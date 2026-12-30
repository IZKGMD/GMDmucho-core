<?php

declare(strict_types=1);

namespace MuchoCore\Core;

use Closure;
use MuchoCore\Client\ClientBridgeController;
use MuchoCore\Compatibility\CompatibilityProfile;
use MuchoCore\Database\Database;
use MuchoCore\Diagnostics\ClientTrace;
use MuchoCore\Diagnostics\RequestProfiler;
use MuchoCore\Http\Request;
use MuchoCore\Http\Response;
use MuchoCore\News\NativeNewsFormat;
use MuchoCore\News\NewsService;
use MuchoCore\Plugin\PluginManager;
use MuchoCore\Routing\Router;
use MuchoCore\Security\MuchoProtect;
use PDO;
use Throwable;

final readonly class Application
{
    private Router $router;
    private PluginManager $plugins;

    public function __construct(?PDO $requestDatabase = null, ?Request $knownRequest = null)
    {
        $pdo = $requestDatabase ?? (new Database())->connection();
        $this->router = new Router();
        $this->plugins = PluginManager::fromEnvironment(
            $pdo,
            $this->router,
            dirname(__DIR__, 2)
        );

        if (!$this->registerFastRoutes($pdo, $knownRequest)) {
            $this->registerCoreRoutes($pdo, new ControllerFactory($pdo));
        }

        // Reserve every route in the selected graph before loading plugins.
        $this->plugins->load();
        $this->plugins->boot();
        RequestProfiler::phase('app_init');
    }

    private function registerFastRoutes(PDO $pdo, ?Request $request): bool
    {
        if ($request === null || ($_SERVER['MUCHO_PROTECT_PRECHECKED'] ?? '') !== '1') {
            return false;
        }

        // Both reduced graphs are opt-in. Even on the level-only path,
        // LevelController checks access to moderator and friends-only lists.
        if (
            Environment::get('MUCHO_FAST_LEVEL_BOOT', '0') === '1'
            && $this->router->normalizePath($request->path) === '/getgjlevels21'
        ) {
            $controller = (new ControllerFactory($pdo))->level();
            $this->router->add('ANY', '/getGJLevels21', [$controller, 'list']);
            return true;
        }

        if (Environment::get('MUCHO_FAST_DISCOVERY_BOOT', '0') !== '1') {
            return false;
        }

        $path = $this->router->normalizePath($request->path);
        if (!FastDiscoveryRoutes::supports($path)) {
            return false;
        }

        FastDiscoveryRoutes::register($this->router, $pdo, $path);
        return true;
    }

    private function registerCoreRoutes(PDO $pdo, ControllerFactory $controllers): void
    {
        $route = function (string $path, Closure|array $handler): void {
            if (is_array($handler)) {
                [$factory, $method] = $handler;
                $handler = static fn(Request $request): Response => $factory()->$method($request);
            }
            $this->router->add('ANY', $path, $handler);
        };

        $this->registerPublicRoutes($pdo, $route);

        // Accounts and Cloud Save.
        $account = $controllers->account(...);
        $route('/loginGJAccount', [$account, 'login']);
        $route('/registerGJAccount', [$account, 'register']);
        $route('/activate', static fn(Request $r): Response => (new \MuchoCore\Account\AccountActivationController(new \MuchoCore\Account\AccountActivationService($pdo)))->handle($r));
        $accountManagement = $controllers->accountManagement(...);
        $route('/accountManagement', [$accountManagement, 'handle']);
        $legacyUsername = $controllers->legacyUsername(...);
        $route('/updateGJUserName', [$legacyUsername, 'updateUsername']);
        $cloudSave = $controllers->cloudSave(...);
        $route('/backupGJAccount', [$cloudSave, 'backup']);
        $route('/backupGJAccount20', [$cloudSave, 'backup']);
        $route('/syncGJAccount', [$cloudSave, 'sync']);
        $route('/syncGJAccount20', [$cloudSave, 'sync']);

        // Profiles and scores.
        $user = $controllers->user(...);
        $route('/requestUserAccess', [$user, 'requestAccess']);
        $route('/getGJUserInfo20', [$user, 'profile']);
        $route('/getGJUsers20', [$user, 'search']);
        $route('/getGJUserSearch', [$user, 'search209']);
        $route('/getGJScores20', [$user, 'scores']);
        $route('/updateGJAccSettings20', [$user, 'updateSettings']);
        $route('/updateGJUserScore', [$user, 'updateScore']);
        $route('/updateGJUserScore22', [$user, 'updateScore']);
        $userInfo = $controllers->userInfo(...);
        $route('/submitGJUserInfo', [$userInfo, 'submit']);
        $route('/restoreGJItems', [$userInfo, 'restore']);
        $levelScores = $controllers->levelScores(...);
        $route('/getGJLevelScores', [$levelScores, 'regular']);
        $route('/getGJLevelScores211', [$levelScores, 'regular']);
        $platformerScores = $controllers->platformerScores(...);
        $route('/getGJLevelScoresPlat', [$platformerScores, 'handle']);

        // Levels and discovery.
        $level = $controllers->level(...);
        $route('/getGJLevels21', [$level, 'list']);
        $levelTransfer = $controllers->levelTransfer(...);
        $route('/updateGJLevel', [$levelTransfer, 'checkUpdate']);
        $route('/uploadGJLevel21', [$levelTransfer, 'upload']);
        $route('/uploadGJLevel22', [$levelTransfer, 'upload']);
        $route('/downloadGJLevel21', [$levelTransfer, 'download']);
        $route('/downloadGJLevel22', [$levelTransfer, 'download']);
        $route('/deleteGJLevelUser20', [$levelTransfer, 'delete']);
        $route('/updateGJLevelDesc20', [$levelTransfer, 'updateDescription']);
        $route('/getGJLevelLists', static fn(Request $r): Response => Response::text($controllers->levelList()->get()));
        $route('/uploadGJLevelList', static fn(Request $r): Response => Response::text($controllers->levelList()->upload()));
        $route('/deleteGJLevelList', static fn(Request $r): Response => Response::text($controllers->levelList()->delete()));
        $discovery = $controllers->discovery(...);
        $route('/getGJCreators', [$discovery, 'creators']);
        $route('/getGJCreators19', [$discovery, 'creators']);
        $route('/getGJDailyLevel', [$discovery, 'daily']);
        $route('/getGJGauntlets', [$discovery, 'gauntlets']);
        $route('/getGJGauntlets21', [$discovery, 'gauntlets']);
        $route('/getGJMapPacks', [$discovery, 'mapPacks']);
        $route('/getGJMapPacks20', [$discovery, 'mapPacks']);
        $route('/getGJMapPacks21', [$discovery, 'mapPacks']);
        $levelTelemetry = $controllers->levelTelemetry(...);
        $route('/getGJDeathData', [$levelTelemetry, 'getDeaths']);
        $route('/uploadGJDeathData', [$levelTelemetry, 'uploadDeath']);
        $route('/getGJLevelControls', [$levelTelemetry, 'getControls']);
        $route('/uploadGJLevelControls', [$levelTelemetry, 'uploadControls']);
        $route('/deleteGJLevelControls', [$levelTelemetry, 'deleteControls']);

        // Music and editor audio.
        $song = $controllers->song(...);
        $route('/getGJSongInfo', [$song, 'info']);
        $songUsage = $controllers->songUsage(...);
        $route('/getGJSongUsage', [$songUsage, 'get']);
        $route('/getGJTopArtists', static fn(Request $r): Response => Response::text($controllers->topArtist()->get()));
        $editorSounds = $controllers->editorSounds(...);
        $route('/getGJEditorSounds', [$editorSounds, 'get']);
        $route('/uploadGJEditorSound', [$editorSounds, 'upload']);
        $route('/downloadGJEditorSound', [$editorSounds, 'download']);
        $route('/deleteGJEditorSound', [$editorSounds, 'delete']);
        $route('/updateGJSoundDesc', [$editorSounds, 'updateDescription']);

        // Comments and reactions.
        $comment = $controllers->comment(...);
        $route('/getGJComments21', [$comment, 'getLevelComments']);
        $route('/uploadGJComment20', [$comment, 'uploadLevelComment']);
        $route('/uploadGJComment21', [$comment, 'uploadLevelComment']);
        $route('/deleteGJComment20', [$comment, 'deleteComment']);
        $route('/getGJAccountComments20', [$comment, 'getAccountComments']);
        $route('/uploadGJAccComment20', [$comment, 'uploadAccountComment']);
        $route('/deleteGJAccComment20', [$comment, 'deleteAccountComment']);
        $route('/getGJCommentHistory', static fn(Request $r): Response => Response::text($controllers->commentHistory()->get()));
        $like = $controllers->like(...);
        $route('/likeGJItem21', [$like, 'like']);
        $route('/likeGJItem211', [$like, 'like']);

        // Friends, messages and notifications.
        $relationship = $controllers->relationship(...);
        $route('/uploadFriendRequest20', [$relationship, 'send']);
        $route('/getGJFriendRequests20', [$relationship, 'get']);
        $route('/readGJFriendRequest20', [$relationship, 'read']);
        $route('/acceptGJFriendRequest20', [$relationship, 'accept']);
        $route('/deleteGJFriendRequests20', [$relationship, 'delete']);
        $route('/removeGJFriend20', [$relationship, 'remove']);
        $route('/blockGJUser20', [$relationship, 'block']);
        $route('/unblockGJUser20', [$relationship, 'unblock']);
        $route('/getGJUserList20', [$relationship, 'userList']);
        $message = $controllers->message(...);
        $route('/getGJMessages20', [$message, 'getMessages']);
        $route('/downloadGJMessage20', [$message, 'readMessage']);
        $route('/uploadGJMessage20', [$message, 'sendMessage']);
        $route('/deleteGJMessages20', [$message, 'deleteMessage']);
        $thread = $controllers->thread(...);
        $route('/getGJThreads', [$thread, 'getThreads']);
        $route('/getGJThreadMessages', [$thread, 'getMessages']);
        $route('/getGJThreadMembers', [$thread, 'getMembers']);
        $route('/getGJThreadInvites', [$thread, 'getInvites']);
        $route('/sendGJThreadMessage', [$thread, 'send']);
        $route('/searchGJThreadMessages', [$thread, 'search']);
        $route('/updateGJThread', [$thread, 'update']);
        $notification = $controllers->notification(...);
        $route('/getGJNotifications', [$notification, 'get']);
        $route('/claimGJNotificationReward', [$notification, 'claim']);
        $following = $controllers->following(...);
        $route('/getGJFollowing', [$following, 'get']);
        $route('/syncGJFollowing', [$following, 'sync']);
        $route('/followGJUser', [$following, 'follow']);
        $route('/unfollowGJUser', [$following, 'unfollow']);
        $route('/muteGJUser', [$following, 'mute']);

        // Ratings, reports and moderation.
        $moderation = $controllers->moderation(...);
        $route('/suggestGJStars20', [$moderation, 'suggest']);
        $route('/rateGJStars20', [$moderation, 'rateStars']);
        $route('/rateGJLevel', [$moderation, 'rateDifficulty']);
        $route('/rateGJStars211', [$moderation, 'rateStars']);
        $route('/rateGJDemon21', [$moderation, 'rateDemon']);
        $route('/reportGJLevel', [$moderation, 'report']);
        $reportQueue = $controllers->reportQueue(...);
        $route('/adminGetReportQueue', [$reportQueue, 'queue']);
        // Native abuse case response shapes are provisional pending captures.
        $cases = $controllers->cases(...);
        $route('/reportGJContent', [$cases, 'reportContent']);
        $route('/adminGetUserHistory', [$cases, 'userHistory']);
        $route('/adminGetReportedContent', [$cases, 'reportedContent']);
        $route('/adminGetAbuseInfo', [$cases, 'abuseInfo']);
        $route('/adminGetAccountReview', [$cases, 'accountReview']);
        $route('/adminClearReportedContent', [$cases, 'clearReportedContent']);
        $route('/adminCloseCase', [$cases, 'closeCase']);
        $contentActions = $controllers->contentActions(...);
        $route('/deleteGJComments', [$contentActions, 'deleteOwn']);
        $route('/adminDeleteUserComments', [$contentActions, 'deleteUser']);
        $route('/adminThreadAction', [$contentActions, 'threadAction']);
        // Sanction authorization is enforced by the controller and its service.
        $route('/adminQueueMute', static fn(Request $r): Response => $controllers->sanctions()->apply($r, 'queue', true));
        $route('/adminQueueUnmute', static fn(Request $r): Response => $controllers->sanctions()->apply($r, 'queue', false));
        $route('/adminCommentBan', static fn(Request $r): Response => $controllers->sanctions()->apply($r, 'comment', true));
        $route('/adminCommentUnban', static fn(Request $r): Response => $controllers->sanctions()->apply($r, 'comment', false));
        $route('/adminUploadBan', static fn(Request $r): Response => $controllers->sanctions()->apply($r, 'upload', true));
        $route('/adminUploadUnban', static fn(Request $r): Response => $controllers->sanctions()->apply($r, 'upload', false));
        $route('/adminMessageBan', static fn(Request $r): Response => $controllers->sanctions()->apply($r, 'message', true));
        $route('/adminMessageUnban', static fn(Request $r): Response => $controllers->sanctions()->apply($r, 'message', false));
        $route('/adminFreezeAccount', static fn(Request $r): Response => $controllers->sanctions()->apply($r, 'freeze', true));
        $route('/adminUnfreezeAccount', static fn(Request $r): Response => $controllers->sanctions()->apply($r, 'freeze', false));
        $route('/adminTrendingBan', static fn(Request $r): Response => $controllers->sanctions()->apply($r, 'trending', true));
        $route('/adminTrendingUnban', static fn(Request $r): Response => $controllers->sanctions()->apply($r, 'trending', false));
        $route('/adminNameLock', static fn(Request $r): Response => $controllers->sanctions()->apply($r, 'name', true));
        $route('/adminNameUnlock', static fn(Request $r): Response => $controllers->sanctions()->apply($r, 'name', false));

        // Clans and player customization.
        $clan = $controllers->clan(...);
        $route('/api/clans/create', [$clan, 'create']);
        $route('/api/clans/my', [$clan, 'myClan']);
        $route('/api/clans/get', [$clan, 'get']);
        $route('/api/clans/search', [$clan, 'search']);
        $route('/api/clans/leaderboard', [$clan, 'leaderboard']);
        $route('/api/clans/join', [$clan, 'join']);
        $route('/api/clans/leave', [$clan, 'leave']);
        $route('/api/clans/invite', [$clan, 'invite']);
        $route('/api/clans/invite/accept', [$clan, 'acceptInvite']);
        $route('/api/clans/invite/decline', [$clan, 'declineInvite']);
        $route('/api/clans/kick', [$clan, 'kick']);
        $route('/api/clans/role', [$clan, 'setRole']);
        $route('/api/clans/invites', [$clan, 'invites']);
        $route('/api/clans/invites/sent', [$clan, 'sentInvites']);
        $route('/api/clans/settings', [$clan, 'updateSettings']);
        $route('/api/clans/transfer', [$clan, 'transferOwnership']);
        $route('/api/clans/disband', [$clan, 'disband']);
        $route('/api/clans/invite/revoke', [$clan, 'revokeInvite']);
        $route('/api/clans/ban', [$clan, 'ban']);
        $route('/api/clans/unban', [$clan, 'unban']);
        $route('/api/clans/bans', [$clan, 'bans']);
        $clanQuests = $controllers->clanQuests(...);
        $route('/api/clans/quests', [$clanQuests, 'quests']);
        $route('/api/clans/quests/create', [$clanQuests, 'create']);
        $route('/api/clans/quests/cancel', [$clanQuests, 'cancel']);
        $route('/api/clans/quests/contributions', [$clanQuests, 'contributions']);
        $route('/api/clans/activity', [$clanQuests, 'activity']);
        $appearance = $controllers->appearance(...);
        $route('/api/appearance/batch', [$appearance, 'batch']);
        $route('/api/appearance/my', [$appearance, 'mine']);
        $route('/api/appearance/save', [$appearance, 'save']);
        $profileMedia = $controllers->profileMedia(...);
        $route('/api/profile/get', [$profileMedia, 'profile']);
        $route('/api/profile/upload', [$profileMedia, 'upload']);
        $route('/api/profile/remove', [$profileMedia, 'remove']);
        $route('/api/profile/image', [$profileMedia, 'image']);

        // Client URLs, compatibility and rewards.
        $route('/getAccountURL', static fn(Request $r): Response => Response::text($controllers->url()->accountUrl()));
        $route('/getCustomContentURL', static fn(Request $r): Response => Response::text($controllers->url()->customContentUrl()));
        // Some GD 2.209 utility payloads are provisional pending captures.
        $clientUtilities = $controllers->clientUtilities(...);
        $route('/getLevelRateInfo', [$clientUtilities, 'levelRateInfo']);
        $route('/getSaveData', [$clientUtilities, 'savedLevelRatings']);
        $route('/getGJAudioFilesize', [$clientUtilities, 'audioSize']);
        $route('/getGJContentStatus', [$clientUtilities, 'contentStatus']);
        $route('/openedRegister', [$clientUtilities, 'openedRegister']);
        $route('/accounts/openedRegister', [$clientUtilities, 'openedRegister']);
        $rewards = $controllers->rewards(...);
        $route('/getGJRewards', [$rewards, 'getRewards']);
        $route('/getGJSecretReward', [$rewards, 'getSecretReward']);
        $route('/getGJChallenges', [$rewards, 'getChallenges']);
    }

    private function registerPublicRoutes(PDO $pdo, Closure $route): void
    {
        $bridge = fn() => new ClientBridgeController(
            $this->plugins->clientFeatures(),
            trim((string)@file_get_contents(dirname(__DIR__, 2) . '/VERSION'))
        );
        $route('/muchoclient/manifest', [$bridge, 'manifest']);
        $route('/muchoclient/negotiate', [$bridge, 'negotiate']);

        $route('/health',
            static fn(Request $r): Response =>
                Response::text('1'));

        // JSON feed for custom clients and the web news board.
        $news = new NewsService($pdo);
        $route('/muchocore/news',
            static fn(Request $r): Response =>
                strtoupper((string)$r->method) === 'GET'
                    ? Response::json(['version' => 1, 'posts' => $news->published()])
                    : Response::json(['error' => 'Method not allowed'], 405));

        // Apache and Caddy can send native news requests to the front controller.
        $nativeNewsData = static function (Request $r) use ($news): Response {
            if (strtoupper((string)$r->method) !== 'GET') {
                return Response::text('', 405);
            }
            try {
                return Response::text(
                    NativeNewsFormat::encode($news->published(30))
                );
            } catch (\Throwable $e) {
                error_log('[MuchoCore Native News Data] ' . $e::class . ': ' . $e->getMessage());
                return Response::text('', 503);
            }
        };
        $nativeNewsVersion = static function (Request $r) use ($news): Response {
            if (strtoupper((string)$r->method) !== 'GET') {
                return Response::text('', 405);
            }
            try {
                return Response::text($news->nativeVersion());
            } catch (\Throwable $e) {
                error_log('[MuchoCore Native News Version] ' . $e::class . ': ' . $e->getMessage());
                return Response::text('', 503);
            }
        };

        // Paths used by the native client after getCustomContentURL.
        $route('/gd-content/news/news.dat', $nativeNewsData);
        $route('/gd-content/news/news_version.txt', $nativeNewsVersion);
        // Direct diagnostic aliases, also handled in the Caddyfile.
        $route('/news/news.dat', $nativeNewsData);
        $route('/news/news_version.txt', $nativeNewsVersion);
    }

    public function handle(Request $request): Response
    {
        ClientTrace::captureRequest($request);
        $pluginRequest = $request->forPluginEvent();

        $this->plugins->emit('request.received', [
            'request' => $pluginRequest,
        ]);

        if (($_SERVER['MUCHO_PROTECT_PRECHECKED'] ?? '') !== '1') {
            // The front controller has already inspected this request.
            // Only standalone Application::handle() calls need a guard here.
            $protection = (new MuchoProtect())->inspect(
                $request,
                $this->router->normalizePath($request->path)
            );

            if ($protection['decision'] === 'block') {
                // Keep a successful HTTP transport response for Geometry Dash
                // clients; the legacy protocol uses "-1" as its failure signal.
                $response = Response::text('-1');
                $this->plugins->emit('request.completed', [
                    'request' => $pluginRequest,
                    'response' => $response->forPluginEvent(),
                    'blocked' => true,
                ]);
                ClientTrace::captureResponse($response);
                return $response;
            }
        }

        try {
            $compatibilityProfile = CompatibilityProfile::fromEnvironment();

            if (!$compatibilityProfile->allows($request->clientVersion())) {
                $response = Response::text('-1');
                $this->plugins->emit('request.completed', [
                    'request' => $pluginRequest,
                    'response' => $response->forPluginEvent(),
                    'compatible' => false,
                ]);
                ClientTrace::captureResponse($response);
                return $response;
            }

            $response = $this->router->dispatch($request);
            $this->plugins->emit('request.completed', [
                'request' => $pluginRequest,
                'response' => $response->forPluginEvent(),
                'compatible' => true,
            ]);
            ClientTrace::captureResponse($response);
            return $response;
        } catch (Throwable $e) {
            error_log(sprintf(
                '[MuchoCore] %s %s | %s: %s | %s:%d',
                (string)($request->method ?? '?'),
                (string)($request->path ?? '?'),
                $e::class,
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));

            $response = Response::text('-1');
            $this->plugins->emit('request.failed', [
                'request' => $pluginRequest,
                'error' => $e::class,
                'response' => $response->forPluginEvent(),
            ]);
            ClientTrace::captureResponse($response);
            return $response;
        }
    }

    public function run(?Request $request = null): void
    {
        // Reuse the exact immutable Request already inspected by the
        // front-controller guard. Direct callers can still omit it.
        $response = $this->handle($request ?? Request::fromGlobals());
        RequestProfiler::response($response);
        $response->send();
    }
}
