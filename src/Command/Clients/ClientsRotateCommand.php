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
 * Rotate client tokens.
 *
 * By default in two phases, so the consumer never runs on a dead token: this mints a
 * new client per key and delivers it, keeping the old one alive; once the consumer is
 * deployed with the new tokens, `clients:retire` kills the old ones. `--now` rotates in
 * place instead — the old token dies immediately, which only suits a consumer that
 * reads its token live (or an incident).
 */
#[AsCommand(
    name: 'clients:rotate',
    description: 'Rotate client tokens: new client per key now, old one retired after the deploy (or --now).',
)]
final class ClientsRotateCommand extends AbstractClientsCommand
{
    protected function configure(): void
    {
        $this->addSelectionArguments()
            ->addOption('now', null, InputOption::VALUE_NONE, 'Rotate in place: the old token stops working immediately.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would happen without minting, delivering or recording anything.')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Deliver without asking.')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output the result as JSON (never contains tokens).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new OutputStyle($input, $output);
        $now = (bool) $input->getOption('now');

        try {
            $manifest = $this->loadManifest();
            $targets = [];
            foreach ($this->selectClients($manifest, $input) as $client) {
                $targets[] = [$client, $this->selectTargets($client, $input)];
            }

            $exit = $this->planThenRun($input, $io, $manifest, $this->resolveVendorId(), static function (ClientManager $manager, bool $dry) use ($targets, $now): array {
                $changes = [];
                foreach ($targets as [$client, $keys]) {
                    foreach ($keys as $target) {
                        $changes[] = $manager->rotate($client, $target, $now, $dry);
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

        if (!$now && !(bool) $input->getOption('dry-run') && !(bool) $input->getOption('json') && Command::SUCCESS === $exit) {
            $io->hint('Deploy the consumer with the new tokens, verify it, then run `llmor clients:retire` to kill the old ones.');
        }

        return $exit;
    }
}
