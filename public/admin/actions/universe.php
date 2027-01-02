<?php
declare(strict_types=1);

use MuchoCore\Universe\Catalog;
use MuchoCore\Universe\Publisher;
use MuchoCore\Universe\Registry;
use MuchoCore\Universe\Snapshot;

if ((string)(admin()['role'] ?? '') !== 'owner') {
    throw new RuntimeException('Only the owner can manage MuchoUniverse.');
}
if (!extension_loaded('sodium')) {
    throw new RuntimeException('The sodium PHP extension is required.');
}
$input = static function (string $field, int $max): string {
    $value = $_POST[$field] ?? '';
    if (!is_string($value) || strlen($value) > $max) {
        throw new RuntimeException('Invalid form input.');
    }
    return trim($value);
};
switch ($action) {
    case 'universe-initialize':
        Registry::initialize();
        break;
    case 'universe-key':
        Registry::initialize();
        (new Publisher(Registry::directory()))->generate();
        break;
    case 'universe-add':
        Registry::add($input('name', 128), $input('origin', 253), $input('key', 128));
        break;
    case 'universe-remove':
        Registry::remove($input('key', 128));
        break;
    case 'universe-prepare':
        $origin = $input('hub', 253);
        if ($origin !== '' && !Publisher::validOrigin($origin)) {
            throw new RuntimeException('Enter an HTTPS directory origin.');
        }
        $_SESSION['universe_export'] = [
            'snapshot' => (new Publisher(Registry::directory()))->snapshot($db),
            'hub' => $origin,
        ];
        break;
    case 'universe-import':
        $envelope = json_decode($input('snapshot', Snapshot::MAX_BODY * 2), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($envelope)) {
            throw new RuntimeException('Invalid snapshot.');
        }
        (new Catalog(Registry::directory()))->publish($envelope, time());
        break;
    default:
        throw new RuntimeException('Unknown universe action.');
}
audit($db, $action);
flash('MuchoUniverse updated.');
