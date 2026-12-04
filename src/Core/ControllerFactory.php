<?php

declare(strict_types=1);

namespace MuchoCore\Core;

use MuchoCore\Account\AccountAuthenticator;
use MuchoCore\Account\AccountController;
use MuchoCore\Account\AccountManagementController;
use MuchoCore\Account\AccountManagementService;
use MuchoCore\Account\AccountRepository;
use MuchoCore\Account\AccountService;
use MuchoCore\Account\UserInfoController;
use MuchoCore\Account\UserInfoSubmissionService;
use MuchoCore\Appearance\AppearanceController;
use MuchoCore\Appearance\AppearanceService;
use MuchoCore\Appearance\ProfileMediaController;
use MuchoCore\Appearance\ProfileMediaService;
use MuchoCore\Artist\TopArtistController;
use MuchoCore\Artist\TopArtistRepository;
use MuchoCore\Artist\TopArtistService;
use MuchoCore\Cache\CacheInterface;
use MuchoCore\Cache\CacheManager;
use MuchoCore\Clan\ClanController;
use MuchoCore\Clan\ClanQuestController;
use MuchoCore\Clan\ClanQuestRepository;
use MuchoCore\Clan\ClanRepository;
use MuchoCore\Clan\ClanService;
use MuchoCore\CloudSave\CloudSaveController;
use MuchoCore\CloudSave\CloudSaveRepository;
use MuchoCore\CloudSave\CloudSaveService;
use MuchoCore\Comment\CommentHistoryController;
use MuchoCore\Comment\CommentHistoryRepository;
use MuchoCore\Comment\CommentHistoryService;
use MuchoCore\Compatibility\DiscoveryController;
use MuchoCore\Compatibility\Gd2209UtilityController;
use MuchoCore\Compatibility\Gd2209UtilityService;
use MuchoCore\Compatibility\Legacy10IdentityController;
use MuchoCore\Compatibility\Legacy10IdentityService;
use MuchoCore\Interaction\CommentController;
use MuchoCore\Interaction\CommentRepository;
use MuchoCore\Interaction\CommentService;
use MuchoCore\Interaction\LikeController;
use MuchoCore\Interaction\LikeRepository;
use MuchoCore\Interaction\LikeService;
use MuchoCore\Interaction\RewardsController;
use MuchoCore\Interaction\RewardsRepository;
use MuchoCore\Interaction\RewardsService;
use MuchoCore\Job\JobQueue;
use MuchoCore\LevelList\LevelListController;
use MuchoCore\LevelList\LevelListRepository;
use MuchoCore\LevelList\LevelListService;
use MuchoCore\Level\LevelController;
use MuchoCore\Level\LevelDownloadTracker;
use MuchoCore\Level\LevelRepository;
use MuchoCore\Level\LevelRevisionService;
use MuchoCore\Level\LevelService;
use MuchoCore\Level\LevelTelemetryController;
use MuchoCore\Level\LevelTelemetryService;
use MuchoCore\Level\LevelTransferController;
use MuchoCore\Level\LevelTransferRepository;
use MuchoCore\Level\LevelTransferService;
use MuchoCore\Level\LevelValidator;
use MuchoCore\Moderation\Gd2209CaseController;
use MuchoCore\Moderation\Gd2209CaseService;
use MuchoCore\Moderation\Gd2209ContentActionController;
use MuchoCore\Moderation\Gd2209ContentActionService;
use MuchoCore\Moderation\Gd2209SanctionController;
use MuchoCore\Moderation\Gd2209SanctionService;
use MuchoCore\Moderation\ModerationController;
use MuchoCore\Moderation\ModerationRepository;
use MuchoCore\Moderation\ModerationService;
use MuchoCore\Moderation\ReportQueueController;
use MuchoCore\Moderation\ReportQueueRepository;
use MuchoCore\Moderation\ReportQueueService;
use MuchoCore\Music\EditorSoundController;
use MuchoCore\Music\EditorSoundService;
use MuchoCore\Music\SongController;
use MuchoCore\Music\SongRepository;
use MuchoCore\Music\SongService;
use MuchoCore\Music\SongUsageController;
use MuchoCore\Music\SongUsageService;
use MuchoCore\Protocol\GdCommentEncoder;
use MuchoCore\Protocol\GdLevelDownloadEncoder;
use MuchoCore\Protocol\GdLevelListEncoder;
use MuchoCore\Protocol\GdMessageEncoder;
use MuchoCore\Protocol\GdRelationshipEncoder;
use MuchoCore\Protocol\GdSongEncoder;
use MuchoCore\Protocol\GdUserEncoder;
use MuchoCore\Score\LevelScoreController;
use MuchoCore\Score\PlatformerScoreController;
use MuchoCore\Search\LevelSearchIndexer;
use MuchoCore\Security\RateLimiter;
use MuchoCore\Social\FollowingController;
use MuchoCore\Social\FollowingService;
use MuchoCore\Social\Gd2209NativeThreadOperations;
use MuchoCore\Social\Gd2209ThreadActionService;
use MuchoCore\Social\MessageController;
use MuchoCore\Social\MessageRepository;
use MuchoCore\Social\MessageService;
use MuchoCore\Social\NotificationController;
use MuchoCore\Social\NotificationService;
use MuchoCore\Social\RelationshipController;
use MuchoCore\Social\RelationshipRepository;
use MuchoCore\Social\RelationshipService;
use MuchoCore\Social\ThreadController;
use MuchoCore\Social\ThreadService;
use MuchoCore\Url\UrlController;
use MuchoCore\User\UserController;
use MuchoCore\User\UserRepository;
use MuchoCore\User\UserService;
use MuchoCore\V71\AuthService;
use PDO;

/** Builds the dependencies of the controller selected by the router. */
final readonly class ControllerFactory
{
    public function __construct(private PDO $pdo)
    {
    }

    public function account(): AccountController
    {
        return new AccountController(
            new AccountService(
                $this->pdo,
                $this->accountRepository(),
                $this->jobs()
            )
        );
    }

    public function accountManagement(): AccountManagementController
    {
        return new AccountManagementController(
            new AccountManagementService(
                $this->pdo,
                new RateLimiter(Environment::get(
                    'MUCHO_ACCOUNT_RATE_DIR',
                    dirname(__DIR__, 2) . '/storage/control/account-rate'
                ))
            )
        );
    }

    public function legacyUsername(): Legacy10IdentityController
    {
        return new Legacy10IdentityController($this->legacyIdentity());
    }

    public function cloudSave(): CloudSaveController
    {
        return new CloudSaveController(
            new CloudSaveService(
                $this->pdo,
                $this->authenticator(),
                new CloudSaveRepository($this->pdo)
            )
        );
    }

    public function user(): UserController
    {
        return new UserController(
            new UserService(
                $this->pdo,
                $this->authenticator(),
                $this->accountRepository(),
                new UserRepository($this->pdo),
                new GdUserEncoder(),
                $this->legacyIdentity(),
                new ClanQuestRepository($this->pdo)
            )
        );
    }

    public function userInfo(): UserInfoController
    {
        return new UserInfoController(
            new UserInfoSubmissionService($this->pdo, $this->authenticator())
        );
    }

    public function levelScores(): LevelScoreController
    {
        return new LevelScoreController($this->pdo, $this->authenticator());
    }

    public function platformerScores(): PlatformerScoreController
    {
        return new PlatformerScoreController($this->pdo, $this->authenticator());
    }

    public function level(): LevelController
    {
        return new LevelController(
            new LevelService(
                new LevelRepository($this->pdo),
                new GdLevelListEncoder(),
                $this->cache()
            ),
            $this->authenticator(),
            $this->moderationRepository()
        );
    }

    public function levelTransfer(): LevelTransferController
    {
        return new LevelTransferController(
            new LevelTransferService(
                $this->pdo,
                $this->authenticator(),
                $this->legacyIdentity(),
                new LevelTransferRepository($this->pdo),
                new LevelDownloadTracker($this->pdo),
                new GdLevelDownloadEncoder(),
                new LevelValidator(),
                new LevelRevisionService($this->pdo),
                new LevelSearchIndexer($this->pdo),
                $this->cache(),
                $this->jobs()
            )
        );
    }

    public function levelList(): LevelListController
    {
        return new LevelListController(
            new LevelListService(
                new LevelListRepository($this->pdo),
                new AuthService($this->pdo)
            )
        );
    }

    public function discovery(): DiscoveryController
    {
        return new DiscoveryController($this->pdo);
    }

    public function levelTelemetry(): LevelTelemetryController
    {
        return new LevelTelemetryController(
            new LevelTelemetryService($this->pdo, $this->authenticator())
        );
    }

    public function song(): SongController
    {
        return new SongController(
            new SongService(new SongRepository($this->pdo), new GdSongEncoder())
        );
    }

    public function songUsage(): SongUsageController
    {
        return new SongUsageController(new SongUsageService($this->pdo));
    }

    public function topArtist(): TopArtistController
    {
        return new TopArtistController(
            new TopArtistService(
                new TopArtistRepository($this->pdo)
            )
        );
    }

    public function editorSounds(): EditorSoundController
    {
        return new EditorSoundController(
            new EditorSoundService($this->pdo, $this->authenticator())
        );
    }

    public function comment(): CommentController
    {
        return new CommentController(
            new CommentService(
                new CommentRepository($this->pdo),
                $this->authenticator(),
                new GdCommentEncoder(),
                $this->pdo,
                $this->legacyIdentity()
            )
        );
    }

    public function commentHistory(): CommentHistoryController
    {
        return new CommentHistoryController(
            new CommentHistoryService(
                new CommentHistoryRepository($this->pdo)
            )
        );
    }

    public function like(): LikeController
    {
        return new LikeController(
            new LikeService(
                new LikeRepository($this->pdo),
                $this->authenticator()
            )
        );
    }

    public function relationship(): RelationshipController
    {
        return new RelationshipController(
            new RelationshipService(
                $this->relationshipRepository(),
                $this->authenticator(),
                new GdRelationshipEncoder()
            )
        );
    }

    public function message(): MessageController
    {
        return new MessageController(
            new MessageService(
                new MessageRepository($this->pdo),
                $this->authenticator(),
                new GdMessageEncoder(),
                $this->relationshipRepository()
            )
        );
    }

    public function thread(): ThreadController
    {
        return new ThreadController(
            new ThreadService($this->pdo, $this->authenticator()),
            new GdRelationshipEncoder(),
            new Gd2209NativeThreadOperations($this->pdo, $this->authenticator(), $this->relationshipRepository()),
            new Gd2209ThreadActionService($this->pdo, $this->authenticator())
        );
    }

    public function notification(): NotificationController
    {
        return new NotificationController(
            new NotificationService($this->pdo, $this->authenticator())
        );
    }

    public function following(): FollowingController
    {
        return new FollowingController(
            new FollowingService(
                $this->pdo,
                $this->authenticator(),
                new GdRelationshipEncoder()
            )
        );
    }

    public function moderation(): ModerationController
    {
        return new ModerationController(
            new ModerationService($this->authenticator(), $this->moderationRepository(), $this->cache())
        );
    }

    public function reportQueue(): ReportQueueController
    {
        return new ReportQueueController(
            new ReportQueueService(
                $this->authenticator(),
                $this->moderationRepository(),
                new ReportQueueRepository($this->pdo)
            )
        );
    }

    public function cases(): Gd2209CaseController
    {
        return new Gd2209CaseController(
            new Gd2209CaseService(
                $this->pdo,
                $this->authenticator(),
                $this->moderationRepository(),
                new ReportQueueRepository($this->pdo)
            )
        );
    }

    public function contentActions(): Gd2209ContentActionController
    {
        return new Gd2209ContentActionController(
            new Gd2209ContentActionService($this->pdo, $this->authenticator(), $this->moderationRepository())
        );
    }

    public function sanctions(): Gd2209SanctionController
    {
        return new Gd2209SanctionController(
            new Gd2209SanctionService($this->pdo, $this->authenticator(), $this->moderationRepository())
        );
    }

    public function clan(): ClanController
    {
        return new ClanController(
            new ClanService(
                $this->pdo,
                $this->authenticator(),
                new ClanRepository($this->pdo)
            )
        );
    }

    public function clanQuests(): ClanQuestController
    {
        return new ClanQuestController($this->pdo, $this->authenticator(), new ClanQuestRepository($this->pdo));
    }

    public function appearance(): AppearanceController
    {
        return new AppearanceController(new AppearanceService($this->pdo, $this->authenticator()));
    }

    public function profileMedia(): ProfileMediaController
    {
        return new ProfileMediaController(new ProfileMediaService($this->pdo, $this->authenticator()));
    }

    public function url(): UrlController
    {
        return new UrlController();
    }

    public function clientUtilities(): Gd2209UtilityController
    {
        return new Gd2209UtilityController(
            new Gd2209UtilityService($this->pdo, $this->authenticator())
        );
    }

    public function rewards(): RewardsController
    {
        return new RewardsController(
            new RewardsService(
                new RewardsRepository($this->pdo),
                $this->authenticator()
            )
        );
    }

    private function accountRepository(): AccountRepository
    {
        return new AccountRepository($this->pdo);
    }

    private function authenticator(): AccountAuthenticator
    {
        return new AccountAuthenticator($this->pdo);
    }

    private function cache(): CacheInterface
    {
        return CacheManager::fromEnvironment($this->pdo);
    }

    private function jobs(): JobQueue
    {
        return new JobQueue($this->pdo);
    }

    private function legacyIdentity(): Legacy10IdentityService
    {
        return new Legacy10IdentityService($this->pdo);
    }

    private function moderationRepository(): ModerationRepository
    {
        return new ModerationRepository($this->pdo);
    }

    private function relationshipRepository(): RelationshipRepository
    {
        return new RelationshipRepository($this->pdo);
    }
}
