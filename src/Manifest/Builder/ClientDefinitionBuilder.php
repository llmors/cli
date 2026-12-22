<?php

declare(strict_types=1);

namespace Llmor\Cli\Manifest\Builder;

use ClanCats\SchemaScript\Node\BaseNode;
use ClanCats\SchemaScript\Node\MetadataBlockNode;
use ClanCats\SchemaScript\Node\MetadataEntryNode;
use ClanCats\SchemaScript\Node\ModelDefinitionNode;
use Llmor\Cli\Manifest\ClientDefinition;
use Llmor\Cli\Manifest\ClientTarget;
use Llmor\Cli\Manifest\DeliverySpec;
use Llmor\Cli\Manifest\ManifestException;
use Llmor\Cli\Manifest\MetadataValueReader;
use Llmor\Cli\Manifest\NamedEntries;

/**
 * Builds one {@see ClientDefinition} from a `name: Client { … }` declaration.
 *
 *     pjas_stage: Client {
 *       [name] = 'pjas-stage'
 *       [apps] = { [autopilot_pjas] = pjas_autopilot  [form_make_question] = 713 }
 *       [deliver] = {
 *         [exec] = { command = 'bin/secrets set stage/pjas llmor.{key} -'  cwd = '../pjas-orchestrator' }
 *         [file] = { path = './app.ctn.env'  line = "override :llmor.token.{key}: '{token}'" }
 *       }
 *     }
 *
 * Placeholders are checked here, against a fixed vocabulary, so a typo like `{kye}`
 * fails on parse instead of delivering a token under a literal `{kye}` key.
 */
final class ClientDefinitionBuilder
{
    /** @var list<string> */
    private const KEYS = ['name', 'apps', 'deliver'];

    /** What a delivery template may reference; `{token}` only in a file `line`. */
    public const PLACEHOLDERS = ['key', 'KEY', 'app', 'client', 'declaration'];

    /** @var array<string, list<string>> kind => accepted settings */
    private const DELIVERY_SETTINGS = [
        DeliverySpec::EXEC => ['command', 'cwd'],
        DeliverySpec::FILE => ['path', 'line'],
    ];

    /** A consumer key — it lands in commands and file lines, so keep it shell- and quote-safe. */
    private const TARGET_KEY_PATTERN = '/^[A-Za-z0-9_.-]{1,128}$/D';

    /** A bare positive integer, addressing an app outside this manifest by id. */
    private const POSITIVE_INT_PATTERN = '/^[1-9][0-9]*$/D';

    /**
     * @throws ManifestException
     */
    public function build(ModelDefinitionNode $model, DeclarationContext $ctx): ClientDefinition
    {
        $ctx->assertValidKey();

        $prefix = $ctx->key;
        $targets = null;
        $deliveries = [];

        foreach ($model->getMetadata() as $entry) {
            match ($entry->getKey()) {
                'name' => $prefix = $this->prefix($entry, $ctx),
                'apps' => $targets = $this->targets($entry->getValue(), $ctx),
                // Repeatable at the top level too, the same way `[copy]` is.
                'deliver' => $deliveries = [...$deliveries, ...$this->deliveries($entry->getValue(), $ctx)],
                default => throw $ctx->invalid(\sprintf('[%s] is not a client setting — use %s', $entry->getKey(), \implode(', ', \array_map(static fn (string $k): string => '['.$k.']', self::KEYS)))),
            };
        }

        if (null === $targets || [] === $targets) {
            throw $ctx->invalid('[apps] must name at least one app, like [apps] = { [my_key] = my_app }');
        }

        return new ClientDefinition($ctx->key, $prefix, $targets, $deliveries);
    }

    /**
     * @throws ManifestException
     */
    private function prefix(MetadataEntryNode $entry, DeclarationContext $ctx): string
    {
        $value = MetadataValueReader::asString($entry->getValue());
        if (null === $value || 1 !== \preg_match(ClientDefinition::PREFIX_PATTERN, $value)) {
            throw $ctx->invalid('[name] must be a client name prefix of letters, digits, ".", "_" and "-"');
        }

        return $value;
    }

    /**
     * `[apps] = { [key] = app_declaration  [other] = 713 }`, or `{ app_a, app_b }` when
     * the consumer calls each token by the app's own declaration name.
     *
     * @return list<ClientTarget>
     *
     * @throws ManifestException
     */
    private function targets(?BaseNode $node, DeclarationContext $ctx): array
    {
        $targets = [];

        foreach (NamedEntries::read($node, $ctx, '[apps]') as $key => $value) {
            if (1 !== \preg_match(self::TARGET_KEY_PATTERN, $key)) {
                throw $ctx->invalid(\sprintf('[apps] → "%s" is not a usable key — letters, digits, ".", "_" and "-"', $key));
            }

            $app = null === $value ? $key : MetadataValueReader::asString($value);
            if (null === $app || '' === $app) {
                throw $ctx->invalid(\sprintf('[apps] → %s must name an app declaration or an app id', $key));
            }

            $appId = 1 === \preg_match(self::POSITIVE_INT_PATTERN, $app) ? (int) $app : null;
            if (null === $appId && 1 !== \preg_match(DeclarationContext::KEY_PATTERN, $app)) {
                throw $ctx->invalid(\sprintf('[apps] → %s: "%s" is neither an app declaration name nor an app id', $key, $app));
            }

            $targets[] = new ClientTarget($key, $app, $appId);
        }

        return $targets;
    }

    /**
     * @return list<DeliverySpec>
     *
     * @throws ManifestException
     */
    private function deliveries(?BaseNode $node, DeclarationContext $ctx): array
    {
        if (null === $node) {
            return [];
        }

        if (!$node instanceof MetadataBlockNode) {
            throw $ctx->invalid('[deliver] must be a block of [exec] = { … } and [file] = { … } entries');
        }

        $specs = [];
        // Entries are read directly rather than through NamedEntries: two [file] sinks
        // are legitimate (a dotenv *and* a ctn file), and NamedEntries rejects repeats.
        foreach ($node->getEntries() as $entry) {
            $kind = $entry->getKey();
            $accepted = self::DELIVERY_SETTINGS[$kind] ?? null;
            if (null === $accepted) {
                throw $ctx->invalid(\sprintf('[deliver] → "%s" is not a delivery — use [exec] or [file]', $kind));
            }

            $value = $entry->getValue();
            if (!$value instanceof MetadataBlockNode) {
                throw $ctx->invalid(\sprintf('[deliver] → [%s] must be a block of settings (%s)', $kind, \implode(', ', $accepted)));
            }

            $settings = [];
            foreach ($value->getEntries() as $setting) {
                if (!\in_array($setting->getKey(), $accepted, true)) {
                    throw $ctx->invalid(\sprintf('[deliver] → [%s] → "%s" is not a setting — use %s', $kind, $setting->getKey(), \implode(', ', $accepted)));
                }
                $settings[$setting->getKey()] = MetadataValueReader::asString($setting->getValue()) ?? '';
            }

            $specs[] = DeliverySpec::EXEC === $kind
                ? $this->execDelivery($settings, $ctx)
                : $this->fileDelivery($settings, $ctx);
        }

        return $specs;
    }

    /**
     * @param array<string, string> $settings
     *
     * @throws ManifestException
     */
    private function execDelivery(array $settings, DeclarationContext $ctx): DeliverySpec
    {
        $command = \trim($settings['command'] ?? '');
        if ('' === $command) {
            throw $ctx->invalid('[deliver] → [exec] needs a command; it receives the token on standard input');
        }
        if (\str_contains($command, '{token}')) {
            throw $ctx->invalid('[deliver] → [exec] must not put {token} on the command line, where any process listing shows it — the token arrives on standard input');
        }
        $this->checkPlaceholders($command, [], '[deliver] → [exec] command', $ctx);

        return new DeliverySpec(DeliverySpec::EXEC, [
            'command' => $command,
            'cwd' => '' !== ($settings['cwd'] ?? '') ? $ctx->resolvePath($settings['cwd']) : $ctx->baseDir,
        ]);
    }

    /**
     * @param array<string, string> $settings
     *
     * @throws ManifestException
     */
    private function fileDelivery(array $settings, DeclarationContext $ctx): DeliverySpec
    {
        $path = $settings['path'] ?? '';
        $line = $settings['line'] ?? '';

        if ('' === $path) {
            throw $ctx->invalid('[deliver] → [file] needs a path');
        }
        if (1 !== \substr_count($line, '{token}')) {
            throw $ctx->invalid('[deliver] → [file] needs a line containing {token} exactly once, like line = \'LLMOR_TOKEN_{KEY}={token}\'');
        }
        if (\str_contains($line, "\n")) {
            throw $ctx->invalid('[deliver] → [file] line must be a single line');
        }
        if (\str_starts_with(\trim($line), '{token}')) {
            throw $ctx->invalid('[deliver] → [file] line must not start with {token} — the text before it is how the line is found again on the next rotation');
        }
        $this->checkPlaceholders($path, [], '[deliver] → [file] path', $ctx);
        $this->checkPlaceholders($line, ['token'], '[deliver] → [file] line', $ctx);

        return new DeliverySpec(DeliverySpec::FILE, [
            'path' => $ctx->resolvePath($path),
            'line' => $line,
        ]);
    }

    /**
     * @param list<string> $extra placeholders allowed here beyond {@see PLACEHOLDERS}
     *
     * @throws ManifestException
     */
    private function checkPlaceholders(string $template, array $extra, string $where, DeclarationContext $ctx): void
    {
        \preg_match_all('/\{([^{}\s]*)\}/', $template, $matches);
        $allowed = [...self::PLACEHOLDERS, ...$extra];

        foreach ($matches[1] as $name) {
            if (!\in_array($name, $allowed, true)) {
                throw $ctx->invalid(\sprintf('%s uses an unknown placeholder {%s} — use %s', $where, $name, \implode(', ', \array_map(static fn (string $p): string => '{'.$p.'}', $allowed))));
            }
        }
    }
}
