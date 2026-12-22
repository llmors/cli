<?php

declare(strict_types=1);

namespace Llmor\Cli\Clients;

use Stringable;

/**
 * A freshly minted client token, held only for as long as it takes to deliver it.
 *
 * The value is reachable through {@see reveal()} alone: string conversion, `var_dump`,
 * `print_r` and a serialized exception trace all see the masked form, so a token
 * cannot leak into an error message by accident — only by a call that says so.
 */
final class ClientToken implements Stringable
{
    /** What llmor generates: 32 random alphanumerics. Anything else is refused. */
    public const PATTERN = '/^[A-Za-z0-9_-]{16,256}$/D';

    private function __construct(private readonly string $value)
    {
    }

    /**
     * @throws ClientException when the server handed back something that is not a token
     */
    public static function fromServer(mixed $value): self
    {
        // Validated before any sink sees it: the token is substituted into file lines,
        // and a quote or newline in it would let it rewrite the line around it.
        if (!\is_string($value) || 1 !== \preg_match(self::PATTERN, $value)) {
            throw new ClientException('The API did not return a usable client token — nothing was delivered.');
        }

        return new self($value);
    }

    public function reveal(): string
    {
        return $this->value;
    }

    /** The last four characters, as the console and the API show them. */
    public function tail(): string
    {
        return \substr($this->value, -4);
    }

    public function __toString(): string
    {
        return '…'.$this->tail();
    }

    /**
     * @return array{token: string}
     */
    public function __debugInfo(): array
    {
        return ['token' => (string) $this];
    }

    /**
     * @return array{token: string}
     */
    public function __serialize(): array
    {
        return ['token' => (string) $this];
    }
}
