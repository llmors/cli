<?php

declare(strict_types=1);

namespace Llmor\Cli\Manifest;

/**
 * A vendor secret the project needs to exist, from a `name: Secret { … }` declaration.
 *
 * The manifest owns the secret's *existence* and its description, never its value: the
 * API never returns a value, so there is nothing to compare against, and a value in a
 * committed file is exactly the leak this declaration exists to prevent. The value
 * comes from {@see $source} — only when the secret has to be created, or when someone
 * asks for it with `secrets:set` / `secrets:rotate`.
 *
 * Functions read it at runtime with `secret('NAME')`, and the runtime scrubs it from
 * their output, which is what makes this the place for credentials and an installed
 * function's `config` (stored and returned in plaintext) not.
 */
final class SecretDefinition
{
    /** The server's rule for a secret name (`VendorSecret::NAME_PATTERN`). */
    public const NAME_PATTERN = '/^[A-Z][A-Z0-9_]{0,63}$/D';

    /** The server's limit on a description. */
    public const MAX_DESCRIPTION_LENGTH = 1024;

    /** The server's limit on a value, in bytes. */
    public const MAX_VALUE_BYTES = 32768;

    /**
     * @param string $declaration the declaration name in the manifest
     * @param string $name        the remote secret name, what `secret('…')` reads
     */
    public function __construct(
        public readonly string $declaration,
        public readonly string $name,
        public readonly string $description = '',
        public readonly ?SecretSourceSpec $source = null,
    ) {
    }
}
