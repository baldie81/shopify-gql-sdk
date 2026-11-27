<?php

declare(strict_types=1);

namespace Baldie81\ShopifyGraphQL\Support;

/**
 * Turns what was given as the shop into the hostname requests go to.
 *
 * Accepts a bare handle (`my-store`), a hostname, or a pasted URL — scheme,
 * path and query are dropped. Anything that isn't a hostname is rejected
 * rather than silently producing a broken endpoint, and so is a hostname
 * outside `myshopify.com` unless custom hosts were allowed: tokens and the
 * client secret are sent to this host.
 */
final class ShopHost
{
    /**
     * @throws \InvalidArgumentException if `$shop` isn't a shop handle or a
     *                                   `*.myshopify.com` hostname
     */
    public static function resolve(string $shop, bool $allowCustomHost = false): string
    {
        $host = (string) preg_replace('#^https?://#i', '', trim($shop));
        $host = strtolower((string) preg_replace('#[/?\#].*$#', '', $host));

        if (preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*$/', $host) !== 1) {
            throw new \InvalidArgumentException("Invalid shop \"{$shop}\" (expected a handle like \"my-store\" or a hostname).");
        }

        if (!str_contains($host, '.')) {
            return "{$host}.myshopify.com";
        }

        if (!$allowCustomHost && !self::isShopifyHost($host)) {
            throw new \InvalidArgumentException(
                "Invalid shop \"{$shop}\": not a myshopify.com host. Pass allowCustomHost: true to use another host.",
            );
        }

        return $host;
    }

    /**
     * Whether `$host` is exactly a `<handle>.myshopify.com` hostname (lowercase).
     */
    public static function isShopifyHost(string $host): bool
    {
        return preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.myshopify\.com$/', $host) === 1;
    }
}
