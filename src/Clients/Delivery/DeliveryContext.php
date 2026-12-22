<?php

declare(strict_types=1);

namespace Llmor\Cli\Clients\Delivery;

/**
 * What a delivery template may say about the token it carries — never the token.
 *
 * Every value here is checked before it is substituted: they end up inside a shell
 * command and inside lines of the consumer's config files.
 */
final class DeliveryContext
{
    /** What a substituted value may contain: no quotes, spaces, `$` or shell syntax. */
    private const SAFE = '/^[A-Za-z0-9_.-]+$/D';

    /**
     * @param string $key         the consumer's name for the token
     * @param string $app         the app's declaration name, or its id
     * @param string $client      the remote client name, e.g. `pjas-prod-2026-12`
     * @param string $declaration the `: Client` declaration
     */
    public function __construct(
        public readonly string $key,
        public readonly string $app,
        public readonly string $client,
        public readonly string $declaration,
    ) {
    }

    /**
     * Expand `{key}`, `{KEY}`, `{app}`, `{client}`, `{declaration}`.
     *
     * @throws DeliveryException when a value is not safe to substitute
     */
    public function expand(string $template): string
    {
        $values = [
            '{key}' => $this->key,
            '{KEY}' => \strtoupper(\str_replace(['-', '.'], '_', $this->key)),
            '{app}' => $this->app,
            '{client}' => $this->client,
            '{declaration}' => $this->declaration,
        ];

        foreach ($values as $placeholder => $value) {
            if (\str_contains($template, $placeholder) && 1 !== \preg_match(self::SAFE, $value)) {
                throw new DeliveryException(\sprintf('Refusing to substitute %s: "%s" contains characters that are not safe in a command or a config line.', $placeholder, $value));
            }
        }

        return \strtr($template, $values);
    }
}
