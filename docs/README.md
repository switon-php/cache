# Cache Package {#cache-package}

## How do I connect a service? {#quick-start}

Install `switon/cache`. `Switon\Caching\ServiceProvider` registers `Switon\Caching\SimpleCache` for `Psr\SimpleCache\CacheInterface`. Inject the interface as shown in the [product lookup example](../README.md). The examples here use `$cache` for that injected service.

With an existing Switon Redis client, the default cache needs no additional options. For a dedicated client, configure it on the cache. The listing command takes its namespace from the injected `SimpleCache`.

```yaml
# switon.yml
Switon\Redis\ClientInterface:
  class: Switon\Di\Factory
  default:
    uri: ${REDIS_URL}
  cache:
    uri: ${CACHE_REDIS_URL}

Psr\SimpleCache\CacheInterface:
  prefix: 'shop:products:'
  redisCache: '#cache'

Switon\Caching\Command\CacheCommand:
  prefix: 'shop:products:'
  redisCache: '#cache'
```

## Which keys does clear remove? {#prefixes}

The default Redis key is `cache:{appId}:simple:{key}`. Applications sharing a Redis database need distinct application IDs or distinct explicit prefixes. A custom prefix replaces the entire default, including separators. Use a dedicated namespace, since clearing includes **every** matching key.

**Upgrading from `cache:`** — the new default starts cold. Old keys with an expiry age out. Identify any permanent entries by ownership before removing them. Avoid clearing the old shared prefix wholesale. Other components such as Captcha, Session and Throttle also use keys starting with `cache:`. Explicitly configured prefixes are unchanged.

```bash
bash bin/console cache:list
bash bin/console cache:list --showTtl
bash bin/console cache:clear
```

`cache:list` scans the command's Redis client and uses the injected `SimpleCache` prefix for display. `cache:clear` calls the same injected cache's `clear()`, so listing and clearing share one namespace. An empty prefix prevents listing and clearing.

## What can I store? {#values}

Use JSON-compatible arrays, strings, numbers, booleans and `null`. JSON objects decode to associative arrays. Keep domain object reconstruction in the service. Invalid JSON raises `Switon\Core\Exception\JsonException`.

A stored `null`, `false`, `0` or empty string is a hit. A missing key returns the supplied default. In `getMultiple()`, a missing pipeline reply also returns the default for that key. If `exec()` returns `false`, every key gets the default. [Distinguish a cached null from a miss](../README.md) without calling `has()` first.

## What happens when the TTL changes? {#size-and-ttl}

| TTL supplied to `set()` or `setMultiple()` | Effect |
| --- | --- |
| Omitted or `null` | Write without expiry, removing any previous TTL |
| Positive integer | Expire after that many seconds |
| `new \DateInterval('PT5M')` | Convert to whole seconds at write time, once per batch |
| Zero or negative duration | Delete the affected keys, including any previous values |

## How do I load several products? {#multiple}

```php
$cache->setMultiple(['product.42' => ['name' => 'Tea'], 'product.43' => null], 300);
$miss = new \stdClass();
$products = $cache->getMultiple(['product.42', 'product.43', 'product.44'], $miss);
// On a fresh namespace, 43 is a cached null and 44 returns the same $miss object.
$cache->deleteMultiple(['product.42', 'product.43']);
```

Read and delete iterables yield keys. Write iterables yield key/value pairs. The returned map uses the requested keys. Check the boolean result of writes when refreshing the cache matters. A batch can return `false` after some writes succeeded. Redis and JSON exceptions can also propagate.

[Events and connection handling](design.md) · [Troubleshooting](faq.md)
