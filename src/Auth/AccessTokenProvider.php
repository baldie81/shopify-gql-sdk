<?php

declare(strict_types=1);

namespace Baldie81\ShopifyGraphQL\Auth;

use Baldie81\ShopifyGraphQL\Exception\ShopifyException;

/**
 * Gives the Admin API access token to send with a request.
 *
 * It is asked before every request, so an implementation can hand out a token
 * that expires and renew it in time (see {@see RefreshingAccessToken}). Pass
 * one to `ShopifyClient::create()`.
 */
interface AccessTokenProvider
{
    /**
     * @throws ShopifyException when no token can be given
     */
    public function accessToken(): string;
}
