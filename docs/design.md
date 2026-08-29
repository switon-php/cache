# Cache design {#design-rationale}

## Why does a missing product deserve a cache entry? {#misses}

A database lookup can finish successfully with no row. Repeating that query on every request wastes work. The [product example](../README.md) caches absence briefly and invalidates it when the product is created.

Redis returns a missing-key marker for an absent entry. Stored JSON `null` and `false` are strings until decoded, so the cache can distinguish all three outcomes. A unique default object makes that distinction visible in a single read. Separate `has()` and `get()` calls add a round trip and the key can expire between them.

## Why keep one Redis connection? {#connections}

A pipeline queues commands on a specific connection. Batch reads and writes hold a transient client through `exec()` and release it before notifying listeners. This lets a listener borrow a connection even in a pool of one.

Clearing also needs a dedicated client. Each scan page is deleted on that same connection, including a final nonempty page with cursor zero. An empty intermediate page can still have a live cursor. Concurrent writes may survive a clear. A pipeline or scan does not provide transaction isolation.

## Which events describe the result? {#events}

Events live in `Switon\Caching\Event`. Keys and prefixes are carried separately.

| Operation | Event |
| --- | --- |
| Single or batch read | `CacheHit` with the decoded value or `CacheMiss` with the caller's default for every requested key, including missing pipeline replies |
| Successful single write | `CacheWritten` with the original value and TTL argument |
| Successful nonempty batch write | One `CacheMultipleWritten` with the key/value map and original TTL argument |
| Successful deletion, including a non-positive TTL | `CacheDeleted` with requested keys, even when already absent |
| Clear | `CacheCleared` with the number Redis actually deleted and `successful` set to `true` on completion or `false` after a partial failure |

A failed write reply suppresses the success event. A failed batch read returns the caller default for every requested key and emits `CacheMiss` for each one. A failed scan or delete returns `false` and emits `CacheCleared` with the count already deleted and `successful` set to `false`. An earlier successful item in that batch can still be present. A listener runs after the Redis operation, so an exception from a listener cannot undo it.

[Usage and configuration](README.md) · [Troubleshooting](faq.md)
