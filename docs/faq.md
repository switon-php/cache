# Cache FAQ {#cache-faq}

### Why is a newly created product still missing? {#negative-cache}

An earlier lookup may have cached `null`. Delete the same lookup key after the create commits. If results depend on tenant or locale, include those dimensions in both the lookup and invalidation keys.

### Why does cache:list show different entries from my service? {#cli}

`cache:list` reads the namespace from the injected `SimpleCache`, while the Redis client supplies the scan connection. `cache:clear` calls that same cache instance. If a custom `CacheInterface` is injected, the command's explicit `prefix` is used for listing. [Configuration example](README.md#quick-start)

### Why did a temporary entry become permanent? {#ttl}

A later `set($key, $value)` replaces the previous expiry. Supply the duration again when refreshing the entry. A zero duration deletes it.

### Why did an object come back as an array? {#json}

The Redis adapter decodes JSON objects as associative arrays. Cache the data needed to rebuild the object. For a JSON parse error, check whether another writer uses the same prefix with a different encoding.

### Should I use Cache, HTTP Cache or Redis? {#layers}

Use Cache for reusable service results, HTTP Cache for complete responses, and the Redis client for operations such as incrementing a counter. Keep their key namespaces separate.
