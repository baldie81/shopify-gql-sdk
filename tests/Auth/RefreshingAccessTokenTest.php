<?php

declare(strict_types=1);

namespace Baldie81\ShopifyGraphQL\Tests\Auth;

use Baldie81\ShopifyGraphQL\Auth\InMemoryTokenStore;
use Baldie81\ShopifyGraphQL\Auth\OAuthClient;
use Baldie81\ShopifyGraphQL\Auth\RefreshingAccessToken;
use Baldie81\ShopifyGraphQL\Auth\TokenSet;
use Baldie81\ShopifyGraphQL\Auth\TokenStore;
use Baldie81\ShopifyGraphQL\Configuration;
use Baldie81\ShopifyGraphQL\Exception\AuthorizationRequiredException;
use Baldie81\ShopifyGraphQL\ShopifyClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RefreshingAccessTokenTest extends TestCase
{
    private const string HOST = 'my-store.myshopify.com';

    /** @var list<array{request:\Psr\Http\Message\RequestInterface}> */
    private array $history = [];

    private int $now = 1_000_000;

    /**
     * @param list<mixed> $responses
     */
    private function oauth(array $responses = []): OAuthClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new OAuthClient('my-store', 'client-id', 'secret', maxRetries: 0, http: new Client(['handler' => $stack]), clock: fn (): int => $this->now);
    }

    private function provider(OAuthClient $oauth, TokenStore $store): RefreshingAccessToken
    {
        return new RefreshingAccessToken($oauth, $store, clock: fn (): int => $this->now);
    }

    private static function renewed(string $access = 'shpat_new', string $refresh = 'shprt_new'): Response
    {
        return new Response(200, [], (string) json_encode([
            'access_token' => $access, 'expires_in' => 3600, 'refresh_token' => $refresh, 'refresh_token_expires_in' => 7776000,
        ]));
    }

    private function storeWith(TokenSet $tokens): InMemoryTokenStore
    {
        $store = new InMemoryTokenStore();
        $store->save(self::HOST, $tokens);

        return $store;
    }

    public function testGivesTheStoredTokenWhileItIsGood(): void
    {
        $store    = $this->storeWith(new TokenSet('shpat_a', $this->now + 61, 'shprt_r', $this->now + 9000));
        $provider = $this->provider($this->oauth(), $store);

        self::assertSame('shpat_a', $provider->accessToken());
        self::assertSame('shpat_a', $provider->accessToken());
        self::assertSame([], $this->history);
    }

    public function testRenewsWhenTheTokenIsAboutToExpireAndStoresTheNewPair(): void
    {
        $store    = $this->storeWith(new TokenSet('shpat_a', $this->now + 60, 'shprt_r', $this->now + 9000));
        $provider = $this->provider($this->oauth([self::renewed()]), $store);

        self::assertSame('shpat_new', $provider->accessToken());
        self::assertSame('shpat_new', $provider->accessToken());
        self::assertCount(1, $this->history);

        parse_str((string) $this->history[0]['request']->getBody(), $form);
        self::assertSame('shprt_r', $form['refresh_token']);
        self::assertEquals(
            new TokenSet('shpat_new', $this->now + 3600, 'shprt_new', $this->now + 7776000),
            $store->load(self::HOST),
        );
    }

    public function testALongRunningProcessRenewsAgainWhenTimePasses(): void
    {
        $store    = $this->storeWith(new TokenSet('shpat_a', $this->now + 3600, 'shprt_r', $this->now + 9000));
        $provider = $this->provider($this->oauth([self::renewed('shpat_b', 'shprt_b'), self::renewed('shpat_c', 'shprt_c')]), $store);

        self::assertSame('shpat_a', $provider->accessToken());
        $this->now += 3550;
        self::assertSame('shpat_b', $provider->accessToken());
        $this->now += 3550;
        self::assertSame('shpat_c', $provider->accessToken());

        parse_str((string) $this->history[1]['request']->getBody(), $form);
        self::assertSame('shprt_b', $form['refresh_token']);
    }

    public function testUsesWhatAnotherProcessRenewedMeanwhile(): void
    {
        $store    = $this->storeWith(new TokenSet('shpat_a', $this->now + 3600, 'shprt_r', $this->now + 9000));
        $provider = $this->provider($this->oauth(), $store);
        self::assertSame('shpat_a', $provider->accessToken());

        // The token this process holds runs out, but another process has renewed and stored a new pair.
        $this->now += 3600;
        $store->save(self::HOST, new TokenSet('shpat_theirs', $this->now + 3600, 'shprt_theirs', $this->now + 9000));

        self::assertSame('shpat_theirs', $provider->accessToken());
        self::assertSame([], $this->history);
    }

    public function testRenewsInsideTheStoresLock(): void
    {
        $store = new class () implements TokenStore {
            public bool $locked = false;

            /** @var list<string> */
            public array $calls = [];

            public ?TokenSet $tokens = null;

            public function load(string $host): ?TokenSet
            {
                $this->calls[] = ($this->locked ? 'locked ' : '') . 'load';

                return $this->tokens;
            }

            public function save(string $host, TokenSet $tokens): void
            {
                $this->calls[] = ($this->locked ? 'locked ' : '') . 'save';
                $this->tokens  = $tokens;
            }

            public function synchronized(string $host, callable $work): mixed
            {
                $this->locked = true;

                try {
                    return $work();
                } finally {
                    $this->locked = false;
                }
            }
        };
        $store->tokens = new TokenSet('shpat_a', $this->now, 'shprt_r');

        self::assertSame('shpat_new', $this->provider($this->oauth([self::renewed()]), $store)->accessToken());
        self::assertSame(['load', 'locked load', 'locked save'], $store->calls);
    }

    public function testATokenThatDoesNotExpireIsNeverRenewed(): void
    {
        $this->now = PHP_INT_MAX - 100;
        $provider  = $this->provider($this->oauth(), $this->storeWith(new TokenSet('shpat_forever')));

        self::assertSame('shpat_forever', $provider->accessToken());
        self::assertSame([], $this->history);
    }

    public function testWithoutStoredTokensTheAppHasToBeAuthorized(): void
    {
        $this->expectException(AuthorizationRequiredException::class);
        $this->expectExceptionMessage('No tokens are stored for my-store.myshopify.com');

        $this->provider($this->oauth(), new InMemoryTokenStore())->accessToken();
    }

    #[DataProvider('tokensThatCannotBeRenewed')]
    public function testAnExpiredTokenThatCannotBeRenewedNeedsANewAuthorization(?string $refreshToken, ?int $refreshExpiresIn): void
    {
        $tokens   = new TokenSet('shpat_a', $this->now - 1, $refreshToken, $refreshExpiresIn === null ? null : $this->now + $refreshExpiresIn);
        $provider = $this->provider($this->oauth([self::renewed()]), $this->storeWith($tokens));

        try {
            $provider->accessToken();
            self::fail('An expired token was given.');
        } catch (AuthorizationRequiredException $e) {
            self::assertStringContainsString('cannot be renewed', $e->getMessage());
            self::assertSame([], $this->history);
        }
    }

    /**
     * @return array<string,array{?string,?int}>
     */
    public static function tokensThatCannotBeRenewed(): array
    {
        return ['no refresh token' => [null, null], 'the refresh token expired' => ['shprt_r', 0]];
    }

    public function testWhenShopifyRefusesTheRefreshTokenNothingIsStored(): void
    {
        $before   = new TokenSet('shpat_a', $this->now, 'shprt_r', $this->now + 9000);
        $store    = $this->storeWith($before);
        $provider = $this->provider($this->oauth([new Response(401, [], '{"error":"invalid_request"}')]), $store);

        try {
            $provider->accessToken();
            self::fail('An expired token was given.');
        } catch (AuthorizationRequiredException) {
            self::assertSame($before, $store->load(self::HOST));
        }
    }

    public function testTheClientAsksForTheTokenBeforeEveryRequest(): void
    {
        $store = $this->storeWith(new TokenSet('shpat_a', $this->now + 3600, 'shprt_r', $this->now + 9000));
        $api   = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"data":{"shop":{"name":"A"}}}'),
            new Response(200, [], '{"data":{"shop":{"name":"A"}}}'),
        ]));
        $stack->push(Middleware::history($api));

        $provider = $this->provider($this->oauth([self::renewed()]), $store);
        $shopify  = ShopifyClient::create(new Configuration('my-store'), $provider);

        // Send the API requests to the mock instead of the network, keeping the client's own token middleware.
        $guzzle  = (new \ReflectionProperty($shopify->graphql(), 'client'))->getValue($shopify->graphql());
        self::assertInstanceOf(Client::class, $guzzle);
        $handler = $guzzle->getConfig('handler');
        self::assertInstanceOf(HandlerStack::class, $handler);
        $handler->setHandler($stack);

        $shopify->graphql()->execute('query { shop { name } }');
        $this->now += 3600;
        $shopify->graphql()->execute('query { shop { name } }');

        self::assertSame('shpat_a', $api[0]['request']->getHeaderLine('X-Shopify-Access-Token'));
        self::assertSame('shpat_new', $api[1]['request']->getHeaderLine('X-Shopify-Access-Token'));
        self::assertSame('application/json', $api[1]['request']->getHeaderLine('Content-Type'));
        self::assertFalse($guzzle->getConfig('allow_redirects'));
        self::assertStringNotContainsString('shpat_a', print_r($shopify, true));
    }

    public function testAClientThatIsNotAuthorizedSaysSoInsteadOfSendingARequest(): void
    {
        $shopify = ShopifyClient::create(new Configuration('my-store'), $this->provider($this->oauth(), new InMemoryTokenStore()));

        $this->expectException(AuthorizationRequiredException::class);
        $shopify->graphql()->execute('query { shop { name } }');
    }
}
