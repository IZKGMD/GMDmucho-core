<?php
declare(strict_types=1);

namespace MuchoCore\Universe;

use InvalidArgumentException;
use PDO;

final class Snapshot
{
    public const MAX_LEVELS = 200;
    public const MAX_BODY = 131072;
    public const TTL = 1800;
    public const CLOCK_SKEW = 60;

    public static function export(PDO $db, string $secret, int $now): array
    {
        $rows = $db->query(
            'SELECT level_id, name, game_version, length, stars
             FROM levels
             WHERE is_deleted = 0 AND is_unlisted = 0 AND unlisted2 = 0
             ORDER BY level_id DESC LIMIT ' . self::MAX_LEVELS
        )->fetchAll(PDO::FETCH_ASSOC);
        return self::sign(self::publicMetadata($rows), $secret, $now);
    }

    public static function exportMegaSa1nt(PDO $db, string $secret, int $now): array
    {
        $rows = $db->query(
            'SELECT levelID AS level_id, levelName AS name, gameVersion AS game_version,
                    levelLength AS length, starStars AS stars
             FROM levels WHERE isDeleted = 0 AND unlisted = 0 AND unlisted2 = 0
             ORDER BY levelID DESC LIMIT ' . self::MAX_LEVELS
        )->fetchAll(PDO::FETCH_ASSOC);
        return self::sign(self::publicMetadata($rows), $secret, $now);
    }

    private static function publicMetadata(array $rows): array
    {
        $levels = [];
        foreach ($rows as $row) {
            $id = (int)$row['level_id'];
            $name = (string)$row['name'];
            $version = (int)$row['game_version'];
            $length = (int)$row['length'];
            $stars = (int)$row['stars'];
            if ($id < 1 || $id > 9007199254740991 || $name === '' || strlen($name) > 256
                || preg_match('/\p{Cc}/u', $name) !== 0 || $version < 0 || $version > 1000
                || $length < 0 || $length > 5 || $stars < 0 || $stars > 1000000) {
                continue;
            }
            $levels[] = [
                'id' => $id,
                'name' => $name,
                'game_version' => $version,
                'length' => $length,
                'stars' => $stars,
            ];
        }
        return $levels;
    }

    private static function sign(array $levels, string $secret, int $now): array
    {
        $public = sodium_crypto_sign_publickey_from_secretkey($secret);
        $payload = json_encode([
            'version' => 1,
            'peer_id' => hash('sha256', $public),
            'issued_at' => $now,
            'levels' => $levels,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return [
            'payload' => base64_encode($payload),
            'signature' => base64_encode(sodium_crypto_sign_detached($payload, $secret)),
        ];
    }

    public static function verify(array $envelope, array $peers, int $now): array
    {
        $payload = self::decode($envelope['payload'] ?? null, self::MAX_BODY);
        $signature = self::decode($envelope['signature'] ?? null, SODIUM_CRYPTO_SIGN_BYTES);
        $data = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
        $id = $data['peer_id'] ?? null;
        if (!is_string($id) || !isset($peers[$id])) {
            throw new InvalidArgumentException('unknown_peer');
        }
        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($signature, $payload, $peers[$id]['key'])) {
            throw new InvalidArgumentException('invalid_signature');
        }
        $issued = $data['issued_at'] ?? null;
        if (($data['version'] ?? null) !== 1 || !is_int($issued)
            || $issued > $now + self::CLOCK_SKEW || $issued <= $now - self::TTL
            || !is_array($data['levels'] ?? null) || !array_is_list($data['levels'])
            || count($data['levels']) > self::MAX_LEVELS) {
            throw new InvalidArgumentException('invalid_snapshot');
        }
        $levels = [];
        foreach ($data['levels'] as $level) {
            if (!is_array($level)) {
                throw new InvalidArgumentException('invalid_level');
            }
            $idValue = $level['id'] ?? null;
            $name = $level['name'] ?? null;
            if (!is_int($idValue) || $idValue < 1 || $idValue > 9007199254740991 || isset($levels[$idValue])
                || !is_string($name) || $name === '' || strlen($name) > 256
                || preg_match('/\p{Cc}/u', $name) !== 0) {
                throw new InvalidArgumentException('invalid_level');
            }
            foreach (['game_version' => 1000, 'length' => 5, 'stars' => 1000000] as $field => $max) {
                if (!is_int($level[$field] ?? null) || $level[$field] < 0 || $level[$field] > $max) {
                    throw new InvalidArgumentException('invalid_level');
                }
            }
            $levels[$idValue] = [
                'id' => $idValue, 'name' => $name,
                'game_version' => $level['game_version'],
                'length' => $level['length'], 'stars' => $level['stars'],
            ];
        }
        return ['peer_id' => $id, 'issued_at' => $issued, 'levels' => array_values($levels)];
    }

    public static function decode(mixed $value, int $max): string
    {
        if (!is_string($value) || strlen($value) > 4 * (int)ceil($max / 3)) {
            throw new InvalidArgumentException('invalid_encoding');
        }
        $decoded = base64_decode($value, true);
        if ($decoded === false || strlen($decoded) > $max || base64_encode($decoded) !== $value) {
            throw new InvalidArgumentException('invalid_encoding');
        }
        return $decoded;
    }
}
