<?php

declare(strict_types=1);

namespace Llmor\Cli\Clients;

use Closure;
use DateTimeImmutable;
use Llmor\Cli\Client\Exception\ApiException;
use Llmor\Cli\Client\Exception\AuthenticationException;
use Llmor\Cli\Clients\Delivery\DeliveryContext;
use Llmor\Cli\Clients\Delivery\DeliveryException;
use Llmor\Cli\Clients\Delivery\SinkFactory;
use Llmor\Cli\Clients\Delivery\TokenSink;
use Llmor\Cli\Manifest\ClientDefinition;
use Llmor\Cli\Manifest\ClientTarget;
use Llmor\Cli\Manifest\Manifest;
use Llmor\Cli\Sync\AppLockFile;
use Llmor\Cli\Sync\SyncException;

/**
 * Issues, adopts, rotates and retires the llmor clients a `: Client` declaration
 * describes, and hands each new token to the declared sinks.
 *
 * The one state this class exists to prevent is **a live token nobody holds**: a
 * client that exists but is in no lock file, or that has a token no sink received.
 * Hence, for every mint:
 *
 * 1. the client is recorded in `llmor.lock` *before* delivery, marked undelivered to
 *    every sink — a crash mid-delivery leaves an entry that the next `clients:sync`
 *    repairs, never an orphan;
 * 2. the token goes to each sink in order, and the entry is rewritten with only the
 *    sinks that failed;
 * 3. if none received it, the client is switched off at once.
 *
 * A repair rotates rather than re-delivers: the CLI never keeps a token, and rotating
 * means every sink ends up holding the same, newest one.
 *
 * Rotation is two-phase by default, because the consumer has to be *deployed* with the
 * new token before the old one may die: `rotate` mints a new client and keeps the old
 * one alive under `retiring`; `retire` kills it once the deploy is verified.
 */
final class ClientManager
{
    /** @var array<int, string> client id => who holds it, across every declaration */
    private array $claimed;

    /**
     * @param Closure(): DateTimeImmutable|null $clock
     * @param array<string, list<string>>|null  $approved the deliveries the user approved, from
     *                                                    {@see approvals()}; a real run refuses to
     *                                                    mint anything else. Null for no such check
     */
    public function __construct(
        private readonly ClientApi $api,
        private readonly AppLockFile $lock,
        private readonly string $vendorKey,
        private readonly Manifest $manifest,
        private readonly SinkFactory $sinks,
        private readonly ?Closure $clock = null,
        private readonly ?array $approved = null,
    ) {
        $this->claimed = $lock->claimedClientIds($vendorKey);
    }

    /**
     * What a dry pass showed the user, in the shape the real pass checks itself against.
     * A change that failed to plan was never shown, so it is not in here.
     *
     * @param list<ClientChange> $planned
     *
     * @return array<string, list<string>>
     */
    public static function approvals(array $planned): array
    {
        $approved = [];
        foreach ($planned as $change) {
            if ($change->needsDelivery && ClientChange::FAILED !== $change->action) {
                $approved[$change->declaration.' → '.$change->key] = $change->plannedDeliveries;
            }
        }

        return $approved;
    }

    /**
     * Make one key whole: adopt an existing client, mint a missing one, or repair one
     * whose last token did not reach every sink.
     */
    public function sync(ClientDefinition $client, ClientTarget $target, bool $dryRun = false): ClientChange
    {
        $change = new ClientChange($client->declaration, $target->key, $target->app);

        return $this->guard($change, function (int $appId) use ($client, $target, $change, $dryRun): ClientChange {
            $current = $this->current($client, $target, $appId, $change);

            if (null !== $current) {
                [$remote, $entry] = $current;
                $change->clientId = $remote->id;
                $change->clientName = $remote->name;

                if ([] !== $entry['undelivered']) {
                    $change->notes[] = \sprintf('the last token never reached %s', \implode(', ', $entry['undelivered']));

                    return $this->reissue($client, $target, $appId, $remote, $change, ClientChange::REPAIRED, $dryRun);
                }

                if (!$remote->active) {
                    $change->notes[] = \sprintf('client #%d is switched off — `llmor clients:rotate %s --key %s --now` issues it a fresh token and switches it back on', $remote->id, $client->declaration, $target->key);
                }

                return $change;
            }

            $adoptable = $this->adoptable($client, $appId);
            if (\count($adoptable) > 1) {
                throw new ClientException(\sprintf('%d active clients on app #%d match "%s" (%s) — record the right one with `llmor clients:adopt`, or switch the others off.', \count($adoptable), $appId, $client->prefix, \implode(', ', \array_map(static fn (RemoteClient $c): string => '#'.$c->id.' '.$c->name, $adoptable))));
            }

            if (1 === \count($adoptable)) {
                $remote = $adoptable[0];
                $change->action = ClientChange::ADOPTED;
                $change->clientId = $remote->id;
                $change->clientName = $remote->name;
                if (!$dryRun) {
                    $this->lock->recordClient($this->vendorKey, $client->declaration, $target->key, $remote->id, $appId, $remote->name);
                }
                $this->claimed[$remote->id] = $client->declaration.' → '.$target->key;

                return $change;
            }

            return $this->mint($client, $target, $appId, $change, ClientChange::CREATED, $dryRun);
        });
    }

    /**
     * Start a rotation. Two-phase (default): mint a new client, deliver it, and keep the
     * old one alive under `retiring` until {@see retire()}. With `$now`: rotate the
     * current client's token in place — the old value dies at once.
     */
    public function rotate(ClientDefinition $client, ClientTarget $target, bool $now, bool $dryRun = false): ClientChange
    {
        $change = new ClientChange($client->declaration, $target->key, $target->app);

        return $this->guard($change, function (int $appId) use ($client, $target, $now, $change, $dryRun): ClientChange {
            $current = $this->current($client, $target, $appId, $change);
            if (null === $current) {
                throw new ClientException(\sprintf('"%s" has no client recorded yet — run `llmor clients:sync %s` first.', $target->key, $client->declaration));
            }

            [$remote] = $current;
            $change->clientId = $remote->id;
            $change->clientName = $remote->name;

            if ($now) {
                return $this->reissue($client, $target, $appId, $remote, $change, ClientChange::ROTATED, $dryRun);
            }

            $minted = $this->mint($client, $target, $appId, $change, ClientChange::ROTATED, $dryRun, $remote);
            $minted->notes[] = \sprintf('#%d %s stays live until `llmor clients:retire %s` — deploy the consumer first', $remote->id, $remote->name, $client->declaration);

            return $minted;
        });
    }

    /**
     * Kill the generation a two-phase rotation left alive: rotate its token (so the
     * leaked value is dead even if someone switches it back on) and switch it off.
     *
     * A key whose *current* token has not reached every sink is skipped unless forced:
     * its consumer may still be running on the old one. So is a client whose name is not
     * the recorded one: the lock file is committed, and an edited id in it must not take
     * down somebody else's client. One that is any key's current client is never retired.
     *
     * @param list<int>|null $only only these client ids, the ones the user approved
     *
     * @return list<ClientChange>
     */
    public function retire(ClientDefinition $client, bool $force = false, bool $dryRun = false, ?array $only = null): array
    {
        $changes = [];

        foreach ($this->lock->retiring($this->vendorKey, $client->declaration) as $old) {
            if (null !== $only && !\in_array($old['id'], $only, true)) {
                continue;
            }

            $target = $client->target($old['key']);
            $app = null !== $target && $this->appIdFor($target) === $old['app_id'] ? $target->app : '#'.$old['app_id'];
            $change = new ClientChange($client->declaration, $old['key'], $app, ClientChange::RETIRED, $old['id'], $old['name']);
            $changes[] = $change;

            $current = $this->lock->client($this->vendorKey, $client->declaration, $old['key']);
            if (!$force && null !== $current && [] !== $current['undelivered']) {
                $change->action = ClientChange::FAILED;
                $change->error = \sprintf('the current client #%d never reached %s, so the consumer may still use #%d — fix that with `llmor clients:sync`, or pass --force', $current['id'], \implode(', ', $current['undelivered']), $old['id']);
                continue;
            }

            $holder = $this->lock->claimedClientIds($this->vendorKey, false)[$old['id']] ?? null;
            if (null !== $holder) {
                $change->action = ClientChange::FAILED;
                $change->error = \sprintf('client #%d is the current client of %s, so it cannot be retired — check %s', $old['id'], $holder, AppLockFile::FILE_NAME);
                continue;
            }

            try {
                $remote = $this->api->forApp($old['app_id'])[$old['id']] ?? null;
                if (null !== $remote) {
                    $change->clientName = $remote->name;
                    if (!$force && $remote->name !== $old['name']) {
                        throw new ClientException(\sprintf('client #%d is named "%s", but %s records it as "%s" — make sure it is the right one, then pass --force', $old['id'], $remote->name, AppLockFile::FILE_NAME, $old['name']));
                    }
                }

                if ($dryRun) {
                    $change->notes[] = null === $remote ? 'already gone remotely' : \sprintf('last used %s, %d request(s)', $remote->lastUsed ?? 'never', $remote->requests);
                    continue;
                }

                if (null === $remote) {
                    $change->notes[] = 'already gone remotely';
                } else {
                    $this->api->rotate($old['app_id'], $old['id']);
                    $this->api->setActive($old['app_id'], $old['id'], false);
                }
                $this->lock->removeRetiring($this->vendorKey, $client->declaration, $old['id']);
            } catch (AuthenticationException $e) {
                $change->action = ClientChange::FAILED;
                $change->error = self::permissionMessage($old['app_id'], $e);
            } catch (ApiException|SyncException|ClientException $e) {
                $change->action = ClientChange::FAILED;
                $change->error = $e->getMessage();
            }
        }

        return $changes;
    }

    /**
     * The incident button: kill the current token and switch the client off, then
     * forget it, so the next `clients:sync` mints a fresh one.
     *
     * It works on the app the lock file records, not the one the manifest names now:
     * revoking is how a key is freed before it is pointed at another app.
     */
    public function revoke(ClientDefinition $client, ClientTarget $target, bool $dryRun = false): ClientChange
    {
        $recorded = $this->lock->client($this->vendorKey, $client->declaration, $target->key)['app_id'] ?? null;
        $app = null === $recorded || $this->appIdFor($target) === $recorded ? $target->app : '#'.$recorded;
        $change = new ClientChange($client->declaration, $target->key, $app);

        return $this->guard($change, function (int $appId) use ($client, $target, $change, $dryRun): ClientChange {
            $current = $this->current($client, $target, $appId, $change);
            if (null === $current) {
                throw new ClientException(\sprintf('"%s" has no client recorded — nothing to revoke.', $target->key));
            }

            [$remote] = $current;
            $change->action = ClientChange::REVOKED;
            $change->clientId = $remote->id;
            $change->clientName = $remote->name;

            if (!$dryRun) {
                $this->api->rotate($appId, $remote->id);
                $this->api->setActive($appId, $remote->id, false);
                $this->lock->forgetClient($this->vendorKey, $client->declaration, $target->key);
            }
            $change->notes[] = \sprintf('`llmor clients:sync %s` mints a replacement', $client->declaration);

            return $change;
        }, $recorded);
    }

    /**
     * Bind a key to a client by hand — the way out of an ambiguous adoption.
     */
    public function adopt(ClientDefinition $client, ClientTarget $target, int $clientId, bool $dryRun = false): ClientChange
    {
        $change = new ClientChange($client->declaration, $target->key, $target->app, ClientChange::ADOPTED, $clientId);

        return $this->guard($change, function (int $appId) use ($client, $target, $clientId, $change, $dryRun): ClientChange {
            $remote = $this->api->forApp($appId)[$clientId] ?? null;
            if (null === $remote) {
                throw new ClientException(\sprintf('App #%d has no client #%d.', $appId, $clientId));
            }

            $holder = $this->claimed[$clientId] ?? null;
            $own = $client->declaration.' → '.$target->key;
            if (null !== $holder && $holder !== $own) {
                throw new ClientException(\sprintf('Client #%d is already held by %s.', $clientId, $holder));
            }

            $change->clientName = $remote->name;
            if (!$dryRun) {
                $this->lock->recordClient($this->vendorKey, $client->declaration, $target->key, $remote->id, $appId, $remote->name);
            }

            return $change;
        });
    }

    /**
     * The numeric app id behind a target: an id written in the manifest, the app's
     * `[id]` pin, or its `llmor.lock` binding. Null when the app has never been synced.
     */
    public function appIdFor(ClientTarget $target): ?int
    {
        if (null !== $target->appId) {
            return $target->appId;
        }

        $app = $this->manifest->getApp($target->app);
        if (null !== $app?->id) {
            return $app->id;
        }

        return $this->lock->lookup($this->vendorKey, $target->app)['id'] ?? null;
    }

    /**
     * The sinks a client's tokens go to.
     *
     * @return list<TokenSink>
     */
    public function sinksFor(ClientDefinition $client): array
    {
        return $this->sinks->for($client);
    }

    /**
     * Run an operation for one key, turning every failure into a reported change rather
     * than an exception, so one bad key never stops the others.
     *
     * @param Closure(int): ClientChange $operation receives the app id
     * @param ?int                       $appId     the app to work on; null for the key's target
     */
    private function guard(ClientChange $change, Closure $operation, ?int $appId = null): ClientChange
    {
        $target = $this->manifest->getClient($change->declaration)?->target($change->key);
        $appId ??= null === $target ? null : $this->appIdFor($target);

        if (null === $appId) {
            $change->action = ClientChange::FAILED;
            $change->error = \sprintf('app "%s" has no id yet — run `llmor sync` first, or write its numeric id in [apps]', $change->app);

            return $change;
        }

        try {
            return $operation($appId);
        } catch (AuthenticationException $e) {
            $change->action = ClientChange::FAILED;
            $change->error = self::permissionMessage($appId, $e);
        } catch (ApiException|SyncException|ClientException $e) {
            $change->action = ClientChange::FAILED;
            $change->error = $e->getMessage();
        }

        return $change;
    }

    /**
     * The recorded client of a key and its remote record — or null when there is none,
     * dropping a binding whose client no longer exists.
     *
     * @return array{0: RemoteClient, 1: array{id: int, app_id: int, name: string, undelivered: list<string>}}|null
     */
    private function current(ClientDefinition $client, ClientTarget $target, int $appId, ClientChange $change): ?array
    {
        $entry = $this->lock->client($this->vendorKey, $client->declaration, $target->key);
        if (null === $entry) {
            return null;
        }

        if ($entry['app_id'] !== $appId) {
            throw new ClientException(\sprintf('%s records client #%d on app #%d, but "%s" now points at app #%d — revoke the old client (`llmor clients:revoke %s --key %s`) before re-pointing the key.', AppLockFile::FILE_NAME, $entry['id'], $entry['app_id'], $target->key, $appId, $client->declaration, $target->key));
        }

        $remote = $this->api->forApp($appId)[$entry['id']] ?? null;
        if (null === $remote) {
            $change->notes[] = \sprintf('client #%d no longer exists — forgot it', $entry['id']);
            $this->lock->forgetClient($this->vendorKey, $client->declaration, $target->key);
            unset($this->claimed[$entry['id']]);

            return null;
        }

        return [$remote, $entry];
    }

    /**
     * Active, unclaimed clients on the app whose name this declaration would have
     * given them: `<prefix>`, `<prefix>-YYYY-MM` or `<prefix>-YYYY-MM-N`.
     *
     * @return list<RemoteClient>
     */
    private function adoptable(ClientDefinition $client, int $appId): array
    {
        $pattern = '/^'.\preg_quote($client->prefix, '/').'(-\d{4}-\d{2}(-\d+)?)?$/';

        $matches = [];
        foreach ($this->api->forApp($appId) as $remote) {
            if ($remote->active && !isset($this->claimed[$remote->id]) && 1 === \preg_match($pattern, $remote->name)) {
                $matches[] = $remote;
            }
        }

        return $matches;
    }

    /**
     * Create a new client and deliver its token.
     *
     * @param ?RemoteClient $previous the generation this one replaces (two-phase rotation)
     */
    private function mint(ClientDefinition $client, ClientTarget $target, int $appId, ClientChange $change, string $action, bool $dryRun, ?RemoteClient $previous = null): ClientChange
    {
        $sinks = $this->sinks->for($client);
        $name = $this->nextName($client, $appId);

        $change->action = $action;
        $change->clientName = $name;

        if ($dryRun) {
            $change->clientId = null;

            return $this->plan($change, $sinks, $client, $target, $name);
        }

        $this->assertApproved($sinks, $client, $target, $name);

        [$remote, $token] = $this->api->create($appId, $name);
        $change->clientId = $remote->id;

        // Recorded before anything else can fail, and as undelivered everywhere: from
        // here on the lock knows about this client whatever happens next.
        $labels = \array_map(static fn (TokenSink $sink): string => $sink->label(), $sinks);
        $this->lock->recordClient($this->vendorKey, $client->declaration, $target->key, $remote->id, $appId, $remote->name, $labels);
        $this->claimed[$remote->id] = $client->declaration.' → '.$target->key;

        if (null !== $previous) {
            $this->lock->addRetiring($this->vendorKey, $client->declaration, ['id' => $previous->id, 'app_id' => $appId, 'name' => $previous->name, 'key' => $target->key]);
        }

        $this->deliver($client, $target, $appId, $remote, $token, $sinks, $change);

        return $change;
    }

    /**
     * Rotate an existing client's token in place (switching it back on if needed) and
     * deliver the new one to every sink.
     */
    private function reissue(ClientDefinition $client, ClientTarget $target, int $appId, RemoteClient $remote, ClientChange $change, string $action, bool $dryRun): ClientChange
    {
        $sinks = $this->sinks->for($client);
        $change->action = $action;

        if ($dryRun) {
            return $this->plan($change, $sinks, $client, $target, $remote->name);
        }

        $this->assertApproved($sinks, $client, $target, $remote->name);

        $token = $this->api->rotate($appId, $remote->id);
        if (!$remote->active) {
            $this->api->setActive($appId, $remote->id, true);
        }

        $labels = \array_map(static fn (TokenSink $sink): string => $sink->label(), $sinks);
        $this->lock->recordClient($this->vendorKey, $client->declaration, $target->key, $remote->id, $appId, $remote->name, $labels);

        $this->deliver($client, $target, $appId, $remote, $token, $sinks, $change);

        return $change;
    }

    /**
     * @param list<TokenSink> $sinks
     */
    private function deliver(ClientDefinition $client, ClientTarget $target, int $appId, RemoteClient $remote, ClientToken $token, array $sinks, ClientChange $change): void
    {
        $context = new DeliveryContext($target->key, $target->app, $remote->name, $client->declaration);

        foreach ($sinks as $sink) {
            try {
                $sink->deliver($context, $token);
                $change->delivered[] = $sink->label();
            } catch (DeliveryException $e) {
                $change->undelivered[] = $sink->label();
                $change->notes[] = \sprintf('%s failed: %s', $sink->label(), $e->getMessage());
            }
        }

        $this->lock->recordClient($this->vendorKey, $client->declaration, $target->key, $remote->id, $appId, $remote->name, $change->undelivered);

        if ([] === $change->delivered) {
            // Nobody holds this token, so nobody may use it.
            $this->api->setActive($appId, $remote->id, false);
            $change->error = \sprintf('no sink received the token, so client #%d was switched off — fix the delivery and run `llmor clients:sync %s` to issue it again', $remote->id, $client->declaration);
        } elseif ([] !== $change->undelivered) {
            $change->error = \sprintf('the token reached %s but not %s — `llmor clients:sync %s` rotates it and delivers to all of them again', \implode(', ', $change->delivered), \implode(', ', $change->undelivered), $client->declaration);
        }
    }

    /**
     * The last check before a token is minted: every sink can take it, and what is about
     * to run is exactly what the user was shown.
     *
     * @param list<TokenSink> $sinks
     *
     * @throws ClientException
     */
    private function assertApproved(array $sinks, ClientDefinition $client, ClientTarget $target, string $name): void
    {
        $plan = $this->plan(new ClientChange($client->declaration, $target->key, $target->app), $sinks, $client, $target, $name);
        if (null !== $plan->error) {
            throw new ClientException($plan->error);
        }

        if (null !== $this->approved && ($this->approved[$client->declaration.' → '.$target->key] ?? null) !== $plan->plannedDeliveries) {
            throw new ClientException('this delivery is not the one that was planned, so nothing was minted — run the command again');
        }
    }

    /**
     * @param list<TokenSink> $sinks
     */
    private function plan(ClientChange $change, array $sinks, ClientDefinition $client, ClientTarget $target, string $name): ClientChange
    {
        $change->needsDelivery = true;
        $context = new DeliveryContext($target->key, $target->app, $name, $client->declaration);

        foreach ($sinks as $sink) {
            try {
                $change->plannedDeliveries[] = $sink->label().': '.$sink->describe($context);
            } catch (DeliveryException $e) {
                $change->action = ClientChange::FAILED;
                $change->error = $e->getMessage();
            }
        }

        return $change;
    }

    /**
     * `<prefix>-YYYY-MM`, or `-2`, `-3` … when this month's name is already taken on
     * the app, so a rotation is always distinguishable from what it replaces.
     */
    private function nextName(ClientDefinition $client, int $appId): string
    {
        $now = null !== $this->clock ? ($this->clock)() : new DateTimeImmutable();
        $base = $client->prefix.'-'.$now->format('Y-m');

        $taken = [];
        foreach ($this->api->forApp($appId) as $remote) {
            $taken[$remote->name] = true;
        }

        $name = $base;
        for ($n = 2; isset($taken[$name]); ++$n) {
            $name = $base.'-'.$n;
        }

        return $name;
    }

    private static function permissionMessage(int $appId, AuthenticationException $e): string
    {
        return \sprintf('your user may not manage the clients of app #%d (%s)', $appId, $e->getMessage());
    }
}
