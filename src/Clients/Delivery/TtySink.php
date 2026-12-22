<?php

declare(strict_types=1);

namespace Llmor\Cli\Clients\Delivery;

use Closure;
use Llmor\Cli\Clients\ClientToken;

/**
 * The fallback when a client declares no `[deliver]`: show the token once, on an
 * interactive terminal only. It is the one moment it can be copied — the API never
 * shows it again.
 */
final class TtySink implements TokenSink
{
    /**
     * @param ?Closure(DeliveryContext, ClientToken): void $show null when nobody is
     *                                                           watching a terminal
     */
    public function __construct(private readonly ?Closure $show)
    {
    }

    public function label(): string
    {
        return 'terminal';
    }

    public function describe(DeliveryContext $context): string
    {
        $this->assertTerminal();

        return 'show it once on this terminal';
    }

    public function deliver(DeliveryContext $context, ClientToken $token): void
    {
        ($this->assertTerminal())($context, $token);
    }

    /**
     * @return Closure(DeliveryContext, ClientToken): void
     *
     * @throws DeliveryException
     */
    private function assertTerminal(): Closure
    {
        return $this->show ?? throw new DeliveryException('No [deliver] is declared and this is not an interactive terminal, so the token could not be handed to anyone.');
    }
}
