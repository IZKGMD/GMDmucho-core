<?php

declare(strict_types=1);

namespace MuchoCore\Security;

use MuchoCore\Core\Environment;
use MuchoCore\Database\Database;
use MuchoCore\Http\Request;
use MuchoCore\Routing\Router;
use PDO;

final readonly class MuchoProtect
{
    // Keep abuse telemetry bounded even during a sustained flood.
    private const MAX_AUDIT_BYTES = 8 * 1024 * 1024;
    private const RETAIN_AUDIT_BYTES = 1024 * 1024;

    private const GLOBAL_LIMIT = 900;
    private const GLOBAL_WINDOW = 60;
    private const GLOBAL_BURST = 180;
    private const GLOBAL_BURST_WINDOW = 10;

    /*
     * A network budget is deliberately wider than the per-IP budget. It is
     * a second line of defense against attackers rotating source addresses
     * inside one IPv4 /24 or IPv6 /64. The factor is intentionally generous
     * so normal shared-NAT traffic is not treated like a single client.
     */
    private const NETWORK_FACTOR = 3;

    /** @var array<string, array{limit:int, window:int, burst:int, burstWindow:int, identityLimit?:int, identityWindow?:int, deviceLimit?:int, deviceWindow?:int, accountOnly?:bool}> */
    private const POLICIES = [
        '/logingjaccount' => ['limit' => 12, 'window' => 60, 'burst' => 5, 'burstWindow' => 10],
        // Registration is limited independently by source IP and the client-provided
        // Geometry Dash device identifier (UDID). UDID is not a true hardware
        // fingerprint, so it remains a second layer alongside network controls.
        '/registergjaccount' => [
            'limit' => 6,
            'window' => 300,
            'burst' => 2,
            'burstWindow' => 30,
            'deviceLimit' => 2,
            'deviceWindow' => 86400,
        ],
        '/backupgjaccount' => ['limit' => 12, 'window' => 60, 'burst' => 4, 'burstWindow' => 10],
        '/backupgjaccount20' => ['limit' => 12, 'window' => 60, 'burst' => 4, 'burstWindow' => 10],
        '/syncgjaccount' => ['limit' => 12, 'window' => 60, 'burst' => 4, 'burstWindow' => 10],
        '/syncgjaccount20' => ['limit' => 12, 'window' => 60, 'burst' => 4, 'burstWindow' => 10],

        '/uploadgjlevel21' => ['limit' => 8, 'window' => 60, 'burst' => 3, 'burstWindow' => 15],
        '/uploadgjlevel22' => ['limit' => 8, 'window' => 60, 'burst' => 3, 'burstWindow' => 15],
        '/restoregjitems' => ['limit' => 12, 'window' => 60, 'burst' => 4, 'burstWindow' => 15, 'identityLimit' => 6, 'identityWindow' => 60],
        '/activate' => ['limit' => 12, 'window' => 60, 'burst' => 4, 'burstWindow' => 15, 'identityLimit' => 6, 'identityWindow' => 60],
        '/rategjlevel' => ['limit' => 12, 'window' => 60, 'burst' => 4, 'burstWindow' => 15, 'identityLimit' => 6, 'identityWindow' => 60],
        '/getgjsongusage' => ['limit' => 60, 'window' => 60, 'burst' => 15, 'burstWindow' => 10],
        '/submitgjuserinfo' => ['limit' => 4, 'window' => 60, 'burst' => 2, 'burstWindow' => 15, 'identityLimit' => 4, 'identityWindow' => 60],
        '/deletegjleveluser20' => ['limit' => 20, 'window' => 60, 'burst' => 6, 'burstWindow' => 10],
        '/updategjleveldesc20' => ['limit' => 30, 'window' => 60, 'burst' => 8, 'burstWindow' => 10],
        '/uploadgjlevellist' => ['limit' => 5, 'window' => 60, 'burst' => 2, 'burstWindow' => 15],
        '/deletegjlevellist' => ['limit' => 10, 'window' => 60, 'burst' => 3, 'burstWindow' => 15],
        '/updategjusername' => ['limit' => 20, 'window' => 60, 'burst' => 5, 'burstWindow' => 10],

        // Clan API: authenticated writes get both IP and account/device limits.
        '/clans/create' => ['limit' => 4, 'window' => 300, 'burst' => 2, 'burstWindow' => 30],
        '/clans/my' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/clans/get' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/clans/search' => ['limit' => 60, 'window' => 60, 'burst' => 15, 'burstWindow' => 10],
        '/clans/join' => ['limit' => 20, 'window' => 60, 'burst' => 6, 'burstWindow' => 10],
        '/clans/leave' => ['limit' => 10, 'window' => 60, 'burst' => 3, 'burstWindow' => 10],
        '/clans/invite' => ['limit' => 30, 'window' => 60, 'burst' => 8, 'burstWindow' => 10],
        '/clans/invite/accept' => ['limit' => 20, 'window' => 60, 'burst' => 6, 'burstWindow' => 10],
        '/clans/invite/decline' => ['limit' => 20, 'window' => 60, 'burst' => 6, 'burstWindow' => 10],
        '/clans/kick' => ['limit' => 20, 'window' => 60, 'burst' => 6, 'burstWindow' => 10],
        '/clans/role' => ['limit' => 20, 'window' => 60, 'burst' => 6, 'burstWindow' => 10],
        '/clans/invites' => ['limit' => 60, 'window' => 60, 'burst' => 15, 'burstWindow' => 10],
        '/clans/settings' => ['limit' => 10, 'window' => 60, 'burst' => 3, 'burstWindow' => 10],
        '/clans/transfer' => ['limit' => 4, 'window' => 300, 'burst' => 2, 'burstWindow' => 30],
        '/clans/disband' => ['limit' => 4, 'window' => 300, 'burst' => 2, 'burstWindow' => 30],
        '/clans/invite/revoke' => ['limit' => 20, 'window' => 60, 'burst' => 6, 'burstWindow' => 10],
        '/clans/ban' => ['limit' => 20, 'window' => 60, 'burst' => 6, 'burstWindow' => 10],
        '/clans/unban' => ['limit' => 20, 'window' => 60, 'burst' => 6, 'burstWindow' => 10],
        '/clans/bans' => ['limit' => 30, 'window' => 60, 'burst' => 8, 'burstWindow' => 10],
        '/appearance/batch' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/clans/quests' => ['limit' => 60, 'window' => 60, 'burst' => 15, 'burstWindow' => 10],
        '/clans/quests/create' => ['limit' => 10, 'window' => 60, 'burst' => 3, 'burstWindow' => 10],
        '/clans/quests/cancel' => ['limit' => 10, 'window' => 60, 'burst' => 3, 'burstWindow' => 10],
        '/clans/quests/contributions' => ['limit' => 60, 'window' => 60, 'burst' => 15, 'burstWindow' => 10],
        '/clans/activity' => ['limit' => 60, 'window' => 60, 'burst' => 15, 'burstWindow' => 10],
        '/appearance/my' => ['limit' => 60, 'window' => 60, 'burst' => 15, 'burstWindow' => 10],
        '/appearance/save' => ['limit' => 20, 'window' => 60, 'burst' => 6, 'burstWindow' => 10],
        '/profile/get' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/profile/image' => ['limit' => 240, 'window' => 60, 'burst' => 60, 'burstWindow' => 10],
        '/profile/upload' => ['limit' => 10, 'window' => 60, 'burst' => 3, 'burstWindow' => 10, 'identityLimit' => 10, 'identityWindow' => 60],
        '/profile/remove' => ['limit' => 20, 'window' => 60, 'burst' => 6, 'burstWindow' => 10],

        // API v2 uses the same MuchoProtect engine as the legacy transport.
        '/v2' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/v2/health' => ['limit' => 60, 'window' => 60, 'burst' => 10, 'burstWindow' => 10],
        '/v2/profile' => ['limit' => 180, 'window' => 60, 'burst' => 40, 'burstWindow' => 10],
        '/v2/client-config' => ['limit' => 180, 'window' => 60, 'burst' => 40, 'burstWindow' => 10],
        '/v2/heartbeat' => ['limit' => 120, 'window' => 60, 'burst' => 20, 'burstWindow' => 10],
        '/v2/music' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/v2/levels' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/v2/music-upload' => [
            'limit' => 20,
            'window' => 60,
            'burst' => 4,
            'burstWindow' => 10,
            'identityLimit' => 5,
            'identityWindow' => 900,
        ],

        // Read-heavy endpoints: high enough for normal gameplay, low enough
        // to prevent a single client from turning them into a DB flood.
        '/getgjcommenthistory' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjlevellists' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjtopartists' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjlevels21' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/downloadgjlevel21' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/downloadgjlevel22' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjsonginfo' => ['limit' => 180, 'window' => 60, 'burst' => 40, 'burstWindow' => 10],
        '/getgjaudiofilesize' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjuserinfo20' => ['limit' => 180, 'window' => 60, 'burst' => 40, 'burstWindow' => 10],
        '/getgjusers20' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjscores20' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjcomments21' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjaccountcomments20' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjmessages20' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/downloadgjmessage20' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjfriendrequests20' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjuserlist20' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjcreators' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjcreators19' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjdailylevel' => ['limit' => 60, 'window' => 60, 'burst' => 20, 'burstWindow' => 10],
        '/getgjgauntlets' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjgauntlets21' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjmappacks' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjmappacks20' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjmappacks21' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjlevelscores' => ['limit' => 90, 'window' => 60, 'burst' => 20, 'burstWindow' => 10],
        '/getgjlevelscores211' => ['limit' => 90, 'window' => 60, 'burst' => 20, 'burstWindow' => 10],
        '/getgjlevelscoresplat' => ['limit' => 90, 'window' => 60, 'burst' => 20, 'burstWindow' => 10],
        '/getgjrewards' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],
        '/getgjsecretreward' => ['limit' => 60, 'window' => 60, 'burst' => 20, 'burstWindow' => 10],
        '/getgjchallenges' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10],

        '/uploadgjcomment20' => ['limit' => 30, 'window' => 60, 'burst' => 8, 'burstWindow' => 10],
        '/uploadgjcomment21' => ['limit' => 30, 'window' => 60, 'burst' => 8, 'burstWindow' => 10],
        '/uploadgjacccomment20' => ['limit' => 20, 'window' => 60, 'burst' => 6, 'burstWindow' => 10],
        '/deletegjcomment20' => ['limit' => 20, 'window' => 60, 'burst' => 6, 'burstWindow' => 10],
        '/deletegjaccountcomment20' => ['limit' => 20, 'window' => 60, 'burst' => 6, 'burstWindow' => 10],
        '/deletegjacccomment20' => ['limit' => 20, 'window' => 60, 'burst' => 6, 'burstWindow' => 10],

        '/uploadgjmessage20' => ['limit' => 20, 'window' => 60, 'burst' => 6, 'burstWindow' => 10],
        '/deletegjmessages20' => ['limit' => 20, 'window' => 60, 'burst' => 6, 'burstWindow' => 10],

        // Native 2.209 social endpoints. The service still enforces its own
        // authenticated send limits; these budgets protect the HTTP boundary.
        '/getgjthreads' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10, 'accountOnly' => true],
        '/getgjthreadmessages' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10, 'accountOnly' => true],
        '/getgjthreadmembers' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10, 'accountOnly' => true],
        '/getgjthreadinvites' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10, 'accountOnly' => true],
        '/sendgjthreadmessage' => ['limit' => 60, 'window' => 60, 'burst' => 20, 'burstWindow' => 10, 'accountOnly' => true],
        '/searchgjthreadmessages' => ['limit' => 60, 'window' => 60, 'burst' => 15, 'burstWindow' => 10, 'accountOnly' => true],
        '/updategjthread' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10, 'accountOnly' => true],
        '/adminthreadaction' => ['limit' => 30, 'window' => 60, 'burst' => 10, 'burstWindow' => 10, 'accountOnly' => true],
        '/getgjnotifications' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10, 'accountOnly' => true],
        '/claimgjnotificationreward' => ['limit' => 60, 'window' => 60, 'burst' => 15, 'burstWindow' => 10, 'accountOnly' => true],
        '/getgjfollowing' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10, 'accountOnly' => true],
        '/syncgjfollowing' => ['limit' => 120, 'window' => 60, 'burst' => 30, 'burstWindow' => 10, 'accountOnly' => true],
        '/followgjuser' => ['limit' => 30, 'window' => 60, 'burst' => 10, 'burstWindow' => 10, 'accountOnly' => true],
        '/unfollowgjuser' => ['limit' => 30, 'window' => 60, 'burst' => 10, 'burstWindow' => 10, 'accountOnly' => true],
        '/mutegjuser' => ['limit' => 30, 'window' => 60, 'burst' => 10, 'burstWindow' => 10, 'accountOnly' => true],

        '/uploadfriendrequest20' => ['limit' => 30, 'window' => 60, 'burst' => 10, 'burstWindow' => 10],
        '/acceptgjfriendrequest20' => ['limit' => 30, 'window' => 60, 'burst' => 10, 'burstWindow' => 10],
        '/blockgjuser20' => ['limit' => 30, 'window' => 60, 'burst' => 10, 'burstWindow' => 10],
        '/unblockgjuser20' => ['limit' => 30, 'window' => 60, 'burst' => 10, 'burstWindow' => 10],
        '/removegjfriend20' => ['limit' => 30, 'window' => 60, 'burst' => 10, 'burstWindow' => 10],
        '/deletegjfriendrequests20' => ['limit' => 30, 'window' => 60, 'burst' => 10, 'burstWindow' => 10],
        '/readgjfriendrequest20' => ['limit' => 60, 'window' => 60, 'burst' => 15, 'burstWindow' => 10],

        '/updategjuserscore' => ['limit' => 60, 'window' => 60, 'burst' => 15, 'burstWindow' => 10],
        '/updategjuserscore22' => ['limit' => 60, 'window' => 60, 'burst' => 15, 'burstWindow' => 10],
        '/updategjaccsettings20' => ['limit' => 10, 'window' => 60, 'burst' => 3, 'burstWindow' => 15],
        '/requestuseraccess' => ['limit' => 6, 'window' => 300, 'burst' => 2, 'burstWindow' => 30],
        '/rategjstars20' => ['limit' => 40, 'window' => 60, 'burst' => 12, 'burstWindow' => 10],
        '/rategjstars211' => ['limit' => 40, 'window' => 60, 'burst' => 12, 'burstWindow' => 10],
        '/rategjdemon21' => ['limit' => 40, 'window' => 60, 'burst' => 12, 'burstWindow' => 10],
        '/suggestgjstars20' => ['limit' => 40, 'window' => 60, 'burst' => 12, 'burstWindow' => 10],
        '/reportgjlevel' => ['limit' => 30, 'window' => 60, 'burst' => 8, 'burstWindow' => 10],

        '/likegjitem21' => ['limit' => 60, 'window' => 60, 'burst' => 15, 'burstWindow' => 10],
        '/likegjitem211' => ['limit' => 60, 'window' => 60, 'burst' => 15, 'burstWindow' => 10],
    ];

    private RateLimitBackend $limiter;
    private PenaltyStoreBackend $penalties;
    private ?PDO $storageConnection;

    public function __construct(
        ?RateLimitBackend $limiter = null,
        ?PenaltyStoreBackend $penalties = null
    ) {
        $db = null;
        if (($limiter === null || $penalties === null) && $this->storageMode() === 'db' && $this->enabled()) {
            $db = (new Database())->connection();
        }
        // Reuse the DB-mode security connection in the application request.
        // File-backed protection returns null so blocked requests never
        // open an unnecessary application connection.
        $this->storageConnection = $db;

        $this->limiter = $limiter
            ?? ($db !== null ? new DatabaseRateLimiter($db) : new RateLimiter());

        if ($penalties !== null) {
            $this->penalties = $penalties;
        } elseif ($db !== null) {
            $this->penalties = new DatabasePenaltyStore($db);
        } else {
            $directory = Environment::get('MUCHO_PROTECT_PENALTY_DIR')
                ?: dirname(__DIR__, 2) . '/storage/control/protect-penalties';
            $this->penalties = new AbusePenaltyStore($directory);
        }
    }

    public function storageConnection(): ?PDO
    {
        return $this->storageConnection;
    }

    public function storageMode(): string
    {
        $value = strtolower(trim((string)(Environment::get('MUCHO_PROTECT_STORAGE', 'file') ?? 'file')));
        return in_array($value, ['db','database','mysql','mariadb'], true) ? 'db' : 'file';
    }

    /** @return array{decision:'allow'|'block', reason:string} */
    public function inspect(Request $request, string $endpoint): array
    {
        $endpoint = $this->normalizeEndpoint($endpoint);

        if (!$this->enabled() || $this->isExempt($endpoint)) {
            return ['decision' => 'allow', 'reason' => 'disabled_or_exempt'];
        }

        $ip = $this->canonicalIp($request->clientIp());
        $identityKeys = $this->identityKeys($request);
        $natReads = $this->sharedNatReadEnabled($endpoint);
        // These authenticated routes do not need global quotas keyed by
        // unverified username, email or device fields. Account credentials
        // remain a request fingerprint, not a substitute for authorization.
        if (!empty(self::POLICIES[$endpoint]['accountOnly'])) {
            $identityKeys = array_intersect_key($identityKeys, ['account'=>true]);
        }

        $ipPenaltyKey = 'ip:' . $ip . ':endpoint:' . $endpoint;
        $globalKey = 'ip:' . $ip . ':global';
        $network = $this->networkKey($ip);
        $networkPenaltyKey = $network === null
            ? null
            : 'network:' . $network . ':endpoint:' . $endpoint;
        $penaltyKeys = [$ipPenaltyKey => 'temporary_penalty', $globalKey => 'global_penalty'];
        if ($networkPenaltyKey !== null) {
            $penaltyKeys[$networkPenaltyKey] = 'network_penalty';
        }
        foreach ($identityKeys as $kind => $identityKey) {
            $penaltyKeys[$kind . ':' . $identityKey . ':endpoint:' . $endpoint] = $kind . '_penalty';
        }

        // Anonymous traffic has its own unchanged client quota in NAT mode.
        $natClientKey = null;
        if ($natReads) {
            $natClientKey = isset($identityKeys['account'])
                ? 'account:' . $identityKeys['account'] . ':endpoint:' . $endpoint
                : $ipPenaltyKey . ':anonymous';
            $penaltyKeys[$natClientKey] = isset($identityKeys['account']) ? 'account_penalty' : 'anonymous_penalty';
        }

        // One indexed read for all candidate penalties in DB mode. Walk
        // the keys in the original order so the first active reason wins.
        $statuses = $this->penalties instanceof DatabasePenaltyStore
            ? $this->penalties->statuses(array_keys($penaltyKeys))
            : null;
        foreach ($penaltyKeys as $key => $reason) {
            $penalty = $statuses === null ? $this->penalties->status($key) : ($statuses[$key] ?? null);
            if ($penalty !== null && $penalty['active']) {
                $this->audit($request, $endpoint, $reason, $penalty['remaining'], $penalty['strikes']);
                return ['decision' => 'block', 'reason' => $reason];
            }
        }

        if (!$this->allow(
            $globalKey,
            self::GLOBAL_LIMIT,
            self::GLOBAL_WINDOW
        )) {
            $penalty = $this->penalties->penalize($globalKey);
            $this->audit(
                $request,
                $endpoint,
                'global_rate_limit',
                $penalty['seconds'],
                $penalty['strikes']
            );
            return ['decision' => 'block', 'reason' => 'global_rate_limit'];
        }

        if (!$this->allow(
            $globalKey . ':burst',
            self::GLOBAL_BURST,
            self::GLOBAL_BURST_WINDOW
        )) {
            $penalty = $this->penalties->penalize($globalKey);
            $this->audit(
                $request,
                $endpoint,
                'global_burst_limit',
                $penalty['seconds'],
                $penalty['strikes']
            );
            return ['decision' => 'block', 'reason' => 'global_burst_limit'];
        }

        $policy = self::POLICIES[$endpoint] ?? null;

        if ($policy === null) {
            return ['decision' => 'allow', 'reason' => 'no_policy'];
        }

        // A credential fingerprint is NOT proof of authentication. Even in
        // NAT mode every admitted request must pass the shared IP and subnet
        // ceilings; only a fixed read-only allowlist can use the wider IP cap.
        $ipLimit = $policy['limit'];
        $ipBurst = $policy['burst'];
        if ($natReads && $natClientKey !== null) {
            $kind = isset($identityKeys['account']) ? 'account' : 'anonymous';
            if (!$this->allow($natClientKey, $policy['limit'], $policy['window'])) {
                $penalty = $this->penalties->penalize($natClientKey);
                $reason = $kind . '_rate_limit';
                $this->audit($request, $endpoint, $reason, $penalty['seconds'], $penalty['strikes']);
                return ['decision'=>'block','reason'=>$reason];
            }
            if (!$this->allow($natClientKey . ':burst', $policy['burst'], $policy['burstWindow'])) {
                $penalty = $this->penalties->penalize($natClientKey);
                $reason = $kind . '_burst_limit';
                $this->audit($request, $endpoint, $reason, $penalty['seconds'], $penalty['strikes']);
                return ['decision'=>'block','reason'=>$reason];
            }
            // Avoid charging the existing account counter a second time.
            unset($identityKeys['account']);
            $ipLimit *= 2;
            $ipBurst *= 2;
        }
        // Charge an endpoint's shared subnet budget only after the individual
        // source passes its own endpoint limits. All requests still face the
        // global IP budget and every admitted request faces the subnet limit.
        if (!$this->allow(
            $ipPenaltyKey,
            $ipLimit,
            $policy['window']
        )) {
            $penalty = $this->penalties->penalize($ipPenaltyKey);
            $this->audit(
                $request,
                $endpoint,
                'ip_rate_limit',
                $penalty['seconds'],
                $penalty['strikes']
            );
            return ['decision' => 'block', 'reason' => 'ip_rate_limit'];
        }

        if (!$this->allow(
            $ipPenaltyKey . ':burst',
            $ipBurst,
            $policy['burstWindow']
        )) {
            $penalty = $this->penalties->penalize($ipPenaltyKey);
            $this->audit(
                $request,
                $endpoint,
                'burst_limit',
                $penalty['seconds'],
                $penalty['strikes']
            );
            return ['decision' => 'block', 'reason' => 'burst_limit'];
        }

        if ($networkPenaltyKey !== null) {
            $networkLimit = $this->scaledLimit($policy['limit']);
            $networkBurst = $this->scaledLimit($policy['burst']);

            if (!$this->allow(
                $networkPenaltyKey,
                $networkLimit,
                $policy['window']
            )) {
                $penalty = $this->penalties->penalize($networkPenaltyKey);
                $this->audit(
                    $request,
                    $endpoint,
                    'network_rate_limit',
                    $penalty['seconds'],
                    $penalty['strikes']
                );
                return ['decision' => 'block', 'reason' => 'network_rate_limit'];
            }

            if (!$this->allow(
                $networkPenaltyKey . ':burst',
                $networkBurst,
                $policy['burstWindow']
            )) {
                $penalty = $this->penalties->penalize($networkPenaltyKey);
                $this->audit(
                    $request,
                    $endpoint,
                    'network_burst_limit',
                    $penalty['seconds'],
                    $penalty['strikes']
                );
                return ['decision' => 'block', 'reason' => 'network_burst_limit'];
            }
        }

        foreach ($identityKeys as $kind => $identityKey) {
            $identityRateKey = $kind . ':' . $identityKey . ':endpoint:' . $endpoint;
            if (
                $kind === 'device' &&
                isset($policy['deviceLimit'])
            ) {
                $identityLimit = $policy['deviceLimit'];
                $identityWindow = $policy['deviceWindow'] ?? $policy['window'];
            } else {
                $identityLimit = $policy['identityLimit'] ?? $policy['limit'];
                $identityWindow = $policy['identityWindow'] ?? $policy['window'];

                // Registration has an explicit device budget only. Do not turn
                // username/email into hidden registration quotas.
                if (
                    $endpoint === '/registergjaccount' &&
                    !isset($policy['identityLimit'])
                ) {
                    continue;
                }
            }

            if (!$this->allow(
                $identityRateKey,
                $identityLimit,
                $identityWindow
            )) {
                $penalty = $this->penalties->penalize($identityRateKey);
                $this->audit(
                    $request,
                    $endpoint,
                    $kind . '_rate_limit',
                    $penalty['seconds'],
                    $penalty['strikes']
                );
                return [
                    'decision' => 'block',
                    'reason' => $kind . '_rate_limit'
                ];
            }
        }

        return ['decision' => 'allow', 'reason' => 'ok'];
    }

    private function sharedNatReadEnabled(string $endpoint): bool
    {
        if (!in_array($endpoint, [
            '/getgjthreads', '/getgjthreadmessages', '/getgjthreadmembers',
            '/getgjthreadinvites', '/getgjnotifications', '/getgjfollowing',
            '/searchgjthreadmessages',
        ], true)) {
            return false;
        }
        $value = $this->env('MUCHO_PROTECT_SHARED_NAT_READS');
        return $value !== null && in_array(strtolower($value), ['1','true','on','yes'], true);
    }

    private function scaledLimit(int $limit): int
    {
        return max($limit + 1, $limit * self::NETWORK_FACTOR);
    }

    private function canonicalIp(string $ip): string
    {
        $packed = @inet_pton($ip);
        if (is_string($packed) && strlen($packed) === 16
            && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $mapped = inet_ntop(substr($packed, 12));
            if (is_string($mapped)) {
                return $mapped;
            }
        }
        return $ip;
    }

    private function networkKey(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $octets = explode('.', $ip);

            if (count($octets) === 4) {
                return $octets[0] . '.' . $octets[1] . '.' . $octets[2] . '.0/24';
            }

            return null;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = inet_pton($ip);

            if ($packed === false) {
                return null;
            }

            return bin2hex(substr($packed, 0, 8)) . '/64';
        }

        return null;
    }

    private function allow(
        string $key,
        int $limit,
        int $windowSeconds
    ): bool {
        if ($this->failOpen()) {
            return $this->limiter->allow(
                $key,
                $limit,
                $windowSeconds
            );
        }

        return $this->limiter->allowStrict(
            $key,
            $limit,
            $windowSeconds
        );
    }

    private function failOpen(): bool
    {
        $value = $this->env('MUCHO_PROTECT_FAIL_OPEN');

        return $value !== null &&
            in_array(
                strtolower($value),
                ['1', 'true', 'on', 'yes'],
                true
            );
    }

    private function enabled(): bool
    {
        $value = $this->env('MUCHO_PROTECT');

        if ($value === null) {
            return true;
        }

        return !in_array(
            strtolower($value),
            ['0', 'false', 'off', 'no'],
            true
        );
    }

    private function isExempt(string $endpoint): bool
    {
        return in_array($endpoint, [
            '/health',
            '/checkifserveronline',
            '/getaccounturl',
            '/getcustomcontenturl',
        ], true);
    }

    private function normalizeEndpoint(string $endpoint): string
    {
        // Use the exact path that the dispatcher uses for the real endpoint.
        // Keeping a second, partially synchronized implementation here
        // allowed legacy aliases or deeply nested prefixes to miss their
        // endpoint-specific abuse budgets while still reaching the handler.
        $path = (new Router())->normalizePath($endpoint);
        return $path === '/getgjusersearch' ? '/getgjusers20' : substr($path, 0, 256);
    }

    /**
     * Build non-spoofable request identities without ever trusting accountID
     * on its own. Authenticated requests use accountID + credential; pre-auth
     * requests use username/email, while legacy clients may contribute a UDID.
     *
     * @return array<string,string> kind => stable hashed identity
     */
    private function identityKeys(Request $request): array
    {
        $keys = [];

        $accountId = $this->accountId($request);
        $credential = $request->gdCredential();

        if ($accountId !== null && $credential !== '') {
            $keys['account'] = hash(
                'sha256',
                'account:' . $accountId . ':' . $credential
            );
        }

        $username = $this->inputString($request, 'userName');
        if ($username === '') {
            $username = $this->inputString($request, 'username');
        }

        $email = $this->inputString($request, 'email');
        $udid = $this->inputString($request, 'udid');

        if ($username !== '') {
            $keys['username'] = hash(
                'sha256',
                'username:' . strtolower(trim($username))
            );
        }

        if ($email !== '') {
            $keys['email'] = hash(
                'sha256',
                'email:' . strtolower(trim($email))
            );
        }

        if ($udid !== '') {
            $keys['device'] = hash(
                'sha256',
                'udid:' . trim($udid)
            );
        }

        return $keys;
    }

    private function inputString(Request $request, string $key): string
    {
        $value = $request->post[$key] ?? $request->query[$key] ?? '';

        if (!is_string($value)) {
            return '';
        }

        $value = trim($value);

        if ($value === '' || strlen($value) > 256) {
            return '';
        }

        return $value;
    }

    private function accountId(Request $request): ?int
    {
        foreach (['accountID', 'accountId'] as $key) {
            $value = $request->post[$key] ?? $request->query[$key] ?? null;

            if (is_int($value) && $value > 0) {
                return $value;
            }

            if (
                is_string($value) &&
                preg_match('/^\d+$/', $value) === 1 &&
                (int)$value > 0
            ) {
                return (int)$value;
            }
        }

        return null;
    }

    private function env(string $key): ?string
    {
        $value = Environment::get($key);

        if (!is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }

    private function auditFingerprint(string $ip): array
    {
        $omitted = ['ip_hash' => null, 'ip_hash_scheme' => 'omitted', 'ip_hash_key_id' => null];
        $address = @inet_pton($this->canonicalIp($ip));
        if (!is_string($address)) {
            return $omitted;
        }

        $encoded = $this->env('MUCHO_PROTECT_AUDIT_HMAC_KEY');
        if ($encoded === null) {
            $path = $this->env('MUCHO_PROTECT_AUDIT_KEY_FILE');
            if ($path === null) {
                $path = $this->env('MUCHO_SHARED_HOSTING') === '1'
                    ? dirname(__DIR__, 2) . '/config/protect-audit.key'
                    : '/var/lib/muchocore/protect-audit.key';
            }
            if ($path === '' || $path[0] !== '/' || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
                || is_link($path) || !is_file($path)) {
                return $omitted;
            }
            $file = @fopen($path, 'rb');
            if ($file === false) {
                return $omitted;
            }
            try {
                $stat = fstat($file);
                // Only regular files, with no world access or group write access.
                if (!is_array($stat) || ($stat['mode'] & 0170000) !== 0100000
                    || ($stat['mode'] & 0027) !== 0 || $stat['size'] > 128) {
                    return $omitted;
                }
                $encoded = stream_get_contents($file, 129);
            } finally {
                fclose($file);
            }
        }
        if (!is_string($encoded)) {
            return $omitted;
        }
        $encoded = trim($encoded);
        $key = base64_decode($encoded, true);
        if (!is_string($key) || strlen($key) !== 32 || base64_encode($key) !== $encoded) {
            return $omitted;
        }

        return [
            'ip_hash' => hash_hmac('sha256', "muchoprotect/audit-ip/v1\0" . $address, $key),
            'ip_hash_scheme' => 'hmac-sha256-v1',
            'ip_hash_key_id' => substr(hash_hmac('sha256', 'muchoprotect/audit-key-id/v1', $key), 0, 16),
        ];
    }

    private function audit(
        Request $request,
        string $endpoint,
        string $reason,
        int $penaltySeconds = 0,
        int $strikes = 0
    ): void {
        $directory = $this->env('MUCHO_PROTECT_AUDIT_DIR')
            ?: dirname(__DIR__, 2) . '/storage/control/protect-audit';

        if (
            !is_dir($directory) &&
            !@mkdir($directory, 0700, true) &&
            !is_dir($directory)
        ) {
            return;
        }

        try {
            $entry = json_encode($this->auditFingerprint($request->clientIp()) + [
                'time' => gmdate('c'),
                'endpoint' => $endpoint,
                'reason' => $reason,
                'method' => $request->method,
                'penalty_seconds' => $penaltySeconds,
                'strikes' => $strikes,
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;

            // Bounded, in-place rotation under the same inode lock:
            // independent workers cannot race a rename into an unbounded
            // second file or accidentally erase an active writer's log.
            $path = $directory . '/events.ndjson';
            if (is_link($path)) {
                return;
            }
            $fp = @fopen($path, 'c+');
            if ($fp === false) {
                return;
            }
            try {
                if (!@flock($fp, LOCK_EX)) {
                    return;
                }
                @chmod($path, 0600);
                $stat = fstat($fp);
                $size = is_array($stat) ? (int)($stat['size'] ?? 0) : 0;
                if ($size + strlen($entry) > self::MAX_AUDIT_BYTES) {
                    $retain = min(self::RETAIN_AUDIT_BYTES, $size);
                    if (fseek($fp, -$retain, SEEK_END) !== 0) {
                        return;
                    }
                    // Avoid keeping the tail of a partially cut JSON line.
                    if ($size > $retain) {
                        fgets($fp);
                    }
                    $tail = stream_get_contents($fp, self::RETAIN_AUDIT_BYTES);
                    if (!is_string($tail) || !rewind($fp) || !ftruncate($fp, 0)) {
                        return;
                    }
                    if ($tail !== '' && fwrite($fp, $tail) !== strlen($tail)) {
                        return;
                    }
                }
                if (fseek($fp, 0, SEEK_END) === 0) {
                    $written = fwrite($fp, $entry);
                    if ($written === strlen($entry)) {
                        fflush($fp);
                    }
                }
            } finally {
                @flock($fp, LOCK_UN);
                fclose($fp);
            }
        } catch (\Throwable) {
            // Security telemetry must never break the game protocol.
        }
    }
}
