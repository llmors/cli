<?php

declare(strict_types=1);

namespace Llmor\Cli\Command\Secrets;

use Llmor\Cli\Client\LlmorClient;
use Llmor\Cli\Command\AbstractManifestCommand;
use Llmor\Cli\Config\Configuration;
use Llmor\Cli\Console\OutputStyle;
use Llmor\Cli\Manifest\Manifest;
use Llmor\Cli\Manifest\ManifestException;
use Llmor\Cli\Manifest\SecretDefinition;
use Llmor\Cli\Secrets\SecretApi;
use Llmor\Cli\Secrets\SecretValueException;
use Llmor\Cli\Secrets\SecretValueResolver;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;

/**
 * Shared wiring for `secrets:*`: naming a secret by declaration *or* by its remote
 * name, and reading a value without it ever touching the command line.
 */
abstract class AbstractSecretsCommand extends AbstractManifestCommand
{
    public function __construct(
        LlmorClient $client,
        ?string $vendorKey,
        string $workingDir,
        protected readonly ?Configuration $config = null,
    ) {
        parent::__construct($client, $vendorKey, $workingDir);
    }

    protected function api(): SecretApi
    {
        return new SecretApi($this->client, $this->resolveVendorId());
    }

    /**
     * A declaration from the manifest, or — for a secret no manifest declares — a bare
     * definition made from a remote name like `BN_MANAGER_TOKEN`.
     *
     * @throws ManifestException
     */
    protected function secretFor(Manifest $manifest, string $nameOrDeclaration): SecretDefinition
    {
        $declared = $manifest->getSecret($nameOrDeclaration);
        if (null !== $declared) {
            return $declared;
        }

        foreach ($manifest->secrets as $secret) {
            if ($secret->name === $nameOrDeclaration) {
                return $secret;
            }
        }

        if (1 === \preg_match(SecretDefinition::NAME_PATTERN, $nameOrDeclaration)) {
            return new SecretDefinition($nameOrDeclaration, $nameOrDeclaration);
        }

        throw new ManifestException(\sprintf('"%s" is neither a `: Secret` declaration in the manifest nor a secret name (upper case letters, digits and underscores).', $nameOrDeclaration));
    }

    /**
     * Read a value from standard input when it is piped (or `--stdin` is given), else
     * ask for it hidden. Never from an argument: argv shows up in `ps` and in shell
     * history.
     *
     * @throws SecretValueException
     */
    protected function readValue(InputInterface $input, OutputStyle $io, SecretDefinition $secret, bool $stdin): string
    {
        if ($stdin || !$input->isInteractive()) {
            $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;
            $stream ??= \STDIN;
            $value = \stream_get_contents($stream);

            return SecretValueResolver::validate($secret, false === $value ? '' : $value);
        }

        $value = $io->askHidden(\sprintf('Value for %s%s', $secret->name, '' !== $secret->description ? ' — '.OutputStyle::literal($secret->description) : ''));

        return SecretValueResolver::validate($secret, \is_string($value) ? $value : '');
    }

    /** Resolve a value from the declaration's `[source]`, with a hidden prompt available. */
    protected function resolver(InputInterface $input, OutputStyle $io): SecretValueResolver
    {
        $prompt = $input->isInteractive()
            ? static function (SecretDefinition $secret) use ($io): ?string {
                $value = $io->askHidden(\sprintf('Value for %s', $secret->name));

                return \is_string($value) && '' !== $value ? $value : null;
            }
        : null;

        return new SecretValueResolver($this->config, $prompt);
    }
}
