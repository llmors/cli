<?php

declare(strict_types=1);

namespace Llmor\Cli\Process;

use RuntimeException;

final class CommandFailedException extends RuntimeException
{
    public function __construct(string $message, public readonly ?CommandResult $result = null)
    {
        parent::__construct($message);
    }
}
