<?php

declare(strict_types=1);

namespace Llmor\Cli\Config;

/**
 * Immutable, resolved configuration for a single CLI invocation.
 *
 * Holds the API host, the (optional) login credentials and the path to the
 * resolved `.llmor` directory where the session is persisted.
 */
final class Configuration
{
    /**
     * @param array<string, string> $values every key of the layered `.env` files
     */
    public function __construct(
        public readonly string $host,
        public readonly ?string $identifier,
        public readonly ?string $secret,
        public readonly ?string $vendor,
        public readonly string $directory,
        private readonly array $values = [],
    ) {
    }

    /**
     * A value from the layered `.llmor/.env` files, or from the process environment,
     * which wins — the same precedence the `LLMOR_*` keys get.
     *
     * The env files are parsed whole anyway; keeping every key is what lets a
     * `: Secret` declaration read its value from a gitignored file sitting next to the
     * credentials instead of from the shell.
     */
    public function env(string $name): ?string
    {
        $value = \getenv($name);
        if (\is_string($value) && '' !== $value) {
            return $value;
        }

        $value = $this->values[$name] ?? null;

        return null !== $value && '' !== $value ? $value : null;
    }

    public function hasCredentials(): bool
    {
        return null !== $this->identifier && '' !== $this->identifier
            && null !== $this->secret && '' !== $this->secret;
    }

    /**
     * Absolute path to the persisted session file inside the `.llmor` directory.
     */
    public function sessionFile(): string
    {
        return $this->directory.\DIRECTORY_SEPARATOR.'session.json';
    }

    /**
     * Absolute path to the credentials env file inside the `.llmor` directory.
     */
    public function envFile(): string
    {
        return $this->directory.\DIRECTORY_SEPARATOR.'.env';
    }
}
