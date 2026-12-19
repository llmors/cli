<?php

declare(strict_types=1);

namespace Llmor\Cli\Manifest;

/**
 * One app a client declaration needs a token for.
 *
 * The key is the *consumer's* name for the token — pjas calls the designer app
 * `designer_autogen_variables` while this manifest calls it `pjas_designer_autogen` —
 * so neither side has to rename anything, and it is what a delivery's `{key}`
 * placeholder expands to.
 */
final class ClientTarget
{
    /**
     * @param string $key   the consumer's name for this token
     * @param string $app   an app declaration name, or a numeric id as a string
     * @param ?int   $appId set when the app was written as a numeric id
     */
    public function __construct(
        public readonly string $key,
        public readonly string $app,
        public readonly ?int $appId = null,
    ) {
    }
}
