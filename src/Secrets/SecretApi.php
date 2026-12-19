<?php

declare(strict_types=1);

namespace Llmor\Cli\Secrets;

use Llmor\Cli\Client\LlmorClient;
use Llmor\Cli\Sync\Json;
use Llmor\Cli\Sync\PagedList;

/**
 * The vendor secrets endpoints: `…/v1/vendors/{vendorId}/secrets[/{id}]`.
 *
 * Every route needs the `vendor:secrets:manage` permission — even listing names — and
 * no route ever returns a value: a record carries `has_value` and `used_by` (the
 * functions whose `secret()` calls declare the name) instead.
 */
final class SecretApi
{
    public function __construct(
        private readonly LlmorClient $client,
        private readonly int $vendorId,
    ) {
    }

    /**
     * @return array<string, RemoteSecret> name => secret
     */
    public function all(): array
    {
        $secrets = [];
        foreach (PagedList::fetchAll($this->client, $this->path(), ['order' => 'name']) as $record) {
            $secret = RemoteSecret::fromRecord($record);
            if (null !== $secret) {
                $secrets[$secret->name] = $secret;
            }
        }

        return $secrets;
    }

    public function create(string $name, string $description, string $value): RemoteSecret
    {
        $record = $this->client->post($this->path(), [
            'name' => $name,
            'description' => $description,
            'value' => $value,
        ])->data();

        return RemoteSecret::fromRecord(Json::mapOf($record)) ?? new RemoteSecret(0, $name, $description, true);
    }

    /**
     * A partial update: a null field is left as it is (the server keeps a value that
     * is not sent).
     */
    public function update(int $id, ?string $description = null, ?string $value = null): void
    {
        $payload = [];
        if (null !== $description) {
            $payload['description'] = $description;
        }
        if (null !== $value) {
            $payload['value'] = $value;
        }

        $this->client->put($this->path($id), $payload);
    }

    public function delete(int $id): void
    {
        $this->client->delete($this->path($id));
    }

    private function path(?int $id = null): string
    {
        return \sprintf('/v1/vendors/%d/secrets', $this->vendorId).(null === $id ? '' : '/'.$id);
    }
}
