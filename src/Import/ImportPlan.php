<?php

declare(strict_types=1);

namespace Llmor\Cli\Import;

use Llmor\Cli\Manifest\AppDefinition;
use Llmor\Cli\Manifest\Writer\WrittenDeclaration;
use stdClass;

/**
 * Everything an import would do, decided before anything is written.
 *
 * The same object drives `--dry-run` and the real run, which is the only way to be sure
 * the preview and the write agree.
 */
final class ImportPlan
{
    /** Config keys that almost always hold a credential. */
    private const CREDENTIAL_KEY = '/token|secret|passw|api_?key|credential|private_?key|auth/i';

    /**
     * @param list<string> $warnings what the manifest will not carry, and why
     * @param list<string> $skipped  console-managed fields this app has set
     */
    public function __construct(
        public readonly int $appId,
        public readonly AppDefinition $definition,
        public readonly WrittenDeclaration $written,
        public readonly string $manifestPath,
        public readonly string $lockPath,
        public readonly bool $manifestExists,
        public readonly array $warnings = [],
        public readonly array $skipped = [],
    ) {
    }

    public function declaration(): string
    {
        return $this->definition->declaration;
    }

    /**
     * Function config values that look like credentials, as `function → key` paths.
     *
     * An installed function's config is stored and returned in plaintext, so whatever a
     * console user pasted there comes back verbatim — and an import would write it into
     * a manifest that is meant to be committed. Naming the paths is the useful part; the
     * fix (a `: Secret` the function reads with `secret()`) is the function's to make.
     *
     * @return list<string>
     */
    public function credentialPaths(): array
    {
        $paths = [];
        foreach ($this->definition->functions ?? [] as $link) {
            foreach (self::keyPaths($link->config, $link->name) as $path => $key) {
                if (1 === \preg_match(self::CREDENTIAL_KEY, $key)) {
                    $paths[] = $path;
                }
            }
        }

        return $paths;
    }

    /**
     * Whether the declaration text may be shown — not when it carries a credential.
     */
    public function isDisplayable(): bool
    {
        return [] === $this->credentialPaths();
    }

    /**
     * @return array<string, string> dotted path => the key it ends in
     */
    private static function keyPaths(mixed $value, string $prefix): array
    {
        $paths = [];
        if ($value instanceof stdClass) {
            $value = \get_object_vars($value);
        }
        if (!\is_array($value)) {
            return [];
        }

        foreach ($value as $key => $child) {
            $path = $prefix.' → '.$key;
            if (\is_string($key)) {
                $paths[$path] = $key;
            }
            $paths += self::keyPaths($child, $path);
        }

        return $paths;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $files = [];
        foreach ($this->written->files as $path => $contents) {
            $files[] = ['path' => $path, 'bytes' => \strlen($contents)];
        }

        return [
            'app_id' => $this->appId,
            'declaration' => $this->declaration(),
            'app_type' => $this->definition->appType,
            'manifest' => $this->manifestPath,
            'manifest_created' => !$this->manifestExists,
            'lock' => $this->lockPath,
            // Withheld, like on the terminal, when it carries what looks like a credential:
            // JSON output ends up in CI logs.
            'declaration_scsc' => $this->isDisplayable() ? $this->written->scsc : null,
            'credential_paths' => $this->credentialPaths(),
            'files' => $files,
            'parameters' => $this->definition->parameterCount(),
            'functions' => \count($this->definition->functions ?? []),
            'subagents' => \count($this->definition->subagents ?? []),
            'warnings' => [...$this->warnings, ...$this->written->notes],
            'skipped_fields' => $this->skipped,
        ];
    }
}
