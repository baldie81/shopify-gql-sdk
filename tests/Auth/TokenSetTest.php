<?php

declare(strict_types=1);

namespace Baldie81\ShopifyGraphQL\Tests\Auth;

use Baldie81\ShopifyGraphQL\Auth\TokenSet;
use Baldie81\ShopifyGraphQL\Exception\OAuthException;
use PHPUnit\Framework\TestCase;

final class TokenSetTest extends TestCase
{
    public function testReadsAnExpiringTokenAnswer(): void
    {
        $tokens = TokenSet::fromResponse([
            'access_token'             => 'shpat_a',
            'scope'                    => 'read_products, write_orders',
            'expires_in'               => 3600,
            'refresh_token'            => 'shprt_r',
            'refresh_token_expires_in' => 7776000,
        ], 1_000_000);

        self::assertSame('shpat_a', $tokens->accessToken);
        self::assertSame(1_003_600, $tokens->expiresAt);
        self::assertSame('shprt_r', $tokens->refreshToken);
        self::assertSame(8_776_000, $tokens->refreshTokenExpiresAt);
        self::assertSame(['read_products', 'write_orders'], $tokens->scopes());
        self::assertTrue($tokens->expires());
    }

    public function testANonExpiringAnswerHasNoDeadlines(): void
    {
        $tokens = TokenSet::fromResponse(['access_token' => 'shpat_a', 'scope' => 'read_products'], 1_000_000);

        self::assertNull($tokens->expiresAt);
        self::assertNull($tokens->refreshToken);
        self::assertFalse($tokens->expires());
        self::assertFalse($tokens->expiresWithin(60, PHP_INT_MAX));
        self::assertFalse($tokens->canRefresh(0));
    }

    public function testAnAnswerWithoutAnAccessTokenIsRefused(): void
    {
        $this->expectException(OAuthException::class);
        TokenSet::fromResponse(['scope' => 'read_products'], 0);
    }

    public function testExpiresWithinCountsTheLeeway(): void
    {
        $tokens = new TokenSet('a', expiresAt: 1000);

        self::assertFalse($tokens->expiresWithin(60, 939));
        self::assertTrue($tokens->expiresWithin(60, 940));
        self::assertTrue($tokens->expiresWithin(0, 1000));
        self::assertFalse($tokens->expiresWithin(0, 999));
    }

    public function testCanRefreshUntilTheRefreshTokenExpires(): void
    {
        $tokens = new TokenSet('a', 1000, 'r', 5000);

        self::assertTrue($tokens->canRefresh(4999));
        self::assertFalse($tokens->canRefresh(5000));
        self::assertTrue((new TokenSet('a', 1000, 'r'))->canRefresh(PHP_INT_MAX));
    }

    public function testSurvivesStorage(): void
    {
        $tokens = new TokenSet('a', 1000, 'r', 5000, 'read_products');

        self::assertEquals($tokens, TokenSet::fromArray(json_decode((string) json_encode($tokens->toArray()), true)));
    }

    public function testStoredDataWithoutAnAccessTokenIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TokenSet::fromArray(['refreshToken' => 'r']);
    }

    public function testTheTokensDoNotShowWhenDumpedOrEncoded(): void
    {
        $tokens = new TokenSet('shpat_secret', 1000, 'shprt_secret', 5000);

        foreach ([print_r($tokens, true), (string) json_encode($tokens)] as $text) {
            self::assertStringNotContainsString('shpat_secret', $text);
            self::assertStringNotContainsString('shprt_secret', $text);
        }

        $this->expectException(\LogicException::class);
        serialize($tokens);
    }
}
