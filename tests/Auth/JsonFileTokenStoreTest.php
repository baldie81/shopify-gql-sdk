<?php

declare(strict_types=1);

namespace Baldie81\ShopifyGraphQL\Tests\Auth;

use Baldie81\ShopifyGraphQL\Auth\InMemoryTokenStore;
use Baldie81\ShopifyGraphQL\Auth\JsonFileTokenStore;
use Baldie81\ShopifyGraphQL\Auth\TokenSet;
use Baldie81\ShopifyGraphQL\Exception\TokenStoreException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JsonFileTokenStoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/shopify-tokens-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    public function testNothingIsStoredAtFirst(): void
    {
        self::assertNull((new JsonFileTokenStore($this->dir))->load('my-store.myshopify.com'));
        self::assertDirectoryDoesNotExist($this->dir);
    }

    public function testKeepsEachShopsTokensInAFileOnlyTheOwnerCanRead(): void
    {
        $store = new JsonFileTokenStore($this->dir . '/');
        $store->save('my-store.myshopify.com', new TokenSet('a', 1000, 'r', 5000, 'read_products'));
        $store->save('other.myshopify.com', new TokenSet('b'));

        self::assertEquals(new TokenSet('a', 1000, 'r', 5000, 'read_products'), $store->load('my-store.myshopify.com'));
        self::assertEquals(new TokenSet('b'), (new JsonFileTokenStore($this->dir))->load('other.myshopify.com'));
        self::assertSame($this->dir . '/my-store.myshopify.com.json', $store->path('my-store.myshopify.com'));
        self::assertSame(0600, fileperms($store->path('my-store.myshopify.com')) & 0777);
        self::assertSame(0700, fileperms($this->dir) & 0777);
    }

    public function testSavingReplacesWhatWasStored(): void
    {
        $store = new JsonFileTokenStore($this->dir);
        $store->save('my-store.myshopify.com', new TokenSet('a', 1000, 'r'));
        $store->save('my-store.myshopify.com', new TokenSet('a2', 2000, 'r2'));

        self::assertSame('r2', $store->load('my-store.myshopify.com')?->refreshToken);
        self::assertSame([], glob($this->dir . '/.tmp*'));
    }

    public function testADamagedFileIsAnError(): void
    {
        $store = new JsonFileTokenStore($this->dir);
        $store->save('my-store.myshopify.com', new TokenSet('a'));
        file_put_contents($store->path('my-store.myshopify.com'), '{not json');

        $this->expectException(TokenStoreException::class);
        $store->load('my-store.myshopify.com');
    }

    #[DataProvider('hostsThatAreNotHostnames')]
    public function testOnlyAHostnameNamesAFile(string $host): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new JsonFileTokenStore($this->dir))->path($host);
    }

    /**
     * @return list<array{string}>
     */
    public static function hostsThatAreNotHostnames(): array
    {
        return [['../etc/passwd'], ['a/b'], ['a..b'], [''], ['.hidden'], ['My-Store.myshopify.com'], ["a\0b"]];
    }

    public function testAnEmptyDirectoryIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new JsonFileTokenStore(' ');
    }

    public function testSynchronizedReturnsWhatTheWorkReturnsAndCanUseTheStore(): void
    {
        $store = new JsonFileTokenStore($this->dir);

        $result = $store->synchronized('my-store.myshopify.com', function () use ($store): string {
            $store->save('my-store.myshopify.com', new TokenSet('a'));

            return (string) $store->load('my-store.myshopify.com')?->accessToken;
        });

        self::assertSame('a', $result);
        self::assertFileExists($this->dir . '/my-store.myshopify.com.lock');
    }

    public function testSynchronizedHoldsAnExclusiveLockAndLetsGoOfIt(): void
    {
        $store = new JsonFileTokenStore($this->dir);
        $lock  = $this->dir . '/my-store.myshopify.com.lock';

        $heldInside = $store->synchronized('my-store.myshopify.com', static function () use ($lock): bool {
            $other = fopen($lock, 'c');
            self::assertNotFalse($other);

            return !flock($other, LOCK_EX | LOCK_NB);
        });
        self::assertTrue($heldInside);

        try {
            $store->synchronized('my-store.myshopify.com', static fn () => throw new \RuntimeException('failed'));
        } catch (\RuntimeException) {
        }

        $other = fopen($lock, 'c');
        self::assertNotFalse($other);
        self::assertTrue(flock($other, LOCK_EX | LOCK_NB));
    }

    public function testTheInMemoryStoreKeepsTokensPerShop(): void
    {
        $store = new InMemoryTokenStore();
        self::assertNull($store->load('my-store.myshopify.com'));

        $tokens = new TokenSet('shpat_secret');
        $store->save('my-store.myshopify.com', $tokens);

        self::assertSame($tokens, $store->load('my-store.myshopify.com'));
        self::assertNull($store->load('other.myshopify.com'));
        self::assertSame(7, $store->synchronized('my-store.myshopify.com', static fn (): int => 7));
        self::assertStringNotContainsString('shpat_secret', print_r($store, true));
    }
}
