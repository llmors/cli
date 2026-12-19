<?php

declare(strict_types=1);

namespace Llmor\Cli\Clients;

use Llmor\Cli\Client\LlmorClient;
use Llmor\Cli\Sync\Json;
use Llmor\Cli\Sync\PagedList;

/**
 * The app client endpoints: `…/v1/vendors/{v}/apps/{app}/clients[/{id}[/rotate]]`.
 *
 * A token in plaintext comes back exactly twice in a client's life — from create (as
 * `meta.full_token`) and from rotate (as a top-level `full_token`) — and is masked
 * everywhere else. There is no delete: a client is switched off with `active = false`,
 * and rotated first so the value that leaked is dead even if someone switches it back on.
 */
final class ClientApi
{
    /** @var array<int, array<int, RemoteClient>> app id => id => client, per run */
    private array $cache = [];

    public function __construct(
        private readonly LlmorClient $client,
        private readonly int $vendorId,
    ) {
    }

    /**
     * @return array<int, RemoteClient> id => client
     */
    public function forApp(int $appId): array
    {
        if (isset($this->cache[$appId])) {
            return $this->cache[$appId];
        }

        $clients = [];
        foreach (PagedList::fetchAll($this->client, $this->path($appId), ['order' => 'id']) as $record) {
            $client = RemoteClient::fromRecord($record, $appId);
            if (null !== $client) {
                $clients[$client->id] = $client;
            }
        }

        return $this->cache[$appId] = $clients;
    }

    /**
     * @return array{0: RemoteClient, 1: ClientToken}
     *
     * @throws ClientException
     */
    public function create(int $appId, string $name): array
    {
        $response = $this->client->post($this->path($appId), ['name' => $name, 'active' => true]);
        unset($this->cache[$appId]);

        $client = RemoteClient::fromRecord(Json::mapOf($response->data()), $appId)
            ?? throw new ClientException(\sprintf('Creating client "%s" returned no id.', $name));

        $meta = $response->meta();

        return [$client, ClientToken::fromServer($meta['full_token'] ?? $response->body['full_token'] ?? null)];
    }

    /**
     * Replace a client's token. The old one stops working at once.
     *
     * @throws ClientException
     */
    public function rotate(int $appId, int $clientId): ClientToken
    {
        $response = $this->client->post($this->path($appId, $clientId).'/rotate');
        unset($this->cache[$appId]);

        return ClientToken::fromServer($response->body['full_token'] ?? $response->meta()['full_token'] ?? null);
    }

    public function setActive(int $appId, int $clientId, bool $active): void
    {
        $this->client->put($this->path($appId, $clientId), ['active' => $active]);
        unset($this->cache[$appId]);
    }

    private function path(int $appId, ?int $clientId = null): string
    {
        return \sprintf('/v1/vendors/%d/apps/%d/clients', $this->vendorId, $appId).(null === $clientId ? '' : '/'.$clientId);
    }
}
