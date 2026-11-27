<?php

declare(strict_types=1);

namespace Baldie81\ShopifyGraphQL\Auth;

use Baldie81\ShopifyGraphQL\Exception\ShopifyException;

/**
 * Where an app keeps the tokens of each shop it is installed on, between
 * requests and between processes.
 *
 * A shop's refresh token is replaced every time it is used, so the store has
 * to be durable (not a cache that gets cleared) and shared by every process
 * that talks to the shop. Losing it means someone must authorize the app
 * again. The tokens are secrets: keep them encrypted, or where only the app
 * can read them.
 *
 * `$host` is the shop's hostname, e.g. `my-store.myshopify.com`.
 */
interface TokenStore
{
    /**
     * The shop's tokens, or null when none are stored.
     *
     * @throws ShopifyException when the store cannot be read
     */
    public function load(string $host): ?TokenSet;

    /**
     * Keeps the shop's tokens, replacing what was stored.
     *
     * @throws ShopifyException when the store cannot be written
     */
    public function save(string $host, #[\SensitiveParameter] TokenSet $tokens): void;

    /**
     * Runs `$work` while no other process can run its own for the same shop,
     * and returns what it returned. Tokens are renewed inside it: two
     * processes renewing at once would each replace the other's refresh token.
     *
     * `$work` calls {@see load()} and {@see save()}, so those must not wait
     * for the same lock.
     *
     * @template T
     *
     * @param callable():T $work
     *
     * @return T
     *
     * @throws ShopifyException when the lock cannot be taken
     */
    public function synchronized(string $host, callable $work): mixed;
}
