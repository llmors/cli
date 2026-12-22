<?php

declare(strict_types=1);

namespace Llmor\Cli\Clients\Delivery;

use Llmor\Cli\Clients\ClientToken;
use Llmor\Cli\Process\CommandFailedException;
use Llmor\Cli\Process\CommandRunner;

/**
 * Upserts one line per key into a local config file, so a checkout can talk to llmor
 * with the new token the moment it exists:
 *
 *     line = "override :llmor.token.{key}: '{token}'"   →   app.ctn.env
 *     line = 'LLMOR_TOKEN_{KEY}={token}'                 →   .env
 *
 * The rendered text before `{token}` is the line's identity: a line starting with it is
 * replaced where it stands, otherwise the line is appended. Every other byte of the
 * file is left exactly as it was.
 *
 * The file must be ignored by git. A sink that could write a token into a tracked file
 * would recreate the leak this whole mechanism exists to end, one commit later.
 */
final class FileSink implements TokenSink
{
    public function __construct(
        private readonly string $label,
        private readonly string $path,
        private readonly string $line,
        private readonly CommandRunner $runner = new CommandRunner(30),
    ) {
    }

    public function label(): string
    {
        return $this->label;
    }

    /**
     * The whole line and the real path, symlinked directories resolved: this is what the
     * user approves, so nothing about the write may be left out.
     */
    public function describe(DeliveryContext $context): string
    {
        $path = $this->checkedPath($context);
        [$prefix, $suffix] = $this->parts($context);

        return \sprintf('write `%s<token>%s` into %s', $prefix, $suffix, $path);
    }

    public function deliver(DeliveryContext $context, ClientToken $token): void
    {
        $path = $this->checkedPath($context);

        [$prefix, $suffix] = $this->parts($context);
        $line = $prefix.$token->reveal().$suffix;

        $exists = \is_file($path);
        $content = $exists ? @\file_get_contents($path) : '';
        if (false === $content) {
            throw new DeliveryException(\sprintf('Cannot read %s.', $path));
        }

        $mode = $exists ? (@\fileperms($path) ?: 0o600) & 0o777 : 0o600;
        self::replaceFile($path, self::upsert($content, $prefix, $line), $mode);
    }

    /**
     * Write atomically through a temp file that is private from its first byte, has an
     * unpredictable name, and is never an existing file or symlink (mode `x`).
     *
     * @throws DeliveryException
     */
    private static function replaceFile(string $path, string $content, int $mode): void
    {
        $temp = \sprintf('%s.%s.llmor-tmp', $path, \bin2hex(\random_bytes(8)));

        $umask = \umask(0o077);
        $handle = @\fopen($temp, 'x');
        \umask($umask);
        if (false === $handle) {
            throw new DeliveryException(\sprintf('Cannot write %s.', $temp));
        }

        $done = false;
        try {
            $written = @\fwrite($handle, $content);
            $closed = \fclose($handle);
            $done = \strlen($content) === $written && $closed && @\chmod($temp, $mode) && @\rename($temp, $path);
        } finally {
            if (!$done) {
                @\unlink($temp);
            }
        }

        if (!$done) {
            throw new DeliveryException(\sprintf('Cannot write %s.', $path));
        }
    }

    /**
     * Replace the line that starts with `$prefix`, or append `$line`.
     */
    public static function upsert(string $content, string $prefix, string $line): string
    {
        $lines = '' === $content ? [] : \explode("\n", $content);
        $trailingNewline = '' === $content || \str_ends_with($content, "\n");
        if ($trailingNewline && [] !== $lines) {
            \array_pop($lines);
        }

        $replaced = false;
        foreach ($lines as $index => $existing) {
            // Leading whitespace is the file's business, not part of the identity.
            if (\str_starts_with(\ltrim(\rtrim($existing, "\r")), \ltrim($prefix))) {
                $lines[$index] = $line;
                $replaced = true;
            }
        }

        if (!$replaced) {
            $lines[] = $line;
        }

        return \implode("\n", $lines)."\n";
    }

    /**
     * @return array{0: string, 1: string} the rendered text before and after `{token}`
     */
    private function parts(DeliveryContext $context): array
    {
        [$before, $after] = \explode('{token}', $this->line, 2) + [1 => ''];

        return [$context->expand($before), $context->expand($after)];
    }

    /**
     * The path with its directory resolved, refused when a token must not go there.
     *
     * @throws DeliveryException
     */
    private function checkedPath(DeliveryContext $context): string
    {
        $path = $context->expand($this->path);

        $dir = \realpath(\dirname($path));
        if (false === $dir || !\is_dir($dir)) {
            throw new DeliveryException(\sprintf('Cannot write %s: the directory does not exist.', $path));
        }

        $path = \rtrim($dir, '/').'/'.\basename($path);
        if (\is_link($path)) {
            throw new DeliveryException(\sprintf('Refusing to write a token into %s: it is a symbolic link. Name the real file in [deliver].', $path));
        }
        $this->assertIgnored($path);

        return $path;
    }

    /**
     * Refuse a path git would track. Outside a repository there is nothing to protect.
     *
     * @throws DeliveryException
     */
    private function assertIgnored(string $path): void
    {
        $dir = \dirname($path);

        try {
            $this->runner->run('git rev-parse --is-inside-work-tree', $dir);
        } catch (CommandFailedException) {
            return;
        }

        try {
            $this->runner->run('git check-ignore -q -- '.\escapeshellarg(\basename($path)), $dir);
        } catch (CommandFailedException) {
            throw new DeliveryException(\sprintf('Refusing to write a token into %s: git does not ignore it, so the token would end up in a commit. Add it to .gitignore first.', $path));
        }
    }
}
