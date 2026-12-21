<?php

declare(strict_types=1);

namespace Llmor\Cli\Tests\Unit\Manifest;

use Llmor\Cli\Manifest\Builder\ClientDefinitionBuilder;
use Llmor\Cli\Manifest\Builder\SecretDefinitionBuilder;
use Llmor\Cli\Manifest\DeliverySpec;
use Llmor\Cli\Manifest\Manifest;
use Llmor\Cli\Manifest\ManifestException;
use Llmor\Cli\Manifest\ManifestParser;
use Llmor\Cli\Manifest\SecretSourceSpec;
use Llmor\Cli\Tests\Support\TempProject;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SecretDefinitionBuilder::class)]
#[CoversClass(ClientDefinitionBuilder::class)]
#[CoversClass(ManifestParser::class)]
final class SecretAndClientDeclarationTest extends TestCase
{
    use TempProject;

    protected function setUp(): void
    {
        $this->makeProject();
    }

    protected function tearDown(): void
    {
        $this->removeProject();
    }

    public function testASecretDeclaresItsNameDescriptionAndSource(): void
    {
        $manifest = $this->parse(<<<'SCSC'
            bn_token: Secret {
              [name]        = 'BN_MANAGER_TOKEN'
              [description] = 'bn-manager client 20'
              [source]      = { [env] = 'BN_TOKEN' }
            }
            SCSC);

        $secret = $manifest->getSecret('bn_token');
        self::assertNotNull($secret);
        self::assertSame('BN_MANAGER_TOKEN', $secret->name);
        self::assertSame('bn-manager client 20', $secret->description);
        self::assertSame(SecretSourceSpec::ENV, $secret->source?->kind);
        self::assertSame('BN_TOKEN', $secret->source->value);
    }

    public function testASecretNameDefaultsToTheUpperCasedDeclaration(): void
    {
        $secret = $this->parse("bn_token: Secret { }\n")->getSecret('bn_token');

        self::assertSame('BN_TOKEN', $secret?->name);
        self::assertNull($secret->source, 'No source is fine: the value then comes from `secrets:set`.');
    }

    public function testPromptAndExecSourcesParse(): void
    {
        $manifest = $this->parse(<<<'SCSC'
            a: Secret { [source] = { prompt } }
            b: Secret { [source] = { [exec] = './mint.sh' } }
            c: Secret { [source] = { [exec] = { command = './mint.sh agent'  cwd = './ops' } } }
            SCSC);

        self::assertSame(SecretSourceSpec::PROMPT, $manifest->getSecret('a')?->source?->kind);
        self::assertSame('./mint.sh', $manifest->getSecret('b')?->source?->value);
        self::assertSame($this->projectDir, $manifest->getSecret('b')->source->cwd, 'An exec source runs next to the manifest by default.');
        self::assertSame($this->projectDir.'/./ops', $manifest->getSecret('c')?->source?->cwd, 'Resolved against the manifest directory, like every other path.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidSecrets(): iterable
    {
        yield 'a literal value' => ["x: Secret { [value] = 'hunter2' }", 'never carries its value'];
        yield 'a lower-case name' => ["x: Secret { [name] = 'bn_token' }", 'upper case'];
        yield 'two sources' => ["x: Secret { [source] = { [env] = 'A'  [exec] = 'b' } }", 'exactly one'];
        yield 'an unknown source' => ["x: Secret { [source] = { [vault] = 'a' } }", 'not a source'];
        yield 'an unknown key' => ['x: Secret { [rotate] = true }', 'not a secret setting'];
        yield 'an env source without a variable' => ["x: Secret { [source] = { [env] = 'not a var' } }", 'environment variable'];
        yield 'an env source reading the CLI\'s own settings' => ["x: Secret { [source] = { [env] = 'LLMOR_SECRET' } }", 'may not read LLMOR_SECRET'];
        yield 'two declarations, one name' => ["x: Secret { [name] = 'A' }\ny: Secret { [name] = 'A' }", 'already declared by "x"'];
    }

    #[DataProvider('invalidSecrets')]
    public function testInvalidSecretsAreRejected(string $scsc, string $message): void
    {
        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage($message);

        $this->parse($scsc."\n");
    }

    public function testAClientMapsConsumerKeysToAppsAndDeliveries(): void
    {
        $manifest = $this->parse(<<<'SCSC'
            support_bot: App { [app_type] = 'llmor/generic' }

            pjas_stage: Client {
              [name] = 'pjas-stage'
              [apps] = {
                [designer_autogen_variables] = support_bot
                [form_make_question]         = 713
              }
              [deliver] = {
                [exec] = { command = 'bin/secrets set stage/pjas llmor.{key} -'  cwd = '../orchestrator' }
                [file] = { path = './app.ctn.env'  line = "override :llmor.token.{key}: '{token}'" }
                [file] = { path = './.env'  line = 'LLMOR_TOKEN_{KEY}={token}' }
              }
            }
            SCSC);

        $client = $manifest->getClient('pjas_stage');
        self::assertNotNull($client);
        self::assertSame('pjas-stage', $client->prefix);

        self::assertSame('support_bot', $client->target('designer_autogen_variables')?->app);
        self::assertNull($client->target('designer_autogen_variables')->appId);
        self::assertSame(713, $client->target('form_make_question')?->appId, 'A numeric target addresses an app this manifest does not declare.');

        self::assertSame([DeliverySpec::EXEC, DeliverySpec::FILE, DeliverySpec::FILE], \array_map(static fn (DeliverySpec $d): string => $d->kind, $client->deliveries), 'Sinks keep their order, and [file] may repeat.');
        self::assertSame($this->projectDir.'/../orchestrator', $client->deliveries[0]->settings['cwd'], 'A cwd resolves against the manifest directory.');
        self::assertSame($this->projectDir.'/./app.ctn.env', $client->deliveries[1]->settings['path']);
    }

    public function testAListOfAppsUsesEachDeclarationNameAsItsKey(): void
    {
        $client = $this->parse(<<<'SCSC'
            a: App { [app_type] = 'llmor/generic' }
            b: App { [app_type] = 'llmor/generic' }
            web: Client { [apps] = { a, b } }
            SCSC)->getClient('web');

        self::assertNotNull($client);
        self::assertSame(['a', 'b'], \array_map(static fn ($t): string => $t->key, $client->targets));
        self::assertSame('web', $client->prefix, 'The prefix defaults to the declaration name.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidClients(): iterable
    {
        $app = "bot: App { [app_type] = 'llmor/generic' }\nfn: Function { [name] = 'F' [description] = 'D' [runtime] = 'silicon' [srcdir] = './src' [entry] = 'main.lua' }\n";

        yield 'no apps' => [$app.'c: Client { }', 'must name at least one app'];
        yield 'an undeclared app' => [$app.'c: Client { [apps] = { [k] = nope } }', 'undeclared app "nope"'];
        yield 'a function as the app' => [$app.'c: Client { [apps] = { [k] = fn } }', 'which is a function, not an app'];
        yield 'a token on the command line' => [$app."c: Client { [apps] = { bot } [deliver] = { [exec] = { command = 'store {token}' } } }", 'standard input'];
        yield 'an unknown placeholder' => [$app."c: Client { [apps] = { bot } [deliver] = { [exec] = { command = 'store {kye}' } } }", 'unknown placeholder {kye}'];
        yield 'a file line without the token' => [$app."c: Client { [apps] = { bot } [deliver] = { [file] = { path = '.env' line = 'X={key}' } } }", '{token} exactly once'];
        yield 'a file line starting with the token' => [$app."c: Client { [apps] = { bot } [deliver] = { [file] = { path = '.env' line = '{token}' } } }", 'must not start with {token}'];
        yield 'an unknown sink' => [$app."c: Client { [apps] = { bot } [deliver] = { [slack] = { url = 'x' } } }", 'not a delivery'];
    }

    #[DataProvider('invalidClients')]
    public function testInvalidClientsAreRejected(string $scsc, string $message): void
    {
        $this->writeProjectFile('src/main.lua', "return 1\n");

        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage($message);

        $this->parse($scsc."\n");
    }

    public function testSecretsAndClientsShareTheDeclarationNamespace(): void
    {
        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage('Duplicate declaration "shared"');

        $this->parse("shared: Secret { }\nshared: App { [app_type] = 'llmor/generic' }\n");
    }

    private function parse(string $scsc): Manifest
    {
        $path = $this->writeProjectFile('llmor.scsc', $scsc);

        return (new ManifestParser())->parseFile($path);
    }
}
