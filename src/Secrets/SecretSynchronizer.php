<?php

declare(strict_types=1);

namespace Llmor\Cli\Secrets;

use Closure;
use Llmor\Cli\Manifest\SecretDefinition;
use Llmor\Cli\Manifest\SecretSourceSpec;

/**
 * Makes sure every declared secret exists, without ever reading or comparing a value.
 *
 * - **Missing remotely** → created with a value from the declared source. No value
 *   available is a warning that names the command to run, not a failure: the person
 *   syncing may simply not be the one holding the credential.
 * - **Exists** → only the description is reconciled. The value is unreadable, so there
 *   is nothing to compare; replacing it is `secrets:set` / `secrets:rotate`, on purpose.
 *
 * A dry run never resolves a value: an `[exec]` source may mint a credential in
 * another system, and a prompt is not something a dry run should do.
 */
final class SecretSynchronizer
{
    /**
     * @param array<string, RemoteSecret>      $remote     name => secret, from {@see SecretApi::all()}
     * @param ?Closure(SecretDefinition): bool $approveEnv whether an `[env]` value may be
     *                                                     uploaded; null when nobody can be asked
     */
    public function __construct(
        private readonly SecretApi $api,
        private readonly SecretValueResolver $values,
        private array $remote,
        private readonly ?Closure $approveEnv = null,
    ) {
    }

    /**
     * @throws SecretValueException when the declared source fails
     */
    public function sync(SecretDefinition $secret, bool $dryRun = false): SecretSyncResult
    {
        $result = new SecretSyncResult($secret->declaration, $secret->name);
        $existing = $this->remote[$secret->name] ?? null;

        if (null !== $existing) {
            $result->secretId = $existing->id;
            $result->usedBy = $existing->usedBy;

            if ($existing->description !== $secret->description) {
                $result->descriptionChanged = true;
                $result->secretAction = SecretSyncResult::UPDATED;
                if (!$dryRun) {
                    $this->api->update($existing->id, description: $secret->description);
                }
            }

            if (!$existing->hasValue) {
                $result->warnings[] = \sprintf('%s has no value — set it with `llmor secrets:set %s`.', $secret->name, $secret->declaration);
            }

            return $result;
        }

        // An [exec] source is a command from a committed file: `sync` is the command people
        // run on any checkout, so it never runs one. `secrets:rotate` shows it and asks first.
        if (SecretSourceSpec::EXEC === $secret->source?->kind) {
            return $this->needsRotate($secret, $result);
        }

        if ($dryRun) {
            return $this->plannedCreate($secret, $result);
        }

        $value = $this->values->resolve($secret);
        if (null === $value) {
            return $this->missing($secret, $result);
        }

        // The manifest picks the variable, and any function of the vendor can read the
        // secret: a checkout must not be able to collect the user's environment unasked.
        if (SecretSourceSpec::ENV === $secret->source?->kind && (null === $this->approveEnv || !($this->approveEnv)($secret))) {
            $result->secretAction = SecretSyncResult::MISSING;
            $result->warnings[] = \sprintf('%s does not exist on the vendor, and uploading your local variable %s was not approved — run `llmor sync` on a terminal and confirm, or pass --yes.', $secret->name, $secret->source->value);

            return $result;
        }

        $created = $this->api->create($secret->name, $secret->description, $value);
        $this->remote[$secret->name] = $created;

        $result->secretAction = SecretSyncResult::CREATED;
        $result->secretId = 0 === $created->id ? null : $created->id;
        $result->valueSource = $secret->source?->describe();

        return $result;
    }

    /**
     * What a real run would do, judged without producing a value: an env source can be
     * checked for presence, the others are assumed to deliver.
     */
    private function plannedCreate(SecretDefinition $secret, SecretSyncResult $result): SecretSyncResult
    {
        $source = $secret->source;
        if (null === $source || (SecretSourceSpec::ENV === $source->kind && null === $this->values->resolve($secret))) {
            return $this->missing($secret, $result);
        }

        $result->secretAction = SecretSyncResult::CREATED;
        $result->valueSource = $source->describe();

        return $result;
    }

    private function needsRotate(SecretDefinition $secret, SecretSyncResult $result): SecretSyncResult
    {
        $result->secretAction = SecretSyncResult::MISSING;
        $result->warnings[] = \sprintf(
            '%s does not exist on the vendor. Its source runs a command, which sync never does — create it with `llmor secrets:rotate %s` (shows the command and asks first) or `llmor secrets:set %s`.',
            $secret->name,
            $secret->declaration,
            $secret->declaration,
        );

        return $result;
    }

    private function missing(SecretDefinition $secret, SecretSyncResult $result): SecretSyncResult
    {
        $result->secretAction = SecretSyncResult::MISSING;
        $result->warnings[] = null === $secret->source
            ? \sprintf('%s does not exist on the vendor and declares no [source] — set it with `llmor secrets:set %s`.', $secret->name, $secret->declaration)
            : \sprintf('%s does not exist on the vendor and its source (%s) gave no value — set it with `llmor secrets:set %s`.', $secret->name, $secret->source->describe(), $secret->declaration);

        return $result;
    }
}
