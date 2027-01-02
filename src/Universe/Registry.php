<?php
declare(strict_types=1);

namespace MuchoCore\Universe;

use RuntimeException;
use MuchoCore\Core\Environment;

final class Registry
{
    public static function directory(): string
    {
        $configured = Environment::get('MUCHO_UNIVERSE_DIR', '') ?? '';
        if ($configured !== '') {
            return $configured;
        }
        return is_dir('/var/lib/muchocore') ? '/var/lib/muchocore/universe'
            : dirname(__DIR__, 2) . '/storage/universe';
    }

    public static function enabled(): bool
    {
        return is_file(self::directory() . '/peers.json');
    }

    public static function initialize(): void
    {
        $directory = self::directory();
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create private universe storage.');
        }
        self::locked(static function (string $path): void {
            if (!is_file($path . '/peers.json')) {
                self::write($path, []);
            }
        });
    }

    public static function peers(): array
    {
        $path = self::directory();
        new Catalog($path);
        return self::read($path);
    }

    public static function add(string $name, string $origin, string $key): void
    {
        self::locked(static function (string $path) use ($name, $origin, $key): void {
            $entries = self::read($path);
            $decoded = Snapshot::decode($key, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
            if (strlen($decoded) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                || $name === '' || strlen($name) > 128 || preg_match('/\p{Cc}/u', $name) !== 0
                || !Publisher::validOrigin($origin) || count($entries) >= 32) {
                throw new RuntimeException('Invalid server details or directory full.');
            }
            foreach ($entries as $entry) {
                if ($entry['public_key'] === $key) {
                    throw new RuntimeException('Server already registered.');
                }
            }
            $entries[] = ['name' => $name, 'origin' => $origin, 'public_key' => $key];
            self::write($path, $entries);
        });
    }

    public static function remove(string $key): void
    {
        self::locked(static function (string $path) use ($key): void {
            $entries = self::read($path);
            $entries = array_values(array_filter($entries,
                static fn(array $entry): bool => $entry['public_key'] !== $key));
            self::write($path, $entries);
        });
    }

    private static function read(string $path): array
    {
        $data = file_get_contents($path . '/peers.json', false, null, 0, Snapshot::MAX_BODY + 1);
        if ($data === false || strlen($data) > Snapshot::MAX_BODY) {
            throw new RuntimeException('Invalid peer registry.');
        }
        $entries = json_decode($data, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($entries) || !array_is_list($entries)) {
            throw new RuntimeException('Invalid peer registry.');
        }
        return $entries;
    }

    private static function locked(callable $operation): void
    {
        $path = realpath(self::directory());
        $root = dirname(__DIR__, 2);
        if ($path === false || $path === $root
            || (str_starts_with($path, $root . '/') && !str_starts_with($path, $root . '/storage/'))) {
            throw new RuntimeException('Invalid private universe storage.');
        }
        $lock = fopen($path . '/registry.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot lock registry.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot lock registry.');
            }
            if (is_file($path . '/peers.json')) {
                new Catalog($path);
            }
            $operation($path);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function write(string $path, array $entries): void
    {
        $data = json_encode($entries, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $temporary = tempnam($path, 'registry-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot write registry.');
        }
        try {
            if (file_put_contents($temporary, $data) !== strlen($data)
                || !rename($temporary, $path . '/peers.json')) {
                throw new RuntimeException('Cannot write registry.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
