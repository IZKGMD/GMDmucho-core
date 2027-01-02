<?php
declare(strict_types=1);

namespace MuchoCore\Universe;

use PDO;
use RuntimeException;

final class Publisher
{
    public function __construct(private string $directory)
    {
        if (!extension_loaded('sodium') || !is_dir($directory)) {
            throw new RuntimeException('Private publisher storage and sodium are required.');
        }
    }

    public static function validOrigin(string $origin): bool
    {
        return strlen($origin) <= 253
            && preg_match('~\Ahttps://(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z~i', $origin) === 1;
    }

    public function generate(): void
    {
        $file = $this->directory . '/publisher.key';
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $old = umask(0077);
        try {
            $handle = fopen($file, 'x');
            if ($handle === false) {
                throw new RuntimeException('Signing key already exists or storage is not writable.');
            }
            try {
                $encoded = base64_encode($secret);
                if (fwrite($handle, $encoded) !== strlen($encoded)) {
                    throw new RuntimeException('Cannot write signing key.');
                }
            } finally {
                fclose($handle);
            }
        } finally {
            umask($old);
            sodium_memzero($secret);
            sodium_memzero($pair);
        }
    }

    public function publicKey(): string
    {
        $secret = $this->secret();
        try {
            return base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret));
        } finally {
            sodium_memzero($secret);
        }
    }

    public function snapshot(PDO $db, bool $mega = false): string
    {
        $secret = $this->secret();
        try {
            return json_encode($mega ? Snapshot::exportMegaSa1nt($db, $secret, time())
                : Snapshot::export($db, $secret, time()), JSON_THROW_ON_ERROR);
        } finally {
            sodium_memzero($secret);
        }
    }

    private function secret(): string
    {
        $file = $this->directory . '/publisher.key';
        if (!is_file($file) || is_link($file) || (fileperms($file) & 0077) !== 0) {
            throw new RuntimeException('Generate a private signing key first.');
        }
        $raw = file_get_contents($file, false, null, 0, 256);
        $secret = Snapshot::decode($raw, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);
        if (strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('Invalid signing key.');
        }
        return $secret;
    }
}
