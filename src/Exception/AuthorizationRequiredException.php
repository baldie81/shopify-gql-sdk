<?php

declare(strict_types=1);

namespace Baldie81\ShopifyGraphQL\Exception;

/**
 * The app has no usable tokens for the shop, and cannot get any by itself:
 * none were ever stored, or the refresh token expired, was replaced or was
 * revoked (the app was uninstalled, the client secret was rotated).
 *
 * Retrying does not help. Someone has to authorize the app again (see
 * `OAuthClient::authorizationUrl()`); catch this to tell them so.
 */
final class AuthorizationRequiredException extends OAuthException
{
}
