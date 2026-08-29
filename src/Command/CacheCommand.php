<?php

declare(strict_types=1);

namespace Switon\Caching\Command;

use Psr\SimpleCache\CacheInterface;
use Switon\Caching\SimpleCache;
use Switon\Core\AppInterface;
use Switon\Core\Attribute\Autowired;
use Switon\Core\ConsoleInterface;
use Switon\Pooling\Exception\PoolNotFoundException;
use Switon\Redis\ClientInterface;
use Switon\Redis\Exception\CallInPoolException;
use Throwable;

use function count;
use function is_int;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Manage cache namespace keys and maintenance tasks.
 *
 * Guidance: Use for prefix-scoped cache inspection and clear operations from CLI.
 *
 * Road-signs:
 * - listAction() uses the injected SimpleCache namespace when available
 * - listAction() scans Redis keys directly
 * - clearAction() delegates to CacheInterface::clear()
 *
 * @see \Psr\SimpleCache\CacheInterface
 * @see \Switon\Caching\SimpleCache
 * @see \Switon\Redis\ClientInterface
 */
class CacheCommand
{
    #[Autowired] protected ConsoleInterface $console;
    #[Autowired] protected CacheInterface $cache;
    #[Autowired] protected ClientInterface $redisCache;

    #[Autowired] protected AppInterface $app;
    protected string $prefix;

    /** Scope the default to this application's simple cache. Explicit prefixes are used verbatim. */
    public function __construct(?string $prefix = null)
    {
        $this->prefix = $prefix ?? sprintf('cache:%s:simple:', $this->app->id());
    }

    /**
     * List keys under the configured cache prefix
     *
     * @param bool $showTtl Show TTL column (seconds, permanent, or expired)
     */
    public function listAction(bool $showTtl = false): int
    {
        try {
            $prefix = $this->cache instanceof SimpleCache ? $this->cache->getPrefix() : $this->prefix;
            if ($prefix === '') {
                return $this->console->error('Cache prefix must be configured to list cache keys.');
            }

            $this->console->writeLn("Cache prefix: $prefix");
            $this->console->writeLn();

            // Use transient client for scan operation (required for connection pool compatibility)
            $transient = $this->redisCache->getTransient();
            $iterator = null;
            $keys = [];
            $pattern = addcslashes($prefix, '\\*?[]') . '*';

            do {
                $batch = $transient->scan($iterator, $pattern, 100);
                if (!is_array($batch)) {
                    return $this->console->error('Failed to scan cache keys.');
                }
                foreach ($batch as $fullKey) {
                    if (str_starts_with($fullKey, $prefix)) {
                        $keys[] = [
                            'key' => substr($fullKey, strlen($prefix)),
                            'fullKey' => $fullKey,
                        ];
                    }
                }
            } while ($iterator !== 0 && $iterator !== '0' && $iterator !== null);

            if (empty($keys)) {
                $this->console->writeLn('No cache keys found.');
                return 0;
            }

            // Sort keys alphabetically
            usort($keys, static fn ($a, $b) => strcmp($a['key'], $b['key']));

            $ttlRows = [];
            if ($showTtl) {
                foreach ($keys as $keyInfo) {
                    $ttlValue = $transient->ttl($keyInfo['fullKey']);
                    $ttlDisplay = match (true) {
                        $ttlValue === -1 => 'permanent',
                        $ttlValue === -2 => 'expired',
                        is_int($ttlValue) => $ttlValue . 's',
                        default => 'unknown',
                    };
                    $ttlRows[] = [$keyInfo['key'], $ttlDisplay];
                }
            }
            unset($transient);

            // Display keys
            $this->console->writeLn(sprintf('Found %d cache key(s):', count($keys)));
            $this->console->writeLn();

            if ($showTtl) {
                $this->console->table(['KEY', 'TTL'], $ttlRows);
            } else {
                // Simple list without TTL
                foreach ($keys as $keyInfo) {
                    $this->console->writeLn('  ' . $keyInfo['key']);
                }
            }

            return 0;
        } catch (CallInPoolException|PoolNotFoundException) {
            return $this->console->error('Redis connection not configured for cache. Set Redis client URI to use cache:list.');
        } catch (Throwable $e) {
            return $this->console->error('Failed to list cache keys: {message}', [
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Clear the injected cache. The listing prefix does not override its namespace.
     */
    public function clearAction(): int
    {
        try {
            if (!$this->cache->clear()) {
                return $this->console->error('Failed to clear cache.');
            }
            $this->console->writeLn('Cache cleared successfully.');
            return 0;
        } catch (Throwable $e) {
            return $this->console->error('Failed to clear cache: {message}', [
                'message' => $e->getMessage(),
            ]);
        }
    }
}
