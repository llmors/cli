<?php

declare(strict_types=1);

namespace Llmor\Cli\Tests\Functional;

use Llmor\Cli\Command\Secrets\SecretsListCommand;
use Llmor\Cli\Command\Secrets\SecretsRotateCommand;
use Llmor\Cli\Command\Secrets\SecretsSetCommand;
use Llmor\Cli\Command\Sync\SyncCommand;
use Llmor\Cli\Config\Configuration;
use Llmor\Cli\Secrets\SecretSynchronizer;
use Llmor\Cli\Tests\Support\FakeLlmorApi;
use Llmor\Cli\Tests\Support\TempProject;
use Llmor\Cli\Tests\Support\TestClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(SyncCommand::class)]
#[CoversClass(SecretSynchronizer::class)]
#[CoversClass(SecretsSetCommand::class)]
#[CoversClass(SecretsRotateCommand::class)]
#[CoversClass(SecretsListCommand::class)]
final class SecretsCommandTest extends TestCase
{
    use TempProject;

    private const VALUE = 'bn-secret-value-0123456789';

    /** @var list<array<string, mixed>> the fake server's secrets */
    private array $secrets = [];

    protected function setUp(): void
    {
        $this->makeProject();
        $this->writeProjectFile('llmor.scsc', <<<'SCSC'
            bn_token: Secret {
              [name]        = 'BN_MANAGER_TOKEN'
              [description] = 'bn-manager client 20'
              [source]      = { [env] = 'BN_TOKEN_FOR_TEST' }
            }
            SCSC);
    }

    protected function tearDown(): void
    {
        $this->removeProject();
    }

    public function testSyncCreatesAMissingSecretFromTheLlmorEnvFile(): void
    {
        $api = $this->api();
        $tester = $this->sync($api, ['BN_TOKEN_FOR_TEST' => self::VALUE]);

        $tester->setInputs(['yes']);
        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        self::assertStringContainsString('local variable BN_TOKEN_FOR_TEST as the vendor secret BN_MANAGER_TOKEN', $tester->getDisplay());

        $create = $api->findCall('POST', '#/v1/vendors/42/secrets$#');
        self::assertSame(['name' => 'BN_MANAGER_TOKEN', 'description' => 'bn-manager client 20', 'value' => self::VALUE], $create['body'] ?? null);
        self::assertStringContainsString('value from env BN_TOKEN_FOR_TEST', $tester->getDisplay());
        self::assertStringNotContainsString(self::VALUE, $tester->getDisplay());
    }

    public function testAnEnvValueIsNeverUploadedWithoutApproval(): void
    {
        foreach ([[['no'], true, []], [[], false, []], [[], true, ['--json' => true]]] as [$answers, $interactive, $options]) {
            $api = $this->api();
            $tester = $this->sync($api, ['BN_TOKEN_FOR_TEST' => self::VALUE]);
            $tester->setInputs($answers);

            self::assertSame(0, $tester->execute($options, ['interactive' => $interactive]), $tester->getDisplay());
            self::assertSame([], $api->writes());
            self::assertStringContainsString('was not approved', $tester->getDisplay());
            self::assertStringNotContainsString(self::VALUE, $tester->getDisplay());
        }

        $api = $this->api();
        $tester = $this->sync($api, ['BN_TOKEN_FOR_TEST' => self::VALUE]);
        self::assertSame(0, $tester->execute(['--yes' => true], ['interactive' => false]), $tester->getDisplay());
        self::assertSame(['POST /v1/vendors/42/secrets'], $api->writes());
    }

    public function testRotateShowsWhereTheCommandRunsAndEscapesItsErrors(): void
    {
        \mkdir($this->projectDir.'/tools');
        $this->writeProjectFile('llmor.scsc', <<<'SCSC'
            bn_token: Secret {
              [name]   = 'BN_MANAGER_TOKEN'
              [source] = { [exec] = { command = 'printf "\\033[8mhidden" >&2; exit 1'  cwd = './tools' } }
            }
            SCSC);

        $tester = new CommandTester(new SecretsRotateCommand(TestClient::forApi($this->api(), $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));
        $tester->setInputs(['yes']);

        self::assertSame(1, $tester->execute(['secret' => 'bn_token']));
        self::assertMatchesRegularExpression('#exit 1` in \S*/tools\?#', $tester->getDisplay());
        self::assertStringContainsString('\\x1B[8mhidden', $tester->getDisplay());
        self::assertStringNotContainsString("\e", $tester->getDisplay());
    }

    public function testAPromptDescriptionCannotRestyleTheTerminal(): void
    {
        $this->writeProjectFile('llmor.scsc', "bn_token: Secret { [name] = 'BN_MANAGER_TOKEN' [description] = 'x\e[8m<options=conceal>y' [source] = { [prompt] = true } }");

        $tester = $this->sync($this->api(), []);
        $tester->setInputs(['']);
        $tester->execute([]);

        self::assertStringContainsString('\\x1B[8m<options=conceal>y', $tester->getDisplay());
        self::assertStringNotContainsString("\e", $tester->getDisplay());
    }

    public function testAnExistingSecretNeverHasItsValueSent(): void
    {
        $this->secrets = [['id' => 5, 'name' => 'BN_MANAGER_TOKEN', 'description' => 'old text', 'has_value' => true, 'used_by' => [['id' => 1, 'name' => 'bn_browser']]]];

        $api = $this->api();
        $tester = $this->sync($api, ['BN_TOKEN_FOR_TEST' => 'a-different-value']);
        self::assertSame(0, $tester->execute([]), $tester->getDisplay());

        self::assertSame(['PUT /v1/vendors/42/secrets/5'], $api->writes());
        self::assertSame(['description' => 'bn-manager client 20'], $api->findCall('PUT', '#/secrets/5$#')['body'] ?? null, 'The manifest owns the description, never the value.');
        self::assertStringContainsString('used by bn_browser', $tester->getDisplay());
    }

    public function testNoValueAnywhereIsAWarningNotAFailure(): void
    {
        $api = $this->api();
        $tester = $this->sync($api, []);

        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        self::assertSame([], $api->writes());
        self::assertStringContainsString('missing', $tester->getDisplay());
        self::assertStringContainsString('llmor secrets:set bn_token', $tester->getDisplay());
    }

    public function testSyncNeverRunsAnExecSource(): void
    {
        $marker = $this->projectDir.'/ran';
        $this->writeProjectFile('llmor.scsc', <<<SCSC
            bn_token: Secret {
              [name]   = 'BN_MANAGER_TOKEN'
              [source] = { [exec] = 'touch {$marker}; echo minted-value-0123456789' }
            }
            SCSC);

        foreach ([[], ['--dry-run' => true]] as $options) {
            $api = $this->api();
            $tester = $this->sync($api, []);

            self::assertSame(0, $tester->execute($options), $tester->getDisplay());
            self::assertFileDoesNotExist($marker, 'sync must not run a command from the manifest.');
            self::assertSame([], $api->writes());
            self::assertStringContainsString('missing', $tester->getDisplay());
            self::assertStringContainsString('llmor secrets:rotate bn_token', $tester->getDisplay());
        }
    }

    public function testDryRunWritesNothing(): void
    {
        $api = $this->api();
        $tester = $this->sync($api, ['BN_TOKEN_FOR_TEST' => self::VALUE]);

        self::assertSame(0, $tester->execute(['--dry-run' => true]), $tester->getDisplay());
        self::assertSame([], $api->writes());
        self::assertStringContainsString('created', $tester->getDisplay());
    }

    public function testWithoutThePermissionTheSecretsAreSkippedWithAWarning(): void
    {
        $api = (new FakeLlmorApi())
            ->on('GET', '#/v1/vendors$#', static fn (): array => [200, ['data' => [['id' => 42, 'key' => 'acme-co']]]])
            ->on('GET', '#/secrets$#', static fn (): array => [401, ['message' => 'You are not allowed to access this resource.']]);

        $tester = $this->sync($api, ['BN_TOKEN_FOR_TEST' => self::VALUE]);
        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        self::assertStringContainsString('vendor:secrets:manage', $tester->getDisplay());
        self::assertSame([], $api->writes());
    }

    public function testAFunctionReadingAnUnknownSecretIsFlagged(): void
    {
        $this->writeProjectFile('fn/main.lua', "return secret('BN_OTHER')\n");
        $this->writeProjectFile('llmor.scsc', $this->readProjectFile('llmor.scsc')."\nbn_browser: Function { [name] = 'B' [description] = 'D' [runtime] = 'silicon' [srcdir] = './fn' [entry] = 'main.lua' }\n");
        $this->secrets = [['id' => 5, 'name' => 'BN_MANAGER_TOKEN', 'description' => 'bn-manager client 20', 'has_value' => true]];

        $remoteFunction = ['id' => 3, 'function_key' => 'bn_browser', 'name' => 'B', 'description' => 'D', 'runtime' => 'silicon', 'code' => "return secret('BN_OTHER')\n",
            'secret_schema' => [['name' => 'BN_MANAGER_TOKEN', 'description' => ''], ['name' => 'BN_OTHER', 'description' => '']]];
        $api = $this->api()
            ->on('GET', '#/functions$#', static fn (): array => [200, ['data' => [$remoteFunction]]])
            ->on('GET', '#/functions/3/files$#', static fn (): array => [200, ['data' => []]]);

        $tester = $this->sync($api, []);
        self::assertSame(0, $tester->execute(['--function' => 'bn_browser']), $tester->getDisplay());

        $display = $tester->getDisplay();
        self::assertStringContainsString('reads secret BN_OTHER, which the vendor does not have', $display);
        self::assertStringNotContainsString('reads secret BN_MANAGER_TOKEN', $display);
    }

    public function testSetReadsTheValueFromStandardInput(): void
    {
        $this->secrets = [['id' => 5, 'name' => 'BN_MANAGER_TOKEN', 'description' => 'bn-manager client 20', 'has_value' => true]];

        $api = $this->api();
        $tester = new CommandTester(new SecretsSetCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));
        $tester->setInputs([self::VALUE]);

        self::assertSame(0, $tester->execute(['secret' => 'bn_token', '--stdin' => true]), $tester->getDisplay());
        self::assertSame(['value' => self::VALUE], $api->findCall('PUT', '#/secrets/5$#')['body'] ?? null, 'The trailing newline of the pipe is not part of the value.');
        self::assertStringNotContainsString(self::VALUE, $tester->getDisplay());
    }

    public function testRotateRunsTheExecSourceAndStoresItsOutput(): void
    {
        $this->writeProjectFile('llmor.scsc', <<<'SCSC'
            bn_token: Secret {
              [name]   = 'BN_MANAGER_TOKEN'
              [source] = { [exec] = 'printf "minted-%s\n" fresh-value-42' }
            }
            SCSC);
        $this->secrets = [['id' => 5, 'name' => 'BN_MANAGER_TOKEN', 'description' => '', 'has_value' => true]];

        $api = $this->api();
        $tester = new CommandTester(new SecretsRotateCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));

        self::assertSame(0, $tester->execute(['secret' => 'bn_token', '--yes' => true], ['interactive' => false]), $tester->getDisplay());
        self::assertSame(['value' => 'minted-fresh-value-42'], $api->findCall('PUT', '#/secrets/5$#')['body'] ?? null);
    }

    public function testListShowsDeclaredSecretsTheVendorLacks(): void
    {
        $this->secrets = [['id' => 9, 'name' => 'CONSOLE_ONLY', 'description' => '', 'has_value' => true]];

        $tester = new CommandTester(new SecretsListCommand(TestClient::forApi($this->api(), $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));
        self::assertSame(0, $tester->execute(['--json' => true]), $tester->getDisplay());

        $rows = \json_decode($tester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertSame([['CONSOLE_ONLY', 'set', null], ['BN_MANAGER_TOKEN', 'missing', 'bn_token']], \array_map(static fn (array $r): array => [$r['name'], $r['state'], $r['declared_as']], $rows));
    }

    /**
     * @param array<string, string> $env the layered `.llmor/.env` values
     */
    private function sync(FakeLlmorApi $api, array $env): CommandTester
    {
        $config = new Configuration('https://api.test', 'admin@test.llmor', 'pw', TestClient::VENDOR_KEY, $this->projectDir, $env);

        return new CommandTester(new SyncCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir, $config));
    }

    private function api(): FakeLlmorApi
    {
        return (new FakeLlmorApi())
            ->on('GET', '#/v1/vendors$#', static fn (): array => [200, ['data' => [['id' => 42, 'key' => 'acme-co']]]])
            ->on('GET', '#/secrets$#', fn (): array => [200, ['data' => $this->secrets, 'meta' => ['total_count' => \count($this->secrets)]]])
            ->on('POST', '#/secrets$#', static fn (string $m, string $p, array $body): array => [200, ['data' => ['id' => 6, 'name' => $body['name'], 'description' => $body['description'] ?? '', 'has_value' => true]]])
            ->on('PUT', '#/secrets/\d+$#', static fn (): array => [200, ['data' => []]]);
    }
}
