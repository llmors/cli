<?php

declare(strict_types=1);

namespace Llmor\Cli\Command\Secrets;

use Llmor\Cli\Client\Exception\ApiException;
use Llmor\Cli\Client\Exception\AuthenticationException;
use Llmor\Cli\Console\OutputStyle;
use Llmor\Cli\Manifest\ManifestException;
use Llmor\Cli\Sync\SyncException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The vendor's secrets next to the manifest's declarations: which exist, which have a
 * value, which functions read them, and which declarations still need one.
 */
#[AsCommand(
    name: 'secrets:list',
    description: 'List the vendor secrets and the ones llmor.scsc declares (never values).',
)]
final class SecretsListCommand extends AbstractSecretsCommand
{
    protected function configure(): void
    {
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Output the result as JSON.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new OutputStyle($input, $output);

        try {
            $manifest = $this->loadManifestOrEmpty();
            $remote = $this->api()->all();
        } catch (AuthenticationException $e) {
            $io->error(OutputStyle::literalLines($e->getMessage()));
            $io->hint('Listing secrets needs the vendor:secrets:manage permission on this vendor.');

            return Command::FAILURE;
        } catch (ApiException $e) {
            return $this->renderApiError($io, $e);
        } catch (ManifestException|SyncException $e) {
            $io->error(OutputStyle::literalLines($e->getMessage()));

            return Command::FAILURE;
        }

        $declaredBy = [];
        foreach ($manifest->secrets as $secret) {
            $declaredBy[$secret->name] = $secret->declaration;
        }

        $rows = [];
        foreach ($remote as $name => $secret) {
            $rows[] = [
                'name' => $name,
                'state' => $secret->hasValue ? 'set' : 'no value',
                'declared_as' => $declaredBy[$name] ?? null,
                'used_by' => $secret->usedBy,
                'last_used_at' => $secret->lastUsedAt,
                'description' => $secret->description,
            ];
        }
        foreach ($manifest->secrets as $secret) {
            if (!isset($remote[$secret->name])) {
                $rows[] = [
                    'name' => $secret->name,
                    'state' => 'missing',
                    'declared_as' => $secret->declaration,
                    'used_by' => [],
                    'last_used_at' => null,
                    'description' => $secret->description,
                ];
            }
        }

        if ((bool) $input->getOption('json')) {
            $output->writeln($this->encodeJson($rows));

            return Command::SUCCESS;
        }

        if ([] === $rows) {
            $io->info('This vendor has no secrets and the manifest declares none.');

            return Command::SUCCESS;
        }

        $io->table(['Name', 'Value', 'Declared as', 'Used by', 'Last used'], \array_map(static fn (array $row): array => [
            $row['name'],
            match ($row['state']) {
                'set' => '<ok>set</ok>',
                'missing' => '<bad>missing</bad>',
                default => '<warn>no value</warn>',
            },
            $row['declared_as'] ?? '<muted>—</muted>',
            [] === $row['used_by'] ? '<muted>—</muted>' : \implode(', ', $row['used_by']),
            $row['last_used_at'] ?? '<muted>never</muted>',
        ], $rows));

        return Command::SUCCESS;
    }
}
