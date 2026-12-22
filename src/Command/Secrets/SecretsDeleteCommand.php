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
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Delete a vendor secret. The server hard-deletes it, so every function reading it gets
 * nil from the next run on — which is why the confirmation names them.
 */
#[AsCommand(
    name: 'secrets:delete',
    description: 'Delete a vendor secret (functions reading it get nil afterwards).',
)]
final class SecretsDeleteCommand extends AbstractSecretsCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('secret', InputArgument::REQUIRED, 'A `: Secret` declaration, or a secret name.')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Do not ask for confirmation.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new OutputStyle($input, $output);

        try {
            $manifest = $this->loadManifestOrEmpty();
            $secret = $this->secretFor($manifest, (string) $input->getArgument('secret'));
            $api = $this->api();
            $existing = $api->all()[$secret->name] ?? null;

            if (null === $existing) {
                $io->note(\sprintf('%s does not exist on this vendor — nothing to delete.', $secret->name));

                return Command::SUCCESS;
            }

            if (!(bool) $input->getOption('yes')) {
                if (!$input->isInteractive()) {
                    throw new ManifestException('Deleting a secret cannot be undone; pass --yes to do it non-interactively.');
                }
                $users = [] === $existing->usedBy ? '' : \sprintf(' %s read%s it.', \implode(', ', $existing->usedBy), 1 === \count($existing->usedBy) ? 's' : '');
                if (!$io->confirm(\sprintf('Delete %s (#%d)?%s', $secret->name, $existing->id, $users), false)) {
                    $io->note('Nothing changed.');

                    return Command::SUCCESS;
                }
            }

            $api->delete($existing->id);
            $io->success(\sprintf('Deleted %s.', $secret->name));

            if (null !== $manifest->getSecret($secret->declaration)) {
                $io->note(\sprintf('"%s" is still declared in the manifest, so the next sync will create it again if its source has a value.', $secret->declaration));
            }
        } catch (AuthenticationException $e) {
            $io->error(OutputStyle::literalLines($e->getMessage()));
            $io->hint('Deleting secrets needs the vendor:secrets:manage permission on this vendor.');

            return Command::FAILURE;
        } catch (ApiException $e) {
            return $this->renderApiError($io, $e);
        } catch (ManifestException|SyncException $e) {
            $io->error(OutputStyle::literalLines($e->getMessage()));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
