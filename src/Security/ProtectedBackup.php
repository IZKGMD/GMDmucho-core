<?php

declare(strict_types=1);

namespace MuchoCore\Security;

use RuntimeException;

final class ProtectedBackup
{
    private const MAGIC = "MCBACKUP\0\x01";
    private const CHUNK_BYTES = 1048576;
    private const KEY_ID_BYTES = 16;
    private const KEY_FILE_MAX = 128;

    public static function generateKey(string $path): void
    {
        self::requireSodium();
        $path = self::outputPath($path);
        self::assertPrivateKeyPath($path);
        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        try {
            self::atomicOutput($path, static function ($out) use ($key): void {
                self::writeAll($out, base64_encode($key) . "\n");
            });
        } finally {
            sodium_memzero($key);
        }
    }

    public static function encrypt(string $keyPath, string $inputPath, string $outputPath): void
    {
        self::requireSodium();
        $key = self::readKey($keyPath);
        try {
            $input = self::openInput($inputPath);
            try {
                self::atomicOutput(self::outputPath($outputPath), static function ($out) use ($input, $key): void {
                    [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
                    $aad = self::MAGIC . self::keyId($key) . $header;
                    try {
                        self::writeAll($out, $aad);
                        while (!feof($input)) {
                            $chunk = fread($input, self::CHUNK_BYTES);
                            if ($chunk === false || ($chunk === '' && !feof($input))) {
                                throw new RuntimeException('Cannot read backup input.');
                            }
                            if ($chunk !== '') {
                                self::writeRecord($out, sodium_crypto_secretstream_xchacha20poly1305_push(
                                    $state, $chunk, $aad, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE
                                ));
                            }
                        }
                        self::writeRecord($out, sodium_crypto_secretstream_xchacha20poly1305_push(
                            $state, '', $aad, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                        ));
                    } finally {
                        sodium_memzero($state);
                    }
                });
            } finally {
                fclose($input);
            }
        } finally {
            sodium_memzero($key);
        }
    }

    public static function decrypt(string $keyPath, string $inputPath, string $outputPath): void
    {
        self::requireSodium();
        $key = self::readKey($keyPath);
        try {
            $input = self::openInput($inputPath);
            try {
                $prefix = self::readExact($input, strlen(self::MAGIC) + self::KEY_ID_BYTES);
                if (!hash_equals(self::MAGIC . self::keyId($key), $prefix)) {
                    throw new RuntimeException('Unsupported backup format or incorrect key.');
                }
                $header = self::readExact($input, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
                $aad = $prefix . $header;
                self::atomicOutput(self::outputPath($outputPath), static function ($out) use ($input, $key, $header, $aad): void {
                    $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
                    try {
                        $overhead = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
                        while (true) {
                            $length = unpack('Nlength', self::readExact($input, 4))['length'];
                            if ($length < $overhead || $length > self::CHUNK_BYTES + $overhead) {
                                throw new RuntimeException('Invalid encrypted backup record length.');
                            }
                            $record = self::readExact($input, $length);
                            $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $record, $aad);
                            if ($result === false) {
                                throw new RuntimeException('Backup authentication failed.');
                            }
                            [$plain, $tag] = $result;
                            if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                                if ($plain !== '' || fread($input, 1) !== '' || !feof($input)) {
                                    throw new RuntimeException('Invalid end of encrypted backup.');
                                }
                                break;
                            }
                            if ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE || $plain === '') {
                                throw new RuntimeException('Unexpected encrypted backup record.');
                            }
                            self::writeAll($out, $plain);
                        }
                    } finally {
                        sodium_memzero($state);
                    }
                });
            } finally {
                fclose($input);
            }
        } finally {
            sodium_memzero($key);
        }
    }

    private static function requireSodium(): void
    {
        if (!function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            throw new RuntimeException('Protected backups require PHP with Sodium secretstream support.');
        }
    }

    private static function keyId(string $key): string
    {
        return substr(hash_hmac('sha256', 'muchoprotect/backup-key-id/v1', $key, true), 0, self::KEY_ID_BYTES);
    }

    private static function readKey(string $path): string
    {
        $resolved = realpath($path);
        if ($resolved === false) {
            throw new RuntimeException('Backup key is unavailable.');
        }
        self::assertPrivateKeyPath($resolved);
        $input = self::openInput($path);
        try {
            $stat = fstat($input);
            if ($stat === false || ($stat['mode'] & 0077) !== 0 || $stat['size'] > self::KEY_FILE_MAX) {
                throw new RuntimeException('Backup key must be owner-only and contain exactly one base64 key.');
            }
            $encoded = stream_get_contents($input, self::KEY_FILE_MAX + 1);
            if ($encoded === false || strlen($encoded) > self::KEY_FILE_MAX) {
                throw new RuntimeException('Invalid backup key file.');
            }
            $encoded = rtrim($encoded, "\r\n");
            $key = base64_decode($encoded, true);
            if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES
                || base64_encode($key) !== $encoded) {
                throw new RuntimeException('Invalid backup key file.');
            }
            return $key;
        } finally {
            fclose($input);
        }
    }

    private static function assertPrivateKeyPath(string $path): void
    {
        $root = realpath(dirname(__DIR__, 2));
        if ($root === false || $path === $root || str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Store the backup key outside the application directory.');
        }
    }

    private static function outputPath(string $path): string
    {
        $dir = realpath(dirname($path));
        $name = basename($path);
        if ($dir === false || !is_dir($dir) || $name === '' || $name === '.' || $name === '..') {
            throw new RuntimeException('Output directory must already exist.');
        }
        $public = realpath(dirname(__DIR__, 2) . '/public');
        if ($public !== false && ($dir === $public || str_starts_with($dir, $public . DIRECTORY_SEPARATOR))) {
            throw new RuntimeException('Protected backup output must not be stored in public.');
        }
        return $dir . DIRECTORY_SEPARATOR . $name;
    }

    private static function openInput(string $path)
    {
        if (is_link($path) || !is_file($path)) {
            throw new RuntimeException('Input must be a regular, non-symlink file.');
        }
        $input = @fopen($path, 'rb');
        if ($input === false) {
            throw new RuntimeException('Cannot open input file.');
        }
        $stat = fstat($input);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            fclose($input);
            throw new RuntimeException('Input must be a regular file.');
        }
        return $input;
    }

    private static function atomicOutput(string $path, callable $writer): void
    {
        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException('Refusing to overwrite an existing output.');
        }
        $temp = dirname($path) . '/.mucho-protect-' . bin2hex(random_bytes(16)) . '.partial';
        $oldMask = umask(0077);
        try {
            $out = @fopen($temp, 'x+b');
        } finally {
            umask($oldMask);
        }
        if ($out === false) {
            throw new RuntimeException('Cannot create private temporary output.');
        }
        try {
            if (!chmod($temp, 0600)) {
                throw new RuntimeException('Cannot restrict output permissions.');
            }
            $writer($out);
            if (!fflush($out) || (function_exists('fsync') && !fsync($out))) {
                throw new RuntimeException('Cannot flush backup output.');
            }
            if (!fclose($out)) {
                throw new RuntimeException('Cannot close backup output.');
            }
            $out = null;
            if (!@link($temp, $path)) {
                throw new RuntimeException('Cannot publish output without overwriting an existing file.');
            }
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
            @unlink($temp);
        }
    }

    private static function readExact($input, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $part = fread($input, $length - strlen($data));
            if ($part === false || $part === '') {
                throw new RuntimeException('Encrypted backup is incomplete.');
            }
            $data .= $part;
        }
        return $data;
    }

    private static function writeRecord($out, string $record): void
    {
        self::writeAll($out, pack('N', strlen($record)));
        self::writeAll($out, $record);
    }

    private static function writeAll($out, string $data): void
    {
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $written = fwrite($out, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Cannot write backup output.');
            }
            $offset += $written;
        }
    }
}
