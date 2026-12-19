<?php

declare(strict_types=1);

namespace Llmor\Cli\Tests\Unit\Clients;

use Llmor\Cli\Clients\ClientException;
use Llmor\Cli\Clients\ClientToken;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ClientToken::class)]
final class ClientTokenTest extends TestCase
{
    private const VALUE = 'abcdefghijklmnopqrstuvwxyz01wxyz';

    public function testTheValueIsOnlyReachableThroughReveal(): void
    {
        $token = ClientToken::fromServer(self::VALUE);

        self::assertSame(self::VALUE, $token->reveal());
        self::assertSame('…wxyz', (string) $token);
        self::assertStringNotContainsString(self::VALUE, \print_r($token, true));
        self::assertStringNotContainsString(self::VALUE, \serialize($token));

        \ob_start();
        \var_dump($token);
        self::assertStringNotContainsString(self::VALUE, (string) \ob_get_clean());
    }

    public function testSomethingThatIsNotATokenIsRefused(): void
    {
        // A quote or newline in a "token" would let it rewrite the config line around it.
        foreach ([null, '', 'short', "abcdefghijklmnop'\n", \str_repeat('a', 300)] as $value) {
            try {
                ClientToken::fromServer($value);
                self::fail(\sprintf('Accepted %s', \var_export($value, true)));
            } catch (ClientException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
