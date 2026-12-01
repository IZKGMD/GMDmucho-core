<?php
declare(strict_types=1);

use MuchoCore\Http\Request;
use MuchoCore\Security\MuchoProtect;
use MuchoCore\Security\PenaltyStoreBackend;
use MuchoCore\Security\RateLimitBackend;

$root = dirname(__DIR__,2);
$compiled = in_array('--compiled',$argv,true);
if ($compiled) {
    require $root . '/compat/php7/domain.php';
} else {
    foreach (['Core/Environment','Http/ClientIp','Compatibility/ClientVersion',
        'Http/Request','Routing/Router','Security/RateLimitBackend',
        'Security/PenaltyStoreBackend','Security/MuchoProtect'] as $name) {
        require $root . '/src/' . $name . '.php';
    }
}

final class SocialRateProbe implements RateLimitBackend
{
    public array $calls = [];
    public string $deny = '';
    public function allowStrict(string $key,int $limit,int $windowSeconds): bool {
        $this->calls[] = [$key,$limit,$windowSeconds];
        return $key !== $this->deny;
    }
    public function allow(string $key,int $limit,int $windowSeconds): bool {
        return $this->allowStrict($key,$limit,$windowSeconds);
    }
    public function cleanup(int $staleAfterSeconds=3600,int $maxEntries=64): int { return 0; }
}
final class SocialPenaltyProbe implements PenaltyStoreBackend
{
    public array $lookups = [];
    public array $writes = [];
    public function status(string $key): array {
        $this->lookups[] = $key;
        return ['active'=>false,'remaining'=>0,'strikes'=>0];
    }
    public function penalize(string $key,int $baseSeconds=15,int $maxSeconds=900,int $strikeWindowSeconds=600): array {
        $this->writes[] = $key;
        return ['seconds'=>$baseSeconds,'strikes'=>1];
    }
    public function cleanup(int $staleAfterSeconds=3600,int $maxEntries=64): int { return 0; }
}

$checks = 0;
$check = static function (bool $ok,string $label) use (&$checks): void {
    if (!$ok) throw new RuntimeException($label);
    ++$checks;
};
$paths = ['getGJThreads','getGJThreadMessages','getGJThreadMembers','getGJThreadInvites',
    'sendGJThreadMessage','searchGJThreadMessages','updateGJThread','adminThreadAction',
    'getGJNotifications','claimGJNotificationReward','getGJFollowing','syncGJFollowing',
    'followGJUser','unfollowGJUser','muteGJUser'];
$audit = sys_get_temp_dir() . '/muchocore-social-protect-' . bin2hex(random_bytes(8));
$_ENV['MUCHO_PROTECT'] = '1';
$_ENV['MUCHO_PROTECT_FAIL_OPEN'] = '0';
$_ENV['MUCHO_PROTECT_AUDIT_DIR'] = $audit;
$rate = new SocialRateProbe();
$penalty = new SocialPenaltyProbe();
$guard = new MuchoProtect($rate,$penalty);
$post = ['accountID'=>'42','gameVersion'=>'22','binaryVersion'=>'51','gjp2'=>'fixture',
    'userName'=>'unverified','email'=>'unverified@example.invalid','udid'=>'unverified-device'];
try {
    foreach ($paths as $name) {
        $canonical = '/' . strtolower($name);
        $key = 'ip:192.0.2.42:endpoint:' . $canonical;
        $account = 'account:' . hash('sha256','account:42:fixture') . ':endpoint:' . $canonical;
        $request = static function (string $path,array $data) : Request {
            return new Request('POST',$path,[],$data,['REMOTE_ADDR'=>'192.0.2.42']);
        };
        $rate->calls = $penalty->lookups = [];
        $check($guard->inspect($request($canonical,$post),$canonical) === ['decision'=>'allow','reason'=>'ok'], $name.' policy');
        $expected = $rate->calls;
        $expectedLookups = $penalty->lookups;
        $check(count($expected) === 7 && in_array($key,array_column($expected,0),true)
            && in_array($account,array_column($expected,0),true) && count($expectedLookups) === 4,
            $name.' bounded identity checks');
        foreach ($expectedLookups as $identity) {
            $check(!preg_match('/^(username|email|device):/',$identity),$name.' ignores unverified fields');
        }
        $alias = '/api/database/' . $name . '.php';
        $rate->calls = $penalty->lookups = [];
        $check($guard->inspect($request($alias,$post),$alias)['reason'] === 'ok'
            && $rate->calls === $expected && $penalty->lookups === $expectedLookups,$name.' alias parity');
        $rate->deny = $key;
        $penalty->writes = [];
        $rate->calls = [];
        $check($guard->inspect($request($alias,$post),$alias) === ['decision'=>'block','reason'=>'ip_rate_limit']
            && $penalty->writes === [$key],$name.' route quota enforced');
        $check(count(array_filter($rate->calls,static function($call) {
            return strpos($call[0],'network:')===0;
        }))===0,$name.' rejected IP does not consume subnet quota');
        $rate->deny = $key . ':burst';
        $rate->calls = [];
        $penalty->writes = [];
        $check($guard->inspect($request($alias,$post),$alias) === ['decision'=>'block','reason'=>'burst_limit']
            && $penalty->writes === [$key],$name.' IP burst quota enforced');
        $check(count(array_filter($rate->calls,static function($call) {
            return strpos($call[0],'network:')===0;
        }))===0,$name.' rejected IP burst does not consume subnet quota');
        $rate->deny = '';
        $rate->calls = $penalty->lookups = [];
        $withoutCredential = $post;
        unset($withoutCredential['gjp2']);
        $check($guard->inspect($request($canonical,$withoutCredential),$canonical)['reason'] === 'ok'
            && count($rate->calls) === 6 && count($penalty->lookups) === 3,$name.' network and IP retained');
    }
    // Existing login policy retains its pre-auth identity budget.
    $rate->calls = [];
    $login = '/loginGJAccount.php';
    $guard->inspect(new Request('POST',$login,[],['userName'=>'fixture'],['REMOTE_ADDR'=>'192.0.2.42']),$login);
    $check(in_array('username:'.hash('sha256','username:fixture').':endpoint:/logingjaccount',array_column($rate->calls,0),true),'login retains username protection');
    echo "social-protect-policy: $checks OK\n";
} finally {
    foreach (glob($audit.'/*') ?: [] as $path) unlink($path);
    if (is_dir($audit)) rmdir($audit);
}
