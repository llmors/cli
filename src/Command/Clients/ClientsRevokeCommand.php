<?php

declare(strict_types=1);

namespace Llmor\Cli\Command\Clients;

use Llmor\Cli\Client\Exception\ApiException;
use Llmor\Cli\Clients\ClientApi;
use Llmor\Cli\Clients\ClientManager;
use Llmor\Cli\Clients\Delivery\SinkFactory;
use Llmor\Cli\Console\OutputStyle;
use Llmor\Cli\Manifest\ManifestException;
use Llmor\Cli\Sync\SyncException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The incident button: the current token of one key dies now and its client is switched
 * off. `clients:sync` mints a replacement afterwards.
 */
#[AsCommand(
    name: 'clients:revoke',
    description: 'Kill one key\'s current token and switch its client off (incident use).',
)]
final class ClientsRevokeCommand extends AbstractClientsCommand
{
    protected function configure(): void
    {
        $this->addSelectionArguments(keyRequired: true)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would be revoked without changing anything.')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Do not ask for confirmation.')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output the result as JSON.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new OutputStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $json = (bool) $input->getOption('json');

        try {
            $manifest = $this->loadManifest();
            [$client] = $this->selectClients($manifest, $input);
            [$target] = $this->selectTargets($client, $input);

            if (!$dryRun && !(bool) $input->getOption('yes')) {
                if (!$input->isInteractive() || $json) {
                    $io->error('Revoking breaks the consumer immediately; pass --yes to do it non-interactively.');

                    return Command::FAILURE;
                }
                // Name the client the server has under that id, not just what the lock file says.
                $manager = new ClientManager(new ClientApi($this->client, $this->resolveVendorId()), $this->lockFile($manifest, true), $this->vendorKey(), $manifest, new SinkFactory(), $this->clock);
                $planned = $manager->revoke($client, $target, true);
                if ($planned->failed()) {
                    return $this->report($io, [$planned], $json, false, null);
                }

                if (!$io->confirm(\sprintf('Revoke client #%d %s on app %s, the token of %s → %s? Whatever uses it stops working now.', $planned->clientId, OutputStyle::literal($planned->clientName), OutputStyle::literal($planned->app), $client->declaration, $target->key), false)) {
                    $io->note('Nothing changed.');

                    return Command::SUCCESS;
                }
            }

            $lock = $this->lockFile($manifest, $dryRun);
            $manager = new ClientManager(new ClientApi($this->client, $this->resolveVendorId()), $lock, $this->vendorKey(), $manifest, new SinkFactory(), $this->clock);

            return $this->report($io, [$manager->revoke($client, $target, $dryRun)], $json, $dryRun, $dryRun ? null : $lock);
        } catch (ManifestException|SyncException $e) {
            $io->error(OutputStyle::literalLines($e->getMessage()));

            return Command::FAILURE;
        } catch (ApiException $e) {
            return $this->renderApiError($io, $e);
        }
    }
}
