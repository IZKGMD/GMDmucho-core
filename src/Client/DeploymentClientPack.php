<?php

declare(strict_types=1);

namespace MuchoCore\Client;

use MuchoCore\Core\Environment;

use RuntimeException;

final class DeploymentClientPack
{
    public static function token(string $jobDir): string
    {
        $path = $jobDir . '/client-pack-token';

        if (is_file($path)) {
            $token = trim((string)file_get_contents($path));
            if (preg_match('/^[a-f0-9]{64}$/', $token) === 1) {
                return $token;
            }
        }

        $token = bin2hex(random_bytes(32));
        if (@file_put_contents($path, $token, LOCK_EX) === false) {
            throw new RuntimeException('Cannot create client pack token.');
        }

        @chmod($path, 0600);
        return $token;
    }

    public static function prepare(
        string $rootDir,
        string $jobDir,
        string $serverUrl,
        string $serverName = '',
        ?callable $heartbeat = null,
        bool $shared = false
    ): array {
        $server = WindowsClientPatcher::validateServerUrl($serverUrl);
        $serverName = trim($serverName);
        if ($serverName === '') {
            $serverName = trim((string)(Environment::get('MUCHO_SERVER_NAME', 'Mucho GDPS') ?? 'Mucho GDPS'));
        }
        /*
         * Prefer a persistent GD 2.209 base executable when supplied on the
         * VPS. Do not overwrite the tracked legacy GeometryDash.exe file.
         * The binary patcher selects exact-build 2.209 handling by SHA-256.
         */
        $windows2209Base = $rootDir . '/storage/client-sources/GeometryDash-2.209.exe';
        if (is_file($windows2209Base)) {
            if (!is_readable($windows2209Base)) {
                throw new RuntimeException('GD 2.209 base EXE exists but is not readable.');
            }
            if (!Gd2209Binary::supports($windows2209Base)) {
                throw new RuntimeException(
                    'GD 2.209 base EXE has an unexpected SHA-256. Refusing to silently use the older executable.'
                );
            }
            $sourceExe = $windows2209Base;
        } else {
            $sourceExe = $rootDir . '/GeometryDash.exe';
        }
        $sourceApk = self::androidSource($rootDir, $jobDir);

        if (!is_file($sourceExe) || !is_readable($sourceExe)) {
            throw new RuntimeException(
                'Built-in Geometry Dash Windows client is unavailable on this control server.'
            );
        }

        if (!is_file($sourceApk) || !is_readable($sourceApk)) {
            $candidates = self::androidSourceCandidates($rootDir);
            throw new RuntimeException(
                'Built-in Geometry Dash Android APK is unavailable. Checked: ' .
                implode(', ', $candidates) .
                '. Upload the base APK to patched/apk/ or set MUCHO_ANDROID_BASE_APK to a readable path inside the MuchoCore container.'
            );
        }

        $windowsSourceSha = hash_file('sha256', $sourceExe);
        $androidSourceSha = hash_file('sha256', $sourceApk);
        if (!is_string($windowsSourceSha) || !is_string($androidSourceSha)) {
            throw new RuntimeException('Cannot calculate the input client SHA-256 hashes.');
        }
        $packFiles = [
            __FILE__,
            __DIR__ . '/DeploymentClientFiles.php',
            __DIR__ . '/AndroidClientPatcher.php',
            __DIR__ . '/LegacyAndroidBuild.php',
            __DIR__ . '/WindowsClientPatcher.php',
            $rootDir . '/tools/client/Start-MuchoCore.ps1',
            $rootDir . '/tools/client/START-MuchoCore.cmd',
            $rootDir . '/patchers/android/legacy-windows/Start-GD.ps1',
        ];
        $cocos = $rootDir . '/patchers/android/legacy-custom-songs';
        $packFiles[] = $cocos . '/patch_apk.py';
        foreach (glob($cocos . '/android/src/space/muchogdps/legacysongs/*.java') ?: [] as $source) {
            $packFiles[] = $source;
        }
        $packHash = hash_init('sha256');
        foreach ($packFiles as $file) {
            if (is_readable($file)) {
                hash_update_file($packHash, $file);
            }
        }
        $sourceSha256 = [
            'windows' => $windowsSourceSha,
            'android' => $androidSourceSha,
            'pack_code' => hash_final($packHash),
        ];
        if ($shared) {
            $sourceSha256['target'] = '5v-shared';
        }

        $requirements = DeploymentClientFiles::load($rootDir);
        if ($shared && $requirements === null) {
            throw new RuntimeException('Configure the required client files before generating a verified 5v.pl pack.');
        }
        if ($requirements !== null) {
            $sourceSha256['required_files'] = $requirements['fingerprint'];
        }

        $lockPath = $jobDir . '/client-pack.lock';
        $lock = fopen($lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot create client pack lock.');
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot lock client pack generation.');
            }

            $manifestPath = $jobDir . '/client-pack.json';
            $existing = is_file($manifestPath)
                ? json_decode((string)file_get_contents($manifestPath), true)
                : null;

            if (self::canReuseClientPack($existing, $server, $sourceSha256)) {
                return $existing;
            }

            $windowsPath = $jobDir . '/GeometryDash-MuchoGDPS.exe';
            $androidPath = $jobDir . '/GeometryDash-MuchoGDPS.apk';
            $archivePath = $jobDir . '/MuchoGDPS-Client-Pack.zip';

            @unlink($windowsPath);
            @unlink($androidPath);
            @unlink($archivePath);

            $windows = WindowsClientPatcher::patchFile(
                $sourceExe,
                $windowsPath,
                $server
            );

            $android = DeploymentClientFiles::patchAndroid(
                $rootDir, $sourceApk, $androidPath, $server, $requirements, $heartbeat, shared: $shared
            );

            if ($requirements !== null) {
                try {
                    DeploymentClientFiles::verifyApk($androidPath, $requirements);
                } catch (\Throwable $error) {
                    @unlink($windowsPath);
                    @unlink($androidPath);
                    throw $error;
                }
            }

            $createdAt = gmdate('c');
            $publicManifest = [
                'patch_engine' => '2.0',
                'server_url' => $server,
                'server_name' => $serverName,
                'created_at' => $createdAt,
                'files' => [
                    [
                        'name' => 'android/GeometryDash-MuchoGDPS.apk',
                        'size' => (int)$android['output_size'],
                        'sha256' => (string)$android['output_sha256'],
                    ],
                ],
            ];

            $zip = new \ZipArchive();
            if ($zip->open($archivePath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Cannot create the client pack ZIP archive.');
            }

            try {
                if ($requirements !== null) {
                    foreach (DeploymentClientFiles::addWindows($zip, $rootDir, $windowsPath, $requirements, $server) as $file) {
                        $file['name'] = 'windows/' . $file['name'];
                        $publicManifest['files'][] = $file;
                    }
                } else {
                    $windowsEntry = 'windows/GeometryDash-MuchoGDPS.exe';
                    if (!$zip->addFile($windowsPath, $windowsEntry)) {
                        throw new RuntimeException('Cannot add the Windows client to the client pack ZIP.');
                    }
                    array_unshift($publicManifest['files'], [
                        'name' => $windowsEntry,
                        'size' => (int)$windows['output_size'],
                        'sha256' => (string)$windows['output_sha256'],
                    ]);
                }
                if (!$zip->addFile($androidPath, 'android/GeometryDash-MuchoGDPS.apk')) {
                    throw new RuntimeException('Cannot add the Android client to the client pack ZIP.');
                }
                if (is_array($android['legacy_build'] ?? null)) {
                    LegacyAndroidBuild::addWindowsLauncher(
                        $zip, 'windows-emulator/', $androidPath, $android['legacy_build'],
                        $rootDir . '/patchers/android/legacy-windows'
                    );
                }
                if (!$zip->addFromString(
                    'client-pack.json',
                    json_encode($publicManifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)
                )) {
                    throw new RuntimeException('Cannot add the client pack manifest to the ZIP archive.');
                }
            } catch (\Throwable $error) {
                $zip->unchangeAll();
                $zip->close();
                @unlink($archivePath);
                @unlink($windowsPath);
                @unlink($androidPath);
                throw $error;
            }
            if (!$zip->close()) {
                @unlink($archivePath);
                throw new RuntimeException('Cannot finalize client pack ZIP.');
            }

            $archiveSize = filesize($archivePath);
            $archiveSha256 = hash_file('sha256', $archivePath);
            if (
                $archiveSize === false ||
                $archiveSize < 1024 ||
                !is_string($archiveSha256) ||
                $archiveSha256 === ''
            ) {
                throw new RuntimeException('Generated client pack ZIP archive is invalid.');
            }

            $manifest = [
                'patch_engine' => '2.0',
                'server_url' => $server,
                'server_name' => $serverName,
                'created_at' => $createdAt,
                // Key the cached pack to the actual input binaries, not only
                // the server URL. Existing manifests without hashes expire.
                'source_sha256' => $sourceSha256,
                'verified_launch' => $requirements !== null,
                'windows' => [
                    'path' => $windowsPath,
                    'name' => 'GeometryDash-MuchoGDPS.exe',
                    'size' => (int)$windows['output_size'],
                    'sha256' => (string)$windows['output_sha256'],
                    'replacement_count' => (int)$windows['replacement_count'],
                ],
                'android' => [
                    'path' => $androidPath,
                    'name' => 'GeometryDash-MuchoGDPS.apk',
                    'size' => (int)$android['output_size'],
                    'sha256' => (string)$android['output_sha256'],
                    'replacement_count' => (int)$android['replacement_count'],
                    'server_plugin' => isset($requirements['cocos_library']) ? 'legacy-songs' : null,
                ],
                'archive' => [
                    'path' => $archivePath,
                    'name' => 'MuchoGDPS-Client-Pack.zip',
                    'size' => (int)$archiveSize,
                    'sha256' => $archiveSha256,
                ],
            ];

            file_put_contents(
                $manifestPath,
                json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
                LOCK_EX
            );
            @chmod($manifestPath, 0600);

            return $manifest;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * A cached pack must match both input clients. This prevents an EXE
     * upgrade from silently republishing the previous Windows build.
     *
     * @param array<string, mixed>|null $existing
     * @param array{windows:string,android:string} $sourceSha256
     */
    public static function canReuseClientPack(
        ?array $existing,
        string $server,
        array $sourceSha256
    ): bool {
        if (
            !is_array($existing) ||
            ($existing['server_url'] ?? null) !== $server ||
            ($existing['source_sha256']['windows'] ?? null) !== $sourceSha256['windows'] ||
            ($existing['source_sha256']['android'] ?? null) !== $sourceSha256['android'] ||
            ($existing['source_sha256']['required_files'] ?? null) !== ($sourceSha256['required_files'] ?? null) ||
            ($existing['source_sha256']['target'] ?? null) !== ($sourceSha256['target'] ?? null) ||
            ($existing['source_sha256']['pack_code'] ?? null) !== ($sourceSha256['pack_code'] ?? null)
        ) {
            return false;
        }

        foreach (['windows', 'android', 'archive'] as $type) {
            $entry = $existing[$type] ?? [];
            $path = $entry['path'] ?? null;
            $digest = $entry['sha256'] ?? null;
            if (!is_string($path) || !is_readable($path) || !is_file($path) ||
                !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest) ||
                @filesize($path) !== ($entry['size'] ?? null)) {
                return false;
            }
            $actual = hash_file('sha256', $path);
            if (!is_string($actual) || !hash_equals($digest, $actual)) {
                return false;
            }
        }

        return true;
    }

    public static function androidSource(string $rootDir, string $jobDir = ''): string
    {
        foreach (self::androidSourceCandidates($rootDir, $jobDir) as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * Return the ordered locations where the control plane may keep the
     * immutable Android base APK. Persistent control-storage locations survive
     * repository updates and are shared by VPS and shared-hosting workers.
     */
    public static function androidSourceCandidates(string $rootDir, string $jobDir = ''): array
    {
        $configured = trim((string)(Environment::get('MUCHO_ANDROID_BASE_APK', '') ?? ''));
        $filename = 'GeometryDash_2.2.13_MuchoGDPS_Unique_v2.apk';
        $candidates = [];

        if ($configured !== '') {
            $candidates[] = $configured;
        }

        if ($jobDir !== '') {
            $controlRoot = dirname(dirname($jobDir));
            $candidates[] = $controlRoot . '/client-sources/' . $filename;
        }

        $candidates[] = $rootDir . '/storage/client-sources/' . $filename;

        $dir = $rootDir . '/patched/apk';
        $candidates[] = $dir . '/' . $filename;

        foreach (glob($dir . '/*.apk') ?: [] as $path) {
            $candidates[] = (string)$path;
        }

        return array_values(array_unique($candidates));
    }

    public static function manifest(string $jobDir): array
    {
        $path = $jobDir . '/client-pack.json';
        $data = is_file($path)
            ? json_decode((string)file_get_contents($path), true)
            : null;

        if (!is_array($data)) {
            throw new RuntimeException('Client pack has not been prepared yet.');
        }

        return $data;
    }

    public static function stageShared(
        string $rootDir,
        string $jobDir,
        string $stage,
        string $server,
        string $serverName,
        callable $heartbeat
    ): void {
        $manifest = self::prepare($rootDir, $jobDir, $server, $serverName, $heartbeat, true);
        $directory = $stage . '/mc/storage/clients';
        if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot stage the 5v.pl client downloads.');
        }

        if (($manifest['android']['server_plugin'] ?? null) === 'legacy-songs') {
            $source = $rootDir . '/patchers/android/legacy-custom-songs/server/shared/mc';
            $catalogDir = $stage . '/mc/compat/php7';
            if (!is_dir($catalogDir) && !mkdir($catalogDir, 0700, true) && !is_dir($catalogDir)) {
                throw new RuntimeException('Cannot stage the PHP 7 song catalog directory.');
            }
            foreach (['legacy-songs.php', 'compat/php7/legacy-songs-library.php'] as $file) {
                if (!is_file($stage . '/mc/' . $file) && !copy($source . '/' . $file, $stage . '/mc/' . $file)) {
                    throw new RuntimeException('Cannot stage the PHP 7 song catalog.');
                }
            }
        }

        // The complete Windows client is distributed in the archive.
        unset($manifest['windows']);
        foreach (['android', 'archive'] as $kind) {
            $entry = &$manifest[$kind];
            $stem = pathinfo($entry['name'], PATHINFO_FILENAME);
            $extension = pathinfo($entry['name'], PATHINFO_EXTENSION);
            $entry['name'] = $stem . '-' . substr($entry['sha256'], 0, 16) . '.' . $extension;
            if (!copy($entry['path'], $directory . '/' . $entry['name'])) {
                throw new RuntimeException('Cannot stage the 5v.pl ' . $kind . ' download.');
            }
            unset($entry['path'], $entry);
            $heartbeat();
        }
        $encoded = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($directory . '/manifest.json', $encoded) !== strlen($encoded)) {
            throw new RuntimeException('Cannot stage the 5v.pl client download manifest.');
        }
    }
}
