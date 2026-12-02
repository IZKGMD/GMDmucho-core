<?php

declare(strict_types=1);

// Exercise the canonical encoder and its compiled counterpart independently.
$root = dirname(__DIR__, 2);
$prefix = in_array('--php7', $argv, true) ? '/compat/php7/core/src' : '/src';
foreach (['ProtocolText', 'GdLegacyText', 'GdHash', 'GdXor', 'GdLevelDownloadEncoder'] as $class) {
    require $root . $prefix . '/Protocol/' . $class . '.php';
}

use MuchoCore\Protocol\GdLevelDownloadEncoder;

function checkTimely(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    echo "PASS $label\n";
}

date_default_timezone_set('UTC');
$encoder = new GdLevelDownloadEncoder();
$level = [
    'level_id'=>42, 'account_id'=>4, 'user_id'=>13, 'name'=>'Timely test',
    'description'=>'Hello world', 'level_data'=>'Abc012xyz', 'level_version'=>2,
    'game_version'=>22, 'difficulty'=>3, 'downloads'=>6, 'audio_track'=>1,
    'likes'=>7, 'demon'=>0, 'demon_difficulty'=>0, 'auto_level'=>0,
    'stars'=>4, 'featured'=>1, 'epic'=>0, 'object_count'=>14, 'length'=>2,
    'original_level_id'=>0, 'two_player'=>0, 'created_at'=>'2026-10-20 00:00:00',
    'updated_at'=>'2026-10-20 12:00:00', 'song_id'=>0, 'extra_string'=>'test',
    'coins'=>2, 'coins_verified'=>1, 'requested_stars'=>5, 'wt'=>0, 'wt2'=>0,
    'settings_string'=>'', 'ldm'=>0, 'copy_password'=>'12345', 'song_ids'=>'',
    'sfx_ids'=>'', 'ts'=>0, 'level_info'=>'editor-info',
];

// Fixed hash inputs deliberately distinguish total coins from verified coins.
foreach ([[19, 0], [20, 27], [21, 35], [22, 47], [22, 51]] as [$version, $binary]) {
    foreach ([false, true] as $extras) {
        $normal = $encoder->encode($level, $version, $extras, $binary);
        $parts = explode('#', $normal);
        $normalCoinMeta = $version >= 21 ? 1 : 2;
        checkTimely(count($parts) === 3 && $parts[1] === sha1('Abc012xyzxI25fpAapCQg')
            && $parts[2] === sha1('13,4,0,42,' . $normalCoinMeta . ',1,12345,0xI25fpAapCQg'),
            "ordinary hash follows protocol generation: $version/$binary/" . (int)$extras);
        foreach ([17, 100018, 200018] as $timelyId) {
            $actual = $encoder->encode($level, $version, $extras, $binary, $timelyId);
            $expected = $parts[0] . ':41:' . $timelyId . '#' . $parts[1]
                . '#' . sha1('13,4,0,42,1,1,12345,' . $timelyId . 'xI25fpAapCQg');
            checkTimely($actual === $expected, "timely wire: $version/$binary/" . (int)$extras . "/$timelyId");
        }
    }
}

// Modern downloads distinguish user coin count from the verified flag.
foreach ([21, 22] as $version) {
    foreach ([0, 1, 3] as $verified) {
        foreach ([0, 2, 3] as $coins) {
            $fixture = array_merge($level, ['coins'=>$coins, 'coins_verified'=>$verified]);
            $flag = (int)($verified > 0);
            foreach ([0, 17] as $eventId) {
                $wire = explode('#', $encoder->encode($fixture, $version, true, 51, $eventId));
                checkTimely(strpos($wire[0], ':37:' . $coins . ':38:' . $flag . ':39:') !== false,
                    "coin fields $version/$coins/$verified/$eventId");
                checkTimely($wire[2] === sha1('13,4,0,42,' . $flag . ',1,12345,' . $eventId . 'xI25fpAapCQg'),
                    "coin metadata $version/$coins/$verified/$eventId");
            }
        }
    }
}

// A legacy raw payload can contain a field-like token. It must not be used
// as a substitute for the actual event ID or metadata source.
$level['level_data'] = 'raw:41:999:38:99:6:999';
$parts = explode('#', $encoder->encode($level, 19, false, 0, 17));
checkTimely(substr($parts[0], -6) === ':41:17', 'real timely ID is appended even with a field-like payload');
checkTimely($parts[2] === sha1('13,4,0,42,1,1,12345,17xI25fpAapCQg'),
    'metadata hash uses canonical database values, not serialized payload');

$level['level_data'] = 'kS1,1,2;' . str_repeat('1,2,3;', 200000);
$level['copy_password'] = '0';
$normal = explode('#', $encoder->encode($level, 22, true, 51));
$actual = $encoder->encode($level, 22, true, 51, 17);
checkTimely($actual === $normal[0] . ':41:17#' . $normal[1]
    . '#' . sha1('13,4,0,42,1,1,0,17xI25fpAapCQg'), 'compressed large level preserves exact payload and first hash');
echo "MUCHOCORE_TIMELY_DOWNLOAD_WIRE_OK\n";
