<?php
declare(strict_types=1);

namespace MuchoCore\Universe;

use InvalidArgumentException;
use RuntimeException;

final class Catalog
{
    private const MAX_PEERS = 32;
    private const PAGE_SIZE = 25;
    private string $directory;
    private array $peers = [];

    public function __construct(string $directory)
    {
        $path = realpath($directory);
        $root = dirname(__DIR__, 2);
        // Keep state outside the web root, or in the protected storage tree.
        if ($path === false || !is_dir($path) || $path === $root
            || (str_starts_with($path, $root . '/') && !str_starts_with($path, $root . '/storage/'))) {
            throw new RuntimeException('invalid_catalog_directory');
        }
        $this->directory = $path;
        $raw = $this->read($path . '/peers.json', Snapshot::MAX_BODY);
        $entries = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($entries) || !array_is_list($entries) || count($entries) > self::MAX_PEERS) {
            throw new RuntimeException('invalid_peer_registry');
        }
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                throw new RuntimeException('invalid_peer_registry');
            }
            $key = Snapshot::decode($entry['public_key'] ?? null, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
            $name = $entry['name'] ?? null;
            $origin = $entry['origin'] ?? null;
            if (strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                || !is_string($name) || $name === '' || strlen($name) > 128
                || preg_match('/\p{Cc}/u', $name) !== 0
                || !is_string($origin) || strlen($origin) > 253
                || !preg_match('~\Ahttps://(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z~i', $origin)) {
                throw new RuntimeException('invalid_peer_registry');
            }
            $id = hash('sha256', $key);
            if (isset($this->peers[$id])) {
                throw new RuntimeException('duplicate_peer');
            }
            $this->peers[$id] = ['key' => $key, 'name' => $name, 'origin' => $origin];
        }
    }

    public function publish(array $envelope, int $now): array
    {
        $snapshot = Snapshot::verify($envelope, $this->peers, $now);
        $id = $snapshot['peer_id'];
        $file = $this->directory . '/' . $id . '.json';
        $lock = fopen($file . '.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('catalog_lock_failed');
        }
        $temporary = null;
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('catalog_lock_failed');
            }
            if (is_file($file)) {
                $previous = json_decode($this->read($file, Snapshot::MAX_BODY), true, 16, JSON_THROW_ON_ERROR);
                if ($snapshot['issued_at'] <= $previous['issued_at']) {
                    throw new InvalidArgumentException('stale_snapshot');
                }
            }
            $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $temporary = tempnam($this->directory, 'snapshot-');
            if ($temporary === false || strlen($encoded) > Snapshot::MAX_BODY
                || file_put_contents($temporary, $encoded) !== strlen($encoded)
                || !rename($temporary, $file)) {
                throw new RuntimeException('catalog_write_failed');
            }
            $temporary = null;
        } finally {
            if (is_string($temporary) && is_file($temporary)) {
                unlink($temporary);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return ['peer_id' => $id, 'accepted' => count($snapshot['levels'])];
    }

    public function search(string $query, int $page, int $now): array
    {
        $servers = [];
        $levels = [];
        foreach ($this->peers as $id => $peer) {
            $file = $this->directory . '/' . $id . '.json';
            if (!is_file($file)) {
                continue;
            }
            $snapshot = json_decode($this->read($file, Snapshot::MAX_BODY), true, 16, JSON_THROW_ON_ERROR);
            if ($snapshot['issued_at'] <= $now - Snapshot::TTL) {
                continue;
            }
            $server = ['id' => $id, 'name' => $peer['name'], 'origin' => $peer['origin']];
            $servers[] = $server + ['level_count' => count($snapshot['levels']), 'updated_at' => $snapshot['issued_at']];
            foreach ($snapshot['levels'] as $level) {
                $matches = $query === '' || (function_exists('mb_stripos')
                    ? mb_stripos($level['name'], $query, 0, 'UTF-8') !== false
                    : stripos($level['name'], $query) !== false);
                if ($matches) {
                    $levels[] = $level + [
                        'global_id' => $id . ':' . $level['id'],
                        'server' => $server,
                    ];
                }
            }
        }
        usort($levels, static fn(array $a, array $b): int =>
            ($b['stars'] <=> $a['stars']) ?: strcmp($a['global_id'], $b['global_id']));
        $offset = $page * self::PAGE_SIZE;
        return [
            'servers' => $servers,
            'levels' => array_slice($levels, $offset, self::PAGE_SIZE),
            'total' => count($levels),
            'page' => $page,
            'next_page' => $offset + self::PAGE_SIZE < count($levels) ? $page + 1 : null,
        ];
    }

    private function read(string $path, int $max): string
    {
        $raw = file_get_contents($path, false, null, 0, $max + 1);
        if ($raw === false || strlen($raw) > $max) {
            throw new RuntimeException('catalog_read_failed');
        }
        return $raw;
    }
}
