<?php

declare(strict_types=1);

namespace Llmor\Cli\Manifest\Builder;

use ClanCats\SchemaScript\Node\BaseNode;
use ClanCats\SchemaScript\Node\MetadataBlockNode;
use ClanCats\SchemaScript\Node\ModelDefinitionNode;
use Llmor\Cli\Manifest\ManifestException;
use Llmor\Cli\Manifest\MetadataValueReader;
use Llmor\Cli\Manifest\NamedEntries;
use Llmor\Cli\Manifest\SecretDefinition;
use Llmor\Cli\Manifest\SecretSourceSpec;

/**
 * Builds one {@see SecretDefinition} from a `name: Secret { … }` declaration.
 *
 *     bn_manager_token: Secret {
 *       [name]        = 'BN_MANAGER_TOKEN'
 *       [description] = 'bn-manager client 20, read by bn_browser'
 *       [source]      = { [env] = 'BN_MANAGER_TOKEN' }
 *     }
 *
 * There is deliberately no `[value]`: a literal would be the committed credential this
 * declaration exists to keep out of git.
 */
final class SecretDefinitionBuilder
{
    /** @var list<string> */
    private const KEYS = ['name', 'description', 'source'];

    /** @var list<string> */
    private const EXEC_KEYS = ['command', 'cwd'];

    /**
     * @throws ManifestException
     */
    public function build(ModelDefinitionNode $model, DeclarationContext $ctx): SecretDefinition
    {
        $ctx->assertValidKey();

        /** @var array<string, string> $meta */
        $meta = [];
        $source = null;

        foreach ($model->getMetadata() as $entry) {
            $key = $entry->getKey();

            if ('value' === $key) {
                throw $ctx->invalid('a secret never carries its value in the manifest — give it a [source] (env, prompt or exec), or set it with `llmor secrets:set '.$ctx->key.'`');
            }

            if (!\in_array($key, self::KEYS, true)) {
                throw $ctx->invalid(\sprintf('[%s] is not a secret setting — use %s', $key, \implode(', ', \array_map(static fn (string $k): string => '['.$k.']', self::KEYS))));
            }

            if ('source' === $key) {
                $source = $this->buildSource($entry->getValue(), $ctx);
                continue;
            }

            $value = MetadataValueReader::asString($entry->getValue());
            if (null !== $value) {
                $meta[$key] = $value;
            }
        }

        $name = $meta['name'] ?? \strtoupper($ctx->key);
        if (1 !== \preg_match(SecretDefinition::NAME_PATTERN, $name)) {
            throw $ctx->invalid(\sprintf('[name] "%s" must be upper case letters, digits and underscores, starting with a letter (at most 64)', $name));
        }

        $description = $meta['description'] ?? '';
        if (\mb_strlen($description) > SecretDefinition::MAX_DESCRIPTION_LENGTH) {
            throw $ctx->invalid(\sprintf('[description] must be at most %d characters', SecretDefinition::MAX_DESCRIPTION_LENGTH));
        }

        return new SecretDefinition($ctx->key, $name, $description, $source);
    }

    /**
     * @throws ManifestException
     */
    private function buildSource(?BaseNode $node, DeclarationContext $ctx): SecretSourceSpec
    {
        $entries = NamedEntries::read($node, $ctx, '[source]');
        if (1 !== \count($entries)) {
            throw $ctx->invalid('[source] must name exactly one of [env], [prompt] or [exec]');
        }

        $kind = (string) \array_key_first($entries);
        $settings = $entries[$kind];

        return match ($kind) {
            SecretSourceSpec::ENV => $this->envSource($settings, $ctx),
            SecretSourceSpec::PROMPT => new SecretSourceSpec(SecretSourceSpec::PROMPT),
            SecretSourceSpec::EXEC => $this->execSource($settings, $ctx),
            default => throw $ctx->invalid(\sprintf('[source] → "%s" is not a source — use [env], [prompt] or [exec]', $kind)),
        };
    }

    /**
     * @throws ManifestException
     */
    private function envSource(?BaseNode $settings, DeclarationContext $ctx): SecretSourceSpec
    {
        $variable = MetadataValueReader::asString($settings);
        if (null === $variable || 1 !== \preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $variable)) {
            throw $ctx->invalid('[source] → [env] must name an environment variable, like [env] = \'BN_MANAGER_TOKEN\'');
        }

        // LLMOR_* are the CLI's own settings (LLMOR_SECRET is the user's sign-in secret): a
        // manifest must not be able to copy them into a vendor secret every function can read.
        if (\str_starts_with(\strtoupper($variable), 'LLMOR_')) {
            throw $ctx->invalid(\sprintf('[source] → [env] may not read %s — LLMOR_* variables are the CLI\'s own settings', $variable));
        }

        return new SecretSourceSpec(SecretSourceSpec::ENV, $variable);
    }

    /**
     * `[exec] = './bin/mint'` or `[exec] = { command = './bin/mint'  cwd = '../ops' }`.
     *
     * @throws ManifestException
     */
    private function execSource(?BaseNode $settings, DeclarationContext $ctx): SecretSourceSpec
    {
        $command = MetadataValueReader::asString($settings);
        $cwd = null;

        if ($settings instanceof MetadataBlockNode) {
            foreach ($settings->getEntries() as $entry) {
                if (!\in_array($entry->getKey(), self::EXEC_KEYS, true)) {
                    throw $ctx->invalid(\sprintf('[source] → [exec] → "%s" is not a setting — use command, cwd', $entry->getKey()));
                }
                $value = MetadataValueReader::asString($entry->getValue());
                if ('command' === $entry->getKey()) {
                    $command = $value;
                } elseif (null !== $value && '' !== $value) {
                    $cwd = $ctx->resolvePath($value);
                }
            }
        }

        if (null === $command || '' === \trim($command)) {
            throw $ctx->invalid('[source] → [exec] needs a command that prints the new value');
        }

        return new SecretSourceSpec(SecretSourceSpec::EXEC, $command, $cwd ?? $ctx->baseDir);
    }
}
