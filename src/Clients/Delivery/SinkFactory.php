<?php

declare(strict_types=1);

namespace Llmor\Cli\Clients\Delivery;

use Closure;
use Llmor\Cli\Clients\ClientToken;
use Llmor\Cli\Manifest\ClientDefinition;
use Llmor\Cli\Manifest\DeliverySpec;
use Llmor\Cli\Process\CommandRunner;

/**
 * Turns a client declaration's `[deliver]` block into sinks, labelled `exec#1`,
 * `file#1`, `file#2` in declaration order so the lock file can name the ones a token
 * did not reach.
 */
final class SinkFactory
{
    /**
     * @param ?Closure(DeliveryContext, ClientToken): void $show for the terminal fallback
     */
    public function __construct(
        private readonly ?Closure $show = null,
        private readonly CommandRunner $runner = new CommandRunner(),
    ) {
    }

    /**
     * @return list<TokenSink>
     */
    public function for(ClientDefinition $client): array
    {
        if ([] === $client->deliveries) {
            return [new TtySink($this->show)];
        }

        $sinks = [];
        $counts = [];
        foreach ($client->deliveries as $spec) {
            $counts[$spec->kind] = ($counts[$spec->kind] ?? 0) + 1;
            $label = $spec->kind.'#'.$counts[$spec->kind];

            $sinks[] = DeliverySpec::EXEC === $spec->kind
                ? new ExecSink($label, $spec->settings['command'] ?? '', $spec->settings['cwd'] ?? '.', $this->runner)
                : new FileSink($label, $spec->settings['path'] ?? '', $spec->settings['line'] ?? '', $this->runner);
        }

        return $sinks;
    }
}
