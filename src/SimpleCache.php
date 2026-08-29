<?php

declare(strict_types=1);

namespace Switon\Caching;

use DateInterval;
use DateTimeImmutable;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\SimpleCache\CacheInterface;
use Switon\Caching\Event\CacheCleared;
use Switon\Caching\Event\CacheDeleted;
use Switon\Caching\Event\CacheHit;
use Switon\Caching\Event\CacheMiss;
use Switon\Caching\Event\CacheMultipleWritten;
use Switon\Caching\Event\CacheWritten;
use Switon\Caching\Exception\CachePrefixRequiredException;
use Switon\Core\AppInterface;
use Switon\Core\Attribute\AiEntry;
use Switon\Core\Attribute\Autowired;
use Switon\Core\Json;
use Switon\Redis\ClientInterface;
use Traversable;

use function count;
use function ceil;
use function is_array;

/**
 * Redis-backed PSR-16 cache with JSON values and prefix-scoped cache invalidation.
 *
 * JSON objects decode to associative arrays. Stored `null` and `false` are hits.
 * Pass a unique default object to distinguish a cached null from a miss.
 * An explicit prefix replaces `cache:{appId}:simple:`. Bulk reads and writes use a transient pipeline.
 *
 * Road-signs:
 * - prefix-scoped invalidation: clear()
 * - pipelined reads / writes: getMultiple() / setMultiple()
 * - read events: CacheHit / CacheMiss
 * - write events: CacheWritten / CacheMultipleWritten
 * - invalidation events: CacheDeleted / CacheCleared
 *
 * @see \Switon\Caching\ServiceProvider Default PSR-16 binding
 * @see \Switon\Testing\Mock\MockCache In-memory PSR-16 test double
 * @see \Switon\HttpCache\Attribute\PageCache Cache public GET responses
 * @see \Psr\SimpleCache\CacheInterface
 * @see \Switon\Caching\Exception\CachePrefixRequiredException
 * @see \Switon\Redis\ClientInterface
 * @see \Switon\Caching\Event\CacheCleared
 * @see \Switon\Caching\Event\CacheHit
 * @see \Switon\Caching\Event\CacheMiss
 * @see \Switon\Caching\Event\CacheWritten
 * @see \Switon\Caching\Event\CacheMultipleWritten
 * @see \Switon\Caching\Event\CacheDeleted
 */
#[AiEntry('cache')]
class SimpleCache implements CacheInterface
{
    #[Autowired] protected EventDispatcherInterface $eventDispatcher;
    #[Autowired] protected ClientInterface $redisCache;

    #[Autowired] protected AppInterface $app;
    protected string $prefix;

    /** Scope the default to this application's simple cache. Explicit prefixes are used verbatim. */
    public function __construct(?string $prefix = null)
    {
        $this->prefix = $prefix ?? sprintf('cache:%s:simple:', $this->app->id());
    }

    /** Return the exact namespace used by this cache instance. */
    public function getPrefix(): string
    {
        return $this->prefix;
    }

    /**
     * Normalize PSR-16 TTL to Redis seconds.
     *
     * @return int|null Null means no expiration; positive intervals round up to a Redis second
     */
    protected function normalizeTtl(null|int|DateInterval $ttl): ?int
    {
        if ($ttl instanceof DateInterval) {
            $now = new DateTimeImmutable();
            $target = $now->add($ttl);
            $seconds = (float)$target->format('U.u') - (float)$now->format('U.u');

            return $seconds > 0 ? max(1, (int)ceil($seconds)) : 0;
        }

        return $ttl;
    }

    /**
     * {@inheritDoc}
     *
     * A Redis `false` reply returns `$default` and emits `CacheMiss`.
     * Invalid JSON throws before a hit event can be emitted.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        if (($value = $this->redisCache->get($this->prefix . $key)) === false) {
            $this->eventDispatcher->dispatch(new CacheMiss($this, $key, $default, $this->prefix));
            return $default;
        } else {
            $parsedValue = Json::parse($value);
            $this->eventDispatcher->dispatch(new CacheHit($this, $key, $parsedValue, $this->prefix));
            return $parsedValue;
        }
    }

    /**
     * {@inheritDoc}
     *
     * Null TTL removes any previous expiry. Non-positive TTL deletes the key and
     * emits CacheDeleted. Only a successful JSON write emits CacheWritten.
     */
    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        $seconds = $this->normalizeTtl($ttl);
        if ($seconds !== null && $seconds <= 0) {
            return $this->delete($key);
        }

        if (!$this->redisCache->set($this->prefix . $key, Json::stringify($value), $seconds)) {
            return false;
        }
        $this->eventDispatcher->dispatch(new CacheWritten($this, $key, $value, $ttl, $this->prefix));
        return true;
    }

    /**
     * {@inheritDoc}
     *
     * Per PSR-16, returns true even if the key didn't exist (desired state achieved).
     */
    public function delete(string $key): bool
    {
        if ($this->redisCache->del($this->prefix . $key) === false) {
            return false;
        }
        $this->eventDispatcher->dispatch(new CacheDeleted($this, [$key], $this->prefix));
        return true;
    }

    /**
     * {@inheritDoc}
     *
     * Scan and delete keys under the literal prefix. Concurrent writes may survive the scan.
     *
     * @throws CachePrefixRequiredException When the prefix is empty
     */
    public function clear(): bool
    {
        if ($this->prefix === '') {
            CachePrefixRequiredException::raise('Cache prefix is required for clear() to avoid clearing unrelated keys');
        }

        // Use transient client for scan operation (required for connection pool compatibility)
        $transient = $this->redisCache->getTransient();
        $iterator = null;
        $pattern = addcslashes($this->prefix, '\\*?[]') . '*';
        $deletedCount = 0;

        // SCAN may yield empty pages. Reuse its connection so a pool of one can also delete.
        do {
            $batch = $transient->scan($iterator, $pattern, 100);
            if (!is_array($batch)) {
                $this->eventDispatcher->dispatch(new CacheCleared($this, $deletedCount, $this->prefix, false));
                return false;
            }
            if ($batch !== []) {
                $deleted = $transient->del($batch);
                if ($deleted === false) {
                    $this->eventDispatcher->dispatch(new CacheCleared($this, $deletedCount, $this->prefix, false));
                    return false;
                }
                $deletedCount += $deleted;
            }
        } while ($iterator !== 0 && $iterator !== '0' && $iterator !== null);
        unset($transient);

        $this->eventDispatcher->dispatch(new CacheCleared($this, $deletedCount, $this->prefix));
        return true;
    }

    /**
     * {@inheritDoc}
     *
     * Each yielded value is a key. Repeated keys share one result entry but emit separate events.
     * Missing or false pipeline replies count as misses. If `exec()` returns false,
     * every key receives `$default`. Redis and JSON exceptions propagate.
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        // Normalize iterable of keys to a numerically indexed array of key strings.
        // This ensures consistent behavior for arrays, generators, and other Traversables.
        if ($keys instanceof Traversable) {
            $keyArray = array_map('strval', array_values(iterator_to_array($keys, false)));
        } else {
            $keyArray = array_map('strval', array_values((array)$keys));
        }

        if ($keyArray === []) {
            return [];
        }

        // Pipeline is connection-stateful; always use transient client for pooled safety.
        $pipeline = $this->redisCache->getTransient()->pipeline();

        foreach ($keyArray as $key) {
            $pipeline->get($this->prefix . $key);
        }

        $values = [];
        $results = $pipeline->exec();
        unset($pipeline);
        foreach ($keyArray as $i => $key) {
            $value = is_array($results) && array_key_exists($i, $results) ? $results[$i] : false;

            if ($value === false) {
                $values[$key] = $default;
                $this->eventDispatcher->dispatch(new CacheMiss($this, $key, $default, $this->prefix));
            } else {
                $parsedValue = Json::parse($value);
                $values[$key] = $parsedValue;
                $this->eventDispatcher->dispatch(new CacheHit($this, $key, $parsedValue, $this->prefix));
            }
        }

        return $values;
    }

    /**
     * {@inheritDoc}
     *
     * Non-positive TTL deletes the supplied keys. A failed Redis reply returns false
     * without a batch success event. Already applied writes remain in Redis.
     *
     * @param iterable<string, mixed> $values
     */
    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        $seconds = $this->normalizeTtl($ttl);
        if ($seconds !== null && $seconds <= 0) {
            $keys = [];
            foreach ($values as $key => $value) {
                $keys[] = (string)$key;
            }

            return $this->deleteMultiple($keys);
        }

        $writtenValues = [];
        foreach ($values as $key => $value) {
            $writtenValues[$key] = $value;
        }
        if ($writtenValues === []) {
            return true;
        }

        $pipeline = $this->redisCache->getTransient()->pipeline();
        $queued = 0;
        foreach ($writtenValues as $key => $value) {
            $pipeline->set($this->prefix . $key, Json::stringify($value), $seconds);
            ++$queued;
        }

        $results = $pipeline->exec();
        unset($pipeline);
        if (!is_array($results) || count($results) !== $queued || in_array(false, $results, true)) {
            return false;
        }

        $this->eventDispatcher->dispatch(new CacheMultipleWritten($this, $writtenValues, $ttl, $this->prefix));

        return true;
    }

    /**
     * {@inheritDoc}
     *
     * Deleting absent keys succeeds. A Redis failure returns false without a deletion event.
     */
    public function deleteMultiple(iterable $keys): bool
    {
        $prefixedKeys = [];
        $rawKeys = [];
        foreach ($keys as $key) {
            $prefixedKeys[] = $this->prefix . $key;
            $rawKeys[] = (string)$key;
        }

        if (count($prefixedKeys) === 0) {
            return true;
        }

        if ($this->redisCache->del($prefixedKeys) === false) {
            return false;
        }
        $this->eventDispatcher->dispatch(new CacheDeleted($this, $rawKeys, $this->prefix));
        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function has(string $key): bool
    {
        return (bool)$this->redisCache->exists($this->prefix . $key);
    }
}
