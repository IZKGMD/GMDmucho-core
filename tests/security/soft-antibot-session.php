<?php
declare(strict_types=1);

namespace MuchoCore\Security {
    function microtime($asFloat = false) {
        return $asFloat ? $GLOBALS['softBotClock'] : \microtime(false);
    }
}

namespace {
    use MuchoCore\Security\SoftAntiBot;

    $root = dirname(__DIR__, 2);
    $compiled = in_array('--compiled', $argv, true);
    require $root . ($compiled ? '/compat/php7/core' : '') . '/src/Security/SoftAntiBot.php';
    $checks = 0;
    function checkSoftBot(bool $ok, string $label) {
        if (!$ok) throw new RuntimeException($label);
        ++$GLOBALS['checks'];
    }
    function state(string $token, $started): array {
        return ['token'=>$token,'started_at'=>$started];
    }
    $GLOBALS['softBotClock'] = 10000.0;
    $_SESSION = [];
    $unknown = str_repeat('a',32);
    checkSoftBot(!SoftAntiBot::verify('login',$unknown,'') && $_SESSION === [],'missing session fails without creating state');
    $_SESSION['mucho_antibot'] = 'damaged';
    $token = SoftAntiBot::issue('login')['token'];
    checkSoftBot(preg_match('/^[a-f0-9]{32}$/D',$token) === 1,'invalid root is recovered');
    checkSoftBot(!SoftAntiBot::verify('login',$token,''),'premature submit rejected');
    $GLOBALS['softBotClock'] += 2;
    checkSoftBot(!SoftAntiBot::verify('login',$token,''),'premature token consumed');
    $_SESSION['mucho_antibot']['login'] = 42;
    $login = SoftAntiBot::issue('login')['token'];
    $upload = SoftAntiBot::issue('upload')['token'];
    checkSoftBot(count($_SESSION['mucho_antibot']['login']) === 1,'invalid scope repaired');
    $GLOBALS['softBotClock'] += 1;
    checkSoftBot(!SoftAntiBot::verify('upload',$login,''),'scopes isolated');
    checkSoftBot(!SoftAntiBot::verify('login',$login,'filled'),'honeypot still enforced');
    checkSoftBot(SoftAntiBot::verify('login',$login,''),'minimum age inclusive');
    checkSoftBot(!SoftAntiBot::verify('login',$login,''),'replay rejected');
    checkSoftBot(SoftAntiBot::verify('upload',$upload,''),'other scope preserved');
    checkSoftBot(!isset($_SESSION['mucho_antibot']['upload']),'empty scope removed');

    $now = $GLOBALS['softBotClock'];
    $valid = str_repeat('b',32);
    $expired = str_repeat('c',32);
    $future = str_repeat('d',32);
    $nonFinite = str_repeat('e',32);
    $malformed = str_repeat('f',32);
    $_SESSION['mucho_antibot']['login'] = [state($expired,$now-1801),state($future,$now+1),
        state($nonFinite,NAN),state($malformed,[$now]),state('invalid',$now-10),state($valid,$now-1800)];
    $fresh = SoftAntiBot::issue('login')['token'];
    checkSoftBot(array_column($_SESSION['mucho_antibot']['login'],'token') === [$valid,$fresh],'malformed and expired entries pruned');
    checkSoftBot(SoftAntiBot::verify('login',$valid,''),'maximum age inclusive');
    checkSoftBot(!SoftAntiBot::verify('login',$expired,''),'expired token rejected');
    checkSoftBot(!SoftAntiBot::verify('login',$future,''),'future token rejected');
    checkSoftBot(!SoftAntiBot::verify('login',$nonFinite,''),'nonfinite time rejected');
    checkSoftBot(!SoftAntiBot::verify('login',$malformed,''),'malformed time rejected');
    checkSoftBot(!SoftAntiBot::verify('login',str_repeat('a',33),''),'malformed token rejected');

    $_SESSION = [];
    $tokens = [];
    for ($i=0; $i<5; ++$i) $tokens[] = SoftAntiBot::issue('login')['token'];
    checkSoftBot(count(array_unique($tokens)) === 5,'fresh tokens are distinct');
    checkSoftBot(array_column($_SESSION['mucho_antibot']['login'],'token') === array_slice($tokens,1),'four recent forms retained');
    $GLOBALS['softBotClock'] += 2;
    checkSoftBot(!SoftAntiBot::verify('login',$tokens[0],''),'evicted form rejected');
    foreach (array_slice($tokens,1) as $token) {
        checkSoftBot(SoftAntiBot::verify('login',$token,''),'each retained form works independently');
    }
    $_SESSION['mucho_antibot']['login'] = [state($valid,$now),state($valid,$now)];
    checkSoftBot(SoftAntiBot::verify('login',$valid,''),'duplicate stored token accepted once');
    checkSoftBot(!SoftAntiBot::verify('login',$valid,''),'all duplicate entries consumed');
    echo "soft-antibot-session: $checks OK\n";
}
