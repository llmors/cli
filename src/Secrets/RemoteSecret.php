<?php

declare(strict_types=1);

namespace Llmor\Cli\Secrets;

use Llmor\Cli\Sync\Json;

/**
 * A vendor secret as the API shows it — everything but the value.
 */
final class RemoteSecret
{
    /**
     * @param list<string> $usedBy names of the functions that declare this secret
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $description,
        public readonly bool $hasValue,
        public readonly array $usedBy = [],
        public readonly ?string $lastUsedAt = null,
    ) {
    }

    /**
     * @param array<array-key, mixed> $record
     */
    public static function fromRecord(array $record): ?self
    {
        $id = Json::idOf($record['id'] ?? null);
        $name = Json::stringOf($record['name'] ?? null);
        if (null === $id || '' === $name) {
            return null;
        }

        $usedBy = [];
        foreach (Json::listOf($record['used_by'] ?? null) as $function) {
            $label = Json::stringOf(Json::mapOf($function)['name'] ?? null);
            if ('' !== $label) {
                $usedBy[] = $label;
            }
        }

        $lastUsed = Json::stringOf($record['last_used_at'] ?? null);

        return new self(
            id: $id,
            name: $name,
            description: Json::stringOf($record['description'] ?? null),
            // Older servers omit the flag; a secret that exists was created with a value.
            hasValue: (bool) ($record['has_value'] ?? true),
            usedBy: $usedBy,
            lastUsedAt: '' === $lastUsed ? null : $lastUsed,
        );
    }
}
