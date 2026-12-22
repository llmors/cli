<?php

declare(strict_types=1);

namespace Llmor\Cli\Command\Clients;

use Llmor\Cli\Client\Exception\ApiException;
use Llmor\Cli\Clients\ClientManager;
use Llmor\Cli\Console\OutputStyle;
use Llmor\Cli\Manifest\ManifestException;
use Llmor\Cli\Sync\SyncException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Make every declared client key whole: adopt a matching client that already exists,
 * mint one that is missing, and repair one whose last token did not reach every sink.
 */
#[AsCommand(
    name: 'clients:sync',
    description: 'Adopt, create or repair the llmor clients a `: Client` declares, delivering new tokens.',
)]
final class ClientsSyncCommand extends AbstractClientsCommand
{
    protected function configure(): void
    {
        $this->addSelectionArguments()
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would happen without minting, delivering or recording anything.')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Deliver without asking.')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output the result as JSON (never contains tokens).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new OutputStyle($input, $output);

        try {
            $manifest = $this->loadManifest();
            $clients = $this->selectClients($manifest, $input);
            $targets = [];
            foreach ($clients as $client) {
                $targets[] = [$client, $this->selectTargets($client, $input)];
            }

            return $this->planThenRun($input, $io, $manifest, $this->resolveVendorId(), static function (ClientManager $manager, bool $dry) use ($targets): array {
                $changes = [];
                foreach ($targets as [$client, $keys]) {
                    foreach ($keys as $target) {
                        $changes[] = $manager->sync($client, $target, $dry);
                    }
                }

                return $changes;
            });
        } catch (ManifestException|SyncException $e) {
            $io->error(OutputStyle::literalLines($e->getMessage()));

            return Command::FAILURE;
        } catch (ApiException $e) {
            return $this->renderApiError($io, $e);
        }
    }
}
