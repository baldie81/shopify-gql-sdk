<?php

declare(strict_types=1);

namespace Baldie81\ShopifyGraphQL\Tests\Auth;

use Baldie81\ShopifyGraphQL\Auth\OAuthClient;
use Baldie81\ShopifyGraphQL\Exception\AuthorizationRequiredException;
use Baldie81\ShopifyGraphQL\Exception\OAuthException;
use Baldie81\ShopifyGraphQL\Exception\TransportException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OAuthClientTest extends TestCase
{
    private const string SECRET = 'shpss_secret';

    /** @var list<array{request:\Psr\Http\Message\RequestInterface,options:array<string,mixed>}> */
    private array $history = [];

    /** @var list<int> */
    private array $slept = [];

    /**
     * @param list<mixed> $responses
     */
    private function oauth(array $responses = [], int $maxRetries = 2): OAuthClient
    {
        $this->history = [];
        $this->slept   = [];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new OAuthClient(
            shop: 'my-store',
            clientId: 'client-id',
            clientSecret: self::SECRET,
            maxRetries: $maxRetries,
            http: new Client(['handler' => $stack]),
            sleeper: function (int $microseconds): void { $this->slept[] = $microseconds; },
            clock: static fn (): int => 1_000_000,
        );
    }

    private static function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /**
     * @return array<string,string>
     */
    private function form(int $index = -1): array
    {
        $entry = $index < 0 ? $this->history[array_key_last($this->history)] : $this->history[$index];
        parse_str((string) $entry['request']->getBody(), $form);

        /** @var array<string,string> $form */
        return $form;
    }

    /**
     * A redirect the way Shopify signs it.
     *
     * @param array<string,string> $params
     *
     * @return array<string,string>
     */
    private static function signed(array $params, string $secret = self::SECRET): array
    {
        ksort($params);
        $message = implode('&', array_map(static fn (string $k, string $v): string => "{$k}={$v}", array_keys($params), $params));

        return $params + ['hmac' => hash_hmac('sha256', $message, $secret)];
    }

    /**
     * @return array<string,string>
     */
    private static function redirect(): array
    {
        return ['code' => 'the-code', 'shop' => 'my-store.myshopify.com', 'state' => 'the-state', 'timestamp' => '1700000000'];
    }

    public function testBuildsTheAuthorizationUrl(): void
    {
        $url = $this->oauth()->authorizationUrl('https://app.example/shopify/callback?x=1', ['read_products', 'write_orders'], 'the state');

        self::assertSame(
            'https://my-store.myshopify.com/admin/oauth/authorize?client_id=client-id&scope=read_products%2Cwrite_orders'
            . '&redirect_uri=https%3A%2F%2Fapp.example%2Fshopify%2Fcallback%3Fx%3D1&state=the%20state',
            $url,
        );
        self::assertStringContainsString('scope=read_products%2Cwrite_orders', $this->oauth()->authorizationUrl('https://a.example/', 'read_products,write_orders', 's'));
    }

    public function testAnEmptyStateIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->oauth()->authorizationUrl('https://app.example/cb', ['read_products'], '');
    }

    public function testStatesAreRandom(): void
    {
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', OAuthClient::newState());
        self::assertNotSame(OAuthClient::newState(), OAuthClient::newState());
    }

    public function testOnlyAShopifyHostGetsTheSecretUnlessAllowed(): void
    {
        self::assertSame('my-store.myshopify.com', $this->oauth()->host());
        self::assertSame('mock.local', (new OAuthClient('mock.local', 'id', 'secret', allowCustomHost: true))->host());

        $this->expectException(\InvalidArgumentException::class);
        new OAuthClient('evil.example', 'id', 'secret');
    }

    public function testEmptyCredentialsAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new OAuthClient('my-store', 'id', ' ');
    }

    public function testAcceptsARedirectSignedByShopify(): void
    {
        self::assertSame('the-code', $this->oauth()->verifyCallback(self::signed(self::redirect()), 'the-state'));
    }

    public function testAcceptsASignatureOverUrlEncodedValues(): void
    {
        // Shopify's own libraries sign the URL-encoded query; a value that needs encoding tells the two apart.
        $params = self::redirect() + ['host' => 'YWRtaW4uc2hvcGlmeS5jb20vc3RvcmUvbXk='];
        ksort($params);
        $query = $params + ['hmac' => hash_hmac('sha256', http_build_query($params), self::SECRET)];

        self::assertSame('the-code', $this->oauth()->verifyCallback($query, 'the-state'));
    }

    /**
     * @param array<string,mixed> $query
     */
    #[DataProvider('redirectsThatDoNotCheckOut')]
    public function testRefusesARedirectThatDoesNotCheckOut(array $query, string $state, string $why): void
    {
        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage($why);

        $this->oauth()->verifyCallback($query, $state);
    }

    /**
     * @return array<string,array{array<string,mixed>,string,string}>
     */
    public static function redirectsThatDoNotCheckOut(): array
    {
        $unsigned = self::redirect();
        $tampered = ['code' => 'another-code'] + self::signed(self::redirect());
        $noCode   = self::redirect();
        unset($noCode['code']);

        return [
            'no hmac'              => [$unsigned, 'the-state', 'hmac'],
            'empty hmac'           => [$unsigned + ['hmac' => ''], 'the-state', 'hmac'],
            'only an hmac'         => [['hmac' => hash_hmac('sha256', '', self::SECRET)], 'the-state', 'hmac'],
            'signed by another'    => [self::signed(self::redirect(), 'other-secret'), 'the-state', 'hmac'],
            'changed after signing' => [$tampered, 'the-state', 'hmac'],
            'another shop'         => [self::signed(['shop' => 'other.myshopify.com'] + self::redirect()), 'the-state', 'another shop'],
            'no shop'              => [self::signed(['code' => 'c', 'state' => 'the-state']), 'the-state', 'another shop'],
            'another state'        => [self::signed(self::redirect()), 'other-state', 'state'],
            'no state expected'    => [self::signed(['state' => ''] + self::redirect()), '', 'state'],
            'no code'              => [self::signed($noCode), 'the-state', 'no authorization code'],
            'a list as a value'    => [self::signed(self::redirect()) + ['ids' => ['1']], 'the-state', 'malformed'],
        ];
    }

    public function testExchangesTheCodeForExpiringTokens(): void
    {
        $oauth = $this->oauth([self::json(200, [
            'access_token'             => 'shpat_a',
            'scope'                    => 'read_products',
            'expires_in'               => 3600,
            'refresh_token'            => 'shprt_r',
            'refresh_token_expires_in' => 7776000,
        ])]);

        $tokens = $oauth->authorize(self::signed(self::redirect()), 'the-state');

        self::assertSame('shpat_a', $tokens->accessToken);
        self::assertSame(1_003_600, $tokens->expiresAt);
        self::assertSame('shprt_r', $tokens->refreshToken);
        self::assertSame(8_776_000, $tokens->refreshTokenExpiresAt);

        $request = $this->history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://my-store.myshopify.com/admin/oauth/access_token', (string) $request->getUri());
        self::assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
        self::assertSame('application/json', $request->getHeaderLine('Accept'));
        self::assertFalse($this->history[0]['options']['allow_redirects']);
        self::assertSame(
            ['client_id' => 'client-id', 'client_secret' => self::SECRET, 'code' => 'the-code', 'expiring' => '1'],
            $this->form(),
        );
    }

    public function testARedirectThatFailsItsChecksIsNotExchanged(): void
    {
        $oauth = $this->oauth([self::json(200, ['access_token' => 'shpat_a'])]);

        try {
            $oauth->authorize(self::redirect(), 'the-state');
            self::fail('The redirect was accepted.');
        } catch (OAuthException) {
            self::assertSame([], $this->history);
        }
    }

    public function testRenewsTheTokens(): void
    {
        $oauth = $this->oauth([self::json(200, [
            'access_token'             => 'shpat_b',
            'expires_in'               => 3600,
            'refresh_token'            => 'shprt_s',
            'refresh_token_expires_in' => 7776000,
            'scope'                    => 'read_products',
        ])]);

        $tokens = $oauth->refresh('shprt_r');

        self::assertSame('shpat_b', $tokens->accessToken);
        self::assertSame('shprt_s', $tokens->refreshToken);
        self::assertSame(
            ['client_id' => 'client-id', 'client_secret' => self::SECRET, 'grant_type' => 'refresh_token', 'refresh_token' => 'shprt_r'],
            $this->form(),
        );
    }

    public function testARefreshTokenThatEndedNeedsANewAuthorization(): void
    {
        $oauth = $this->oauth([self::json(401, ['error' => 'invalid_request', 'error_description' => 'This request requires an active refresh_token'])]);

        try {
            $oauth->refresh('shprt_r');
            self::fail('The refresh token was accepted.');
        } catch (AuthorizationRequiredException $e) {
            self::assertSame(401, $e->statusCode);
            self::assertSame('invalid_request', $e->error);
            self::assertSame('This request requires an active refresh_token', $e->errorDescription);
            self::assertStringContainsString('my-store.myshopify.com', $e->getMessage());
            self::assertStringNotContainsString('shprt_r', $e->getMessage());
            self::assertCount(1, $this->history);
        }
    }

    public function testAnInvalidGrantNeedsANewAuthorizationToo(): void
    {
        $this->expectException(AuthorizationRequiredException::class);
        $this->oauth([self::json(400, ['error' => 'invalid_grant'])])->refresh('shprt_r');
    }

    /**
     * @param array<string,string> $body
     */
    #[DataProvider('refusalsThatAreNotAboutTheRefreshToken')]
    public function testOtherRefusalsOfARenewalAreNotANeedToAuthorize(int $status, array $body): void
    {
        try {
            $this->oauth([self::json($status, $body)])->refresh('shprt_r');
            self::fail('The refusal was not reported.');
        } catch (OAuthException $e) {
            self::assertNotInstanceOf(AuthorizationRequiredException::class, $e);
            self::assertSame($status, $e->statusCode);
        }
    }

    /**
     * @return list<array{int,array<string,string>}>
     */
    public static function refusalsThatAreNotAboutTheRefreshToken(): array
    {
        return [[401, ['error' => 'invalid_client']], [400, ['error' => 'invalid_request']], [403, []]];
    }

    public function testARefusalSaysWhatShopifySaid(): void
    {
        try {
            $this->oauth([self::json(400, ['error' => 'invalid_request', 'error_description' => 'The code has expired'])])->exchangeCode('the-code');
            self::fail('The refusal was not reported.');
        } catch (OAuthException $e) {
            self::assertSame('Shopify refused the token request (HTTP 400): invalid_request: The code has expired', $e->getMessage());
            self::assertSame(400, $e->statusCode);
        }

        try {
            $this->oauth([new Response(404, [], '<html>Not found</html>')])->exchangeCode('the-code');
            self::fail('The refusal was not reported.');
        } catch (OAuthException $e) {
            self::assertSame('Shopify refused the token request (HTTP 404).', $e->getMessage());
            self::assertNull($e->error);
        }
    }

    public function testAnAnswerThatIsNotATokenIsAnError(): void
    {
        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('no access token');

        $this->oauth([new Response(200, [], 'OK')])->exchangeCode('the-code');
    }

    public function testTriesAgainAfterAConnectionFailureA429AndA5xx(): void
    {
        $oauth = $this->oauth([
            new ConnectException('Connection refused', new Request('POST', 'https://my-store.myshopify.com/admin/oauth/access_token')),
            self::json(429, []),
            self::json(200, ['access_token' => 'shpat_b', 'expires_in' => 3600, 'refresh_token' => 'shprt_s']),
        ]);

        self::assertSame('shpat_b', $oauth->refresh('shprt_r')->accessToken);
        self::assertCount(3, $this->history);
        self::assertSame([1_000_000, 2_000_000], $this->slept);
        self::assertSame('shprt_r', $this->form(2)['refresh_token']);

        $oauth = $this->oauth([self::json(503, []), self::json(200, ['access_token' => 'shpat_c'])]);
        self::assertSame('shpat_c', $oauth->refresh('shprt_r')->accessToken);
    }

    public function testGivesUpAfterTheRetries(): void
    {
        $failure = new ConnectException('Connection refused', new Request('POST', 'https://my-store.myshopify.com/admin/oauth/access_token'));

        try {
            $this->oauth([$failure, $failure], maxRetries: 1)->refresh('shprt_r');
            self::fail('The failure was not reported.');
        } catch (TransportException $e) {
            self::assertSame('Connection refused', $e->getMessage());
            self::assertCount(2, $this->history);
        }

        try {
            $this->oauth([self::json(503, ['error' => 'unavailable']), self::json(200, ['access_token' => 'a'])], maxRetries: 0)->refresh('shprt_r');
            self::fail('The failure was not reported.');
        } catch (OAuthException $e) {
            self::assertSame(503, $e->statusCode);
            self::assertSame([], $this->slept);
        }
    }

    public function testARefusalIsNotTriedAgain(): void
    {
        try {
            $this->oauth([self::json(400, ['error' => 'invalid_request']), self::json(200, ['access_token' => 'a'])])->exchangeCode('the-code');
            self::fail('The refusal was not reported.');
        } catch (OAuthException) {
            self::assertCount(1, $this->history);
        }
    }

    public function testMigratesANonExpiringToken(): void
    {
        $oauth = $this->oauth([self::json(200, ['access_token' => 'shpat_n', 'expires_in' => 3600, 'refresh_token' => 'shprt_n', 'refresh_token_expires_in' => 7776000])]);

        self::assertSame('shprt_n', $oauth->migrate('shpat_old')->refreshToken);
        self::assertSame([
            'client_id'            => 'client-id',
            'client_secret'        => self::SECRET,
            'grant_type'           => 'urn:ietf:params:oauth:grant-type:token-exchange',
            'subject_token'        => 'shpat_old',
            'subject_token_type'   => 'urn:shopify:params:oauth:token-type:offline-access-token',
            'requested_token_type' => 'urn:shopify:params:oauth:token-type:offline-access-token',
            'expiring'             => '1',
        ], $this->form());
    }

    public function testDumpingTheClientDoesNotShowTheSecret(): void
    {
        self::assertStringNotContainsString(self::SECRET, print_r($this->oauth(), true));
    }

    public function testTheDefaultClientDoesNotFollowRedirects(): void
    {
        $oauth = new OAuthClient('my-store', 'id', 'secret', timeout: 5.0, connectTimeout: 2.0, verifySsl: false);
        $http  = (new \ReflectionProperty($oauth, 'http'))->getValue($oauth);

        self::assertInstanceOf(Client::class, $http);
        self::assertFalse($http->getConfig('allow_redirects'));
        self::assertFalse($http->getConfig('verify'));
        self::assertSame(5.0, $http->getConfig('timeout'));
        self::assertSame(2.0, $http->getConfig('connect_timeout'));
    }
}
