<?php

declare(strict_types=1);

namespace Llmor\Cli\Process;

/**
 * Runs one shell command for the manifest's `[exec]` hooks — a delivery that hands a
 * token to another tool, or a secret source that mints one.
 *
 * Two rules, because the data passing through here is a credential:
 *
 * - **Input goes to standard input, never to the command line.** Any user can read
 *   another process's argv from `ps`; nobody can read its stdin.
 * - **It never blocks forever.** A command waiting on a prompt nobody will answer would
 *   hang the CLI, so there is a timeout and stdin is always closed after writing.
 *
 * Kept on `proc_open` rather than symfony/process so the static binary stays small.
 */
class CommandRunner
{
    public const DEFAULT_TIMEOUT = 120;

    public function __construct(private readonly int $timeout = self::DEFAULT_TIMEOUT)
    {
    }

    /**
     * @throws CommandFailedException when the command cannot start, times out or exits non-zero
     */
    public function run(string $command, string $cwd, string $input = ''): CommandResult
    {
        if (!\is_dir($cwd)) {
            throw new CommandFailedException(\sprintf('Cannot run `%s`: working directory %s does not exist.', $command, $cwd));
        }

        $pipes = [];
        $process = @\proc_open(['/bin/sh', '-c', $command], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, $cwd);

        if (!\is_resource($process)) {
            throw new CommandFailedException(\sprintf('Cannot run `%s`.', $command));
        }

        // Small enough to fit a pipe buffer in one go: a token, not a payload.
        if ('' !== $input) {
            @\fwrite($pipes[0], $input);
        }
        \fclose($pipes[0]);

        \stream_set_blocking($pipes[1], false);
        \stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = \microtime(true) + $this->timeout;

        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = null;
            $except = null;
            if (false === @\stream_select($read, $write, $except, 0, 200_000)) {
                break;
            }

            foreach ($read as $pipe) {
                $chunk = (string) \fread($pipe, 65536);
                if ($pipe === $pipes[1]) {
                    $stdout .= $chunk;
                } else {
                    $stderr .= $chunk;
                }
            }

            if (\feof($pipes[1]) && \feof($pipes[2])) {
                break;
            }

            if (\microtime(true) > $deadline) {
                \proc_terminate($process);
                \fclose($pipes[1]);
                \fclose($pipes[2]);
                \proc_close($process);

                throw new CommandFailedException(\sprintf('`%s` did not finish within %d seconds and was stopped.', $command, $this->timeout));
            }
        }

        \fclose($pipes[1]);
        \fclose($pipes[2]);
        $exitCode = \proc_close($process);

        $result = new CommandResult($exitCode, $stdout, $stderr);
        if (0 !== $exitCode) {
            throw new CommandFailedException(\sprintf('`%s` exited with code %d%s', $command, $exitCode, '' !== \trim($stderr) ? ': '.self::firstLine($stderr) : '.'), $result);
        }

        return $result;
    }

    private static function firstLine(string $text): string
    {
        $line = \trim(\strtok(\trim($text), "\n") ?: '');

        return \mb_strlen($line) > 300 ? \mb_substr($line, 0, 300).'…' : $line;
    }
}
