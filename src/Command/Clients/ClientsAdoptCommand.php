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
 * Bind a key to an existing client by id — when automatic adoption found more than
 * one candidate, or the client's name does not follow the declaration's prefix.
 * Mints and delivers nothing: the consumer is assumed to hold that client's token.
 */
#[AsCommand(
    name: 'clients:adopt',
    description: 'Record an existing llmor client as the current one for a key (no new token).',
)]
final class ClientsAdoptCommand extends AbstractClientsCommand
{
    protected function configure(): void
    {
        $this->addSelectionArguments(keyRequired: true)
            ->addOption('id', null, InputOption::VALUE_REQUIRED, 'The client id, as clients:list or the console shows it.')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output the result as JSON.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new OutputStyle($input, $output);
        $json = (bool) $input->getOption('json');

        try {
            $id = self::stringOption($input, 'id');
            if (null === $id || 1 !== \preg_match('/^[1-9][0-9]*$/', $id)) {
                throw new ManifestException('--id must be a client id, like --id 713.');
            }

            $manifest = $this->loadManifest();
            [$client] = $this->selectClients($manifest, $input);
            [$target] = $this->selectTargets($client, $input);

            $lock = $this->lockFile($manifest);
            $manager = new ClientManager(new ClientApi($this->client, $this->resolveVendorId()), $lock, $this->vendorKey(), $manifest, new SinkFactory(), $this->clock);

            return $this->report($io, [$manager->adopt($client, $target, (int) $id)], $json, false, $lock);
        } catch (ManifestException|SyncException $e) {
            $io->error(OutputStyle::literalLines($e->getMessage()));

            return Command::FAILURE;
        } catch (ApiException $e) {
            return $this->renderApiError($io, $e);
        }
    }
}
