<?php

declare(strict_types=1);

namespace Llmor\Cli\Tests\Unit\Sync;

use Llmor\Cli\Sync\AppLockFile;
use Llmor\Cli\Tests\Support\TempProject;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AppLockFile::class)]
final class AppLockFileClientsTest extends TestCase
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

    public function testClientsLiveBesideAppsWithoutDisturbingThem(): void
    {
        $this->writeProjectFile('llmor.lock', (string) \json_encode([
            'version' => 1,
            'future_key' => 'kept',
            'vendors' => [
                'acme-co' => ['apps' => ['bot' => ['id' => 17, 'app_type' => 'llmor/generic']]],
                'other' => ['apps' => ['x' => ['id' => 1, 'app_type' => 'llmor/generic']]],
            ],
        ]));

        $lock = $this->lock();
        $lock->recordClient('acme-co', 'pjas_prod', 'autopilot', 900, 17, 'pjas-prod-2026-12', ['exec#1']);
        $lock->addRetiring('acme-co', 'pjas_prod', ['id' => 713, 'app_id' => 17, 'name' => 'pjas-2026-12', 'key' => 'autopilot']);

        $fresh = $this->lock();
        self::assertSame(['id' => 900, 'app_id' => 17, 'name' => 'pjas-prod-2026-12', 'undelivered' => ['exec#1']], $fresh->client('acme-co', 'pjas_prod', 'autopilot'));
        self::assertSame([['id' => 713, 'app_id' => 17, 'name' => 'pjas-2026-12', 'key' => 'autopilot']], $fresh->retiring('acme-co', 'pjas_prod'));
        self::assertSame(['id' => 17, 'app_type' => 'llmor/generic'], $fresh->lookup('acme-co', 'bot'));
        self::assertSame(['id' => 1, 'app_type' => 'llmor/generic'], $fresh->lookup('other', 'x'));
        self::assertSame([900 => 'pjas_prod → autopilot', 713 => 'pjas_prod → autopilot (retiring)'], $fresh->claimedClientIds('acme-co'));

        $document = \json_decode($this->readProjectFile('llmor.lock'), true, 32, \JSON_THROW_ON_ERROR);
        self::assertSame('kept', $document['future_key'], 'Keys this version does not know survive.');
        self::assertStringNotContainsString('token', $this->readProjectFile('llmor.lock'));

        // delivered after all: the undelivered list disappears from the file
        $fresh->recordClient('acme-co', 'pjas_prod', 'autopilot', 900, 17, 'pjas-prod-2026-12');
        $fresh->removeRetiring('acme-co', 'pjas_prod', 713);
        $document = \json_decode($this->readProjectFile('llmor.lock'), true, 32, \JSON_THROW_ON_ERROR);
        self::assertSame(['keys' => ['autopilot' => ['app_id' => 17, 'id' => 900, 'name' => 'pjas-prod-2026-12']]], $document['vendors']['acme-co']['clients']['pjas_prod']);

        $fresh->forgetClient('acme-co', 'pjas_prod', 'autopilot');
        self::assertNull($this->lock()->client('acme-co', 'pjas_prod', 'autopilot'));
    }

    public function testAReadOnlyLockNeverWrites(): void
    {
        $lock = new AppLockFile($this->projectPath('llmor.lock'), readOnly: true);
        $lock->recordClient('acme-co', 'c', 'k', 1, 2, 'n');

        self::assertFileDoesNotExist($this->projectPath('llmor.lock'));
    }

    private function lock(): AppLockFile
    {
        return new AppLockFile($this->projectPath('llmor.lock'));
    }
}
