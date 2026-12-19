<?php

declare(strict_types=1);

namespace Llmor\Cli\Clients;

use Llmor\Cli\Sync\Json;

/**
 * A llmor client as the API lists it: its token masked down to the last four characters.
 */
final class RemoteClient
{
    public function __construct(
        public readonly int $id,
        public readonly int $appId,
        public readonly string $name,
        public readonly bool $active,
        public readonly string $tokenTail = '',
        public readonly ?string $lastUsed = null,
        public readonly int $requests = 0,
    ) {
    }

    /**
     * @param array<array-key, mixed> $record
     */
    public static function fromRecord(array $record, int $appId): ?self
    {
        $id = Json::idOf($record['id'] ?? null);
        if (null === $id) {
            return null;
        }

        $lastUsed = Json::stringOf($record['last_used'] ?? null);

        return new self(
            id: $id,
            appId: Json::idOf($record['vendor_app_id'] ?? null) ?? $appId,
            name: Json::stringOf($record['name'] ?? null),
            active: (bool) ($record['active'] ?? false),
            tokenTail: \substr(Json::stringOf($record['token'] ?? null), -4),
            lastUsed: '' === $lastUsed ? null : $lastUsed,
            // Spelled `requets_count` by the API; read both in case it is ever fixed.
            requests: Json::intOf($record['requets_count'] ?? $record['requests_count'] ?? null),
        );
    }
}
