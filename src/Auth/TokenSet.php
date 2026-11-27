<?php

declare(strict_types=1);

namespace Baldie81\ShopifyGraphQL\Auth;

use Baldie81\ShopifyGraphQL\Exception\OAuthException;

/**
 * What Shopify's token endpoint hands out: an access token and, for an
 * expiring offline token, the refresh token that renews it.
 *
 * Times are Unix timestamps, worked out from the `expires_in` /
 * `refresh_token_expires_in` seconds when the answer arrived. A null time
 * means "does not expire" (a non-expiring offline token has no refresh token
 * either).
 *
 * Both tokens are secrets. They are kept out of `var_dump()` / `print_r()` /
 * `json_encode()`; {@see toArray()} is the one way to get them out for
 * storage, and what it returns should be stored encrypted or in a file only
 * the app can read.
 */
final class TokenSet implements \JsonSerializable
{
    public function __construct(
        #[\SensitiveParameter]
        public readonly string $accessToken,
        public readonly ?int $expiresAt = null,
        #[\SensitiveParameter]
        public readonly ?string $refreshToken = null,
        public readonly ?int $refreshTokenExpiresAt = null,
        public readonly string $scope = '',
    ) {
        if ($accessToken === '') {
            throw new \InvalidArgumentException('The access token must not be empty.');
        }
    }

    /**
     * From the JSON Shopify's token endpoint answered with.
     *
     * @param array<array-key,mixed> $payload
     * @param int                    $now     when the answer arrived (Unix time)
     *
     * @throws OAuthException when the answer holds no access token
     */
    public static function fromResponse(#[\SensitiveParameter] array $payload, int $now): self
    {
        $accessToken = $payload['access_token'] ?? null;
        if (!is_string($accessToken) || $accessToken === '') {
            throw new OAuthException('Shopify\'s answer holds no access token.');
        }

        $refreshToken = $payload['refresh_token'] ?? null;

        return new self(
            accessToken: $accessToken,
            expiresAt: self::deadline($payload['expires_in'] ?? null, $now),
            refreshToken: is_string($refreshToken) && $refreshToken !== '' ? $refreshToken : null,
            refreshTokenExpiresAt: self::deadline($payload['refresh_token_expires_in'] ?? null, $now),
            scope: is_string($payload['scope'] ?? null) ? $payload['scope'] : '',
        );
    }

    /**
     * From what {@see toArray()} returned.
     *
     * @param array<array-key,mixed> $data
     *
     * @throws \InvalidArgumentException when it holds no access token
     */
    public static function fromArray(#[\SensitiveParameter] array $data): self
    {
        $refreshToken = $data['refreshToken'] ?? null;

        return new self(
            accessToken: is_string($data['accessToken'] ?? null) ? $data['accessToken'] : '',
            expiresAt: is_int($data['expiresAt'] ?? null) ? $data['expiresAt'] : null,
            refreshToken: is_string($refreshToken) && $refreshToken !== '' ? $refreshToken : null,
            refreshTokenExpiresAt: is_int($data['refreshTokenExpiresAt'] ?? null) ? $data['refreshTokenExpiresAt'] : null,
            scope: is_string($data['scope'] ?? null) ? $data['scope'] : '',
        );
    }

    /**
     * Everything, tokens included, for a {@see TokenStore} to keep.
     *
     * @return array{accessToken:string,expiresAt:?int,refreshToken:?string,refreshTokenExpiresAt:?int,scope:string}
     */
    public function toArray(): array
    {
        return [
            'accessToken'           => $this->accessToken,
            'expiresAt'             => $this->expiresAt,
            'refreshToken'          => $this->refreshToken,
            'refreshTokenExpiresAt' => $this->refreshTokenExpiresAt,
            'scope'                 => $this->scope,
        ];
    }

    /**
     * Whether the access token expires at all.
     */
    public function expires(): bool
    {
        return $this->expiresAt !== null;
    }

    /**
     * Whether the access token has expired at `$now`, or will within `$leeway` seconds.
     */
    public function expiresWithin(int $leeway, int $now): bool
    {
        return $this->expiresAt !== null && $this->expiresAt - $leeway <= $now;
    }

    /**
     * Whether there is a refresh token that is still good at `$now`.
     */
    public function canRefresh(int $now): bool
    {
        return $this->refreshToken !== null
            && ($this->refreshTokenExpiresAt === null || $this->refreshTokenExpiresAt > $now);
    }

    /**
     * The scopes the shop granted, as a list.
     *
     * @return list<string>
     */
    public function scopes(): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $this->scope)), static fn (string $s): bool => $s !== ''));
    }

    /**
     * The times and the scope, without the tokens.
     *
     * @return array<string,mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'accessToken'           => '***',
            'expiresAt'             => $this->expiresAt,
            'refreshToken'          => $this->refreshToken === null ? null : '***',
            'refreshTokenExpiresAt' => $this->refreshTokenExpiresAt,
            'scope'                 => $this->scope,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /**
     * The tokens must not end up in a cache or session by accident; use
     * {@see toArray()} with a {@see TokenStore}.
     *
     * @return never
     */
    public function __serialize(): array
    {
        throw new \LogicException('A TokenSet holds tokens and cannot be serialized; store toArray() instead.');
    }

    private static function deadline(mixed $seconds, int $now): ?int
    {
        if (!is_int($seconds) && !(is_string($seconds) && ctype_digit($seconds))) {
            return null;
        }

        return $now + (int) $seconds;
    }
}
