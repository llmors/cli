<?php

declare(strict_types=1);

namespace Llmor\Cli\Manifest;

/**
 * One place a newly minted client token is handed to, as declared under `[deliver]`.
 *
 * - `exec`: a command that receives the token on standard input (`command`, `cwd`).
 * - `file`: a line upserted into a local, git-ignored file (`path`, `line`).
 *
 * Settings are kept as declared strings; {@see \Llmor\Cli\Clients\Delivery\SinkFactory}
 * turns them into a sink, which is where the per-kind rules are enforced.
 */
final class DeliverySpec
{
    public const EXEC = 'exec';
    public const FILE = 'file';

    /**
     * @param array<string, string> $settings
     */
    public function __construct(
        public readonly string $kind,
        public readonly array $settings,
    ) {
    }
}
