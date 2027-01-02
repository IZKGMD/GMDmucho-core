#!/usr/bin/env bash

set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT" || exit 1

# This script writes fixtures and deletes test-owned rows across many tables.
# Require explicit opt-in plus a disposable DB name; never target production.
if [ "$(printenv MUCHO_TEST_ALLOW_WRITES || true)" != "1" ]; then
    echo "[BLOCKED] Set MUCHO_TEST_ALLOW_WRITES=1 only for disposable acceptance DB."
    exit 2
fi
ACCEPTANCE_DB="$(php -r 'require "vendor/autoload.php"; echo (new \MuchoCore\Database\Database())->connection()->query("SELECT DATABASE()")->fetchColumn();' 2>/dev/null)" || exit 2
case "$ACCEPTANCE_DB" in
    mucho_acceptance_*|mc_acceptance_*|testgdps) ;;
    *) echo "[BLOCKED] Refusing destructive regression against non-acceptance DB."; exit 2 ;;
esac


DOMAIN="${MUCHO_TEST_BASE_URL:-http://127.0.0.1}"
PUBLIC="${MUCHO_PUBLIC_BASE_URL:-$DOMAIN}"
HOST="${MUCHO_TEST_HOST:-localhost}"

PASS=0
FAIL=0

RUN_ID="$(date +%s)_$RANDOM"
U1="V80A${RANDOM}${RANDOM}"
U2="V80B${RANDOM}${RANDOM}"
P1="V80_A_${RANDOM}_Password!"
P2="V80_B_${RANDOM}_Password!"
E1="${U1,,}@v80.local"
E2="${U2,,}@v80.local"

AID1=0
AID2=0
UID1=0
UID2=0
LEVEL_ID=0

TEST_IP="127.80.$((RANDOM%200+1)).$((RANDOM%200+1))"

pass() {
    echo "[PASS] $1"
    PASS=$((PASS+1))
}

fail() {
    echo "[FAIL] $1"
    FAIL=$((FAIL+1))
}

expect_eq() {
    local name="$1"
    local got="$2"
    local expected="$3"

    if [ "$got" = "$expected" ]; then
        pass "$name"
    else
        fail "$name :: expected=[$expected] got=[$got]"
    fi
}

expect_not() {
    local name="$1"
    local got="$2"
    local bad="$3"

    if [ -n "$got" ] && [ "$got" != "$bad" ]; then
        pass "$name"
    else
        fail "$name :: got=[$got]"
    fi
}

expect_contains() {
    local name="$1"
    local got="$2"
    local needle="$3"

    if [[ "$got" == *"$needle"* ]]; then
        pass "$name"
    else
        fail "$name :: missing=[$needle]"
    fi
}

post() {
    local endpoint="$1"
    shift

    curl -sS \
        --connect-timeout 5 \
        --max-time 20 \
        -H "Host: $HOST" \
        -H "CF-Connecting-IP: $TEST_IP" \
        -X POST \
        "$DOMAIN/database/${endpoint}.php" \
        "$@"
}

api_get() {
    local path="$1"

    curl -sS \
        --connect-timeout 5 \
        --max-time 20 \
        -H "Host: $HOST" \
        -H "CF-Connecting-IP: $TEST_IP" \
        "$DOMAIN$path"
}

cleanup() {
    echo
    echo "===== CLEANUP ====="

    php tests/integration/music-fixture.php --delete >/dev/null 2>&1 || true

    U1="$U1" U2="$U2" php <<'PHP' || true
<?php
require 'vendor/autoload.php';

$db=\MuchoCore\V71\DatabaseBridge::pdo();

$names=[
    getenv('U1'),
    getenv('U2'),
];

$names=array_values(
    array_filter(
        $names,
        static fn($v)=>is_string($v) && $v!==''
    )
);

if(!$names){
    echo "CLEANUP=NOTHING\n";
    exit;
}

$marks=implode(',',array_fill(0,count($names),'?'));

$q=$db->prepare(
    "SELECT account_id
     FROM accounts
     WHERE username IN ($marks)"
);

$q->execute($names);

$ids=array_map(
    'intval',
    $q->fetchAll(PDO::FETCH_COLUMN)
);

if(!$ids){
    echo "CLEANUP=NO_ACCOUNTS\n";
    exit;
}

$db->exec("SET FOREIGN_KEY_CHECKS=0");

/* V80 cleanup public reports */
try {
    $marks=implode(
        ',',
        array_fill(0,count($ids),'?')
    );

    $q=$db->prepare(
        "SELECT level_id
         FROM levels
         WHERE account_id IN ($marks)"
    );

    $q->execute($ids);

    $levelIds=array_map(
        'intval',
        $q->fetchAll(PDO::FETCH_COLUMN)
    );

    if($levelIds){
        $levelMarks=implode(
            ',',
            array_fill(0,count($levelIds),'?')
        );

        $q=$db->prepare(
            "DELETE FROM mucho_level_reports
             WHERE level_id IN ($levelMarks)"
        );

        $q->execute($levelIds);
    }
} catch(Throwable){}

$tables=$db->query("
    SELECT table_name
    FROM information_schema.tables
    WHERE table_schema=DATABASE()
")->fetchAll(PDO::FETCH_COLUMN);

foreach($tables as $table){

    if(in_array($table,['accounts','profiles'],true)){
        continue;
    }

    try {
        $cols=$db->query(
            "SHOW COLUMNS FROM `".$table."`"
        )->fetchAll(PDO::FETCH_COLUMN);
    } catch(Throwable){
        continue;
    }

    $targets=[];

    foreach($cols as $c){
        if(
            preg_match(
                '/account|sender|receiver|from_|to_|user_id|user1|user2/i',
                $c
            )
        ){
            $targets[]=$c;
        }
    }

    if(!$targets){
        continue;
    }

    $where=[];
    $params=[];

    foreach($targets as $ci=>$col){
        foreach($ids as $ii=>$id){
            $key='p_'.$ci.'_'.$ii;
            $where[]="`".$col."`=:".$key;
            $params[$key]=$id;
        }
    }

    if(!$where){
        continue;
    }

    try {
        $sql=
            "DELETE FROM `".$table."`
             WHERE ".implode(' OR ',$where);

        $st=$db->prepare($sql);
        $st->execute($params);
    } catch(Throwable){}
}

$marks=implode(',',array_fill(0,count($ids),'?'));

try{
    $q=$db->prepare(
        "DELETE FROM profiles
         WHERE account_id IN ($marks)"
    );
    $q->execute($ids);
}catch(Throwable){}

try{
    $q=$db->prepare(
        "DELETE FROM accounts
         WHERE account_id IN ($marks)"
    );
    $q->execute($ids);
}catch(Throwable){}

$db->exec("SET FOREIGN_KEY_CHECKS=1");

echo "CLEANUP=OK\n";
PHP

    rm -f /tmp/mucho_v80_*
}

trap cleanup EXIT INT TERM

latest_pk() {
    TBL="$1" A="$2" B="$3" php <<'PHP'
<?php
require 'vendor/autoload.php';

$db=\MuchoCore\V71\DatabaseBridge::pdo();

$table=(string)getenv('TBL');
$a=(int)getenv('A');
$b=(int)getenv('B');

if(!preg_match('/^[a-zA-Z0-9_]+$/',$table)){
    exit;
}

$pk='';

foreach(
    $db->query("SHOW INDEX FROM `$table` WHERE Key_name='PRIMARY'")
       ->fetchAll(PDO::FETCH_ASSOC)
    as $r
){
    $pk=(string)$r['Column_name'];
    break;
}

if($pk===''){
    exit;
}

$cols=$db->query(
    "SHOW COLUMNS FROM `$table`"
)->fetchAll(PDO::FETCH_COLUMN);

$targets=[];

foreach($cols as $c){
    if(
        preg_match(
            '/account|sender|receiver|from_|to_|user/i',
            (string)$c
        )
    ){
        $targets[]=(string)$c;
    }
}

$where=[];

foreach($targets as $c){
    $where[]=
        "(`$c`=".(int)$a.
        " OR `$c`=".(int)$b.")";
}

if(!$where){
    exit;
}

$sql=
    "SELECT `$pk`
     FROM `$table`
     WHERE ".implode(' OR ',$where)."
     ORDER BY `$pk` DESC
     LIMIT 1";

echo (string)$db->query($sql)->fetchColumn();
PHP
}

echo "========================================"
echo " MUCHOCORE V8.0 REGRESSION"
echo " RUN=$RUN_ID"
echo "========================================"

echo
echo "===== STATIC / SYNTAX ====="

for f in \
src/Core/Application.php \
src/Account/AccountController.php \
src/Level/LevelTransferController.php \
src/Interaction/CommentController.php \
src/Social/RelationshipController.php \
src/Social/MessageController.php \
src/Interaction/RewardsController.php \
src/Music/SongController.php
do
    if php -l "$f" >/dev/null 2>&1; then
        pass "PHP lint $f"
    else
        fail "PHP lint $f"
    fi
done

ROUTE_RESULT="$(
php <<'PHP'
<?php
$source=(string)file_get_contents('src/Core/Application.php');
preg_match_all('~\\$route\\(\\s*\\x27([^\\x27]+)\\x27~', $source, $found);
$routes=array_map('strtolower', $found[1]);
$required=['/registergjaccount','/logingjaccount','/backupgjaccount20','/syncgjaccount20','/submitgjuserinfo','/getgjlevels21','/uploadgjlevel22','/downloadgjlevel22','/deletegjleveluser20','/updategjleveldesc20','/getgjsonginfo','/getgjcomments21','/uploadgjcomment21','/deletegjcomment20','/getgjaccountcomments20','/uploadgjacccomment20','/deletegjacccomment20','/likegjitem211','/uploadfriendrequest20','/getgjfriendrequests20','/acceptgjfriendrequest20','/removegjfriend20','/blockgjuser20','/unblockgjuser20','/getgjmessages20','/downloadgjmessage20','/uploadgjmessage20','/deletegjmessages20','/suggestgjstars20','/rategjstars211','/rategjdemon21','/reportgjlevel','/getgjdailylevel','/getgjgauntlets21','/getgjmappacks21','/getgjlevelscores211','/getgjlevelscoresplat','/getgjrewards','/getgjchallenges'];
$missing=array_values(array_diff($required, $routes));
echo $missing === [] ? 'OK' : 'MISSING:'.implode(',', $missing);
PHP
)"

expect_eq "Required Application routes" "$ROUTE_RESULT" "OK"

for f in \
getGJLevelLists.php \
uploadGJLevelList.php \
deleteGJLevelList.php \
getGJCommentHistory.php \
getGJTopArtists.php \
getAccountURL.php \
getCustomContentURL.php
do
    if [ -f "public/database/$f" ]; then
        pass "Standalone $f"
    else
        fail "Standalone $f"
    fi
done

echo
echo "===== HEALTH ====="

H="$(
api_get /health
)"

expect_eq "Local health" "$H" "1"

PH="$(
curl -sS \
    --connect-timeout 5 \
    --max-time 20 \
    "$PUBLIC/health"
)"

expect_eq "Public health" "$PH" "1"

echo
echo "===== ACCOUNT REGISTER ====="

R1="$(
post registerGJAccount \
    -d "userName=$U1" \
    -d "password=$P1" \
    -d "email=$E1"
)"

R2="$(
post registerGJAccount \
    -d "userName=$U2" \
    -d "password=$P2" \
    -d "email=$E2"
)"

expect_not "Register account A" "$R1" "-1"
expect_not "Register account B" "$R2" "-1"

eval "$(
U1="$U1" U2="$U2" php <<'PHP'
<?php
require 'vendor/autoload.php';

$db=\MuchoCore\V71\DatabaseBridge::pdo();

foreach(['U1'=>getenv('U1'),'U2'=>getenv('U2')] as $k=>$name){
    $q=$db->prepare("
        SELECT
            a.account_id,
            COALESCE(p.user_id,a.account_id)
        FROM accounts a
        LEFT JOIN profiles p
          ON p.account_id=a.account_id
        WHERE a.username=?
        LIMIT 1
    ");

    $q->execute([$name]);
    $r=$q->fetch(PDO::FETCH_NUM);

    echo ($k==='U1'?'AID1':'AID2').
        '='.(int)($r[0]??0)."\n";

    echo ($k==='U1'?'UID1':'UID2').
        '='.(int)($r[1]??0)."\n";
}
PHP
)"

if [ "$AID1" -gt 0 ] && [ "$AID2" -gt 0 ]; then
    pass "Registered accounts exist in DB"
else
    fail "Registered accounts exist in DB"
fi

echo
echo "===== ACCOUNT LOGIN ====="

L1="$(
post loginGJAccount \
    -d "userName=$U1" \
    -d "password=$P1"
)"

L2="$(
post loginGJAccount \
    -d "userName=$U2" \
    -d "password=$P2"
)"

expect_not "Login A" "$L1" "-1"
expect_not "Login B" "$L2" "-1"

# Pin the native GD GJP2 wire contract independently of AccountService constants.
GJP2_A="$(
    PASSWORD="$P1" php -r 'echo sha1((string)getenv("PASSWORD") . "mI29fmAnxgTs");'
)"
GJP2_B="$(
    PASSWORD="$P2" php -r 'echo sha1((string)getenv("PASSWORD") . "mI29fmAnxgTs");'
)"
L1_GJP2="$(
curl -sS \
    --connect-timeout 5 \
    --max-time 20 \
    -H "Host: $HOST" \
    -H "CF-Connecting-IP: $TEST_IP" \
    -X POST \
    "$DOMAIN/a/accounts/loginGJAccount22.php" \
    -d "userName=$U1" \
    -d "gjp2=$GJP2_A" \
    -d 'gameVersion=22' \
    -d 'binaryVersion=51'
)"
expect_eq "GD 2.209 GJP2 login via /a/accounts HTTP route" "$L1_GJP2" "$AID1,$UID1"

BAD_GJP2_LOGIN="$(
    curl -sS \
        --connect-timeout 5 \
        --max-time 20 \
        -H "Host: $HOST" \
        -H "CF-Connecting-IP: $TEST_IP" \
        -X POST \
        "$DOMAIN/a/accounts/loginGJAccount22.php" \
        -d "userName=$U1" \
        -d 'gjp2=0000000000000000000000000000000000000000' \
        -d 'gameVersion=22' \
        -d 'binaryVersion=51'
)"
expect_eq "Reject invalid GD 2.209 GJP2 login" "$BAD_GJP2_LOGIN" "-1"

BAD_LOGIN="$(
post loginGJAccount \
    -d "userName=$U1" \
    -d 'password=V80_WRONG_PASSWORD'
)"

expect_eq "Reject wrong password" "$BAD_LOGIN" "-1"

echo
echo "===== USER CORE ====="

US="$(
post updateGJUserScore22 \
    -d "accountID=$AID1" \
    -d "gjp2=$GJP2_A" \
    -d "userName=$U1" \
    -d 'stars=123' \
    -d 'demons=4' \
    -d 'diamonds=321' \
    -d 'coins=7' \
    -d 'userCoins=8' \
    -d 'icon=1' \
    -d 'color1=2' \
    -d 'color2=3' \
    -d 'color3=4' \
    -d 'iconType=0' \
    -d 'special=1' \
    -d 'accGlow=7' \
    -d 'dinfo=1,2,3,4,5' \
    -d 'sinfo=6,7,8,9,10,11' \
    -d 'pinfo=12,13,14,15'
)"

expect_not "Update user score" "$US" "-1"

UI="$(
post getGJUserInfo20 \
    -d "targetAccountID=$AID1" \
    -d "accountID=$AID1" \
    -d "gjp2=$GJP2_A" \
    -d 'gameVersion=22' \
    -d 'binaryVersion=51'
)"

expect_contains "Get user info" "$UI" "$U1"

SEARCH_USER="$(
post getGJUsers20 \
    -d "str=$U1" \
    -d 'page=0'
)"

expect_contains "Search user" "$SEARCH_USER" "$U1"
expect_contains "2.2 user info demon state" "$UI" ':55:1,2,3,4,5'
expect_contains "2.2 user info star state" "$UI" ':56:6,7,8,9,10,11'
expect_contains "2.2 user info platformer state" "$UI" ':57:12,13,14,15'
expect_contains "2.2 user info color3" "$UI" ':51:4'
# The key-15 special icon flag belongs to the *search/leaderboard*
# user record. getGJUserInfo20 does not emit key 15 (also true in MegaSa1nt).
expect_contains "2.2 user search special" "$SEARCH_USER" ':15:1'
expect_contains "2.2 user info glow" "$UI" ':28:7'

echo
echo "===== 2.2 PLATFORMER SCORES ====="

PLATFORMER_LEVEL="$(
    post uploadGJLevel22 \
        -d "accountID=$AID1" \
        -d "gjp2=$GJP2_A" \
        -d 'levelName=Mucho 2.2 Platformer Regression' \
        --data-urlencode "levelDesc=Mucho 2.2 platformer description" \
        -d 'levelString=MUCHO_22_PLATFORMER_LEVEL' \
        -d 'levelVersion=1' \
        -d 'gameVersion=22' \
        -d 'binaryVersion=45' \
        -d 'levelLength=5' \
        -d 'objects=2200'
)"

if [[ "$PLATFORMER_LEVEL" =~ ^[0-9]+$ ]] && [ "$PLATFORMER_LEVEL" -gt 0 ]; then
    pass "Upload 2.2 platformer level"
else
    fail "Upload 2.2 platformer level :: got=[$PLATFORMER_LEVEL]"
    PLATFORMER_LEVEL=0
fi

if [ "$PLATFORMER_LEVEL" -gt 0 ]; then
    PS="$(
        post getGJLevelScoresPlat \
            -d "accountID=$AID1" \
            -d "gjp2=$GJP2_A" \
            -d "levelID=$PLATFORMER_LEVEL" \
            -d 'time=12345' \
            -d 'points=987' \
            -d 'mode=0' \
            -d 'type=1'
    )"

    expect_contains "2.2 platformer leaderboard username" "$PS" "$U1"
    expect_contains "2.2 platformer leaderboard color3" "$PS" ':15:4'
fi

echo
echo "===== LEVEL CORE ====="

DESC1="$(
printf 'V8 regression description A' |
base64 -w0
)"

DESC2="$(
printf 'V8 regression description B' |
base64 -w0
)"

LEVEL_ID="$(
post uploadGJLevel22 \
    -d "accountID=$AID1" \
    -d "gjp2=$GJP2_A" \
    -d 'levelName=Mucho V80 Regression' \
    --data-urlencode "levelDesc=$DESC1" \
    -d 'levelString=MUCHO_V80_LEVEL_DATA_A' \
    -d 'levelVersion=1' \
    -d 'gameVersion=22' \
    -d 'binaryVersion=45' \
    -d 'levelLength=2' \
    -d 'objects=8080' \
    -d 'coins=3' \
    -d 'requestedStars=7'
)"

if [[ "$LEVEL_ID" =~ ^[0-9]+$ ]] && [ "$LEVEL_ID" -gt 0 ]; then
    pass "Upload level"
else
    fail "Upload level :: got=[$LEVEL_ID]"
    LEVEL_ID=0
fi

if [ "$LEVEL_ID" -gt 0 ]; then

    LS="$(
        post getGJLevels21 \
            -d 'type=0' \
            -d "str=$LEVEL_ID" \
            -d 'page=0' \
            -d 'gameVersion=22'
    )"

    expect_contains "Search level by ID" "$LS" "1:$LEVEL_ID:"

    RATING_FEED="$(api_get "/api/v2/ratings.php?limit=1" | php -r '
        $j=json_decode(stream_get_contents(STDIN),true);
        echo (int)(($j["ok"]??false)===true && is_array($j["events"]??null)
            && count($j["events"])<=1 && is_int($j["next_after_id"]??null)
            && is_bool($j["has_more"]??null));
    ')"
    expect_eq "Public rating feed HTTP contract" "$RATING_FEED" "1"
    RATING_ERROR="$(api_get "/api/v2/ratings.php?limit=51" | php -r '
        $j=json_decode(stream_get_contents(STDIN),true); echo (int)(($j["error"]??null)==="invalid_limit");
    ')"
    expect_eq "Public rating feed rejects oversized pagination" "$RATING_ERROR" "1"
    PUBLIC_LEVEL="$(api_get "/api/v2/levels.php?q=$LEVEL_ID" | php -r '
        $body = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        $levels = $body["levels"] ?? [];
        echo (int)(
            count($levels) === 1 && ($body["total"] ?? null) === 1
            && array_key_exists("next_page", $body) && $body["next_page"] === null
            && ($levels[0]["id"] ?? null) === (int)$argv[1]
            && ($levels[0]["creator"]["account_id"] ?? null) === (int)$argv[2]
            && ($levels[0]["name"] ?? null) === "Mucho V80 Regression"
            && ($levels[0]["length"] ?? null) === 2
            && ($levels[0]["coins"] ?? null) === 3
            && ($levels[0]["object_count"] ?? null) === 8080
            && ($levels[0]["two_player"] ?? null) === false
            && is_int($levels[0]["difficulty"] ?? null)
            && is_bool($levels[0]["demon"] ?? null)
            && !array_key_exists("level_data", $levels[0])
        );
    ' "$LEVEL_ID" "$AID1")"
    expect_eq "JSON catalog publishes level metadata using the game search" "$PUBLIC_LEVEL" "1"

    PUBLIC_TOTAL="$(api_get "/api/v2/levels.php?q=$LEVEL_ID&length=2&rating=unrated&original=1" | php -r '
        $body = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        echo $body["total"] ?? "missing";
    ')"
    expect_eq "JSON catalog combines native filters" "$PUBLIC_TOTAL" "1"

    for PAGE in 0 1; do
        PUBLIC_FAST="$(api_get "/api/v2/levels.php?q=$LEVEL_ID&include_total=0&page=$PAGE" | php -r '
            $body = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
            echo (int)(($body["ok"] ?? false) === true
                && array_key_exists("total", $body) && $body["total"] === null
                && array_key_exists("next_page", $body) && $body["next_page"] === null
                && count($body["levels"] ?? []) === (int)$argv[1]);
        ' "$((1-PAGE))")"
        expect_eq "JSON catalog count-free pagination (page $PAGE)" "$PUBLIC_FAST" "1"
    done

    PUBLIC_CURSOR="$(api_get "/api/v2/levels.php?view=id&before_id=$((LEVEL_ID+1))" | php -r '
        $body = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        $ids = array_column($body["levels"] ?? [], "id");
        $sorted = $ids;
        rsort($sorted, SORT_NUMERIC);
        echo (int)(($body["ok"] ?? false) === true
            && ($ids[0] ?? null) === (int)$argv[1]
            && $ids === $sorted && count($ids) === count(array_unique($ids))
            && count($ids) <= 10
            && array_key_exists("total", $body) && $body["total"] === null
            && array_key_exists("next_page", $body) && $body["next_page"] === null
            && array_key_exists("next_before_id", $body)
            && ($body["next_before_id"] === null
                || (count($ids) === 10 && $body["next_before_id"] === end($ids))));
    ' "$LEVEL_ID")"
    expect_eq "JSON catalog stable ID cursor" "$PUBLIC_CURSOR" "1"

    PUBLIC_END="$(api_get "/api/v2/levels.php?view=id&before_id=1" | php -r '
        $body = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        echo (int)(($body["ok"] ?? false) === true && ($body["levels"] ?? null) === []
            && array_key_exists("next_before_id", $body) && $body["next_before_id"] === null);
    ')"
    expect_eq "JSON catalog cursor exhaustion" "$PUBLIC_END" "1"

    for QUERY in "q=$LEVEL_ID&game_version=21" 'q=Mucho%20V80%25Regression' \
        "q=$LEVEL_ID&length=1" "q=$LEVEL_ID&rating=rated" \
        "q=$LEVEL_ID&award=mythic" "q=$LEVEL_ID&two_player=1"; do
        PUBLIC_TOTAL="$(api_get "/api/v2/levels.php?$QUERY" | php -r '
            $body = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
            echo $body["total"] ?? "missing";
        ')"
        expect_eq "JSON catalog filter excludes unmatched levels ($QUERY)" "$PUBLIC_TOTAL" "0"
    done

    for QUERY in 'length=6' 'award=unknown' 'rating=maybe' 'original=2' 'two_player%5B%5D=1' 'verified_coins=invalid' 'include_total=2' 'before_id=1' 'view=id&before_id=-1' 'view=id&before_id%5B%5D=2' 'view=id&page=1' 'view=id&include_total=1'; do
        ERROR="$(api_get "/api/v2/levels.php?$QUERY" | php -r '
            $body = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
            echo (int)(($body["ok"] ?? null) === false && str_starts_with($body["error"] ?? "", "invalid_"));
        ')"
        expect_eq "JSON catalog rejects invalid filter ($QUERY)" "$ERROR" "1"
    done

    LD="$(
        post downloadGJLevel22 \
            -d "levelID=$LEVEL_ID" \
            -d 'gameVersion=22'
    )"

    expect_contains "Download level" "$LD" 'MUCHO_V80_LEVEL_DATA_A'

    DU="$(
        post updateGJLevelDesc20 \
            -d "accountID=$AID1" \
            -d "gjp2=$GJP2_A" \
            -d "levelID=$LEVEL_ID" \
            --data-urlencode "levelDesc=$DESC2"
    )"

    expect_eq "Update level description" "$DU" "1"

    WRONG="$(
        post updateGJLevelDesc20 \
            -d "accountID=$AID2" \
            -d "gjp2=$GJP2_B" \
            -d "levelID=$LEVEL_ID" \
            --data-urlencode "levelDesc=$DESC1"
    )"

    expect_eq "Reject foreign level edit" "$WRONG" "-1"

    echo
    echo "===== GD 1.9 PROTOCOL ====="

    legacy_gjp() {
        php -r '
            $password=(string)$argv[1];
            $key="37526";
            $result="";
            for($i=0,$n=strlen($password);$i<$n;$i++){
                $result.=$password[$i] ^ $key[$i % strlen($key)];
            }
            echo rtrim(strtr(base64_encode($result),"+/","-_"),"=");
        ' "$1"
    }

    GJP19="$(legacy_gjp "$P1")"

    # Distinguish a malformed 1.9 credential from HTTP routing or request
    # decoding regressions without ever printing password or GJP material.
    LEGACY_GJP_AUTH="$(
        AID="$AID1" ENCODED_GJP="$GJP19" php <<'PHP'
<?php
require 'vendor/autoload.php';
try {
    $auth = new \MuchoCore\Account\AccountAuthenticator(
        \MuchoCore\V71\DatabaseBridge::pdo()
    );
    $auth->authenticate(
        (int)getenv('AID'),
        (string)getenv('ENCODED_GJP')
    );
    echo '1';
} catch (Throwable) {
    echo '-1';
}
PHP
    )"
    expect_eq "GD 1.9 generated GJP authenticates against acceptance DB" "$LEGACY_GJP_AUTH" "1"

    LEGACY_DESC="Legacy Mucho 1.9 description"
    LEGACY_DESC_B64="$(
        printf '%s' "$LEGACY_DESC" |
        base64 -w0 |
        tr '+/' '-_'
    )"

    LEGACY_LEVEL_ID="$(
        post uploadGJLevel19 \
            -d "accountID=$AID1" \
            -d "gjp=$GJP19" \
            -d "userName=$U1" \
            -d 'levelName=Mucho Legacy 19' \
            --data-urlencode "levelDesc=$LEGACY_DESC" \
            -d 'levelString=MUCHO_LEGACY_19_LEVEL' \
            -d 'levelVersion=1' \
            -d 'gameVersion=19' \
            -d 'binaryVersion=25' \
            -d 'levelLength=2' \
            -d 'objects=1900'
    )"

    if [[ "$LEGACY_LEVEL_ID" =~ ^[0-9]+$ ]] && [ "$LEGACY_LEVEL_ID" -gt 0 ]; then
        pass "GD 1.9 level upload with GJP"
    else
        fail "GD 1.9 level upload with GJP :: got=[$LEGACY_LEVEL_ID]"
        LEGACY_LEVEL_ID=0
    fi

    if [ "$LEGACY_LEVEL_ID" -gt 0 ]; then
        LEGACY_LIST="$(
            post getGJLevels19 \
                -d 'type=0' \
                -d "str=$LEGACY_LEVEL_ID" \
                -d 'page=0' \
                -d 'gameVersion=19' \
                -d 'binaryVersion=25'
        )"

        expect_contains \
            "GD 1.9 list keeps legacy description encoding" \
            "$LEGACY_LIST" \
            "3:$LEGACY_DESC_B64:"

        LEGACY_DOWNLOAD="$(
            post downloadGJLevel19 \
                -d "levelID=$LEGACY_LEVEL_ID" \
                -d 'gameVersion=19' \
                -d 'binaryVersion=25'
        )"

        expect_contains \
            "GD 1.9 download decodes description" \
            "$LEGACY_DOWNLOAD" \
            "3:$LEGACY_DESC:"

        RESTRICTED_LEVEL_ID="$(
            post uploadGJLevel19 \
                -d "accountID=$AID1" \
                -d "gjp=$GJP19" \
                -d "userName=$U1" \
                -d 'levelName=Mucho Legacy Restricted 19' \
                --data-urlencode "levelDesc=$LEGACY_DESC" \
                -d 'levelString=MUCHO_LEGACY_19_RESTRICTED' \
                -d 'levelVersion=1' \
                -d 'gameVersion=19' \
                -d 'binaryVersion=25' \
                -d 'unlisted1=1' \
                -d 'unlisted2=1'
        )"

        if [[ "$RESTRICTED_LEVEL_ID" =~ ^[0-9]+$ ]] && [ "$RESTRICTED_LEVEL_ID" -gt 0 ]; then
            pass "GD 1.9 restricted level upload"
        else
            fail "GD 1.9 restricted level upload :: got=[$RESTRICTED_LEVEL_ID]"
            RESTRICTED_LEVEL_ID=0
        fi

        if [ "$RESTRICTED_LEVEL_ID" -gt 0 ]; then
            RESTRICTED_JSON="$(api_get "/api/v2/levels.php?q=$RESTRICTED_LEVEL_ID" | php -r '
                $body = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
                echo (int)(($body["total"] ?? null) === 0 && ($body["levels"] ?? null) === []);
            ')"
            expect_eq "JSON catalog excludes restricted levels from results and total" "$RESTRICTED_JSON" "1"

            RESTRICTED_PUBLIC="$(
                post downloadGJLevel19 \
                    -d "levelID=$RESTRICTED_LEVEL_ID" \
                    -d 'gameVersion=19' \
                    -d 'binaryVersion=25'
            )"

            expect_eq \
                "GD 1.9 rejects restricted download without auth" \
                "$RESTRICTED_PUBLIC" \
                "-1"

            RESTRICTED_OWNER="$(
                post downloadGJLevel19 \
                    -d "levelID=$RESTRICTED_LEVEL_ID" \
                    -d 'gameVersion=19' \
                    -d 'binaryVersion=25' \
                    -d "accountID=$AID1" \
                    -d "gjp=$GJP19"
            )"

            expect_contains \
                "GD 1.9 allows restricted owner download" \
                "$RESTRICTED_OWNER" \
                "MUCHO_LEGACY_19_RESTRICTED"
        fi
    fi
    echo
    echo "===== COMMENTS / LIKES ====="

    COMMENT="$(
        printf 'Mucho V80 level comment' |
        base64 -w0
    )"

    CID="$(
        post uploadGJComment21 \
            -d "accountID=$AID1" \
            -d "gjp2=$GJP2_A" \
            -d "levelID=$LEVEL_ID" \
            --data-urlencode "comment=$COMMENT" \
            -d 'percent=77' \
            -d 'gameVersion=22' \
            -d 'binaryVersion=51'
    )"

    if [[ "$CID" =~ ^[0-9]+$ ]] && [ "$CID" -gt 0 ]; then
        pass "Upload level comment"
    else
        fail "Upload level comment :: got=[$CID]"
        CID=0
    fi

    GC="$(
        post getGJComments21 \
            -d "levelID=$LEVEL_ID" \
            -d 'page=0' \
            -d 'gameVersion=22' \
            -d 'binaryVersion=51' \
            -d "accountID=$AID1" \
            -d "gjp2=$GJP2_A"
    )"

    if [ "$CID" -gt 0 ]; then
        expect_contains "Get level comments" "$GC" "$CID"
    fi

    if [ "$CID" -gt 0 ]; then
        SELF_LIKE="$(
            post likeGJItem211 \
                -d "accountID=$AID1" \
                -d "gjp2=$GJP2_A" \
                -d "itemID=$CID" \
                -d 'type=2' \
                -d 'like=1'
        )"
        expect_eq "Reject own comment reaction" "$SELF_LIKE" "-1"

        SELF_SCORE="$(CID="$CID" php -r 'require "vendor/autoload.php"; $db=\MuchoCore\V71\DatabaseBridge::pdo(); $q=$db->prepare("SELECT likes FROM comments WHERE id=?"); $q->execute([(int)getenv("CID")]); echo (int)$q->fetchColumn();')"
        expect_eq "Own reaction does not change net score" "$SELF_SCORE" "0"

        DISLIKE="$(
            post likeGJItem211 \
                -d "accountID=$AID2" \
                -d "gjp2=$GJP2_B" \
                -d "itemID=$CID" \
                -d "levelID=$LEVEL_ID" \
                -d 'type=2' \
                -d 'like=0'
        )"
        expect_eq "Dislike comment with levelID context" "$DISLIKE" "1"

        DISLIKE_STATE="$(CID="$CID" AID="$AID2" php -r 'require "vendor/autoload.php"; $db=\MuchoCore\V71\DatabaseBridge::pdo(); $q=$db->prepare("SELECT c.likes, l.is_like FROM comments c INNER JOIN likes l ON l.item_id=c.id AND l.type=2 WHERE c.id=? AND l.account_id=?"); $q->execute([(int)getenv("CID"),(int)getenv("AID")]); $r=$q->fetch(PDO::FETCH_ASSOC); if(!$r){exit(2);} echo (int)$r["likes"].":".(int)$r["is_like"];')"
        expect_eq "First dislike decrements net score" "$DISLIKE_STATE" "-1:0"

        DISLIKE_REPEAT="$(
            post likeGJItem211 \
                -d "accountID=$AID2" \
                -d "gjp2=$GJP2_B" \
                -d "itemID=$CID" \
                -d 'type=2' \
                -d 'like=0'
        )"
        expect_eq "Repeated dislike response" "$DISLIKE_REPEAT" "1"
        DISLIKE_REPEAT_STATE="$(CID="$CID" AID="$AID2" php -r 'require "vendor/autoload.php"; $db=\MuchoCore\V71\DatabaseBridge::pdo(); $q=$db->prepare("SELECT c.likes, l.is_like FROM comments c INNER JOIN likes l ON l.item_id=c.id AND l.type=2 WHERE c.id=? AND l.account_id=?"); $q->execute([(int)getenv("CID"),(int)getenv("AID")]); $r=$q->fetch(PDO::FETCH_ASSOC); if(!$r){exit(2);} echo (int)$r["likes"].":".(int)$r["is_like"];')"
        expect_eq "Repeated dislike is idempotent" "$DISLIKE_REPEAT_STATE" "-1:0"

        LIKE="$(
            post likeGJItem211 \
                -d "accountID=$AID2" \
                -d "gjp2=$GJP2_B" \
                -d "itemID=$CID" \
                -d 'type=2' \
                -d 'like=1'
        )"
        expect_eq "Switch dislike to like" "$LIKE" "1"
        LIKE_STATE="$(CID="$CID" AID="$AID2" php -r 'require "vendor/autoload.php"; $db=\MuchoCore\V71\DatabaseBridge::pdo(); $q=$db->prepare("SELECT c.likes, l.is_like FROM comments c INNER JOIN likes l ON l.item_id=c.id AND l.type=2 WHERE c.id=? AND l.account_id=?"); $q->execute([(int)getenv("CID"),(int)getenv("AID")]); $r=$q->fetch(PDO::FETCH_ASSOC); if(!$r){exit(2);} echo (int)$r["likes"].":".(int)$r["is_like"];')"
        expect_eq "Switching dislike to like changes score by 2" "$LIKE_STATE" "1:1"

        LIKE_REPEAT="$(
            post likeGJItem211 \
                -d "accountID=$AID2" \
                -d "gjp2=$GJP2_B" \
                -d "itemID=$CID" \
                -d 'type=2' \
                -d 'like=1'
        )"
        expect_eq "Repeated like response" "$LIKE_REPEAT" "1"
        LIKE_REPEAT_STATE="$(CID="$CID" AID="$AID2" php -r 'require "vendor/autoload.php"; $db=\MuchoCore\V71\DatabaseBridge::pdo(); $q=$db->prepare("SELECT c.likes, l.is_like FROM comments c INNER JOIN likes l ON l.item_id=c.id AND l.type=2 WHERE c.id=? AND l.account_id=?"); $q->execute([(int)getenv("CID"),(int)getenv("AID")]); $r=$q->fetch(PDO::FETCH_ASSOC); if(!$r){exit(2);} echo (int)$r["likes"].":".(int)$r["is_like"];')"
        expect_eq "Repeated like is idempotent" "$LIKE_REPEAT_STATE" "1:1"

        DISLIKE_AGAIN="$(
            post likeGJItem211 \
                -d "accountID=$AID2" \
                -d "gjp2=$GJP2_B" \
                -d "itemID=$CID" \
                -d 'type=2' \
                -d 'like=0'
        )"
        expect_eq "Switch like back to dislike" "$DISLIKE_AGAIN" "1"
        REVERSED_SCORE="$(CID="$CID" AID="$AID2" php -r 'require "vendor/autoload.php"; $db=\MuchoCore\V71\DatabaseBridge::pdo(); $q=$db->prepare("SELECT c.likes,l.is_like FROM comments c JOIN likes l ON l.item_id=c.id AND l.type=2 WHERE c.id=? AND l.account_id=?"); $q->execute([(int)getenv("CID"),(int)getenv("AID")]); $r=$q->fetch(PDO::FETCH_ASSOC); echo (int)$r["likes"].":".(int)$r["is_like"];')"
        expect_eq "Switching like to dislike changes score by -2" "$REVERSED_SCORE" "-1:0"

        DELC="$(
            post deleteGJComment20 \
                -d "accountID=$AID1" \
                -d "gjp2=$GJP2_A" \
                -d "commentID=$CID"
        )"

        expect_eq "Delete own level comment" "$DELC" "1"

        ORPHAN="$(
            CID="$CID" php <<'PHP'
<?php
require 'vendor/autoload.php';
$db=\MuchoCore\V71\DatabaseBridge::pdo();

$q=$db->prepare(
    "SELECT COUNT(*)
     FROM likes
     WHERE item_id=?
       AND type=2"
);

$q->execute([(int)getenv('CID')]);

echo (int)$q->fetchColumn();
PHP
        )"

        expect_eq "No orphan comment likes" "$ORPHAN" "0"
    fi

    ACC_COMMENT="$(
        printf 'Mucho V80 account comment' |
        base64 -w0
    )"

    ACID="$(
        post uploadGJAccComment20 \
            -d "accountID=$AID1" \
            -d "gjp2=$GJP2_A" \
            --data-urlencode "comment=$ACC_COMMENT" \
            -d 'gameVersion=22' \
            -d 'binaryVersion=51'
    )"

    if [[ "$ACID" =~ ^[0-9]+$ ]] && [ "$ACID" -gt 0 ]; then
        pass "Upload account comment"

        # GD upload replies with status 1, not the newly assigned comment ID.
        # Resolve the inserted row for this test-owned account before reading
        # and deleting it; otherwise later runs delete comment ID 1 by mistake.
        ACID="$(latest_pk account_comments "$AID1" "$AID1")"
        if ! [[ "$ACID" =~ ^[0-9]+$ ]] || [ "$ACID" -le 0 ]; then
            fail "Resolve account comment ID"
            ACID=0
        else
            pass "Resolve account comment ID"
        fi

        GA="$(
            post getGJAccountComments20 \
                -d "accountID=$AID1" \
                -d 'page=0' \
                -d 'gameVersion=22' \
                -d 'binaryVersion=51'
        )"

        # Keep the precise HTTP response in the isolated acceptance log on
        # failure. This is a synthetic comment belonging to a test-only user.
        if [[ "$GA" == *"$ACID"* ]]; then
            pass "Get account comments"
        else
            fail "Get account comments :: missing=[$ACID] response=[$(printf '%s' "$GA" | head -c 240)]"
        fi

        DAC="$(
            post deleteGJAccComment20 \
                -d "accountID=$AID1" \
                -d "gjp2=$GJP2_A" \
                -d "commentID=$ACID"
        )"

        expect_eq "Delete account comment" "$DAC" "1"
    else
        fail "Upload account comment :: got=[$ACID]"
    fi
fi

echo
echo "===== SOCIAL ====="

FR="$(
post uploadFriendRequest20 \
    -d "accountID=$AID1" \
    -d "gjp2=$GJP2_A" \
    -d "toAccountID=$AID2" \
    -d 'comment=VjgwIEZSSUVORA=='
)"

expect_eq "Send friend request" "$FR" "1"

FRID="$(latest_pk friend_requests "$AID1" "$AID2")"

if [[ "$FRID" =~ ^[0-9]+$ ]] && [ "$FRID" -gt 0 ]; then
    pass "Resolve friend request ID"
else
    fail "Resolve friend request ID"
    FRID=0
fi

FGET="$(
post getGJFriendRequests20 \
    -d "accountID=$AID2" \
    -d "gjp2=$GJP2_B" \
    -d 'page=0'
)"

expect_not "Get friend requests" "$FGET" "-1"

if [ "$FRID" -gt 0 ]; then
    FA="$(
        post acceptGJFriendRequest20 \
            -d "accountID=$AID2" \
            -d "gjp2=$GJP2_B" \
            -d "requestID=$FRID"
    )"

    expect_eq "Accept friend request" "$FA" "1"
fi

UL="$(
post getGJUserList20 \
    -d "accountID=$AID1" \
    -d "gjp2=$GJP2_A" \
    -d 'type=0'
)"

expect_not "Friend user list" "$UL" "-1"

echo
echo "===== MESSAGES ====="

MESSAGE_SUBJECT='MuchoCore: Subject #|~ Привет'
MESSAGE_BODY='MuchoCore: Body #|~ -4 Привет 😀'
MESSAGE_SUBJECT_WIRE="$(
    MESSAGE_SUBJECT="$MESSAGE_SUBJECT" php -r '
        require "vendor/autoload.php";
        echo (new \MuchoCore\Protocol\GdMessageEncoder())
            ->encodeSubject((string)getenv("MESSAGE_SUBJECT"));
    '
)"
MESSAGE_BODY_WIRE="$(
    MESSAGE_BODY="$MESSAGE_BODY" php -r '
        require "vendor/autoload.php";
        echo (new \MuchoCore\Protocol\GdMessageEncoder())
            ->encodeBody((string)getenv("MESSAGE_BODY"));
    '
)"

MS="$(
post uploadGJMessage20 \
    -d "accountID=$AID1" \
    -d "gjp2=$GJP2_A" \
    -d "toAccountID=$AID2" \
    -d "subject=$MESSAGE_SUBJECT_WIRE" \
    -d "body=$MESSAGE_BODY_WIRE"
)"

expect_eq "Send GD 2.2 encoded message" "$MS" "1"

ML="$(
post getGJMessages20 \
    -d "accountID=$AID2" \
    -d "gjp2=$GJP2_B" \
    -d 'page=0' \
    -d 'getSent=0'
)"

expect_not "Get messages" "$ML" "-1"
expect_contains "Message list serializes Base64 subject" "$ML" ":4:$MESSAGE_SUBJECT_WIRE:"

MID="$(latest_pk messages "$AID1" "$AID2")"

if [[ "$MID" =~ ^[0-9]+$ ]] && [ "$MID" -gt 0 ]; then
    pass "Resolve message ID"

    STORED_MESSAGE="$(
        MID="$MID" MESSAGE_SUBJECT="$MESSAGE_SUBJECT" MESSAGE_BODY="$MESSAGE_BODY" php -r '
            require "vendor/autoload.php";
            $db=\MuchoCore\V71\DatabaseBridge::pdo();
            $q=$db->prepare("SELECT subject,body,content_format FROM messages WHERE id=? LIMIT 1");
            $q->execute([(int)getenv("MID")]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            echo $row
                && $row["subject"]===getenv("MESSAGE_SUBJECT")
                && $row["body"]===getenv("MESSAGE_BODY")
                && (int)$row["content_format"]===1 ? "1" : "0";
        '
    )"
    expect_eq "Database stores decoded plaintext message" "$STORED_MESSAGE" "1"

    MR="$(
        post downloadGJMessage20 \
            -d "accountID=$AID2" \
            -d "gjp2=$GJP2_B" \
            -d "messageID=$MID"
    )"

    expect_not "Download/read message" "$MR" "-1"
    expect_contains "Download serializes Base64 subject" "$MR" ":4:$MESSAGE_SUBJECT_WIRE:"
    expect_contains "Download serializes XOR/Base64 body" "$MR" ":5:$MESSAGE_BODY_WIRE:"
    expect_contains "Download marks message read" "$MR" ":8:1:"

    MD="$(
        post deleteGJMessages20 \
            -d "accountID=$AID2" \
            -d "gjp2=$GJP2_B" \
            -d "messageID=$MID" \
            -d 'isSender=0'
    )"
    expect_eq "Delete received message copy" "$MD" "1"

    MR_DELETED_RECEIVER="$(
        post downloadGJMessage20 \
            -d "accountID=$AID2" \
            -d "gjp2=$GJP2_B" \
            -d "messageID=$MID"
    )"
    expect_eq "Deleted receiver copy cannot be downloaded" "$MR_DELETED_RECEIVER" "-1"

    MSENT="$(
        post getGJMessages20 \
            -d "accountID=$AID1" \
            -d "gjp2=$GJP2_A" \
            -d 'page=0' \
            -d 'getSent=1'
    )"
    expect_contains "Recipient deletion preserves sender outbox" "$MSENT" "1:$MID:"

    MDS="$(
        post deleteGJMessages20 \
            -d "accountID=$AID1" \
            -d "gjp2=$GJP2_A" \
            -d "messageID=$MID" \
            -d 'isSender=1'
    )"
    expect_eq "Delete sender outbox copy" "$MDS" "1"
    MR_DELETED_SENDER="$(
        post downloadGJMessage20 \
            -d "accountID=$AID1" \
            -d "gjp2=$GJP2_A" \
            -d "messageID=$MID" \
            -d 'isSender=1'
    )"
    expect_eq "Deleted sender copy cannot be downloaded" "$MR_DELETED_SENDER" "-1"
else
    fail "Resolve message ID"
fi

echo
echo "===== FRIEND REMOVE / BLOCK ====="

RF="$(
post removeGJFriend20 \
    -d "accountID=$AID1" \
    -d "gjp2=$GJP2_A" \
    -d "targetAccountID=$AID2"
)"

expect_eq "Remove friend" "$RF" "1"

BL="$(
post blockGJUser20 \
    -d "accountID=$AID1" \
    -d "gjp2=$GJP2_A" \
    -d "targetAccountID=$AID2"
)"

expect_eq "Block user" "$BL" "1"

UBL="$(
post unblockGJUser20 \
    -d "accountID=$AID1" \
    -d "gjp2=$GJP2_A" \
    -d "targetAccountID=$AID2"
)"

expect_eq "Unblock user" "$UBL" "1"

echo
echo "===== MUSIC ====="

SONG_FIXTURE="$(php tests/integration/music-fixture.php --create)"
expect_eq "Seed verified song fixture" "$SONG_FIXTURE" "1"

SONG="$(
post getGJSongInfo \
    -d 'songID=99999001'
)"

expect_contains "Known song" "$SONG" 'MuchoCore Acceptance Fixture'

UNKNOWN="$(
post getGJSongInfo \
    -d 'songID=999999999'
)"

expect_eq "Unknown song" "$UNKNOWN" "-1"

MUSIC="$(
api_get /api/v2/music
)"

if [[ "$MUSIC" == '-1' ]]; then
    echo "[SKIP] Legacy JSON music API not exposed; GD song endpoint tested above."
else
    expect_contains "Music API" "$MUSIC" '"id": 99999001'
fi

echo
echo "===== AUTH SECURITY SMOKE ====="

for ep in \
backupGJAccount20 \
syncGJAccount20 \
uploadGJLevel22 \
updateGJLevelDesc20 \
deleteGJLevelUser20 \
suggestGJStars20 \
rateGJStars211 \
rateGJDemon21 \
getGJLevelScores211 \
getGJLevelScoresPlat
do
    BODY="$(
        post "$ep" \
            -d "accountID=$AID1" \
            -d 'gjp2=INVALID_V80' \
            -d "levelID=$LEVEL_ID"
    )"

    if [ "$BODY" = "-1" ]; then
        pass "$ep rejects invalid auth"
    else
        fail "$ep invalid auth :: got=[$BODY]"
    fi
done

echo
echo "===== PUBLIC LEVEL REPORT ====="

if [ "$LEVEL_ID" -gt 0 ]; then
    REPORT1="$(
        post reportGJLevel \
            -d "levelID=$LEVEL_ID" \
            -d 'gameVersion=22' \
            -d 'binaryVersion=51'
    )"

    if [[ "$REPORT1" =~ ^[0-9]+$ ]] && [ "$REPORT1" -gt 0 ]; then
        pass "Public level report"
    else
        fail "Public level report :: got=[$REPORT1]"
    fi

    REPORT2="$(
        post reportGJLevel \
            -d "levelID=$LEVEL_ID"
    )"

    expect_eq "Duplicate report rejected by IP" "$REPORT2" "-1"
fi

echo
echo "===== DISCOVERY / REWARD ROUTE SMOKE ====="

for ep in \
getGJDailyLevel \
getGJGauntlets21 \
getGJMapPacks21 \
getGJRewards \
getGJChallenges
do
    CODE="$(
        curl -sS \
            --connect-timeout 5 \
            --max-time 20 \
            -o "/tmp/mucho_v80_${ep}" \
            -w '%{http_code}' \
            -H "Host: $HOST" \
            -H "CF-Connecting-IP: $TEST_IP" \
            -X POST \
            "$DOMAIN/database/${ep}.php"
    )"

    if [ "$CODE" = "200" ]; then
        pass "$ep HTTP 200"
    else
        fail "$ep HTTP=$CODE"
    fi
done

echo
echo "===== V7.1 STANDALONE SMOKE ====="

for ep in \
getGJLevelLists.php \
getGJCommentHistory.php \
getGJTopArtists.php \
getAccountURL.php \
getCustomContentURL.php
do
    CODE="$(
        curl -sS \
            --connect-timeout 5 \
            --max-time 20 \
            -o "/tmp/mucho_v80_${ep}" \
            -w '%{http_code}' \
            -H "Host: $HOST" \
            -X POST \
            "$DOMAIN/database/$ep"
    )"

    if [ "$CODE" = "200" ]; then
        pass "$ep HTTP 200"
    else
        fail "$ep HTTP=$CODE"
    fi
done

WL="$(
curl -sS \
    -H "Host: $HOST" \
    -X POST \
    "$DOMAIN/database/uploadGJLevelList.php" \
    -d 'accountID=0' \
    -d 'gjp2=INVALID' \
    -d 'listName=V80'
)"

if [ "$WL" = "-100" ] || [ "$WL" = "-1" ]; then
    pass "Level-list upload rejects invalid auth"
else
    fail "Level-list upload invalid auth :: got=[$WL]"
fi

DL="$(
curl -sS \
    -H "Host: $HOST" \
    -X POST \
    "$DOMAIN/database/deleteGJLevelList.php" \
    -d 'accountID=0' \
    -d 'gjp2=INVALID' \
    -d 'listID=1'
)"

expect_eq "Level-list delete rejects invalid auth" "$DL" "-1"

# The 2.209 native delete flow does not send the upload-only level secret.
# Require authentication, ownership, and an actual deletion even without it.
if [ "$LEVEL_ID" -gt 0 ] && [ "$AID1" -gt 0 ] && [ "$AID2" -gt 0 ]; then
    LIST_ID="$(post uploadGJLevelList \
        -d "accountID=$AID1" -d "gjp2=$GJP2_A" \
        -d 'secret=Wmfd2893gb7' -d 'listID=0' \
        -d 'listName=Native list delete regression' -d "listLevels=$LEVEL_ID")"
    if [[ "$LIST_ID" =~ ^[1-9][0-9]*$ ]]; then
        pass "Create disposable level list"
        expect_eq "Reject foreign list deletion without secret" \
            "$(post deleteGJLevelList -d "accountID=$AID2" -d "gjp2=$GJP2_B" -d "listID=$LIST_ID")" "-1"
        expect_eq "Reject invalid list deletion credential without secret" \
            "$(post deleteGJLevelList -d "accountID=$AID1" -d 'gjp2=INVALID' -d "listID=$LIST_ID")" "-1"
        expect_eq "Owner can delete list without upload secret" \
            "$(post deleteGJLevelList -d "accountID=$AID1" -d "gjp2=$GJP2_A" -d "listID=$LIST_ID")" "1"
        expect_eq "Deleted list cannot be deleted again" \
            "$(post deleteGJLevelList -d "accountID=$AID1" -d "gjp2=$GJP2_A" -d "listID=$LIST_ID")" "-1"
        expect_eq "Deleted list no longer appears in lookup" \
            "$(post getGJLevelLists -d 'type=0' -d "str=$LIST_ID")" "-1"
    else
        fail "Create disposable level list"
    fi
fi

echo
echo "===== LEVEL DELETE ====="

if [ "$LEVEL_ID" -gt 0 ]; then

    FOREIGN_DELETE="$(
        post deleteGJLevelUser20 \
            -d "accountID=$AID2" \
            -d "gjp2=$GJP2_B" \
            -d "levelID=$LEVEL_ID"
    )"

    expect_eq "Reject foreign level delete" "$FOREIGN_DELETE" "-1"

    LD="$(
        post deleteGJLevelUser20 \
            -d "accountID=$AID1" \
            -d "gjp2=$GJP2_A" \
            -d "levelID=$LEVEL_ID"
    )"

    expect_eq "Delete own level" "$LD" "1"

    AFTER="$(
        post downloadGJLevel22 \
            -d "levelID=$LEVEL_ID" \
            -d 'gameVersion=22'
    )"

    expect_eq "Deleted level unavailable" "$AFTER" "-1"
fi

echo
echo "===== GD 2.209 USER INFO ====="

USER_INFO_GJP2="$(
    PASSWORD="$P1" php -r 'echo sha1((string)getenv("PASSWORD") . "mI29fmAnxgTs");'
)"
USER_INFO_PAYLOAD='12,87,1|33,100,2|91,45,1'

USER_INFO_RESULT="$(
    post submitGJUserInfo \
        -d "accountID=$AID1" \
        -d "gjp2=$USER_INFO_GJP2" \
        -d "levelsInfo=$USER_INFO_PAYLOAD" \
        -d 'secret=Wmfv3899gc9' \
        -d 'gameVersion=22' \
        -d 'binaryVersion=51' \
        -d 'udid=v80-user-info-device'
)"
expect_eq "Authenticated submitGJUserInfo" "$USER_INFO_RESULT" "1"

USER_INFO_STORED="$(
    USER_INFO_ACCOUNT_ID="$AID1" USER_INFO_EXPECTED="$USER_INFO_PAYLOAD" php <<'PHP'
<?php
require 'vendor/autoload.php';
$db = \MuchoCore\V71\DatabaseBridge::pdo();
$stmt = $db->prepare(
    'SELECT levels_info FROM mucho_account_user_info WHERE account_id=:account_id'
);
$stmt->execute(['account_id'=>(int)getenv('USER_INFO_ACCOUNT_ID')]);
$stored = $stmt->fetchColumn();
echo is_string($stored) && hash_equals((string)getenv('USER_INFO_EXPECTED'), $stored)
    ? 'OK'
    : 'BAD';
PHP
)"
expect_eq "User-info payload persisted through HTTP" "$USER_INFO_STORED" "OK"

BAD_USER_INFO="$(
    post submitGJUserInfo \
        -d "accountID=$AID1" \
        -d 'gjp2=INVALID_V80' \
        -d 'levelsInfo=must-not-overwrite' \
        -d 'gameVersion=22' \
        -d 'binaryVersion=51'
)"
expect_eq "Reject invalid GJP2 on submitGJUserInfo" "$BAD_USER_INFO" "-1"

EMPTY_USER_INFO="$(
    post submitGJUserInfo \
        -d "accountID=$AID1" \
        -d "gjp2=$USER_INFO_GJP2" \
        -d 'levelsInfo=' \
        -d 'gameVersion=22' \
        -d 'binaryVersion=51'
)"
expect_eq "Empty submitGJUserInfo payload uses -2" "$EMPTY_USER_INFO" "-2"

ZERO_USER_INFO="$(
    post submitGJUserInfo \
        -d "accountID=$AID1" \
        -d "gjp2=$USER_INFO_GJP2" \
        -d 'levelsInfo=0' \
        -d 'gameVersion=22' \
        -d 'binaryVersion=51'
)"
expect_eq "Zero submitGJUserInfo payload uses -2" "$ZERO_USER_INFO" "-2"

USER_INFO_AFTER_REJECT="$(
    USER_INFO_ACCOUNT_ID="$AID1" USER_INFO_EXPECTED="$USER_INFO_PAYLOAD" php <<'PHP'
<?php
require 'vendor/autoload.php';
$db = \MuchoCore\V71\DatabaseBridge::pdo();
$stmt = $db->prepare(
    'SELECT levels_info FROM mucho_account_user_info WHERE account_id=:account_id'
);
$stmt->execute(['account_id'=>(int)getenv('USER_INFO_ACCOUNT_ID')]);
$stored = $stmt->fetchColumn();
echo is_string($stored) && hash_equals((string)getenv('USER_INFO_EXPECTED'), $stored)
    ? 'OK'
    : 'BAD';
PHP
)"
expect_eq "Rejected user-info submission preserves stored data" "$USER_INFO_AFTER_REJECT" "OK"

echo
echo "===== GD 2.209 EXE AUTHENTICATED HTTP / SQL REPLAY ====="

if [ "$AID1" -gt 0 ] && [ "$AID2" -gt 0 ] && [ -n "$GJP2_A" ] && [ -n "$GJP2_B" ]; then
    if MUCHO_EXE_AUTH_AID1="$AID1" MUCHO_EXE_AUTH_AID2="$AID2" \
        MUCHO_EXE_AUTH_GJP2_A="$GJP2_A" MUCHO_EXE_AUTH_GJP2_B="$GJP2_B" \
        MUCHO_EXE_AUTH_USERNAME_A="$U1" MUCHO_EXE_AUTH_USERNAME_B="$U2" \
        python3 tests/integration/gd2209-exe-authenticated-http.py; then
        pass "GD 2.209 EXE-shaped authenticated HTTP and SQL persistence"
    else
        fail "GD 2.209 EXE-shaped authenticated HTTP and SQL persistence"
    fi
else
    fail "GD 2.209 EXE auth fixture requires both registered test accounts"
fi

echo
echo "===== FINAL HEALTH ====="

FH="$(api_get /health)"
expect_eq "Final health" "$FH" "1"

echo
echo "========================================"
echo " V8.0 RESULT"
echo " PASS=$PASS"
echo " FAIL=$FAIL"
echo "========================================"

echo
echo "===== CRITICAL PATH GUARDS ====="
grep -q "this->auth->authenticate(\$accountId, \$credential)" "$ROOT/src/CloudSave/CloudSaveService.php"
grep -q "authenticate(\$accountId, \$credential)" "$ROOT/public/api/v2/music-upload.php"
grep -q 'storage/music-public' "$ROOT/docker/app-entrypoint.sh"
grep -q 'handle_path /music/\*' "$ROOT/docker/Caddyfile"
grep -q "/var/lib/muchocore/runtime.env" "$ROOT/public/api/v2/bootstrap.php"
grep -q "/var/lib/muchocore/runtime.env" "$ROOT/public/database/muchoProfileV1.php"
grep -q "MuchoCore\\\\Database\\\\Database" "$ROOT/src/V71/DatabaseBridge.php"
grep -q "require __DIR__ . '/../index.php';" "$ROOT/public/database/uploadGJComment20.php"
grep -q "require __DIR__ . '/../index.php';" "$ROOT/public/database/uploadGJComment21.php"
! grep -q "role_id.*>= 1" "$ROOT/public/database/uploadGJComment20.php"
! grep -q "role_id.*>= 1" "$ROOT/public/database/uploadGJComment21.php"
echo "Critical path guards: PASS"

if [ "$FAIL" -eq 0 ]; then
    echo "MUCHOCORE_REGRESSION_OK"
    exit 0
fi

echo "MUCHOCORE_REGRESSION_FAILED"
exit 1
