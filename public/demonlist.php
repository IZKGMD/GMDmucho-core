<?php
declare(strict_types=1);

use MuchoCore\Account\PlayerSession;
use MuchoCore\Database\Database;
use MuchoCore\Demonlist\DemonlistService;
use MuchoCore\Demonlist\DemonlistCatalog;

require dirname(__DIR__) . '/vendor/autoload.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$db = (new Database())->connection();
$list = new DemonlistService($db);
$account = null;
$notice = '';
$csrf = '';
if ($method === 'POST' || isset($_COOKIE['MUCHO_PLAYER'])) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_secure', (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? '1' : '0');
    ini_set('session.cookie_samesite', 'Lax');
    session_name('MUCHO_PLAYER');
    session_start();
    $account = PlayerSession::resolve($db, $_SESSION['account'] ?? null);
    if ($account !== null) {
        $csrf = $_SESSION['csrf'] = $_SESSION['csrf'] ?? bin2hex(random_bytes(32));
    }
    $notice = $_SESSION['demonlist_notice'] ?? '';
    unset($_SESSION['demonlist_notice']);
    if ($method !== 'POST') {
        session_write_close();
    }
}
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; script-src 'self'; style-src 'self'; frame-src https://www.youtube-nocookie.com; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

if ($method === 'POST') {
    $token = $_POST['csrf'] ?? null;
    if ($account === null || !is_string($token) || !hash_equals($csrf, $token)) {
        http_response_code(403);
        exit('Sign in again from the player dashboard.');
    }
    $target = filter_var($_POST['level_id'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 0;
    $proof = is_string($_POST['proof'] ?? null) ? $_POST['proof'] : '';
    try {
        $_SESSION['demonlist_notice'] = $list->submit($account['id'], $target, $proof)
            ? 'Your record was submitted for review.'
            : 'This level is unavailable, or you already submitted a record for it.';
    } catch (InvalidArgumentException $e) {
        $_SESSION['demonlist_notice'] = $e->getMessage();
    }
    header('Location: /demonlist.php' . ($target > 0 ? '?level=' . $target : ''), true, 303);
    exit;
}
if ($method !== 'GET' && $method !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET, HEAD, POST');
    exit;
}

$catalog = new DemonlistCatalog($db);
$levels = $catalog->levels();
$view = is_string($_GET['view'] ?? null) ? $_GET['view'] : 'list';
if (!in_array($view, ['list','players','history','rules'], true)) {
    $view = 'list';
}
$category = is_string($_GET['category'] ?? null) ? $_GET['category'] : 'all';
if (!in_array($category, ['all','main','extended','legacy'], true)) {
    $category = 'all';
}
$search = is_string($_GET['q'] ?? null) ? trim(substr($_GET['q'], 0, 120)) : '';
if (!preg_match('//u', $search)) {
    $search = '';
}
$matches = array_values(array_filter($levels, static function (array $level) use ($category, $search): bool {
    if ($category !== 'all' && DemonlistCatalog::category((int)$level['position']) !== $category) {
        return false;
    }
    $haystack = $level['name'] . ' ' . ($level['creator'] ?? '') . ' ' . $level['level_id'];
    return $search === '' || (function_exists('mb_stripos') ? mb_stripos($haystack, $search, 0, 'UTF-8') !== false : stripos($haystack, $search) !== false);
}));
$selectedId = (int)(filter_var($_GET['level'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 0);
$selected = null;
if ($selectedId > 0) {
    $view = 'list';
} elseif ($view === 'list' && $matches) {
    $selectedId = (int)$matches[0]['level_id'];
}
foreach ($levels as $level) {
    if ((int)$level['level_id'] === $selectedId) {
        $selected = $level;
        break;
    }
}
if ($selectedId > 0 && $selected === null) {
    http_response_code(404);
}
$records = $selected ? $list->records($selectedId) : [];
$metadata = $selected ? $catalog->metadata($selectedId) : [];
$leaderboard = !$selected && $view === 'players' ? $catalog->leaderboard() : [];
$history = !$selected && $view === 'history' ? $catalog->history() : [];
$playerRecord = $selected && $account ? $list->playerRecord($account['id'], $selectedId) : null;
$recordStatus = $playerRecord['status'] ?? null;
$videoId = $metadata['verification_video_id'] ?? '';
$hasVideo = is_string($videoId) && preg_match('/^[A-Za-z0-9_-]{11}$/D', $videoId);
$showVideo = $hasVideo && ($_GET['video'] ?? '') === '1';
$categories = ['all'=>'All', 'main'=>'Main', 'extended'=>'Extended', 'legacy'=>'Legacy'];
$levelUrl = static fn(int $id): string => '?level=' . $id . '&category=' . $category . '&q=' . rawurlencode($search);
$h = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
<link rel="icon" href="/assets/muchocore-favicon-v4.png" type="image/png" sizes="64x64">
<link rel="apple-touch-icon" href="/assets/muchocore-icon.png?v=3">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $selected ? $h($selected['name']) . ' · ' : '' ?>Demonlist</title>
<link rel="stylesheet" href="/assets/demonlist.css?v=2.2">
<link rel="stylesheet" href="/assets/player-navigation.css?v=1">
<script src="/assets/player-navigation.js?v=1" defer></script>
</head>
<body>
<header class="site-header">
    <div class="shell header-inner">
        <a class="brand" href="/demonlist.php"><img class="brand-mark mc-brand-mark" src="/assets/muchocore-icon.png?v=3" alt="" width="40" height="40" decoding="async"><span class="brand-copy"><strong>MuchoCore</strong><small>Demonlist</small></span></a>
        <nav class="main-nav" aria-label="Demonlist navigation">
            <?php foreach (['list'=>'Demonlist','players'=>'Leaderboard','history'=>'Changelog','rules'=>'Rules'] as $key=>$label): ?>
            <a href="?view=<?= $key ?>" <?= $view === $key ? 'aria-current="page"' : '' ?>><?= $label ?></a>
            <?php endforeach ?>
        </nav>

    </div>
</header>
<div class="mc-portal-wide-nav"><?php require_once __DIR__.'/dashboard/navigation.php'; echo playerNavigation('demonlist'); ?></div>
<main class="shell">
<?php if ($notice !== ''): ?><p class="notice" role="status"><?= $h($notice) ?></p><?php endif ?>
<?php if ($view === 'list'): ?>
<div class="list-layout">
    <aside class="list-sidebar" aria-label="Ranked demons">
        <div class="list-header"><h2>Ranked demons</h2><span><?= count($levels) ?></span></div>
        <form method="get" class="filter">
            <input type="hidden" name="category" value="<?= $h($category) ?>">
            <label class="sr-only" for="q">Find a demon</label>
            <div class="search-field"><input id="q" name="q" type="search" maxlength="120" value="<?= $h($search) ?>" placeholder="Search levels"><button type="submit" aria-label="Search">Go</button></div>
        </form>
        <nav class="categories" aria-label="List categories">
            <?php foreach ($categories as $key=>$label): ?>
            <a href="?category=<?= $key ?>&amp;q=<?= $h(rawurlencode($search)) ?>" <?= $category === $key ? 'aria-current="page"' : '' ?>><?= $label ?></a>
            <?php endforeach ?>
        </nav>
        <ol class="level-list">
            <?php foreach ($matches as $level): $position = (int)$level['position']; $active = (int)$level['level_id'] === $selectedId; ?>
            <li><a class="level-row" href="<?= $h($levelUrl((int)$level['level_id'])) ?>" <?= $active ? 'aria-current="page"' : '' ?>><span class="rank-number">#<?= $position ?></span><span class="level-name"><strong><?= $h($level['name']) ?></strong><small><?= $h($level['creator'] ?? 'Unknown') ?></small></span><span class="chevron" aria-hidden="true">&rsaquo;</span></a></li>
            <?php endforeach ?>
        </ol>
        <?php if (!$matches): ?><p class="empty">No matching demons.</p><?php endif ?>
    </aside>
    <section class="level-content" aria-label="Level details">
        <?php if ($selected): ?>
        <div class="level-heading">
            <div class="rank-group"><span class="rank-badge">#<?= (int)$selected['position'] ?></span><span><?= ucfirst(DemonlistCatalog::category((int)$selected['position'])) ?> list</span></div>
            <h1><?= $h($selected['name']) ?></h1>
            <dl class="credits">
                <dt>Publisher</dt><dd><?= $h($selected['creator'] ?? 'Unknown') ?></dd>
                <dt>Verifier</dt><dd><?= $h($metadata['verifier'] ?? 'Not specified') ?></dd>
                <?php if (!empty($metadata['creators'])): ?><dt>Co-creators</dt><dd><?= $h(implode(', ',array_column($metadata['creators'],'username'))) ?></dd><?php endif ?>
            </dl>
        </div>
        <div class="verification">
            <?php if ($showVideo): ?>
            <iframe title="Level verification video" src="https://www.youtube-nocookie.com/embed/<?= $h($videoId) ?>" allow="encrypted-media; picture-in-picture; fullscreen" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"></iframe>
            <?php elseif ($hasVideo): ?>
            <a class="video-action" href="<?= $h($levelUrl($selectedId) . '&video=1') ?>"><span class="play-icon" aria-hidden="true">&#9654;</span><strong>Watch verification</strong><small>Load YouTube player</small></a>
            <?php else: ?>
            <div class="video-empty"><span class="play-icon inactive" aria-hidden="true">&#9654;</span><span>No verification video</span></div>
            <?php endif ?>
        </div>
        <?php if ($hasVideo): ?><a class="video-link" href="https://www.youtube.com/watch?v=<?= $h($videoId) ?>" target="_blank" rel="noopener noreferrer">Open on YouTube <span aria-hidden="true">&nearr;</span></a><?php endif ?>
        <dl class="facts">
            <div><dt>Completion points</dt><dd><?= DemonlistCatalog::points((int)$selected['position']) ?></dd></div>
            <div><dt>Level ID</dt><dd><?= $selectedId ?></dd></div>
            <div><dt>To qualify</dt><dd>100%</dd></div>
        </dl>
        <?php if (!empty($metadata['description'])): ?><p class="description"><?= $h($metadata['description']) ?></p><?php endif ?>
        <section class="record-list">
            <div class="section-title"><h2>Records</h2><span class="muted"><?= count($records) ?> shown</span></div>
            <p class="qualify"><strong>100%</strong> completion required</p>
            <?php if (!$records): ?><p class="empty">No verified records yet.</p><?php else: ?>
            <table class="record-table"><thead><tr><th>Progress</th><th>Player</th><th>Proof</th></tr></thead><tbody>
            <?php foreach ($records as $record): ?>
            <tr><td class="points">100%</td><td><?= $h($record['username']) ?></td><td><a href="https://www.youtube.com/watch?v=<?= $h($record['video_id']) ?>">Watch &nearr;</a></td></tr>
            <?php endforeach ?>
            </tbody></table>
            <?php endif ?>
        </section>
        <?php else: ?>
        <div class="empty-level"><div class="empty-glyph" aria-hidden="true">#</div><h1><?= $selectedId > 0 ? 'Level unavailable' : 'No demons selected' ?></h1><p><?= $selectedId > 0 ? 'The requested level is not publicly listed.' : 'Published demons will appear here. Select a level from the ranking to view its verification and records.' ?></p><?php if ($selectedId > 0 || $search !== '' || $category !== 'all'): ?><a href="/demonlist.php">View all demons</a><?php endif ?></div>
        <?php endif ?>
    </section>
    <aside class="info-sidebar" aria-label="Submission information">
        <section class="side-section">
            <h2>Submit a record</h2>
            <?php if (!$selected): ?>
            <p>Select a listed demon to submit a run.</p>
            <?php else: ?>
<?php if ($recordStatus === 'pending'): ?>
<p>Your record is awaiting review.</p>
<?php elseif ($recordStatus === 'approved'): ?>
<p>Your record was approved.</p>
<?php elseif ($account): ?>
<?php if ($recordStatus === 'rejected'): ?>
<p>Your last record was rejected or removed. You can submit another recording.</p>
<?php if ($playerRecord['decision_note'] !== ''): ?><p><strong>Moderator note</strong> <?= $h($playerRecord['decision_note']) ?></p><?php endif ?>
<?php endif ?>
<form method="post">
<input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
<input type="hidden" name="level_id" value="<?= $selectedId ?>">
<label for="proof">YouTube link to your 100% run</label>
<div class="submit"><input id="proof" name="proof" type="url" maxlength="512" required><button type="submit">Submit record</button></div>
</form>
<?php else: ?>
<p><a href="/dashboard">Sign in to submit a record</a></p>
<?php endif ?>


            <?php endif ?>
        </section>
        <section class="side-section"><h2>Requirements</h2><ul class="requirements">
            <li>Complete the listed level on this server.</li>
            <li>Provide video proof of your own 100% run.</li>
            <li>Wait for moderator approval before your score appears.</li>
        </ul><a href="?view=rules">Read full rules &rsaquo;</a></section>
        <section class="side-section"><h2>List format</h2><dl class="list-format">
            <div><dt>Main</dt><dd>#1–<?= DemonlistCatalog::MAIN_END ?></dd></div>
            <div><dt>Extended</dt><dd>#<?= DemonlistCatalog::MAIN_END+1 ?>–<?= DemonlistCatalog::EXTENDED_END ?></dd></div>
            <div><dt>Legacy</dt><dd>#<?= DemonlistCatalog::EXTENDED_END+1 ?>+</dd></div>
        </dl><a href="?view=players">Player leaderboard &rsaquo;</a></section>
    </aside>
</div>
<?php elseif ($view === 'players'): ?>
<div class="wide-view">
<h1>Player ranking</h1><p class="muted">Top 100 players by points from approved Main and Extended records.</p>
<section class="panel leaderboard">
<?php if (!$leaderboard): ?><p class="empty">No ranked completions yet.</p><?php else: ?>
<div class="table-wrap"><table><thead><tr><th>Rank</th><th>Player</th><th>Completions</th><th>Hardest</th><th>Points</th></tr></thead><tbody>
<?php foreach ($leaderboard as $index=>$player): ?>
<tr><td>#<?= $index+1 ?></td><td><?= $h($player['username']) ?></td><td><?= (int)$player['completions'] ?></td><td>#<?= (int)$player['hardest'] ?></td><td class="points"><?= (int)$player['points'] ?></td></tr>
<?php endforeach ?>
</tbody></table></div><?php endif ?>
</section>
</div>
<?php elseif ($view === 'history'): ?>
<div class="wide-view">
<h1>Position history</h1><p class="muted">Recent changes for currently public levels.</p>
<section class="panel"><ul class="entries history">
<?php foreach ($history as $event): ?>
<li><div><a href="?level=<?= (int)$event['level_id'] ?>"><?= $h($event['name']) ?></a><small><?= $h($event['created_at']) ?></small></div><span><?= $event['previous_position'] === null ? 'Unranked' : '#'.(int)$event['previous_position'] ?> &rarr; <?= $event['new_position'] === null ? 'Unranked' : '#'.(int)$event['new_position'] ?></span></li>
<?php endforeach ?>
</ul><?php if (!$history): ?><p class="empty">No position changes recorded yet.</p><?php endif ?></section>
</div>
<?php elseif ($view === 'rules'): ?>
<div class="wide-view">
<h1>Record rules</h1>
<section class="panel rules"><h2>Submission requirements</h2><ol>
<li>Use your own GDPS account and submit your own 100% completion.</li>
<li>Provide an HTTPS YouTube link showing the complete run.</li>
<li>A moderator must approve the record before points are awarded.</li>
<li>Rejected or revoked records do not contribute to the ranking.</li>
</ol><h2>Scoring</h2><p>Rank 1 awards <?= DemonlistCatalog::points(1) ?> points. Each subsequent rank awards one point less, through rank <?= DemonlistCatalog::EXTENDED_END ?>. Legacy records award no points. Position changes automatically recalculate scores.</p></section>
</div>

<?php endif ?>
</main>
</body>
</html>
