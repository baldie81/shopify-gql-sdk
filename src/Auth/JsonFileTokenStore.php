<?php

declare(strict_types=1);

namespace Baldie81\ShopifyGraphQL\Auth;

use Baldie81\ShopifyGraphQL\Exception\TokenStoreException;

/**
 * Keeps each shop's tokens in a JSON file of its own, under a directory you
 * choose:
 *
 *   <directory>/<shop host>.json
 *
 * The files hold the tokens as they are, readable by the file's owner only
 * (mode 0600); the directory is created on first write (mode 0700). Writes go
 * to a temporary file that is then renamed into place, and
 * {@see synchronized()} holds an exclusive lock on `<shop host>.lock`.
 *
 * The directory must persist across deploys, must not be served by the web
 * server, and is local to the machine: several servers need shared storage
 * (with working file locks) or a store of their own, such as a database.
 */
final class JsonFileTokenStore implements TokenStore
{
    private readonly string $directory;

    public function __construct(string $directory)
    {
        if (trim($directory) === '') {
            throw new \InvalidArgumentException('The token directory must not be empty.');
        }

        $this->directory = rtrim($directory, '/\\');
    }

    public function load(string $host): ?TokenSet
    {
        $file = $this->path($host);
        if (!is_file($file)) {
            return null;
        }

        $raw     = @file_get_contents($file);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        try {
            return TokenSet::fromArray(is_array($decoded) ? $decoded : []);
        } catch (\InvalidArgumentException) {
            throw new TokenStoreException("Could not read the token file {$file}.");
        }
    }

    public function save(string $host, #[\SensitiveParameter] TokenSet $tokens): void
    {
        $file = $this->path($host);
        $this->ensureDirectory();

        $json = json_encode($tokens->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $temp = @tempnam($this->directory, '.tmp'); // created with mode 0600

        if ($json === false || $temp === false || @file_put_contents($temp, $json . "\n") === false || !@rename($temp, $file)) {
            if (is_string($temp)) {
                @unlink($temp);
            }

            throw new TokenStoreException("Could not write the token file {$file}.");
        }

        @chmod($file, 0600);
    }

    public function synchronized(string $host, callable $work): mixed
    {
        $file = substr($this->path($host), 0, -5) . '.lock';
        $this->ensureDirectory();

        $handle = @fopen($file, 'c');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new TokenStoreException("Could not lock the token file {$file}.");
        }

        try {
            return $work();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * The file holding a shop's tokens.
     *
     * @throws \InvalidArgumentException when `$host` is not a hostname
     */
    public function path(string $host): string
    {
        // A hostname only: never let anything else name a file.
        if (preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $host) !== 1 || str_contains($host, '..')) {
            throw new \InvalidArgumentException("Invalid shop host \"{$host}\".");
        }

        return $this->directory . DIRECTORY_SEPARATOR . $host . '.json';
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new TokenStoreException("Could not create the token directory {$this->directory}.");
        }
    }
}
