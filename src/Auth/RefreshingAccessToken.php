<?php

declare(strict_types=1);

namespace Baldie81\ShopifyGraphQL\Auth;

use Baldie81\ShopifyGraphQL\Exception\AuthorizationRequiredException;

/**
 * Gives a shop's access token from a {@see TokenStore}, and renews it shortly
 * before it expires.
 *
 *   $oauth   = new OAuthClient(shop: 'my-store', clientId: '...', clientSecret: '...');
 *   $tokens  = new RefreshingAccessToken($oauth, new JsonFileTokenStore('/var/lib/my-app/shopify'));
 *   $shopify = ShopifyClient::create(new Configuration(shop: 'my-store'), $tokens);
 *
 * The client asks before every request, so a process that runs for hours
 * keeps working. A renewal happens inside the store's lock, after reading the
 * store again: when another process renewed meanwhile, its tokens are used
 * and Shopify is not asked a second time.
 *
 * When there is nothing to renew with (the app was never authorized, the
 * refresh token ran out after 90 days without use, the app was uninstalled),
 * {@see AuthorizationRequiredException} is thrown.
 */
final class RefreshingAccessToken implements AccessTokenProvider
{
    /** Seconds before its expiry at which an access token is renewed. */
    public const int DEFAULT_LEEWAY = 60;

    private ?TokenSet $current = null;

    /** @var callable():int */
    private $clock;

    /**
     * @param int                   $leeway renew when the access token has this many seconds left, or fewer
     * @param (callable():int)|null $clock  the current Unix time (for tests)
     */
    public function __construct(
        private readonly OAuthClient $oauth,
        private readonly TokenStore $store,
        private readonly int $leeway = self::DEFAULT_LEEWAY,
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? time(...);
    }

    public function accessToken(): string
    {
        return $this->tokens()->accessToken;
    }

    /**
     * The shop's current tokens, renewed when the access token is about to expire.
     *
     * @throws AuthorizationRequiredException when the app has to be authorized (again)
     */
    public function tokens(): TokenSet
    {
        $host = $this->oauth->host();
        $this->current ??= $this->stored($host);

        if (!$this->current->expiresWithin($this->leeway, ($this->clock)())) {
            return $this->current;
        }

        return $this->current = $this->store->synchronized($host, function () use ($host): TokenSet {
            // Another process may have renewed while this one waited for the lock.
            $stored = $this->stored($host);
            $now    = ($this->clock)();

            if (!$stored->expiresWithin($this->leeway, $now)) {
                return $stored;
            }

            if ($stored->refreshToken === null || !$stored->canRefresh($now)) {
                throw new AuthorizationRequiredException(
                    "The tokens for {$host} have expired and cannot be renewed: the app has to be authorized again.",
                );
            }

            $renewed = $this->oauth->refresh($stored->refreshToken);
            $this->store->save($host, $renewed);

            return $renewed;
        });
    }

    private function stored(string $host): TokenSet
    {
        return $this->store->load($host)
            ?? throw new AuthorizationRequiredException("No tokens are stored for {$host}: the app has to be authorized first.");
    }
}
