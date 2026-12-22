<?php

declare(strict_types=1);

namespace Llmor\Cli\Command\Secrets;

use Llmor\Cli\Client\Exception\ApiException;
use Llmor\Cli\Client\Exception\AuthenticationException;
use Llmor\Cli\Console\OutputStyle;
use Llmor\Cli\Manifest\ManifestException;
use Llmor\Cli\Secrets\SecretValueException;
use Llmor\Cli\Sync\SyncException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Set (or replace) one secret's value — created when it doesn't exist yet.
 *
 *     llmor secrets:set bn_manager_token                 # hidden prompt
 *     ./mint-token | llmor secrets:set BN_MANAGER_TOKEN  # from a pipe
 *
 * There is no value argument on purpose.
 */
#[AsCommand(
    name: 'secrets:set',
    description: 'Set a vendor secret\'s value from a hidden prompt or standard input.',
)]
final class SecretsSetCommand extends AbstractSecretsCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('secret', InputArgument::REQUIRED, 'A `: Secret` declaration, or a secret name like BN_MANAGER_TOKEN.')
            ->addOption('stdin', null, InputOption::VALUE_NONE, 'Read the value from standard input even on a terminal.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new OutputStyle($input, $output);

        try {
            $secret = $this->secretFor($this->loadManifestOrEmpty(), (string) $input->getArgument('secret'));
            $api = $this->api();
            $existing = $api->all()[$secret->name] ?? null;

            $value = $this->readValue($input, $io, $secret, (bool) $input->getOption('stdin'));

            if (null === $existing) {
                $created = $api->create($secret->name, $secret->description, $value);
                $io->success(\sprintf('Created %s%s.', $secret->name, 0 !== $created->id ? ' (#'.$created->id.')' : ''));
            } else {
                // Keep a declared description in step while we're here; an ad-hoc name
                // has none to offer and must not blank the one the console set.
                $description = $secret->declaration !== $secret->name && $existing->description !== $secret->description ? $secret->description : null;
                $api->update($existing->id, $description, $value);
                $io->success(\sprintf('Replaced the value of %s (#%d).', $secret->name, $existing->id));
            }
        } catch (AuthenticationException $e) {
            $io->error(OutputStyle::literalLines($e->getMessage()));
            $io->hint('Setting secrets needs the vendor:secrets:manage permission on this vendor.');

            return Command::FAILURE;
        } catch (ApiException $e) {
            return $this->renderApiError($io, $e);
        } catch (ManifestException|SyncException|SecretValueException $e) {
            $io->error(OutputStyle::literalLines($e->getMessage()));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
