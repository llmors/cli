<?php

declare(strict_types=1);

namespace Llmor\Cli\Command\Clients;

use Llmor\Cli\Client\Exception\ApiException;
use Llmor\Cli\Client\Exception\AuthenticationException;
use Llmor\Cli\Clients\ClientApi;
use Llmor\Cli\Clients\ClientManager;
use Llmor\Cli\Clients\Delivery\SinkFactory;
use Llmor\Cli\Clients\RemoteClient;
use Llmor\Cli\Console\OutputStyle;
use Llmor\Cli\Manifest\ClientDefinition;
use Llmor\Cli\Manifest\ClientTarget;
use Llmor\Cli\Manifest\ManifestException;
use Llmor\Cli\Sync\SyncException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Every declared key with the client it holds: what the lock says, what the server
 * says (active, last used, request count, the token's last four characters), and what
 * still needs doing. Read-only.
 */
#[AsCommand(
    name: 'clients:list',
    description: 'Show each declared client key, its llmor client and what still needs doing.',
)]
final class ClientsListCommand extends AbstractClientsCommand
{
    protected function configure(): void
    {
        $this->addSelectionArguments()
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output the result as JSON (never contains tokens).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new OutputStyle($input, $output);

        try {
            $manifest = $this->loadManifest();
            $clients = $this->selectClients($manifest, $input);
            $api = new ClientApi($this->client, $this->resolveVendorId());
            $lock = $this->lockFile($manifest, true);
            $manager = new ClientManager($api, $lock, $this->vendorKey(), $manifest, new SinkFactory());
        } catch (ManifestException|SyncException $e) {
            $io->error(OutputStyle::literalLines($e->getMessage()));

            return Command::FAILURE;
        } catch (ApiException $e) {
            return $this->renderApiError($io, $e);
        }

        $rows = [];
        foreach ($clients as $client) {
            foreach ($this->selectTargetsOrEmpty($client, $input) as $target) {
                $appId = $manager->appIdFor($target);
                $entry = $lock->client($this->vendorKey(), $client->declaration, $target->key);
                $row = [
                    'client' => $client->declaration,
                    'key' => $target->key,
                    'app' => $target->app,
                    'app_id' => $appId,
                    'client_id' => $entry['id'] ?? null,
                    'client_name' => $entry['name'] ?? null,
                    'active' => null,
                    'last_used' => null,
                    'requests' => null,
                    'token_tail' => null,
                    'state' => 'missing',
                ];

                if (null === $appId) {
                    $row['state'] = 'app not synced';
                } elseif (null !== $entry) {
                    try {
                        $remote = $api->forApp($appId)[$entry['id']] ?? null;
                    } catch (AuthenticationException) {
                        $remote = null;
                        $row['state'] = 'no permission';
                    } catch (ApiException $e) {
                        $remote = null;
                        $row['state'] = 'error: '.$e->getMessage();
                    }

                    if ($remote instanceof RemoteClient) {
                        $row['active'] = $remote->active;
                        $row['last_used'] = $remote->lastUsed;
                        $row['requests'] = $remote->requests;
                        $row['token_tail'] = $remote->tokenTail;
                        $row['state'] = match (true) {
                            [] !== $entry['undelivered'] => 'undelivered: '.\implode(', ', $entry['undelivered']),
                            !$remote->active => 'switched off',
                            default => 'ok',
                        };
                    } elseif ('missing' === $row['state']) {
                        $row['state'] = 'gone remotely';
                    }
                }

                $rows[] = $row;
            }

            foreach ($lock->retiring($this->vendorKey(), $client->declaration) as $old) {
                $rows[] = [
                    'client' => $client->declaration,
                    'key' => $old['key'],
                    'app' => $client->target($old['key'])->app ?? '#'.$old['app_id'],
                    'app_id' => $old['app_id'],
                    'client_id' => $old['id'],
                    'client_name' => $old['name'],
                    'active' => null,
                    'last_used' => null,
                    'requests' => null,
                    'token_tail' => null,
                    'state' => 'retiring',
                ];
            }
        }

        if ((bool) $input->getOption('json')) {
            $output->writeln($this->encodeJson($rows));

            return Command::SUCCESS;
        }

        $io->table(['Client', 'Key', 'App', 'Client id', 'Token', 'Last used', 'Requests', 'State'], \array_map(static fn (array $row): array => [
            $row['client'],
            $row['key'],
            $row['app'].(null !== $row['app_id'] && (string) $row['app_id'] !== $row['app'] ? ' <muted>#'.$row['app_id'].'</muted>' : ''),
            null === $row['client_id'] ? '<muted>—</muted>' : '#'.$row['client_id'].' <muted>'.$row['client_name'].'</muted>',
            null === $row['token_tail'] ? '<muted>—</muted>' : '…'.$row['token_tail'],
            $row['last_used'] ?? '<muted>—</muted>',
            null === $row['requests'] ? '<muted>—</muted>' : (string) $row['requests'],
            match (true) {
                'ok' === $row['state'] => '<ok>ok</ok>',
                'retiring' === $row['state'] => '<warn>retiring</warn>',
                default => '<bad>'.$row['state'].'</bad>',
            },
        ], $rows));

        return Command::SUCCESS;
    }

    /**
     * @return list<ClientTarget>
     */
    private function selectTargetsOrEmpty(ClientDefinition $client, InputInterface $input): array
    {
        try {
            return $this->selectTargets($client, $input);
        } catch (ManifestException) {
            return [];
        }
    }
}
