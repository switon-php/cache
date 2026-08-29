# Switon Cache Package

[![CI](https://img.shields.io/github/actions/workflow/status/switon-php/cache/ci.yml?branch=main&label=CI)](https://github.com/switon-php/cache/actions/workflows/ci.yml) [![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4)](https://www.php.net/)

How do you cache “no product found” without querying the database again on every request?

Switon’s Redis implementation of `Psr\SimpleCache\CacheInterface` treats a stored `null` as a hit. Pass a unique object as the default to identify a miss in one read.

```bash
composer require switon/cache
```

## Cache a lookup, including an empty result

```php
use Psr\SimpleCache\CacheInterface;
use Switon\Core\Attribute\Autowired;

final class ProductCache
{
    #[Autowired] protected CacheInterface $cache;

    /**
     * @param callable(int): (array<string, mixed>|null) $load
     * @return array<string, mixed>|null
     */
    public function find(int $id, callable $load): ?array
    {
        $key = "product.$id";
        $miss = new \stdClass();
        $value = $this->cache->get($key, $miss);
        if ($value === $miss) {
            $value = $load($id);
            $this->cache->set($key, $value, $value === null ? 30 : 600);
        }

        return $value;
    }

    public function invalidate(int $id): void
    {
        $this->cache->delete("product.$id");
    }
}
```

Call `invalidate()` after a successful create, update or delete. Creating a product can make an earlier “not found” result stale too.

Configure Redis and load `Switon\Caching\ServiceProvider`. The default prefix is `cache:{appId}:simple:`. [Read the upgrade note](docs/README.md#prefixes) if your deployment used the former `cache:` default.

[Setup and batch operations](docs/README.md) · [Design decisions](docs/design.md) · [Troubleshooting](docs/faq.md)

## License

MIT.
