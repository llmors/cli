<?php

declare(strict_types=1);

namespace Llmor\Cli\Secrets;

use Llmor\Cli\Sync\SyncOutcome;

/**
 * What a sync did to one declared secret. Never carries a value — only where one came
 * from, so the report can say "from env BN_TOKEN" without saying what it was.
 */
final class SecretSyncResult implements SyncOutcome
{
    public string $secretAction = self::UNCHANGED;

    public ?int $secretId = null;

    /** How the value was obtained on create, e.g. "env BN_TOKEN". */
    public ?string $valueSource = null;

    public bool $descriptionChanged = false;

    /** @var list<string> */
    public array $usedBy = [];

    /** @var list<string> */
    public array $warnings = [];

    public function __construct(
        public readonly string $declaration,
        public readonly string $name,
    ) {
    }

    public function kind(): string
    {
        return 'secret';
    }

    public function subject(): string
    {
        return $this->declaration;
    }

    public function action(): string
    {
        return $this->secretAction;
    }

    public function detail(): string
    {
        $parts = [null === $this->secretId ? '(new)' : '#'.$this->secretId, $this->name];

        if (null !== $this->valueSource) {
            $parts[] = 'value from '.$this->valueSource;
        }
        if ($this->descriptionChanged) {
            $parts[] = 'description';
        }
        if ([] !== $this->usedBy) {
            $parts[] = 'used by '.\implode(', ', $this->usedBy);
        }

        return \implode(' · ', $parts);
    }

    /**
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * @return list<string>
     */
    public function detailLines(): array
    {
        return [];
    }

    /**
     * @return array{created: int, updated: int, deleted: int}
     */
    public function fileCounts(): array
    {
        return ['created' => 0, 'updated' => 0, 'deleted' => 0];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind(),
            'secret' => $this->declaration,
            'name' => $this->name,
            'action' => $this->secretAction,
            'secret_id' => $this->secretId,
            'value_source' => $this->valueSource,
            'description_changed' => $this->descriptionChanged,
            'used_by' => $this->usedBy,
            'warnings' => $this->warnings,
        ];
    }
}
