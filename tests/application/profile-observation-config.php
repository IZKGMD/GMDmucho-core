<?php
declare(strict_types=1);

// Run the actual Environment implementation in a disposable project root.
// Composer supplies the same dotenv parser used in the PHP 8 deployment.
$project=dirname(__DIR__,2);
$compiled=in_array('--compiled',$argv,true);
$source=$project.($compiled?'/compat/php7/core':'');
$fixture=sys_get_temp_dir().'/mc_observation_config_'.bin2hex(random_bytes(6));
if (!mkdir($fixture.'/src/Core',0700,true)) throw new RuntimeException('fixture directory');
require $project.'/vendor/autoload.php';
if ($compiled) {
    define('MUCHO7_PROJECT_ROOT',$fixture);
    function mucho7_domain_environment($key) {
        return $GLOBALS['native_config'][$key]??null;
    }
}
$key='MUCHO_PROFILE_SCORE_OBSERVATION';
$oldEnv=$_ENV[$key]??null;
$oldServer=$_SERVER[$key]??null;
$oldProcess=getenv($key);
function configCheck($condition,$name) {
    if (!$condition) throw new RuntimeException($name);
    echo 'PASS '.$name.PHP_EOL;
}
try {
    copy($source.'/src/Core/Environment.php',$fixture.'/src/Core/Environment.php');
    require $fixture.'/src/Core/Environment.php';
    require $source.'/src/User/ProfileScoreObservation.php';
    $reset=static function() {
        foreach (['cache','fileCache','projectFileCache'] as $name) {
            $p=new ReflectionProperty(\MuchoCore\Core\Environment::class,$name);
            $p->setAccessible(true);
            $p->setValue(null,[]);
        }
    };
    unset($_ENV[$key],$_SERVER[$key]);
    putenv($key);
    configCheck(!\MuchoCore\User\ProfileScoreObservation::enabled(),'disabled by default');
    $_ENV[$key]='yes';$reset();
    configCheck(\MuchoCore\User\ProfileScoreObservation::enabled(),'process environment fallback');
    file_put_contents($fixture.'/.env',$key."=0\n");$reset();
    configCheck(!\MuchoCore\User\ProfileScoreObservation::enabled(),'project config overrides process environment');
    file_put_contents($fixture.'/.env.local',$key."=true\n");$reset();
    configCheck(\MuchoCore\User\ProfileScoreObservation::enabled(),'local override enables observation');
    file_put_contents($fixture.'/.env.local',$key."=invalid\n");$reset();
    configCheck(!\MuchoCore\User\ProfileScoreObservation::enabled(),'invalid setting stays disabled');
    file_put_contents($fixture.'/.env.local',$key."=on\n");$reset();
    configCheck(\MuchoCore\User\ProfileScoreObservation::enabled(),'documented truthy value');
    if ($compiled) {
        $GLOBALS['native_config'][$key]='0';
        configCheck(!\MuchoCore\User\ProfileScoreObservation::enabled(),'native runtime config has priority');
        unset($GLOBALS['native_config'][$key]);
    }
    echo "MUCHOCORE_PROFILE_OBSERVATION_CONFIG_OK\n";
} finally {
    if ($oldEnv===null) unset($_ENV[$key]);else $_ENV[$key]=$oldEnv;
    if ($oldServer===null) unset($_SERVER[$key]);else $_SERVER[$key]=$oldServer;
    putenv($oldProcess===false?$key:$key.'='.$oldProcess);
    foreach (['.env','.env.local','src/Core/Environment.php'] as $file) {
        if (is_file($fixture.'/'.$file)) unlink($fixture.'/'.$file);
    }
    rmdir($fixture.'/src/Core');rmdir($fixture.'/src');rmdir($fixture);
}
