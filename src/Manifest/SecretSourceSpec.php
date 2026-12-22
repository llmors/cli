<?php

declare(strict_types=1);

namespace Llmor\Cli\Manifest;

/**
 * Where a secret's value comes from when the CLI has to supply one.
 *
 * - `env`: a variable read from the process environment, then the project and home
 *   `.llmor/.env` — so a value can sit in a gitignored file next to the credentials.
 * - `prompt`: asked for, hidden, on an interactive terminal.
 * - `exec`: a command whose standard output is the value. This is how a secret that is
 *   itself a credential of another system gets *minted* rather than typed: the command
 *   talks to that system and prints the new token.
 */
final class SecretSourceSpec
{
    public const ENV = 'env';
    public const PROMPT = 'prompt';
    public const EXEC = 'exec';

    /**
     * @param string  $kind  one of the constants above
     * @param string  $value the variable name for `env`, the command for `exec`, '' for `prompt`
     * @param ?string $cwd   absolute working directory for `exec`
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $value = '',
        public readonly ?string $cwd = null,
    ) {
    }

    /** How the source reads in a message, without revealing anything. */
    public function describe(): string
    {
        return match ($this->kind) {
            self::ENV => \sprintf('env %s', $this->value),
            self::EXEC => \sprintf('exec `%s`%s', $this->value, null === $this->cwd ? '' : ' in '.$this->cwd),
            default => 'prompt',
        };
    }
}
