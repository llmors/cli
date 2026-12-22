<?php

declare(strict_types=1);

namespace Llmor\Cli\Clients\Delivery;

use Llmor\Cli\Clients\ClientToken;
use Llmor\Cli\Process\CommandFailedException;
use Llmor\Cli\Process\CommandRunner;

/**
 * Hands the token to a command on standard input — `bin/secrets set prod/pjas
 * llmor.{key} -`, `gh secret set`, `vault kv put …`, whatever the consumer's secret
 * store speaks. The token is never on the command line.
 */
final class ExecSink implements TokenSink
{
    public function __construct(
        private readonly string $label,
        private readonly string $command,
        private readonly string $cwd,
        private readonly CommandRunner $runner = new CommandRunner(),
    ) {
    }

    public function label(): string
    {
        return $this->label;
    }

    public function describe(DeliveryContext $context): string
    {
        return \sprintf('run `%s` in %s (token on stdin)', $context->expand($this->command), $this->cwd);
    }

    public function deliver(DeliveryContext $context, ClientToken $token): void
    {
        try {
            $this->runner->run($context->expand($this->command), $this->cwd, $token->reveal()."\n");
        } catch (CommandFailedException $e) {
            // The message quotes the command's stderr, which may echo what it was given.
            throw new DeliveryException(\str_replace($token->reveal(), '****', $e->getMessage()));
        }
    }
}
