<?php

declare(strict_types=1);

namespace Llmor\Cli\Command\Clients;

use Llmor\Cli\Client\Exception\ApiException;
use Llmor\Cli\Clients\ClientApi;
use Llmor\Cli\Clients\ClientChange;
use Llmor\Cli\Clients\ClientManager;
use Llmor\Cli\Clients\Delivery\SinkFactory;
use Llmor\Cli\Console\OutputStyle;
use Llmor\Cli\Manifest\ManifestException;
use Llmor\Cli\Sync\SyncException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Finish a two-phase rotation: the previous generation's tokens are rotated (so the
 * value that may have leaked is dead) and the clients switched off.
 */
#[AsCommand(
    name: 'clients:retire',
    description: 'Kill the clients a two-phase rotation kept alive (run after the consumer is deployed).',
)]
final class ClientsRetireCommand extends AbstractClientsCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('client', InputArgument::OPTIONAL, 'A `: Client` declaration (all of them when omitted).')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Retire even when the current token did not reach every sink, or the client was renamed.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would be retired without changing anything.')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Do not ask for confirmation.')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output the result as JSON.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new OutputStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $json = (bool) $input->getOption('json');
        $force = (bool) $input->getOption('force');

        try {
            $manifest = $this->loadManifest();
            $clients = $this->selectClients($manifest, $input);
            $vendorId = $this->resolveVendorId();

            $lock = $this->lockFile($manifest, true);
            $count = 0;
            foreach ($clients as $client) {
                $count += \count($lock->retiring($this->vendorKey(), $client->declaration));
            }
            if (0 === $count) {
                if (!$json) {
                    $io->info('Nothing is waiting to be retired.');
                } else {
                    $io->writeln($this->encodeJson(['ok' => true, 'dry_run' => $dryRun, 'changes' => []]));
                }

                return Command::SUCCESS;
            }

            $yes = (bool) $input->getOption('yes');
            if (!$dryRun && !$yes && (!$input->isInteractive() || $json)) {
                $io->error(\sprintf('%d old client(s) would stop working; pass --yes to retire them non-interactively.', $count));

                return Command::FAILURE;
            }

            // The lock file only says which ids; what they are comes from the server.
            $manager = new ClientManager(new ClientApi($this->client, $vendorId), $lock, $this->vendorKey(), $manifest, new SinkFactory(), $this->clock);
            $planned = [];
            foreach ($clients as $client) {
                $planned = [...$planned, ...$manager->retire($client, $force, true)];
            }

            $failed = \array_values(\array_filter($planned, static fn (ClientChange $c): bool => $c->failed()));
            $ready = \array_values(\array_filter($planned, static fn (ClientChange $c): bool => !$c->failed()));
            if ($dryRun || [] === $ready) {
                return $this->report($io, $planned, $json, $dryRun, null);
            }

            if (!$yes) {
                $io->writeln('<accent>Clients to switch off:</accent>');
                foreach ($ready as $change) {
                    $io->writeln(\sprintf('  #%d %s  <muted>app %s · %s</muted>', $change->clientId, OutputStyle::literal($change->clientName), OutputStyle::literal($change->app), OutputStyle::literal(\implode(' · ', $change->notes))));
                }
                $io->newLine();

                if (!$io->confirm(\sprintf('Retire %d old client(s)? Their tokens stop working immediately — only do this once the consumer runs on the new ones.', \count($ready)), false)) {
                    $io->note('Nothing changed.');

                    return Command::SUCCESS;
                }
            }

            $only = [];
            foreach ($ready as $change) {
                if (null !== $change->clientId) {
                    $only[] = $change->clientId;
                }
            }

            $lock = $this->lockFile($manifest);
            $manager = new ClientManager(new ClientApi($this->client, $vendorId), $lock, $this->vendorKey(), $manifest, new SinkFactory(), $this->clock);
            $changes = $failed;
            foreach ($clients as $client) {
                $changes = [...$changes, ...$manager->retire($client, $force, false, $only)];
            }

            return $this->report($io, $changes, $json, false, $lock);
        } catch (ManifestException|SyncException $e) {
            $io->error(OutputStyle::literalLines($e->getMessage()));

            return Command::FAILURE;
        } catch (ApiException $e) {
            return $this->renderApiError($io, $e);
        }
    }
}
