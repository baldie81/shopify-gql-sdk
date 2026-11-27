<?php

declare(strict_types=1);

namespace Baldie81\ShopifyGraphQL\Auth;

/**
 * Keeps tokens for as long as the object lives. For tests and one-off
 * scripts: nothing is shared with other processes or kept for the next run.
 */
final class InMemoryTokenStore implements TokenStore
{
    /** @var array<string,TokenSet> */
    private array $tokens = [];

    public function load(string $host): ?TokenSet
    {
        return $this->tokens[$host] ?? null;
    }

    public function save(string $host, #[\SensitiveParameter] TokenSet $tokens): void
    {
        $this->tokens[$host] = $tokens;
    }

    public function synchronized(string $host, callable $work): mixed
    {
        return $work();
    }

    /**
     * @return array<string,mixed>
     */
    public function __debugInfo(): array
    {
        return ['shops' => array_keys($this->tokens)];
    }
}
