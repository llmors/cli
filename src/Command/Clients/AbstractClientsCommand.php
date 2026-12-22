<?php

declare(strict_types=1);

namespace Llmor\Cli\Command\Clients;

use Closure;
use Llmor\Cli\Clients\ClientApi;
use Llmor\Cli\Clients\ClientChange;
use Llmor\Cli\Clients\ClientManager;
use Llmor\Cli\Clients\ClientToken;
use Llmor\Cli\Clients\Delivery\DeliveryContext;
use Llmor\Cli\Clients\Delivery\SinkFactory;
use Llmor\Cli\Command\AbstractManifestCommand;
use Llmor\Cli\Console\OutputStyle;
use Llmor\Cli\Manifest\ClientDefinition;
use Llmor\Cli\Manifest\ClientTarget;
use Llmor\Cli\Manifest\Manifest;
use Llmor\Cli\Manifest\ManifestException;
use Llmor\Cli\Sync\AppLockFile;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Shared wiring for `clients:*`: picking declarations and keys, building the
 * {@see ClientManager}, the confirm-before-delivering step, and the report.
 *
 * A manifest's `[deliver]` block can make the CLI run commands, so any command that
 * may mint a token first runs the same operation dry, shows exactly which commands and
 * files will receive tokens, and asks — or needs `--yes`.
 */
abstract class AbstractClientsCommand extends AbstractManifestCommand
{
    /** Overridable by tests so client names don't depend on the month. */
    public ?Closure $clock = null;

    /** Overridable by tests; null asks whether standard input and output are a terminal. */
    public ?Closure $isTerminal = null;

    protected function addSelectionArguments(bool $keyRequired = false): static
    {
        return $this
            ->addArgument('client', $keyRequired ? InputArgument::REQUIRED : InputArgument::OPTIONAL, 'A `: Client` declaration (all of them when omitted).')
            ->addOption('key', null, $keyRequired ? InputOption::VALUE_REQUIRED : InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, $keyRequired ? 'The consumer key.' : 'Only these consumer keys (repeatable).');
    }

    /**
     * @return list<ClientDefinition>
     *
     * @throws ManifestException
     */
    protected function selectClients(Manifest $manifest, InputInterface $input): array
    {
        $only = $input->getArgument('client');
        if (!\is_string($only) || '' === $only) {
            if ([] === $manifest->clients) {
                throw new ManifestException('The manifest declares no `: Client` blocks.');
            }

            return $manifest->clients;
        }

        $client = $manifest->getClient($only);
        if (null === $client) {
            throw new ManifestException(\sprintf('Client "%s" is not declared in the manifest.', $only));
        }

        return [$client];
    }

    /**
     * @return list<ClientTarget>
     *
     * @throws ManifestException
     */
    protected function selectTargets(ClientDefinition $client, InputInterface $input): array
    {
        $keys = $input->getOption('key');
        $keys = \is_array($keys) ? $keys : (\is_string($keys) && '' !== $keys ? [$keys] : []);
        if ([] === $keys) {
            return $client->targets;
        }

        $targets = [];
        foreach ($keys as $key) {
            $target = $client->target((string) $key);
            if (null === $target) {
                throw new ManifestException(\sprintf('Client "%s" has no key "%s" in its [apps].', $client->declaration, (string) $key));
            }
            $targets[] = $target;
        }

        return $targets;
    }

    /**
     * @param array<string, list<string>>|null $approved see {@see ClientManager::approvals()}
     */
    protected function manager(Manifest $manifest, AppLockFile $lock, int $vendorId, OutputStyle $io, InputInterface $input, ?array $approved = null): ClientManager
    {
        $json = (bool) ($input->hasOption('json') && $input->getOption('json'));

        // Symfony calls a run interactive unless told `-n`, even in a pipeline — and a token
        // shown there is a token in the CI log.
        $terminal = null !== $this->isTerminal ? ($this->isTerminal)() : \stream_isatty(\STDIN) && \stream_isatty(\STDOUT);

        return new ClientManager(
            new ClientApi($this->client, $vendorId),
            $lock,
            $this->vendorKey(),
            $manifest,
            new SinkFactory($terminal && $input->isInteractive() && !$json ? self::showOnce($io) : null),
            $this->clock,
            $approved,
        );
    }

    /**
     * Run an operation dry, show and confirm what it would deliver, then run it for real.
     *
     * The dry pass uses a read-only lock and mints nothing, so declining leaves the
     * world exactly as it was. The real pass mints only what the dry one planned.
     *
     * @param Closure(ClientManager, bool): list<ClientChange> $operation receives the
     *                                                                    manager and whether this pass is dry
     */
    protected function planThenRun(InputInterface $input, OutputStyle $io, Manifest $manifest, int $vendorId, Closure $operation): int
    {
        $dryRun = (bool) $input->getOption('dry-run');
        $json = (bool) $input->getOption('json');

        $planned = $operation($this->manager($manifest, $this->lockFile($manifest, true), $vendorId, $io, $input), true);
        if ($dryRun) {
            return $this->report($io, $planned, $json, true, null);
        }

        if (!$this->confirmDeliveries($planned, $io, $input, $json)) {
            return Command::FAILURE;
        }

        $lock = $this->lockFile($manifest);

        return $this->report($io, $operation($this->manager($manifest, $lock, $vendorId, $io, $input, ClientManager::approvals($planned)), false), $json, false, $lock);
    }

    /**
     * Show the planned deliveries and ask. False means stop.
     *
     * @param list<ClientChange> $planned
     */
    protected function confirmDeliveries(array $planned, OutputStyle $io, InputInterface $input, bool $json): bool
    {
        $deliveries = \array_values(\array_filter($planned, static fn (ClientChange $c): bool => $c->needsDelivery && ClientChange::FAILED !== $c->action));
        if ([] === $deliveries) {
            return true;
        }

        if ((bool) $input->getOption('yes')) {
            return true;
        }

        if (!$input->isInteractive() || $json) {
            $io->error(\sprintf('%d token(s) would be minted and handed to the [deliver] sinks; pass --yes to do that non-interactively.', \count($deliveries)));

            return false;
        }

        $io->writeln('<accent>New tokens and where they go:</accent>');
        foreach ($deliveries as $change) {
            $io->writeln(\sprintf('  %s → %s  <muted>%s %s</muted>', $change->declaration, $change->key, $change->action, OutputStyle::literal($change->clientName)));
            foreach ($change->plannedDeliveries as $line) {
                $io->writeln(\sprintf('    <muted>↳</muted> %s', OutputStyle::literal($line)));
            }
        }
        $io->newLine();

        return $io->confirm('Mint these tokens and deliver them?', false);
    }

    /**
     * @param list<ClientChange> $changes
     */
    protected function report(OutputStyle $io, array $changes, bool $json, bool $dryRun, ?AppLockFile $lock): int
    {
        $failed = \array_filter($changes, static fn (ClientChange $c): bool => $c->failed());

        if ($json) {
            $io->writeln($this->encodeJson([
                'ok' => [] === $failed,
                'dry_run' => $dryRun,
                'changes' => \array_map(static fn (ClientChange $c): array => $c->toArray(), $changes),
            ]));

            return [] === $failed ? Command::SUCCESS : Command::FAILURE;
        }

        if ($dryRun) {
            $io->note('Dry run — nothing was minted, delivered or recorded.');
            $io->newLine();
        }

        foreach ($changes as $change) {
            [$glyph, $tag] = match (true) {
                $change->failed() => ['<bad>✗</bad>', 'bad'],
                ClientChange::UNCHANGED === $change->action => ['<muted>·</muted>', 'muted'],
                ClientChange::ADOPTED === $change->action => ['<ok>✓</ok>', 'ok'],
                default => ['<warn>●</warn>', 'warn'],
            };

            $io->writeln(\sprintf(
                '%s %s → %s  <%s>%s</%s>  <muted>%s</muted>',
                $glyph,
                $change->declaration,
                $change->key,
                $tag,
                $change->action,
                $tag,
                \implode(' · ', \array_filter([
                    null !== $change->clientId ? '#'.$change->clientId : null,
                    '' !== $change->clientName ? OutputStyle::literal($change->clientName) : null,
                    $change->app,
                    [] !== $change->delivered ? 'delivered: '.\implode(', ', $change->delivered) : null,
                ])),
            ));

            foreach ($change->plannedDeliveries as $line) {
                if ($dryRun) {
                    $io->writeln(\sprintf('  <muted>↳ would %s</muted>', OutputStyle::literal($line)));
                }
            }
            foreach ($change->notes as $note) {
                $io->writeln(\sprintf('  <muted>↳</muted> %s', OutputStyle::literal($note)));
            }
            if (null !== $change->error) {
                $io->writeln(\sprintf('  <bad>↳ %s</bad>', OutputStyle::literal($change->error)));
            }
        }

        $io->newLine();
        if ([] === $failed) {
            $io->success(\sprintf('%s %d key(s).', $dryRun ? 'Would handle' : 'Handled', \count($changes)));
        } else {
            $io->writeln(\sprintf('<bad>✗ %d of %d key(s) need attention.</bad>', \count($failed), \count($changes)));
        }

        if (null !== $lock && $lock->wasWritten()) {
            $io->note(\sprintf('Recorded client ids in %s — commit this file.', AppLockFile::FILE_NAME));
        }

        return [] === $failed ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * The terminal fallback for a client without `[deliver]`: the token, once, with the
     * warning that it will not be shown again.
     *
     * @return Closure(DeliveryContext, ClientToken): void
     */
    private static function showOnce(OutputStyle $io): Closure
    {
        return static function (DeliveryContext $context, ClientToken $token) use ($io): void {
            $io->writeln(\sprintf('  <accent>%s</accent> token for <accent>%s</accent>: %s', $context->client, $context->key, $token->reveal()));
            $io->writeln('  <warn>!</warn> <muted>shown once — llmor never shows it again. Declare a [deliver] block to send it somewhere instead.</muted>');
        };
    }
}
