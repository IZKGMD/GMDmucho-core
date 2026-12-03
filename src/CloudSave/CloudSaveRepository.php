<?php

declare(strict_types=1);

namespace MuchoCore\CloudSave;

use MuchoCore\Core\Environment;
use PDO;
use RuntimeException;
use Throwable;

/*
 * MuchoCore Secure Cloud Save Repository
 * Copyright (C) 2026 IZK
 */
final readonly class CloudSaveRepository
{
    private const KEY_FILE =
        '/var/lib/muchocore/cloudsave.key';

    private const HISTORY_LIMIT = 5;

    public function __construct(
        private PDO $db
    ) {}


    public function save(int $accountId, string $saveData): int
    {
        return $this->write($accountId, $saveData);
    }

    /** Metadata only; never return encrypted or decrypted payloads to the portal. */
    public function revisions(int $accountId): array
    {
        $stmt = $this->prepare('SELECT revision,size_bytes,backed_up_at,1 AS is_current
            FROM mucho_cloud_saves WHERE account_id=:current_account
            UNION ALL
            SELECT revision,size_bytes,original_backed_up_at,0 AS is_current
            FROM mucho_cloud_save_revisions WHERE account_id=:history_account
            ORDER BY is_current DESC,revision DESC LIMIT 6');
        $this->execute($stmt, ['current_account'=>$accountId,'history_account'=>$accountId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function restore(int $accountId, int $revision, int $expectedCurrent, string $credentialVersion): int
    {
        if ($revision <= 0 || $expectedCurrent <= 0 || $revision >= $expectedCurrent
            || preg_match('/^[a-f0-9]{64}$/D', $credentialVersion) !== 1) {
            throw new RuntimeException('Invalid cloud save revision.');
        }
        return $this->write($accountId, '', $revision, $expectedCurrent, $credentialVersion);
    }

    private function write(int $accountId, string $saveData, int $restoreRevision = 0,
        int $expectedCurrent = 0, string $credentialVersion = ''): int
    {

        // Only encrypt a new revision. Duplicate backups verify the stored
        // ciphertext first, avoiding another large payload allocation.
        if ($this->db->inTransaction()) {
            throw new RuntimeException('Cloud save requires its own transaction.');
        }
        if (!$this->db->beginTransaction()) {
            throw new RuntimeException('Unable to begin cloud save transaction.');
        }

        try {

            // The cloud-save row does not exist on a first backup.
            // Lock its existing parent account so two concurrent first saves
            // cannot both choose revision 1 and silently overwrite each other.
            $owner=$this->prepare(
                'SELECT account_id FROM accounts WHERE account_id=:account FOR UPDATE'
            );
            $this->execute($owner, ['account'=>$accountId]);
            if ($owner->fetchColumn() === false) {
                throw new RuntimeException('Cloud save account not found.');
            }

            $q=$this->prepare("
                SELECT
                    account_id,
                    ciphertext,
                    nonce,
                    auth_tag,
                    sha256,
                    size_bytes,
                    revision,
                    backed_up_at

                FROM mucho_cloud_saves

                WHERE account_id=:account

                FOR UPDATE
            ");

            $this->execute($q, [
                'account'=>$accountId
            ]);

            $old=$q->fetch(PDO::FETCH_ASSOC);

            if ($restoreRevision > 0) {
                // The account row is already locked by this transaction.
                $identity = $this->prepare('SELECT password_hash,gjp2_hash,is_active,is_banned
                    FROM accounts WHERE account_id=:account FOR UPDATE');
                $this->execute($identity, ['account'=>$accountId]);
                $account = $identity->fetch(PDO::FETCH_ASSOC);
                $identity->closeCursor();
                if (!$account || (int)$account['is_active'] !== 1 || (int)$account['is_banned'] !== 0
                    || !hash_equals(hash('sha256', (string)$account['password_hash']."\0".(string)$account['gjp2_hash']), $credentialVersion)) {
                    throw new RuntimeException('Player session is no longer valid.');
                }
                if (!$old || (int)$old['revision'] !== $expectedCurrent) {
                    throw new RuntimeException('Current save changed; refresh the revision list.');
                }
                $source = $this->prepare('SELECT ciphertext,nonce,auth_tag,sha256,size_bytes
                    FROM mucho_cloud_save_revisions WHERE account_id=:account AND revision=:revision FOR UPDATE');
                $this->execute($source, ['account'=>$accountId,'revision'=>$restoreRevision]);
                $row = $source->fetch(PDO::FETCH_ASSOC);
                $source->closeCursor();
                if (!$row) {
                    throw new RuntimeException('Cloud save revision not found.');
                }
                $saveData = $this->decrypt((string)$row['ciphertext'], (string)$row['nonce'], (string)$row['auth_tag']);
                if ($saveData === '' || strlen($saveData) !== (int)$row['size_bytes']
                    || !hash_equals((string)$row['sha256'], hash('sha256',$saveData))) {
                    throw new RuntimeException('Cloud save revision failed integrity verification.');
                }
                unset($row);
            }
            $hash = hash('sha256', $saveData);
            $size = strlen($saveData);



            /*
             * Identical cloud save:
             * don't create useless history revision.
             */
            if(
                $old &&
                hash_equals(
                    (string)$old['sha256'],
                    $hash
                )
            ){

                // A matching checksum alone does not prove that the
                // encrypted save is readable. Never acknowledge a duplicate
                // when its GCM envelope, checksum or size is damaged, or
                // when the configured encryption key has changed.
                $storedPlain=$this->decrypt(
                    (string)$old['ciphertext'],
                    (string)$old['nonce'],
                    (string)$old['auth_tag']
                );

                if (
                    strlen($storedPlain)!==(int)$old['size_bytes'] ||
                    strlen($storedPlain)!==$size ||
                    !hash_equals($hash,hash('sha256',$storedPlain))
                ) {
                    throw new RuntimeException(
                        'Existing cloud save revision failed integrity verification.'
                    );
                }
                unset($storedPlain);

                $touch=$this->prepare("
                    UPDATE mucho_cloud_saves

                    SET backed_up_at=CURRENT_TIMESTAMP

                    WHERE account_id=:account
                ");

                $this->execute($touch, [
                    'account'=>$accountId
                ]);

                $revision=(int)$old['revision'];

                $this->commit();

                return $revision;
            }


            $revision=1;


            if($old){

                $revision=
                    (int)$old['revision']+1;


                $archive=$this->prepare("
                    INSERT INTO
                    mucho_cloud_save_revisions
                    (
                        account_id,
                        revision,
                        ciphertext,
                        nonce,
                        auth_tag,
                        sha256,
                        size_bytes,
                        original_backed_up_at
                    )
                    VALUES
                    (
                        :account,
                        :revision,
                        :ciphertext,
                        :nonce,
                        :tag,
                        :sha256,
                        :size,
                        :backed_up
                    )
                ");


                $this->execute($archive, [
                    'account'=>$accountId,
                    'revision'=>(int)$old['revision'],
                    'ciphertext'=>$old['ciphertext'],
                    'nonce'=>$old['nonce'],
                    'tag'=>$old['auth_tag'],
                    'sha256'=>$old['sha256'],
                    'size'=>(int)$old['size_bytes'],
                    'backed_up'=>$old['backed_up_at'],
                ]);
            }


            $encrypted=$this->encrypt($saveData);

            $upsert=$this->prepare("
                INSERT INTO mucho_cloud_saves
                (
                    account_id,
                    ciphertext,
                    nonce,
                    auth_tag,
                    sha256,
                    size_bytes,
                    revision,
                    backed_up_at
                )
                VALUES
                (
                    :account,
                    :ciphertext,
                    :nonce,
                    :tag,
                    :sha256,
                    :size,
                    :revision,
                    CURRENT_TIMESTAMP
                )

                ON DUPLICATE KEY UPDATE

                    ciphertext=VALUES(ciphertext),
                    nonce=VALUES(nonce),
                    auth_tag=VALUES(auth_tag),
                    sha256=VALUES(sha256),
                    size_bytes=VALUES(size_bytes),
                    revision=VALUES(revision),
                    backed_up_at=CURRENT_TIMESTAMP
            ");


            $this->bind($upsert, 
                ':account',
                $accountId,
                PDO::PARAM_INT
            );

            $this->bind($upsert, 
                ':ciphertext',
                $encrypted['ciphertext'],
                PDO::PARAM_LOB
            );

            $this->bind($upsert, 
                ':nonce',
                $encrypted['nonce'],
                PDO::PARAM_LOB
            );

            $this->bind($upsert, 
                ':tag',
                $encrypted['tag'],
                PDO::PARAM_LOB
            );

            $this->bind($upsert, 
                ':sha256',
                $hash
            );

            $this->bind($upsert, 
                ':size',
                $size,
                PDO::PARAM_INT
            );

            $this->bind($upsert, 
                ':revision',
                $revision,
                PDO::PARAM_INT
            );

            $this->execute($upsert);


            /*
             * Keep precisely five previous revisions, including after
             * migrating unusually long legacy histories. Only the revision
             * numbers of the newest five rows need to be read.
             */
            $history=$this->prepare("
                SELECT revision
                FROM mucho_cloud_save_revisions
                WHERE account_id=:account
                ORDER BY revision DESC
                LIMIT 5
            ");
            $this->execute($history, ['account'=>$accountId]);
            $revisions=array_map(
                'intval',
                $history->fetchAll(PDO::FETCH_COLUMN)
            );

            if (count($revisions) === self::HISTORY_LIMIT) {
                $delete=$this->prepare("
                    DELETE FROM mucho_cloud_save_revisions
                    WHERE account_id=:account
                      AND revision<:oldest
                ");
                $this->execute($delete, [
                    'account'=>$accountId,
                    'oldest'=>min($revisions),
                ]);
            }

            $this->commit();

            return $revision;

        } catch(Throwable $e) {

            if($this->db->inTransaction()){
                $this->db->rollBack();
            }

            throw $e;
        }
    }


    public function load(
        int $accountId
    ): ?string {

        $q=$this->prepare("
            SELECT
                ciphertext,
                nonce,
                auth_tag,
                sha256,
                size_bytes

            FROM mucho_cloud_saves

            WHERE account_id=:account

            LIMIT 1
        ");

        $this->execute($q, [
            'account'=>$accountId
        ]);

        $row=$q->fetch(PDO::FETCH_ASSOC);

        if(!$row){
            return null;
        }


        $plain=$this->decrypt(
            (string)$row['ciphertext'],
            (string)$row['nonce'],
            (string)$row['auth_tag']
        );


        if(
            strlen($plain)!==(int)$row['size_bytes']
        ){
            throw new RuntimeException(
                'Cloud save size integrity failure.'
            );
        }


        if(
            !hash_equals(
                (string)$row['sha256'],
                hash('sha256',$plain)
            )
        ){
            throw new RuntimeException(
                'Cloud save checksum failure.'
            );
        }


        return $plain;
    }


    private function prepare(string $sql): \PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            throw new RuntimeException('Unable to prepare cloud save statement.');
        }
        return $stmt;
    }

    private function execute(\PDOStatement $stmt, array $params = []): void
    {
        if (!($params === [] ? $stmt->execute() : $stmt->execute($params))) {
            throw new RuntimeException('Unable to execute cloud save statement.');
        }
    }

    private function bind(\PDOStatement $stmt, string $name, $value, int $type = PDO::PARAM_STR): void
    {
        if (!$stmt->bindValue($name, $value, $type)) {
            throw new RuntimeException('Unable to bind cloud save value.');
        }
    }

    private function commit(): void
    {
        if (!$this->db->commit()) {
            throw new RuntimeException('Unable to commit cloud save transaction.');
        }
    }

    private function encrypt(
        string $plain
    ): array {

        $key=$this->key();

        $nonce=random_bytes(12);
        $tag='';


        $ciphertext=openssl_encrypt(
            $plain,
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            '',
            16
        );


        if(
            $ciphertext===false ||
            strlen($tag)!==16
        ){
            throw new RuntimeException(
                'Cloud save encryption failed.'
            );
        }


        return [
            'ciphertext'=>$ciphertext,
            'nonce'=>$nonce,
            'tag'=>$tag,
        ];
    }


    private function decrypt(
        string $ciphertext,
        string $nonce,
        string $tag
    ): string {

        if(
            strlen($nonce)!==12 ||
            strlen($tag)!==16
        ){
            throw new RuntimeException(
                'Invalid cloud save cryptographic metadata.'
            );
        }


        $plain=openssl_decrypt(
            $ciphertext,
            'aes-256-gcm',
            $this->key(),
            OPENSSL_RAW_DATA,
            $nonce,
            $tag
        );


        if($plain===false){
            throw new RuntimeException(
                'Cloud save decryption failed.'
            );
        }


        return $plain;
    }


    /**
     * VPS deployments keep the key in a protected Docker volume. The
     * no-Docker shared-hosting installer instead creates config/cloudsave.key.
     * Never generate a new key here: rotating it would make old saves unreadable.
     */
    private function keyPath(): string
    {
        $configured = trim((string)(
            Environment::get('MUCHO_CLOUDSAVE_KEY_FILE', '') ?? ''
        ));

        if ($configured !== '') {
            if (
                !str_starts_with($configured, '/') ||
                preg_match('/[\x00-\x1F\x7F]/', $configured) === 1
            ) {
                throw new RuntimeException(
                    'Cloud save key path must be an absolute private filesystem path.'
                );
            }

            return $configured;
        }

        if (Environment::get('MUCHO_SHARED_HOSTING', '0') === '1') {
            return dirname(__DIR__, 2) . '/config/cloudsave.key';
        }

        return self::KEY_FILE;
    }

    private function key(): string
    {
        $raw = @file_get_contents($this->keyPath());

        if($raw===false){
            throw new RuntimeException(
                'Cloud save key unavailable.'
            );
        }


        $encoded = trim($raw);

        // Accept both canonical Base64 keys and legacy 64-character HEX
        // keys. Some early VPS bootstrap flows generated HEX; decoding it
        // as Base64 yields 48 bytes and breaks every Cloud Save operation.
        $key = preg_match('/\\A[a-f0-9]{64}\\z/i', $encoded) === 1
            ? hex2bin($encoded)
            : base64_decode($encoded, true);

        if (!is_string($key) || strlen($key) !== 32) {
            throw new RuntimeException(
                'Invalid cloud save key.'
            );
        }


        return $key;
    }
}
