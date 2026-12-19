<?php

declare(strict_types=1);

namespace Llmor\Cli\Clients\Delivery;

use Llmor\Cli\Clients\ClientToken;

/**
 * One place a minted client token is handed to — the bridge between llmor and whatever
 * the consumer actually reads its credentials from.
 */
interface TokenSink
{
    /** A short, stable name for the lock file's `undelivered` list, e.g. `exec#1`. */
    public function label(): string;

    /** What delivering for this key will do, for the confirmation — never the token. */
    public function describe(DeliveryContext $context): string;

    /**
     * @throws DeliveryException
     */
    public function deliver(DeliveryContext $context, ClientToken $token): void;
}
