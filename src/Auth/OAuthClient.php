<?php

declare(strict_types=1);

namespace Baldie81\ShopifyGraphQL\Auth;

use Baldie81\ShopifyGraphQL\Exception\AuthorizationRequiredException;
use Baldie81\ShopifyGraphQL\Exception\OAuthException;
use Baldie81\ShopifyGraphQL\Exception\TransportException;
use Baldie81\ShopifyGraphQL\Support\ShopHost;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;

/**
 * Shopify's OAuth for one shop and one app: the authorization code grant
 * with expiring offline tokens, and their renewal.
 *
 *   $oauth = new OAuthClient(shop: 'my-store', clientId: '...', clientSecret: '...');
 *
 *   // 1. Send whoever installs the app to Shopify. Keep $state for step 2.
 *   $state = OAuthClient::newState();
 *   $url   = $oauth->authorizationUrl('https://app.example/shopify/callback', ['read_products'], $state);
 *
 *   // 2. Shopify redirects back to that address. Check the redirect and get the tokens.
 *   $tokens = $oauth->authorize($_GET, $state);
 *   $store->save($oauth->host(), $tokens);
 *
 *   // 3. From then on, RefreshingAccessToken renews them by itself.
 *
 * The access token lasts an hour and the refresh token 90 days; every renewal
 * replaces both. Apps created since December 1, 2026 can get no other kind.
 *
 * The client secret and the tokens are only ever sent to the shop's own host.
 */
final class OAuthClient
{
    private const string TOKEN_PATH = '/admin/oauth/access_token';

    private const string OFFLINE_TOKEN_TYPE = 'urn:shopify:params:oauth:token-type:offline-access-token';

    private readonly string $host;

    private readonly ClientInterface $http;

    /** @var callable(int):void */
    private $sleeper;

    /** @var callable():int */
    private $clock;

    /**
     * @param string               $clientId        the app's client ID (Dev Dashboard > the app > Settings)
     * @param string               $clientSecret    the app's client secret, from the same place
     * @param int                  $maxRetries      how many times a request is sent again after a
     *                                              connection failure, a 429 or a 5xx
     * @param bool                 $allowCustomHost accept a `$shop` host outside `myshopify.com`
     *                                              (a proxy, a mock server). The client secret is
     *                                              sent there, so never turn it on for a value you
     *                                              don't control.
     * @param ClientInterface|null $http            a client of your own (custom middleware/handlers);
     *                                              give it `'allow_redirects' => false`
     * @param (callable(int):void)|null $sleeper    waits that many microseconds (for tests)
     * @param (callable():int)|null     $clock      the current Unix time (for tests)
     *
     * @throws \InvalidArgumentException if `$shop` isn't a shop handle or a `*.myshopify.com`
     *                                   hostname, or a credential is empty
     */
    public function __construct(
        string $shop,
        private readonly string $clientId,
        #[\SensitiveParameter]
        private readonly string $clientSecret,
        float $timeout = 30.0,
        float $connectTimeout = 10.0,
        bool $verifySsl = true,
        private readonly int $maxRetries = 2,
        bool $allowCustomHost = false,
        ?ClientInterface $http = null,
        ?callable $sleeper = null,
        ?callable $clock = null,
    ) {
        if (trim($clientId) === '' || trim($clientSecret) === '') {
            throw new \InvalidArgumentException('The client ID and the client secret must not be empty.');
        }

        $this->host = ShopHost::resolve($shop, $allowCustomHost);
        $this->http = $http ?? new GuzzleClient([
            'timeout'         => $timeout,
            'connect_timeout' => $connectTimeout,
            'verify'          => $verifySsl,
            // The endpoint never redirects. Following one would re-send the
            // client secret to wherever it points.
            'allow_redirects' => false,
        ]);
        $this->sleeper = $sleeper ?? static fn (int $microseconds) => usleep($microseconds);
        $this->clock   = $clock ?? time(...);
    }

    /**
     * The shop's hostname, e.g. `my-store.myshopify.com`: the key its tokens
     * are stored under.
     */
    public function host(): string
    {
        return $this->host;
    }

    /**
     * A new random value for the `state` of one authorization. Keep it where
     * only the browser that started the authorization gets it back (its
     * session), and pass it to {@see authorize()} when the redirect arrives.
     */
    public static function newState(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * The address to send whoever installs the app to. Shopify asks them to
     * approve the scopes (or not at all, when they already did) and redirects
     * to `$redirectUri` with a code.
     *
     * @param string              $redirectUri one of the redirect URLs set for the app, exactly
     * @param list<string>|string $scopes      access scopes, as a list or comma-separated
     * @param string              $state       from {@see newState()}
     */
    public function authorizationUrl(string $redirectUri, array|string $scopes, string $state): string
    {
        if ($state === '') {
            throw new \InvalidArgumentException('The state must not be empty.');
        }

        $query = http_build_query([
            'client_id'    => $this->clientId,
            'scope'        => is_array($scopes) ? implode(',', $scopes) : $scopes,
            'redirect_uri' => $redirectUri,
            'state'        => $state,
        ], '', '&', PHP_QUERY_RFC3986);

        return "https://{$this->host}/admin/oauth/authorize?{$query}";
    }

    /**
     * Checks the redirect back from Shopify and exchanges its code for tokens:
     * {@see verifyCallback()} followed by {@see exchangeCode()}.
     *
     * @param array<array-key,mixed> $query         the query parameters of the redirect (`$_GET`)
     * @param string                 $expectedState the state the authorization was started with
     *
     * @throws OAuthException|TransportException
     */
    public function authorize(array $query, string $expectedState): TokenSet
    {
        return $this->exchangeCode($this->verifyCallback($query, $expectedState));
    }

    /**
     * Checks that a redirect really comes from Shopify, for this shop and for
     * the authorization that was started, and returns its code.
     *
     * Checked, in this order: the `hmac` signature (HMAC-SHA256 of the other
     * parameters with the client secret), the `shop`, and the `state`.
     *
     * @param array<array-key,mixed> $query         the query parameters of the redirect (`$_GET`)
     * @param string                 $expectedState the state the authorization was started with
     *
     * @throws OAuthException when a check fails; nothing should be done with the redirect then
     */
    public function verifyCallback(array $query, string $expectedState): string
    {
        $params = [];
        foreach ($query as $name => $value) {
            if (!is_scalar($value)) {
                throw new OAuthException('The redirect from Shopify is malformed.');
            }
            $params[(string) $name] = (string) $value;
        }

        if (!$this->signatureIsValid($params)) {
            throw new OAuthException('The redirect is not signed by Shopify (the hmac does not match).');
        }

        if (strtolower($params['shop'] ?? '') !== $this->host) {
            throw new OAuthException('The redirect is for another shop.');
        }

        if ($expectedState === '' || !hash_equals($expectedState, $params['state'] ?? '')) {
            throw new OAuthException('The redirect does not belong to the authorization that was started (the state does not match).');
        }

        if (($params['code'] ?? '') === '') {
            throw new OAuthException('The redirect holds no authorization code.');
        }

        return $params['code'];
    }

    /**
     * Exchanges an authorization code for an expiring offline access token and
     * its refresh token. A code works once.
     *
     * @throws OAuthException|TransportException
     */
    public function exchangeCode(#[\SensitiveParameter] string $code): TokenSet
    {
        return $this->requestTokens([
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'code'          => $code,
            'expiring'      => '1',
        ]);
    }

    /**
     * Renews the tokens. Shopify answers with a new access token and a new
     * refresh token; store both, and use the new refresh token next time. The
     * one given here stays usable until the new one is used, so a renewal
     * whose answer got lost can be made again.
     *
     * Renew one shop in one process at a time (see {@see TokenStore::synchronized()}).
     *
     * @throws AuthorizationRequiredException when the refresh token is no longer accepted:
     *                                        the app has to be authorized again
     * @throws OAuthException|TransportException
     */
    public function refresh(#[\SensitiveParameter] string $refreshToken): TokenSet
    {
        try {
            return $this->requestTokens([
                'client_id'     => $this->clientId,
                'client_secret' => $this->clientSecret,
                'grant_type'    => 'refresh_token',
                'refresh_token' => $refreshToken,
            ]);
        } catch (OAuthException $e) {
            // One answer covers every way a refresh token ends: expired, replaced, revoked, uninstalled.
            if ($e->error === 'invalid_grant' || ($e->statusCode === 401 && $e->error !== 'invalid_client')) {
                throw new AuthorizationRequiredException(
                    "Shopify no longer accepts the refresh token for {$this->host}: the app has to be authorized again.",
                    $e->statusCode,
                    $e->error,
                    $e->errorDescription,
                    $e,
                );
            }

            throw $e;
        }
    }

    /**
     * Exchanges a non-expiring offline access token of this app (what apps got
     * before expiring tokens) for an expiring one with a refresh token, without
     * anyone having to authorize again.
     *
     * **The token given stops working for the Admin API for good.** Store the
     * result before anything else. Within 7 days, the same call with the same
     * token returns the same pair again.
     *
     * @throws OAuthException|TransportException
     */
    public function migrate(#[\SensitiveParameter] string $nonExpiringToken): TokenSet
    {
        return $this->requestTokens([
            'client_id'            => $this->clientId,
            'client_secret'        => $this->clientSecret,
            'grant_type'           => 'urn:ietf:params:oauth:grant-type:token-exchange',
            'subject_token'        => $nonExpiringToken,
            'subject_token_type'   => self::OFFLINE_TOKEN_TYPE,
            'requested_token_type' => self::OFFLINE_TOKEN_TYPE,
            'expiring'             => '1',
        ]);
    }

    /**
     * Keeps the client secret out of `var_dump()` / `print_r()` output.
     *
     * @return array<string,mixed>
     */
    public function __debugInfo(): array
    {
        return ['host' => $this->host, 'clientId' => $this->clientId, 'clientSecret' => '***'];
    }

    /**
     * Shopify signs the parameters other than `hmac`, sorted by name and
     * joined as `name=value` pairs with `&`. Its documentation joins the
     * values as they are and its own libraries URL-encode them; both give the
     * same text for what Shopify actually sends, and either is accepted.
     *
     * @param array<string,string> $params
     */
    private function signatureIsValid(array $params): bool
    {
        $given = $params['hmac'] ?? '';
        unset($params['hmac']);
        ksort($params, SORT_STRING);

        if ($given === '' || $params === []) {
            return false;
        }

        $plain = implode('&', array_map(static fn (string $name, string $value): string => "{$name}={$value}", array_keys($params), $params));

        return hash_equals(hash_hmac('sha256', $plain, $this->clientSecret), $given)
            || hash_equals(hash_hmac('sha256', http_build_query($params), $this->clientSecret), $given);
    }

    /**
     * @param array<string,string> $form
     */
    private function requestTokens(#[\SensitiveParameter] array $form): TokenSet
    {
        $response = $this->send($form);
        $status   = $response->getStatusCode();
        $decoded  = json_decode((string) $response->getBody(), true);
        $payload  = is_array($decoded) ? $decoded : [];

        if ($status < 200 || $status >= 300) {
            throw $this->refusal($status, $payload);
        }

        return TokenSet::fromResponse($payload, ($this->clock)());
    }

    /**
     * Posts to the token endpoint. A connection failure, a 429 and a 5xx are
     * tried again: a request Shopify did answer the first time is refused the
     * second time at worst, and a refresh token stays usable until its
     * replacement is used.
     *
     * @param array<string,string> $form
     */
    private function send(#[\SensitiveParameter] array $form): ResponseInterface
    {
        $attempt = 0;

        while (true) {
            $failure  = null;
            $response = null;

            try {
                $response = $this->http->request('POST', "https://{$this->host}" . self::TOKEN_PATH, [
                    'form_params'     => $form,
                    'headers'         => ['Accept' => 'application/json'],
                    'http_errors'     => false,
                    'allow_redirects' => false,
                ]);
            } catch (GuzzleException $e) {
                // The message of a Guzzle exception names the URL, never the form.
                $failure = new TransportException($e->getMessage(), 0, $e);
            }

            $transient = $response === null || $response->getStatusCode() === 429 || $response->getStatusCode() >= 500;
            if ($transient && $attempt < $this->maxRetries) {
                ($this->sleeper)((int) min(2 ** $attempt, 10) * 1_000_000);
                $attempt++;

                continue;
            }

            if ($response === null) {
                throw $failure ?? new TransportException('No answer from Shopify.');
            }

            return $response;
        }
    }

    /**
     * @param array<array-key,mixed> $payload
     */
    private function refusal(int $status, array $payload): OAuthException
    {
        $error       = is_string($payload['error'] ?? null) ? $payload['error'] : null;
        $description = is_string($payload['error_description'] ?? null) ? $payload['error_description'] : null;
        $detail      = implode(': ', array_filter([$error, $description], static fn (?string $part): bool => $part !== null && $part !== ''));

        return new OAuthException(
            "Shopify refused the token request (HTTP {$status})" . ($detail === '' ? '.' : ": {$detail}"),
            $status,
            $error,
            $description,
        );
    }
}
