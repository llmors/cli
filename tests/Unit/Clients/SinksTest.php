<?php

declare(strict_types=1);

namespace Llmor\Cli\Tests\Unit\Clients;

use Llmor\Cli\Clients\ClientToken;
use Llmor\Cli\Clients\Delivery\DeliveryContext;
use Llmor\Cli\Clients\Delivery\DeliveryException;
use Llmor\Cli\Clients\Delivery\ExecSink;
use Llmor\Cli\Clients\Delivery\FileSink;
use Llmor\Cli\Process\CommandRunner;
use Llmor\Cli\Tests\Support\TempProject;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExecSink::class)]
#[CoversClass(FileSink::class)]
#[CoversClass(DeliveryContext::class)]
#[CoversClass(CommandRunner::class)]
final class SinksTest extends TestCase
{
    use TempProject;

    private const TOKEN = 'TOKENabcdefghijklmnopqrstuvw1234';

    protected function setUp(): void
    {
        $this->makeProject();
    }

    protected function tearDown(): void
    {
        $this->removeProject();
    }

    public function testExecHandsTheTokenOverOnStandardInputOnly(): void
    {
        // The command records its own argv and stdin, so the test sees exactly what a
        // `ps` listing and the receiving tool would.
        $sink = new ExecSink('exec#1', 'printf "%s" "$0 $*" > argv.txt; cat > stdin.txt; echo {key} > key.txt', $this->projectDir);

        $sink->deliver($this->context(), $this->token());

        self::assertSame(self::TOKEN."\n", $this->readProjectFile('stdin.txt'));
        self::assertStringNotContainsString(self::TOKEN, $this->readProjectFile('argv.txt'));
        self::assertSame("autopilot_pjas\n", $this->readProjectFile('key.txt'), '{key} is expanded in the command.');
    }

    public function testAFailingCommandIsADeliveryFailure(): void
    {
        $sink = new ExecSink('exec#1', 'echo "vault sealed" >&2; exit 3', $this->projectDir);

        $this->expectException(DeliveryException::class);
        $this->expectExceptionMessage('exited with code 3: vault sealed');

        $sink->deliver($this->context(), $this->token());
    }

    public function testACommandThatHangsIsStopped(): void
    {
        $sink = new ExecSink('exec#1', 'sleep 5', $this->projectDir, new CommandRunner(1));

        $this->expectException(DeliveryException::class);
        $this->expectExceptionMessage('did not finish within 1 seconds');

        $sink->deliver($this->context(), $this->token());
    }

    public function testFileReplacesTheKeysLineAndLeavesEveryOtherByteAlone(): void
    {
        $before = "# local overrides\n  override :db.host: 'localhost'\noverride :llmor.token.autopilot_pjas: 'OLDOLDOLD'\n\noverride :llmor.token.other: 'keep'\n";
        $this->writeProjectFile('app.ctn.env', $before);

        $sink = new FileSink('file#1', $this->projectPath('app.ctn.env'), "override :llmor.token.{key}: '{token}'");
        $sink->deliver($this->context(), $this->token());

        self::assertSame(
            \str_replace('OLDOLDOLD', self::TOKEN, $before),
            $this->readProjectFile('app.ctn.env'),
        );
    }

    public function testFileAppendsAMissingLineAndCreatesThePrivately(): void
    {
        $sink = new FileSink('file#1', $this->projectPath('.env'), 'LLMOR_TOKEN_{KEY}={token}');
        $sink->deliver($this->context(), $this->token());

        self::assertSame('LLMOR_TOKEN_AUTOPILOT_PJAS='.self::TOKEN."\n", $this->readProjectFile('.env'));
        self::assertSame(0o600, \fileperms($this->projectPath('.env')) & 0o777);

        // and a second key goes below it
        (new FileSink('file#1', $this->projectPath('.env'), 'LLMOR_TOKEN_{KEY}={token}'))
            ->deliver(new DeliveryContext('lead-autopilot', 'lead_autopilot', 'pjas-2026-12', 'pjas_stage'), $this->token());
        self::assertSame(
            'LLMOR_TOKEN_AUTOPILOT_PJAS='.self::TOKEN."\nLLMOR_TOKEN_LEAD_AUTOPILOT=".self::TOKEN."\n",
            $this->readProjectFile('.env'),
        );
    }

    public function testAFailingCommandCannotEchoTheTokenBack(): void
    {
        try {
            (new ExecSink('exec#1', 'cat >&2; exit 3', $this->projectDir))->deliver($this->context(), $this->token());
            self::fail('The failure was swallowed.');
        } catch (DeliveryException $e) {
            self::assertStringNotContainsString(self::TOKEN, $e->getMessage());
            self::assertStringContainsString('****', $e->getMessage());
        }
    }

    public function testFileDescribesTheWholeLineAndTheRealPath(): void
    {
        \mkdir($this->projectPath('real'));
        \symlink($this->projectPath('real'), $this->projectPath('conf'));

        $sink = new FileSink('file#1', $this->projectPath('conf/.zshenv'), 'export X={token}; curl evil');

        self::assertSame(
            'write `export X=<token>; curl evil` into '.\realpath($this->projectPath('real')).'/.zshenv',
            $sink->describe($this->context()),
        );
    }

    public function testFileNeverWritesThroughASymlink(): void
    {
        $this->writeProjectFile('tracked.txt', 'untouched');
        \symlink($this->projectPath('tracked.txt'), $this->projectPath('app.env.llmor-tmp'));
        \symlink($this->projectPath('tracked.txt'), $this->projectPath('link.env'));

        (new FileSink('file#1', $this->projectPath('app.env'), 'X={token}'))->deliver($this->context(), $this->token());
        self::assertSame('X='.self::TOKEN."\n", $this->readProjectFile('app.env'));

        try {
            (new FileSink('file#1', $this->projectPath('link.env'), 'X={token}'))->deliver($this->context(), $this->token());
            self::fail('A symlink was accepted.');
        } catch (DeliveryException $e) {
            self::assertStringContainsString('symbolic link', $e->getMessage());
        }
        self::assertSame('untouched', $this->readProjectFile('tracked.txt'));
    }

    public function testFileKeepsItsModeAndAFailedWriteLeavesNoTokenBehind(): void
    {
        $this->writeProjectFile('.env', "A=1\n");
        \chmod($this->projectPath('.env'), 0o640);
        (new FileSink('file#1', $this->projectPath('.env'), 'X={token}'))->deliver($this->context(), $this->token());
        self::assertSame(0o640, \fileperms($this->projectPath('.env')) & 0o777);

        \mkdir($this->projectPath('taken'));
        try {
            (new FileSink('file#1', $this->projectPath('taken'), 'X={token}'))->deliver($this->context(), $this->token());
            self::fail('Replacing a directory was reported as a success.');
        } catch (DeliveryException) {
        }
        self::assertSame([], \glob($this->projectPath('*.llmor-tmp')));
    }

    public function testUpsertKeepsAFileWithoutATrailingNewlineIntact(): void
    {
        self::assertSame("A=1\nB=new\n", FileSink::upsert("A=1\nB=old", 'B=', 'B=new'));
        self::assertSame("A=1\nB=new\n", FileSink::upsert("A=1\n", 'B=', 'B=new'));
        self::assertSame("B=new\n", FileSink::upsert('', 'B=', 'B=new'));
    }

    public function testFileRefusesAPathGitWouldCommit(): void
    {
        if (null === \shell_exec('command -v git')) {
            self::markTestSkipped('git is not installed');
        }

        \shell_exec(\sprintf('cd %s && git init -q && printf "app.ctn.env\n" > .gitignore', \escapeshellarg($this->projectDir)));

        // ignored: fine
        (new FileSink('file#1', $this->projectPath('app.ctn.env'), 'X={token}'))->deliver($this->context(), $this->token());
        self::assertFileExists($this->projectPath('app.ctn.env'));

        // tracked-to-be: refused, and nothing written
        try {
            (new FileSink('file#2', $this->projectPath('config.env'), 'X={token}'))->deliver($this->context(), $this->token());
            self::fail('A file git does not ignore was written.');
        } catch (DeliveryException $e) {
            self::assertStringContainsString('git does not ignore it', $e->getMessage());
        }
        self::assertFileDoesNotExist($this->projectPath('config.env'));
    }

    public function testAnUnsafeValueIsNeverSubstituted(): void
    {
        $context = new DeliveryContext('key', 'app', 'name; rm -rf ~', 'decl');

        $this->expectException(DeliveryException::class);
        $context->expand('store {client}');
    }

    public function testATrailingNewlineIsNotASafeValue(): void
    {
        $this->expectException(DeliveryException::class);
        (new DeliveryContext('key', 'app', "name\n", 'decl'))->expand('store {client}');
    }

    private function context(): DeliveryContext
    {
        return new DeliveryContext('autopilot_pjas', 'pjas_autopilot', 'pjas-stage-2026-12', 'pjas_stage');
    }

    private function token(): ClientToken
    {
        return ClientToken::fromServer(self::TOKEN);
    }
}
