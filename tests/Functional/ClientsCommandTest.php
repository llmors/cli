<?php

declare(strict_types=1);

namespace Llmor\Cli\Tests\Functional;

use DateTimeImmutable;
use Llmor\Cli\Clients\ClientManager;
use Llmor\Cli\Command\Clients\AbstractClientsCommand;
use Llmor\Cli\Command\Clients\ClientsListCommand;
use Llmor\Cli\Command\Clients\ClientsRetireCommand;
use Llmor\Cli\Command\Clients\ClientsRevokeCommand;
use Llmor\Cli\Command\Clients\ClientsRotateCommand;
use Llmor\Cli\Command\Clients\ClientsSyncCommand;
use Llmor\Cli\Command\Sync\SyncCommand;
use Llmor\Cli\Sync\AppLockFile;
use Llmor\Cli\Tests\Support\FakeLlmorApi;
use Llmor\Cli\Tests\Support\TempProject;
use Llmor\Cli\Tests\Support\TestClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(ClientsSyncCommand::class)]
#[CoversClass(ClientsRotateCommand::class)]
#[CoversClass(ClientsRetireCommand::class)]
#[CoversClass(ClientsRevokeCommand::class)]
#[CoversClass(ClientsListCommand::class)]
#[CoversClass(ClientManager::class)]
final class ClientsCommandTest extends TestCase
{
    use TempProject;

    /** @var array<int, list<array<string, mixed>>> app id => client records, the fake server's state */
    private array $clients = [];

    private int $nextId = 900;

    private int $tokenSeq = 0;

    protected function setUp(): void
    {
        $this->makeProject();
        $this->writeProjectFile('llmor.scsc', $this->manifest());
        $this->lock()->record('acme-co', 'support_bot', 17, 'llmor/generic');
        $this->lock()->record('acme-co', 'autopilot', 18, 'llmor/autopilot');
    }

    protected function tearDown(): void
    {
        $this->removeProject();
    }

    public function testSyncMintsMissingClientsRecordsThemAndDeliversEveryToken(): void
    {
        $api = $this->api();
        $tester = $this->tester(new ClientsSyncCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));

        self::assertSame(0, $tester->execute(['--yes' => true, '--json' => true], ['interactive' => false]), $tester->getDisplay());

        self::assertSame([
            'POST /v1/vendors/42/apps/17/clients',
            'POST /v1/vendors/42/apps/18/clients',
        ], $api->writes());
        self::assertSame('pjas-stage-2026-12', $api->findCall('POST', '#/apps/17/clients$#')['body']['name'] ?? null, 'Named after the prefix and the month.');

        // both sinks got both tokens
        self::assertSame("support=TOKEN000000000000000000000000001\nautopilot=TOKEN000000000000000000000000002\n", $this->readProjectFile('delivered.txt'));
        self::assertSame("LLMOR_TOKEN_SUPPORT=TOKEN000000000000000000000000001\nLLMOR_TOKEN_AUTOPILOT=TOKEN000000000000000000000000002\n", $this->readProjectFile('local.env'));

        self::assertSame(['id' => 900, 'app_id' => 17, 'name' => 'pjas-stage-2026-12', 'undelivered' => []], $this->lock()->client('acme-co', 'pjas_stage', 'support'));
        self::assertStringNotContainsString('TOKEN0', $tester->getDisplay(), '--json never carries a token.');
        self::assertStringNotContainsString('TOKEN0', $this->readProjectFile('llmor.lock'));
    }

    public function testAnExistingClientWithTheDeclaredNameIsAdoptedNotReminted(): void
    {
        $this->clients[17] = [$this->record(713, 17, 'pjas-stage-2026-11')];
        $this->clients[18] = [$this->record(714, 18, 'pjas-stage')];

        $api = $this->api();
        $tester = $this->tester(new ClientsSyncCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));

        self::assertSame(0, $tester->execute([], ['interactive' => false]), $tester->getDisplay());
        self::assertSame([], $api->writes(), 'Adoption writes nothing remotely and delivers nothing.');
        self::assertStringContainsString('adopted', $tester->getDisplay());
        self::assertSame(713, $this->lock()->client('acme-co', 'pjas_stage', 'support')['id'] ?? null);
        self::assertFileDoesNotExist($this->projectPath('delivered.txt'));
    }

    public function testNonInteractiveDeliveryNeedsYes(): void
    {
        $api = $this->api();
        $tester = $this->tester(new ClientsSyncCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));

        self::assertSame(1, $tester->execute([], ['interactive' => false]));
        self::assertStringContainsString('pass --yes', $tester->getDisplay());
        self::assertSame([], $api->writes(), 'Declining mints nothing.');
    }

    public function testDryRunShowsWhereTokensWouldGoAndChangesNothing(): void
    {
        $api = $this->api();
        $tester = $this->tester(new ClientsSyncCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));

        self::assertSame(0, $tester->execute(['--dry-run' => true], ['interactive' => false]), $tester->getDisplay());
        self::assertSame([], $api->writes());
        self::assertStringContainsString('would exec#1: run `printf', $tester->getDisplay());
        self::assertNull($this->lock()->client('acme-co', 'pjas_stage', 'support'));
    }

    public function testATokenNoSinkReceivedIsSwitchedOffAndRepairedOnTheNextSync(): void
    {
        $this->writeProjectFile('llmor.scsc', \str_replace("command = 'printf", "command = 'exit 3; printf", $this->manifest(withFile: false)));

        $api = $this->api();
        $tester = $this->tester(new ClientsSyncCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));
        self::assertSame(1, $tester->execute(['--yes' => true, '--key' => ['support']], ['interactive' => false]));

        self::assertSame(['POST /v1/vendors/42/apps/17/clients', 'PUT /v1/vendors/42/apps/17/clients/900'], $api->writes());
        self::assertFalse($api->findCall('PUT', '#/clients/900$#')['body']['active'] ?? true, 'Nobody holds the token, so nobody may use it.');
        self::assertSame(['exec#1'], $this->lock()->client('acme-co', 'pjas_stage', 'support')['undelivered'] ?? null, 'The client is recorded even though delivery failed.');
        self::assertStringContainsString('switched off', $tester->getDisplay());

        // fix the delivery; the next sync rotates, switches it back on and delivers
        $this->writeProjectFile('llmor.scsc', $this->manifest(withFile: false));
        $api = $this->api();
        $tester = $this->tester(new ClientsSyncCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));
        self::assertSame(0, $tester->execute(['--yes' => true, '--key' => ['support']], ['interactive' => false]), $tester->getDisplay());

        self::assertSame(['POST /v1/vendors/42/apps/17/clients/900/rotate', 'PUT /v1/vendors/42/apps/17/clients/900'], $api->writes());
        self::assertTrue($api->findCall('PUT', '#/clients/900$#')['body']['active'] ?? false);
        self::assertSame([], $this->lock()->client('acme-co', 'pjas_stage', 'support')['undelivered'] ?? null);
        self::assertStringContainsString('repaired', $tester->getDisplay());
    }

    public function testTwoPhaseRotationKeepsTheOldClientUntilRetired(): void
    {
        $this->clients[17] = [$this->record(713, 17, 'pjas-stage-2026-11')];
        $this->lock()->recordClient('acme-co', 'pjas_stage', 'support', 713, 17, 'pjas-stage-2026-11');

        $api = $this->api();
        $rotate = $this->tester(new ClientsRotateCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));
        self::assertSame(0, $rotate->execute(['--yes' => true, '--key' => ['support']], ['interactive' => false]), $rotate->getDisplay());

        self::assertSame(['POST /v1/vendors/42/apps/17/clients'], $api->writes(), 'The old client is left alone until the deploy.');
        self::assertSame(900, $this->lock()->client('acme-co', 'pjas_stage', 'support')['id'] ?? null);
        self::assertSame([713], \array_column($this->lock()->retiring('acme-co', 'pjas_stage'), 'id'));

        // sync nags until it is retired
        $sync = new CommandTester(new SyncCommand(TestClient::forApi($this->api(), $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));
        $sync->execute(['--dry-run' => true]);
        self::assertStringContainsString('still live from a rotation', $sync->getDisplay());

        $api = $this->api();
        $retire = $this->tester(new ClientsRetireCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));
        self::assertSame(0, $retire->execute(['--yes' => true], ['interactive' => false]), $retire->getDisplay());

        self::assertSame(['POST /v1/vendors/42/apps/17/clients/713/rotate', 'PUT /v1/vendors/42/apps/17/clients/713'], $api->writes(), 'Rotated first, so the leaked value is dead even if someone switches it back on.');
        self::assertFalse($api->findCall('PUT', '#/clients/713$#')['body']['active'] ?? true);
        self::assertSame([], $this->lock()->retiring('acme-co', 'pjas_stage'));
    }

    public function testRetiringIsRefusedWhileTheNewTokenIsUndelivered(): void
    {
        $this->clients[17] = [$this->record(713, 17, 'old'), $this->record(900, 17, 'new')];
        $this->lock()->recordClient('acme-co', 'pjas_stage', 'support', 900, 17, 'new', ['exec#1']);
        $this->lock()->addRetiring('acme-co', 'pjas_stage', ['id' => 713, 'app_id' => 17, 'name' => 'old', 'key' => 'support']);

        $api = $this->api();
        $retire = $this->tester(new ClientsRetireCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));

        self::assertSame(1, $retire->execute(['--yes' => true], ['interactive' => false]));
        self::assertSame([], $api->writes());
        self::assertStringContainsString('may still use #713', $retire->getDisplay());
    }

    public function testAKeyWithoutPermissionFailsAloneAndTheOthersProceed(): void
    {
        $api = (new FakeLlmorApi())
            ->on('GET', '#/v1/vendors$#', static fn (): array => [200, ['data' => [['id' => 42, 'key' => 'acme-co']]]])
            ->on('GET', '#/apps/17/clients$#', static fn (): array => [401, ['message' => 'You are not allowed to manage clients.']]);
        $this->route($api);

        $tester = $this->tester(new ClientsSyncCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));
        self::assertSame(1, $tester->execute(['--yes' => true], ['interactive' => false]));

        self::assertSame(['POST /v1/vendors/42/apps/18/clients'], $api->writes());
        self::assertStringContainsString('may not manage the clients of app #17', $tester->getDisplay());
    }

    public function testADeliveryThatCannotBePlannedNeverRunsUnapproved(): void
    {
        // file#1 needs {client}, whose value is unsafe; exec#1 could run — and must not.
        $this->writeProjectFile('llmor.scsc', \str_replace('LLMOR_TOKEN_{KEY}={token}', '{client}={token}', $this->manifest()));
        $this->clients[17] = [$this->record(713, 17, 'My client')];
        $this->lock()->recordClient('acme-co', 'pjas_stage', 'support', 713, 17, 'My client');

        foreach ([[], ['--yes' => true]] as $options) {
            $api = $this->api();
            $tester = $this->tester(new ClientsRotateCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));

            self::assertSame(1, $tester->execute(['--now' => true, '--key' => ['support'], ...$options], ['interactive' => false]));
            self::assertSame([], $api->writes(), 'The live token survives.');
            self::assertFileDoesNotExist($this->projectPath('delivered.txt'));
            self::assertStringContainsString('Refusing to substitute {client}', $tester->getDisplay());
        }
    }

    public function testADeliveryWhosePlanFailedIsNotRunWhenTheRealPassWouldSucceed(): void
    {
        $calls = 0;
        $api = (new FakeLlmorApi())
            ->on('GET', '#/v1/vendors$#', static fn (): array => [200, ['data' => [['id' => 42, 'key' => 'acme-co']]]])
            ->on('GET', '#/apps/17/clients$#', static function () use (&$calls): array {
                return 1 === ++$calls ? [500, ['message' => 'hiccup']] : [200, ['data' => [], 'meta' => ['total_count' => 0]]];
            });
        $this->route($api);

        $tester = $this->tester(new ClientsSyncCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));
        self::assertSame(1, $tester->execute(['--key' => ['support']], ['interactive' => false]));

        self::assertGreaterThan(1, $calls);
        self::assertSame([], $api->writes());
        self::assertStringContainsString('not the one that was planned', $tester->getDisplay());
    }

    public function testATokenIsOnlyShownOnARealTerminal(): void
    {
        $this->writeProjectFile('llmor.scsc', "support_bot: App { [app_type] = 'llmor/generic' }\npjas_stage: Client { [name] = 'pjas-stage' [apps] = { [support] = support_bot } }\n");

        foreach ([false, true] as $terminal) {
            $api = $this->api();
            $command = new ClientsSyncCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir);
            $command->isTerminal = static fn (): bool => $terminal;
            $tester = $this->tester($command);

            self::assertSame($terminal ? 0 : 1, $tester->execute(['--yes' => true]), $tester->getDisplay());
            self::assertSame($terminal ? ['POST /v1/vendors/42/apps/17/clients'] : [], $api->writes(), 'Nothing is minted when nobody can receive it.');
            self::assertSame($terminal, \str_contains($tester->getDisplay(), 'TOKEN0'));
        }
    }

    public function testRetireRefusesAnIdTheLockFileDescribesWrongly(): void
    {
        $this->clients[17] = [$this->record(713, 17, 'other-prod'), $this->record(900, 17, 'new')];
        $this->lock()->recordClient('acme-co', 'pjas_stage', 'support', 900, 17, 'new');
        $this->lock()->addRetiring('acme-co', 'pjas_stage', ['id' => 713, 'app_id' => 17, 'name' => 'pjas-stage-2026-11', 'key' => 'support']);
        $this->lock()->addRetiring('acme-co', 'pjas_stage', ['id' => 900, 'app_id' => 17, 'name' => 'new', 'key' => 'support']);

        $api = $this->api();
        $retire = $this->tester(new ClientsRetireCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));

        self::assertSame(1, $retire->execute(['--yes' => true], ['interactive' => false]));
        self::assertSame([], $api->writes());
        self::assertStringContainsString('#713 is named "other-prod"', $retire->getDisplay());
        self::assertStringContainsString('#900 is the current client of', $retire->getDisplay());
    }

    public function testRetireAndRevokeNameTheClientTheServerHas(): void
    {
        $this->clients[17] = [$this->record(713, 17, 'old', '2026-12-17 10:00:00', 42), $this->record(900, 17, 'server-name')];
        $this->lock()->recordClient('acme-co', 'pjas_stage', 'support', 900, 17, 'lock-name');
        $this->lock()->addRetiring('acme-co', 'pjas_stage', ['id' => 713, 'app_id' => 17, 'name' => 'old', 'key' => 'support']);

        $api = $this->api();
        $retire = $this->tester(new ClientsRetireCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));
        $retire->setInputs(['no']);
        self::assertSame(0, $retire->execute([]));
        self::assertStringContainsString('#713 old  app support_bot · last used 2026-12-17 10:00:00, 42 request(s)', $retire->getDisplay());

        $revoke = $this->tester(new ClientsRevokeCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));
        $revoke->setInputs(['no']);
        self::assertSame(0, $revoke->execute(['client' => 'pjas_stage', '--key' => 'support']));
        self::assertStringContainsString('Revoke client #900 server-name on app support_bot', $revoke->getDisplay());
        self::assertSame([], $api->writes());
    }

    public function testRevokeKillsTheTokenAndForgetsTheClient(): void
    {
        $this->clients[17] = [$this->record(713, 17, 'pjas-stage-2026-11')];
        $this->lock()->recordClient('acme-co', 'pjas_stage', 'support', 713, 17, 'pjas-stage-2026-11');

        $api = $this->api();
        $tester = $this->tester(new ClientsRevokeCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));
        self::assertSame(0, $tester->execute(['client' => 'pjas_stage', '--key' => 'support', '--yes' => true], ['interactive' => false]), $tester->getDisplay());

        self::assertSame(['POST /v1/vendors/42/apps/17/clients/713/rotate', 'PUT /v1/vendors/42/apps/17/clients/713'], $api->writes());
        self::assertNull($this->lock()->client('acme-co', 'pjas_stage', 'support'));
    }

    public function testARepointedKeyCanBeRevokedAndThenMintedOnTheNewApp(): void
    {
        $this->clients[17] = [$this->record(713, 17, 'pjas-stage-2026-11')];
        $this->lock()->recordClient('acme-co', 'pjas_stage', 'support', 713, 17, 'pjas-stage-2026-11');
        $this->writeProjectFile('llmor.scsc', \str_replace('[support] = support_bot', '[support] = autopilot', $this->manifest()));

        $api = $this->api();
        $sync = $this->tester(new ClientsSyncCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));
        self::assertSame(1, $sync->execute(['--key' => ['support'], '--yes' => true], ['interactive' => false]));
        self::assertStringContainsString('clients:revoke', $sync->getDisplay());
        self::assertSame([], $api->writes());

        $revoke = $this->tester(new ClientsRevokeCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));
        self::assertSame(0, $revoke->execute(['client' => 'pjas_stage', '--key' => 'support', '--yes' => true], ['interactive' => false]), $revoke->getDisplay());
        self::assertSame(['POST /v1/vendors/42/apps/17/clients/713/rotate', 'PUT /v1/vendors/42/apps/17/clients/713'], $api->writes(), 'The old client dies on the app it lives on.');

        $api = $this->api();
        $sync = $this->tester(new ClientsSyncCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));
        self::assertSame(0, $sync->execute(['--key' => ['support'], '--yes' => true], ['interactive' => false]), $sync->getDisplay());
        self::assertSame(['POST /v1/vendors/42/apps/18/clients'], $api->writes());
    }

    public function testListShowsTheStateOfEveryKeyWithoutTokens(): void
    {
        $this->clients[17] = [$this->record(713, 17, 'pjas-stage-2026-11', lastUsed: '2026-12-17 10:00:00', requests: 42)];
        $this->lock()->recordClient('acme-co', 'pjas_stage', 'support', 713, 17, 'pjas-stage-2026-11');

        $api = $this->api();
        $tester = $this->tester(new ClientsListCommand(TestClient::forApi($api, $this->projectDir), TestClient::VENDOR_KEY, $this->projectDir));
        self::assertSame(0, $tester->execute(['--json' => true]), $tester->getDisplay());

        $rows = \json_decode($tester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertSame(['support', 'ok', 42, 'abcd'], [$rows[0]['key'], $rows[0]['state'], $rows[0]['requests'], $rows[0]['token_tail']]);
        self::assertSame(['autopilot', 'missing'], [$rows[1]['key'], $rows[1]['state']]);
        self::assertSame([], $api->writes());
    }

    private function tester(AbstractClientsCommand $command): CommandTester
    {
        $command->clock = static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-18');

        return new CommandTester($command);
    }

    /**
     * A fake clients API with real state: creates and rotations show up in later lists.
     */
    private function api(): FakeLlmorApi
    {
        $api = (new FakeLlmorApi())
            ->on('GET', '#/v1/vendors$#', static fn (): array => [200, ['data' => [['id' => 42, 'key' => 'acme-co']]]]);

        return $this->route($api);
    }

    private function route(FakeLlmorApi $api): FakeLlmorApi
    {
        return $api
            ->on('GET', '#/apps/(\d+)/clients$#', function (string $method, string $path): array {
                $app = (int) (\preg_match('#/apps/(\d+)/#', $path, $m) ? $m[1] : 0);

                return [200, ['data' => $this->clients[$app] ?? [], 'meta' => ['total_count' => \count($this->clients[$app] ?? [])]]];
            })
            ->on('POST', '#/apps/(\d+)/clients$#', function (string $method, string $path, array $body): array {
                $app = (int) (\preg_match('#/apps/(\d+)/#', $path, $m) ? $m[1] : 0);
                $record = $this->record($this->nextId++, $app, (string) $body['name']);
                $this->clients[$app][] = $record;

                return [200, ['data' => $record, 'meta' => ['full_token' => $this->nextToken()]]];
            })
            ->on('POST', '#/clients/(\d+)/rotate$#', fn (): array => [200, ['full_token' => $this->nextToken(), 'data' => []]])
            ->on('PUT', '#/apps/(\d+)/clients/(\d+)$#', function (string $method, string $path, array $body): array {
                if (1 !== \preg_match('#/apps/(\d+)/clients/(\d+)$#', $path, $m)) {
                    return [404, ['message' => 'no such client']];
                }
                foreach ($this->clients[(int) $m[1]] ?? [] as $i => $record) {
                    if ($record['id'] === (int) $m[2] && isset($body['active'])) {
                        $this->clients[(int) $m[1]][$i]['active'] = $body['active'];
                    }
                }

                return [200, ['data' => []]];
            });
    }

    /**
     * @return array<string, mixed>
     */
    private function record(int $id, int $app, string $name, ?string $lastUsed = null, int $requests = 0): array
    {
        return [
            'id' => $id,
            'vendor_app_id' => $app,
            'name' => $name,
            'active' => true,
            'token' => \str_repeat('*', 28).'abcd',
            'last_used' => $lastUsed,
            'requets_count' => $requests,
        ];
    }

    private function nextToken(): string
    {
        return \sprintf('TOKEN%027d', ++$this->tokenSeq);
    }

    private function lock(): AppLockFile
    {
        return new AppLockFile($this->projectPath(AppLockFile::FILE_NAME));
    }

    private function manifest(bool $withFile = true): string
    {
        $file = $withFile ? "\n    [file] = { path = './local.env'  line = 'LLMOR_TOKEN_{KEY}={token}' }" : '';

        return <<<SCSC
            support_bot: App { [app_type] = 'llmor/generic' }
            autopilot: App { [app_type] = 'llmor/autopilot' }

            pjas_stage: Client {
              [name] = 'pjas-stage'
              [apps] = { [support] = support_bot  [autopilot] = autopilot }
              [deliver] = {
                [exec] = { command = 'printf "{key}=%s" "\$(cat)" >> delivered.txt; echo >> delivered.txt' }{$file}
              }
            }
            SCSC;
    }
}
