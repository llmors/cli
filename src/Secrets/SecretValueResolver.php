<?php

declare(strict_types=1);

namespace Llmor\Cli\Secrets;

use Closure;
use Llmor\Cli\Config\Configuration;
use Llmor\Cli\Manifest\SecretDefinition;
use Llmor\Cli\Manifest\SecretSourceSpec;
use Llmor\Cli\Process\CommandFailedException;
use Llmor\Cli\Process\CommandRunner;

/**
 * Produces a secret's value from its declared {@see SecretSourceSpec}.
 *
 * A null answer means "no value available here" — an unset variable, or a prompt on a
 * terminal that cannot ask — which the callers turn into a warning, not a failure: a
 * teammate without the value can still sync everything else.
 */
final class SecretValueResolver
{
    /**
     * @param ?Configuration                      $config the layered `.llmor/.env` values
     * @param ?Closure(SecretDefinition): ?string $prompt asks for a value, hidden; null
     *                                                    when nobody can be asked
     */
    public function __construct(
        private readonly ?Configuration $config = null,
        private readonly ?Closure $prompt = null,
        private readonly CommandRunner $runner = new CommandRunner(),
    ) {
    }

    /**
     * @throws SecretValueException when a source exists but produced something unusable
     */
    public function resolve(SecretDefinition $secret): ?string
    {
        $source = $secret->source;
        if (null === $source) {
            return null;
        }

        $value = match ($source->kind) {
            SecretSourceSpec::ENV => $this->fromEnv($source->value),
            SecretSourceSpec::EXEC => $this->fromExec($secret, $source),
            default => null !== $this->prompt ? ($this->prompt)($secret) : null,
        };

        return null === $value ? null : self::validate($secret, $value);
    }

    /**
     * Check a value from any origin — a source, a prompt or standard input.
     *
     * @throws SecretValueException
     */
    public static function validate(SecretDefinition $secret, string $value): string
    {
        // A trailing newline is what every `echo`, heredoc and pasted line adds; it is
        // never part of a token, and sending it would break the very next comparison.
        $value = \rtrim($value, "\r\n");

        if ('' === $value) {
            throw new SecretValueException(\sprintf('The value for %s is empty.', $secret->name));
        }
        if (\strlen($value) > SecretDefinition::MAX_VALUE_BYTES) {
            throw new SecretValueException(\sprintf('The value for %s is %d bytes, over the %d byte limit.', $secret->name, \strlen($value), SecretDefinition::MAX_VALUE_BYTES));
        }
        if (!\mb_check_encoding($value, 'UTF-8')) {
            throw new SecretValueException(\sprintf('The value for %s is not valid UTF-8 text.', $secret->name));
        }

        return $value;
    }

    private function fromEnv(string $variable): ?string
    {
        if (null !== $this->config) {
            return $this->config->env($variable);
        }

        $value = \getenv($variable);

        return \is_string($value) && '' !== $value ? $value : null;
    }

    /**
     * @throws SecretValueException
     */
    private function fromExec(SecretDefinition $secret, SecretSourceSpec $source): string
    {
        try {
            return $this->runner->run($source->value, $source->cwd ?? '.')->stdout;
        } catch (CommandFailedException $e) {
            throw new SecretValueException(\sprintf('The [source] of %s failed: %s', $secret->name, $e->getMessage()), 0, $e);
        }
    }
}
