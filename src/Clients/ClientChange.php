<?php

declare(strict_types=1);

namespace Llmor\Cli\Clients;

/**
 * What one `clients:*` command did (or, dry, would do) for one consumer key.
 */
final class ClientChange
{
    public const UNCHANGED = 'unchanged';
    public const ADOPTED = 'adopted';
    public const CREATED = 'created';
    public const REPAIRED = 'repaired';
    public const ROTATED = 'rotated';
    public const RETIRED = 'retired';
    public const REVOKED = 'revoked';
    public const FAILED = 'failed';

    /** @var list<string> sinks that received the token */
    public array $delivered = [];

    /** @var list<string> sinks that did not */
    public array $undelivered = [];

    /** @var list<string> what a delivery will do, for the confirmation (dry runs only) */
    public array $plannedDeliveries = [];

    /** @var list<string> */
    public array $notes = [];

    public ?string $error = null;

    /** Whether a dry run of this change would mint a token and run the sinks. */
    public bool $needsDelivery = false;

    public function __construct(
        public readonly string $declaration,
        public readonly string $key,
        public readonly string $app,
        public string $action = self::UNCHANGED,
        public ?int $clientId = null,
        public string $clientName = '',
    ) {
    }

    public function failed(): bool
    {
        return self::FAILED === $this->action || [] !== $this->undelivered;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'client' => $this->declaration,
            'key' => $this->key,
            'app' => $this->app,
            'action' => $this->action,
            'client_id' => $this->clientId,
            'client_name' => $this->clientName,
            'delivered' => $this->delivered,
            'undelivered' => $this->undelivered,
            'notes' => $this->notes,
            'error' => $this->error,
        ];
    }
}
