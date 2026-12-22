<?php

declare(strict_types=1);

namespace Llmor\Cli\Manifest;

/**
 * The credentials one consumer uses to reach this project's apps, from a
 * `name: Client { … }` declaration.
 *
 * An app is useless until something can call it, and what calls it — a PHP backend, a
 * script, a frontend — holds one llmor client token per app. This declaration says
 * which apps that consumer needs, under which of *its own* names ({@see ClientTarget::$key}),
 * and how a freshly minted token reaches it ({@see $deliveries}). The tokens themselves
 * never touch the manifest or the lock file.
 *
 * One declaration per consumer environment (`pjas_prod`, `pjas_stage`): environments
 * differ in where the token goes, and spelling each out is clearer than a matrix.
 */
final class ClientDefinition
{
    /** A client name prefix: becomes `<prefix>-YYYY-MM` on the server. */
    public const PREFIX_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,199}$/D';

    /**
     * @param string             $declaration the declaration name in the manifest
     * @param string             $prefix      remote client name prefix
     * @param list<ClientTarget> $targets     consumer key → app, in declaration order
     * @param list<DeliverySpec> $deliveries  where each new token goes, in order
     */
    public function __construct(
        public readonly string $declaration,
        public readonly string $prefix,
        public readonly array $targets,
        public readonly array $deliveries = [],
    ) {
    }

    public function target(string $key): ?ClientTarget
    {
        foreach ($this->targets as $target) {
            if ($target->key === $key) {
                return $target;
            }
        }

        return null;
    }
}
