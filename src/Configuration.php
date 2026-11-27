<?php

declare(strict_types=1);

namespace Baldie81\ShopifyGraphQL;

use Baldie81\ShopifyGraphQL\Support\ShopHost;

/**
 * Connection settings for the Shopify Admin GraphQL API.
 *
 *   new Configuration(
 *       shop:        'my-store',          // or 'my-store.myshopify.com'
 *       accessToken: 'shpat_...',         // Admin API access token
 *       apiVersion:  '2026-10',           // dated, quarterly; ~12-month support window
 *   );
 *
 * Leave `accessToken` out when the client gets its tokens from an
 * {@see Auth\AccessTokenProvider} (an app that signs in with OAuth and renews
 * its tokens): see `ShopifyClient::create()`.
 */
final class Configuration implements \JsonSerializable
{
    /** The Admin API version used when none is given. */
    public const string DEFAULT_API_VERSION = '2026-10';

    /**
     * The API versions this release is validated against: every operation the
     * SDK sends is checked against each one's schema. They are the versions
     * Shopify serves at the time of release (a version lasts about a year).
     * Other versions are accepted, but nothing checks them.
     *
     * @var list<string>
     */
    public const array SUPPORTED_API_VERSIONS = ['2026-01', '2026-04', '2026-07', self::DEFAULT_API_VERSION];

    private readonly string $host;

    /**
     * @param int  $maxRetries      how many times a throttled (or, for queries, a
     *                              transiently failing) request is retried
     * @param bool $allowCustomHost accept a `$shop` host outside `myshopify.com`
     *                              (a proxy, a mock server). Off by default, so a
     *                              shop name taken from user input can't direct the
     *                              access token to another host. Never turn it on
     *                              for a value you don't control.
     *
     * @throws \InvalidArgumentException if `$shop` isn't a shop handle or a
     *                                   `*.myshopify.com` hostname
     */
    public function __construct(
        public readonly string $shop,
        #[\SensitiveParameter]
        public readonly string $accessToken = '',
        public readonly string $apiVersion = self::DEFAULT_API_VERSION,
        public readonly float $timeout = 30.0,
        public readonly float $connectTimeout = 10.0,
        public readonly bool $verifySsl = true,
        public readonly int $maxRetries = 2,
        public readonly bool $allowCustomHost = false,
    ) {
        $this->host = ShopHost::resolve($shop, $allowCustomHost);

        if (preg_match('/^(\d{4}-\d{2}|unstable)$/', $apiVersion) !== 1) {
            throw new \InvalidArgumentException("Invalid API version \"{$apiVersion}\" (expected YYYY-MM or \"unstable\").");
        }
    }

    /**
     * The hostname requests go to, e.g. `my-store.myshopify.com`.
     */
    public function host(): string
    {
        return $this->host;
    }

    /**
     * The versioned Admin API root, used as the HTTP client's base URI.
     * The single GraphQL endpoint (`graphql.json`) is resolved against it.
     */
    public function baseUri(): string
    {
        return "https://{$this->host}/admin/api/{$this->apiVersion}/";
    }

    /**
     * The full GraphQL endpoint, e.g.
     * `https://my-store.myshopify.com/admin/api/2026-10/graphql.json`.
     */
    public function endpoint(): string
    {
        return $this->baseUri() . 'graphql.json';
    }

    /**
     * The settings without the access token, for `var_dump()` / `print_r()`.
     *
     * @return array<string,mixed>
     */
    public function __debugInfo(): array
    {
        return ['accessToken' => '***'] + get_object_vars($this);
    }

    /**
     * @return array<string,mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /**
     * The access token must not end up in a cache or session by accident.
     *
     * @return never
     */
    public function __serialize(): array
    {
        throw new \LogicException('Configuration holds the access token and cannot be serialized.');
    }
}
