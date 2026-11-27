<?php

declare(strict_types=1);

namespace Baldie81\ShopifyGraphQL\Exception;

/**
 * Shopify's OAuth endpoint refused a request, answered with something that is
 * not a token, or the redirect back from the authorization page did not check
 * out (wrong signature, state or shop).
 *
 * `$error` and `$errorDescription` are the `error` / `error_description`
 * members of Shopify's answer, when it gave them.
 */
class OAuthException extends ShopifyException
{
    public function __construct(
        string $message,
        public readonly int $statusCode = 0,
        public readonly ?string $error = null,
        public readonly ?string $errorDescription = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
