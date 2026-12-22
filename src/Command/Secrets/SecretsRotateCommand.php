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
 * Replace a declared secret's value with a fresh one from its `[source]`.
 *
 * With an `[exec]` source this is the whole rotation: the command mints a new
 * credential in the other system and prints it, and it goes straight into the vendor
 * secret without passing through anyone's clipboard. With `[env]` it re-reads the
 * variable; with `[prompt]` it asks.
 */
#[AsCommand(
    name: 'secrets:rotate',
    description: 'Replace a declared secret\'s value with a fresh one from its [source].',
)]
final class SecretsRotateCommand extends AbstractSecretsCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('secret', InputArgument::REQUIRED, 'The `: Secret` declaration to rotate.')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Do not ask for confirmation.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new OutputStyle($input, $output);
        $declaration = (string) $input->getArgument('secret');

        try {
            $manifest = $this->loadManifest();
            $secret = $manifest->getSecret($declaration);
            if (null === $secret) {
                throw new ManifestException(\sprintf('Secret "%s" is not declared in the manifest — use `llmor secrets:set` for an undeclared one.', $declaration));
            }
            if (null === $secret->source) {
                throw new ManifestException(\sprintf('Secret "%s" declares no [source] to rotate from — use `llmor secrets:set %s`.', $declaration, $declaration));
            }

            if (!(bool) $input->getOption('yes')) {
                if (!$input->isInteractive()) {
                    throw new ManifestException('Rotating replaces the live value; pass --yes to do it non-interactively.');
                }
                if (!$io->confirm(\sprintf('Replace the value of %s with a new one from %s?', $secret->name, OutputStyle::literal($secret->source->describe())), false)) {
                    $io->note('Nothing changed.');

                    return Command::SUCCESS;
                }
            }

            $api = $this->api();
            $existing = $api->all()[$secret->name] ?? null;

            $value = $this->resolver($input, $io)->resolve($secret);
            if (null === $value) {
                throw new SecretValueException(\sprintf('The source of %s (%s) gave no value — nothing changed.', $secret->name, $secret->source->describe()));
            }

            if (null === $existing) {
                $api->create($secret->name, $secret->description, $value);
                $io->success(\sprintf('Created %s from %s.', $secret->name, OutputStyle::literal($secret->source->describe())));
            } else {
                $api->update($existing->id, $existing->description !== $secret->description ? $secret->description : null, $value);
                $io->success(\sprintf('Rotated %s (#%d) from %s.', $secret->name, $existing->id, OutputStyle::literal($secret->source->describe())));
            }
        } catch (AuthenticationException $e) {
            $io->error(OutputStyle::literalLines($e->getMessage()));
            $io->hint('Rotating secrets needs the vendor:secrets:manage permission on this vendor.');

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
