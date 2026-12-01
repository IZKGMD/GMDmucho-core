<?php
declare(strict_types=1);

namespace MuchoCore\Core {
    // Isolate operator configuration from the machine running the test.
    final class Environment {
        public static string $trusted = '';
        public static function get(string $key, ?string $default = null): ?string {
            return $key === 'MUCHO_TRUSTED_PROXY_CIDRS' ? self::$trusted : $default;
        }
    }
}

namespace {
    use MuchoCore\Core\Environment;
    use MuchoCore\Http\ClientIp;

    $root = dirname(__DIR__, 2);
    require $root . (in_array('--compiled', $argv, true) ? '/compat/php7/core' : '') . '/src/Http/ClientIp.php';
    $cases = [
        ['', [], '0.0.0.0'],
        ['', ['REMOTE_ADDR'=>[]], '0.0.0.0'],
        ['', ['REMOTE_ADDR'=>'not-an-ip'], '0.0.0.0'],
        ['', ['REMOTE_ADDR'=>' 192.0.2.10 '], '192.0.2.10'],
        ['', ['REMOTE_ADDR'=>'2001:0DB8:0000:0000:0000:0000:0000:0001'], '2001:db8::1'],
        ['', ['REMOTE_ADDR'=>'192.0.2.10','HTTP_X_FORWARDED_FOR'=>'203.0.113.1'], '192.0.2.10'],
        ['', ['REMOTE_ADDR'=>'192.0.2.10','HTTP_CF_CONNECTING_IP'=>'203.0.113.1'], '192.0.2.10'],
        ['', ['REMOTE_ADDR'=>'10.0.0.1','HTTP_X_FORWARDED_FOR'=>'203.0.113.1'], '203.0.113.1'],
        ['', ['REMOTE_ADDR'=>'10.0.0.1','HTTP_X_FORWARDED_FOR'=>'203.0.113.1, 10.0.0.2'], '10.0.0.2'],
        ['', ['REMOTE_ADDR'=>'10.0.0.1','HTTP_CF_CONNECTING_IP'=>'203.0.113.1'], '10.0.0.1'],
        ['invalid', ['REMOTE_ADDR'=>'10.0.0.1','HTTP_X_FORWARDED_FOR'=>'203.0.113.1'], '10.0.0.1'],
        ['10.0.0.0/33', ['REMOTE_ADDR'=>'10.0.0.1','HTTP_X_FORWARDED_FOR'=>'203.0.113.1'], '10.0.0.1'],
        ['10.0.0.0/24', ['REMOTE_ADDR'=>'10.1.0.1','HTTP_X_FORWARDED_FOR'=>'203.0.113.1'], '10.1.0.1'],
        ['10.0.0.0/24', ['REMOTE_ADDR'=>'10.0.0.1','HTTP_X_FORWARDED_FOR'=>'203.0.113.1, 10.0.0.2'], '203.0.113.1'],
        ['10.0.0.0/24', ['REMOTE_ADDR'=>'10.0.0.1','HTTP_X_FORWARDED_FOR'=>'invalid, 203.0.113.1, 10.0.0.2'], '203.0.113.1'],
        ['10.0.0.0/24', ['REMOTE_ADDR'=>'10.0.0.1','HTTP_X_FORWARDED_FOR'=>'203.0.113.1, invalid'], '10.0.0.1'],
        ['10.0.0.0/24', ['REMOTE_ADDR'=>'10.0.0.1','HTTP_X_FORWARDED_FOR'=>'10.0.0.2, 10.0.0.3'], '10.0.0.1'],
        ['10.0.0.0/24', ['REMOTE_ADDR'=>'10.0.0.1','HTTP_X_FORWARDED_FOR'=>['203.0.113.1']], '10.0.0.1'],
        ['10.0.0.0/24', ['REMOTE_ADDR'=>'10.0.0.1','HTTP_X_FORWARDED_FOR'=>str_repeat('10.0.0.2,',64).'203.0.113.1'], '10.0.0.1'],
        ['10.0.0.0/24', ['REMOTE_ADDR'=>'10.0.0.1','HTTP_X_FORWARDED_FOR'=>str_repeat(' ',8193).'203.0.113.1'], '10.0.0.1'],
        ['10.0.0.1', ['REMOTE_ADDR'=>'10.0.0.1','HTTP_X_FORWARDED_FOR'=>'203.0.113.1'], '203.0.113.1'],
        ['2001:db8:1::/64', ['REMOTE_ADDR'=>'2001:0DB8:1::2','HTTP_X_FORWARDED_FOR'=>'2001:0DB8:2:0:0:0:0:3, 2001:db8:1::4'], '2001:db8:2::3'],
        ['2001:db8:1::/64', ['REMOTE_ADDR'=>'2001:db8:2::3','HTTP_X_FORWARDED_FOR'=>'203.0.113.1'], '2001:db8:2::3'],
        ['2001:db8:1::/65', ['REMOTE_ADDR'=>'2001:db8:1:0:8000::1','HTTP_X_FORWARDED_FOR'=>'203.0.113.1'], '2001:db8:1:0:8000::1'],
        ['2001:db8:1::/65', ['REMOTE_ADDR'=>'2001:db8:1:0:7fff::1','HTTP_X_FORWARDED_FOR'=>'203.0.113.1'], '203.0.113.1'],
        ['', ['REMOTE_ADDR'=>'104.16.0.1','HTTP_CF_CONNECTING_IP'=>'203.0.113.1'], '203.0.113.1'],
        ['', ['REMOTE_ADDR'=>'104.16.0.1','HTTP_X_FORWARDED_FOR'=>'203.0.113.1'], '104.16.0.1'],
        ['', ['REMOTE_ADDR'=>'104.16.0.1','HTTP_CF_CONNECTING_IP'=>['203.0.113.1'],'HTTP_X_FORWARDED_FOR'=>'203.0.113.1'], '104.16.0.1'],
        ['', ['REMOTE_ADDR'=>'2606:4700::1','HTTP_CF_CONNECTING_IP'=>'2001:0DB8:0:0:0:0:0:2'], '2001:db8::2'],
        ['', ['REMOTE_ADDR'=>'::ffff:192.0.2.10','HTTP_X_FORWARDED_FOR'=>'203.0.113.1'], '::ffff:192.0.2.10'],
    ];
    set_error_handler(static function (int $severity, string $message): bool {
        throw new RuntimeException($message);
    });
    try {
        foreach ($cases as $index => [$trusted, $server, $expected]) {
            Environment::$trusted = $trusted;
            $actual = ClientIp::resolve($server);
            if ($actual !== $expected) {
                throw new RuntimeException('Client IP case ' . ($index + 1) . ' failed: ' . $actual);
            }
        }
    } finally {
        restore_error_handler();
    }
    echo 'client-ip-parity: ' . count($cases) . " OK\n";
}
