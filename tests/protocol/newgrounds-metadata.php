<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/Music/NewgroundsMetadata.php';

use MuchoCore\Music\NewgroundsMetadata;

function expectMetadata($actual, $expected): void
{
    if ($actual !== $expected) {
        throw new RuntimeException('Unexpected song metadata response');
    }
}

$wire = '1~|~42~|~2~|~Test Track~|~3~|~7~|~4~|~Test Artist~|~5~|~1.25~|~10~|~https%3A%2F%2Fexample.invalid%2Ftrack.mp3~|~8~|~0';
$fields = NewgroundsMetadata::requestFields(42);
expectMetadata($fields['gameVersion'], 22);
expectMetadata($fields['binaryVersion'], 51);
expectMetadata($fields['songID'], 42);
expectMetadata(array_intersect(['accountID', 'gjp2', 'udid', 'uuid'], array_keys($fields)), []);
$calls = 0;
$metadata = new NewgroundsMetadata(static function ($id) use (&$calls, $wire) {
    $calls++;
    return $wire;
});
expectMetadata($metadata->lookup(42), $wire);
expectMetadata($metadata->lookup(43), '-1');
expectMetadata($metadata->lookup(5000000), '-1');
expectMetadata($metadata->lookup(5000001), '-1');
expectMetadata($metadata->lookup(0), '-1');
expectMetadata($calls, 2);

foreach (['-1', '<html>error</html>', str_repeat('a', 8193), $wire . '~|~1~|~42',
    str_replace('https%3A%2F%2F', 'file%3A%2F%2F', $wire)] as $bad) {
    $client = new NewgroundsMetadata(static function ($id) use ($bad) { return $bad; });
    expectMetadata($client->lookup(42), '-1');
}
$denied = new NewgroundsMetadata(static function ($id) { return '-2'; });
expectMetadata($denied->lookup(42), '-2');
echo "Newgrounds metadata and custom ID boundary: PASS\n";
