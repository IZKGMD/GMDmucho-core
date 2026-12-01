<?php
declare(strict_types=1);

/*
 * MuchoCore Music Upload
 * Copyright (C) 2026 IZK
 */

require_once __DIR__.'/bootstrap.php';

muchoV2RequireMethod('POST');

const MUSIC_DIR = MUCHO_V2_ROOT . '/storage/music-public';
const MUSIC_MAX = 20 * 1024 * 1024;
const MUSIC_COOLDOWN = 180;

try {
    $db = muchoV2Db();

    $request = \MuchoCore\Http\Request::fromGlobals();
    $accountId = $request->postInt(isset($_POST['account_id']) ? 'account_id' : 'accountID');
    $credential = $request->postString(isset($_POST['gjp2']) ? 'gjp2' : 'gjp');

    if ($accountId <= 0 || $credential === '') {
        muchoV2Fail('unauthorized',401);
    }

    $auth = new \MuchoCore\Account\AccountAuthenticator($db);
    $auth->authenticate($accountId, $credential);

    try {
        ['title' => $title, 'artist' => $artist, 'newgroundsId' => $newgroundsId, 'youtubeId' => $youtubeId]
            = \MuchoCore\Music\UploadMetadata::parse($_POST);
    } catch (InvalidArgumentException $error) {
        muchoV2Fail($error->getMessage(), 400);
    }

    if (!isset($_FILES['file'])) {
        muchoV2Fail('file_required',400);
    }

    $file = $_FILES['file'];

    if (!is_array($file) || ($file['error'] ?? -1) !== UPLOAD_ERR_OK
        || !is_int($file['size'] ?? null) || !is_string($file['tmp_name'] ?? null)) {
        muchoV2Fail('upload_failed',400);
    }

    $size = $file['size'];

    if ($size <= 0 || $size > MUSIC_MAX) {
        muchoV2Fail('file_too_large',413);
    }

    $tmp = $file['tmp_name'];

    if (!is_uploaded_file($tmp)) {
        muchoV2Fail('invalid_upload',400);
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);

    if (!in_array($mime,[
        'audio/mpeg',
        'audio/mp3',
        'audio/x-mpeg'
    ],true)) {
        muchoV2Fail('mp3_only',415);
    }

    $ip = muchoV2ClientIp();

    if (
        !is_dir(MUSIC_DIR) &&
        !mkdir(MUSIC_DIR,0770,true) &&
        !is_dir(MUSIC_DIR)
    ) {
        throw new RuntimeException('cannot_create_music_dir');
    }

    $db->beginTransaction();

    $q=$db->prepare("
        INSERT IGNORE INTO mucho_music_rate_limits
        (ip,last_upload_at)
        VALUES (?,NULL)
    ");
    $q->execute([$ip]);

    $q=$db->prepare("
        SELECT last_upload_at
        FROM mucho_music_rate_limits
        WHERE ip=?
        FOR UPDATE
    ");
    $q->execute([$ip]);

    $last=$q->fetchColumn();

    if ($last) {
        $elapsed=time()-strtotime((string)$last);

        if ($elapsed < MUSIC_COOLDOWN) {
            $remaining=MUSIC_COOLDOWN-$elapsed;
            $db->rollBack();

            if (PHP_SAPI !== 'cli') {
                header('Retry-After: '.$remaining);
            }

            muchoV2Send([
                'ok'=>false,
                'error'=>'music_rate_limited',
                'retry_after_seconds'=>$remaining
            ],429);
        }
    }

    $stored=bin2hex(random_bytes(20)).'.mp3';
    $target=MUSIC_DIR.'/'.$stored;

    if (!move_uploaded_file($tmp,$target)) {
        throw new RuntimeException('cannot_store_file');
    }

    chmod($target,0640);

    $baseUrl=trim(
        (string)(
            getenv('MUCHO_PUBLIC_URL')
            ?: getenv('MUCHO_ACCOUNT_URL')
            ?: ''
        )
    );

    if (
        $baseUrl === '' ||
        preg_match(
            '~^https://[A-Za-z0-9.-]+(?::\\d+)?$~',
            $baseUrl
        ) !== 1
    ) {
        @unlink($target);
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw new RuntimeException('trusted_public_url_required');
    }

    $baseUrl=rtrim($baseUrl,'/');

    $download=
        $baseUrl.
        '/music/'.
        rawurlencode($stored);

    try {
        $q=$db->prepare("
            INSERT INTO songs
            (
                name,
                author_id,
                author_name,
                size,
                download_url,
                is_verified,
                newgrounds_id,
                youtube_id
            )
            VALUES
            (
                :name,
                :author_id,
                :author,
                :size,
                :url,
                0,
                :newgrounds_id,
                :youtube_id
            )
        ");

        $q->execute([
            'name'=>$title,
            'author_id'=>$accountId,
            'author'=>$artist,
            'size'=>round($size/1024/1024,2),
            'url'=>$download,
            'newgrounds_id'=>$newgroundsId,
            'youtube_id'=>$youtubeId
        ]);

        $songId=(int)$db->lastInsertId();

        $q=$db->prepare("
            UPDATE mucho_music_rate_limits
            SET last_upload_at=NOW()
            WHERE ip=?
        ");
        $q->execute([$ip]);

        $db->commit();

    } catch(Throwable $e) {
        @unlink($target);

        if ($db->inTransaction()) {
            $db->rollBack();
        }

        throw $e;
    }

    muchoV2Send([
        'ok'=>true,
        'song'=>[
            'id'=>$songId,
            'name'=>$title,
            'artist'=>$artist,
            'size_mb'=>round($size/1024/1024,2),
            'download_url'=>$download
        ],
        'next_upload_seconds'=>180
    ],201);

} catch(Throwable $e) {

    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    error_log(
        '[Mucho Music] '.
        $e->getMessage()
    );

    muchoV2Fail('internal_error',500);
}
