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
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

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
$h = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $selected ? $h($selected['name']) . ' · ' : '' ?>Demonlist</title>
<link rel="stylesheet" href="/assets/demonlist.css">
</head>
<body>
<header class="site-header">
    <div class="shell header-inner">
        <a class="brand" href="/demonlist.php">Demonlist</a>
        <nav aria-label="Demonlist navigation">
            <?php foreach (['list'=>'Levels','players'=>'Players','history'=>'History','rules'=>'Rules'] as $key=>$label): ?>
            <a href="?view=<?= $key ?>" <?= !$selected && $view === $key ? 'aria-current="page"' : '' ?>><?= $label ?></a>
            <?php endforeach ?>
        </nav>
        <a class="dashboard-link" href="/dashboard">Player dashboard</a>
    </div>
</header>
<main class="shell">
<?php if ($notice !== ''): ?><p class="notice" role="status"><?= $h($notice) ?></p><?php endif ?>
<?php if ($selectedId > 0 && !$selected): ?>
<h1>Level unavailable</h1>
<p><a href="/demonlist.php">Return to the list</a></p>
<?php elseif ($selected): ?>
<a class="back-link" href="/demonlist.php">All levels</a>
<div class="detail-grid">
    <section class="panel detail">
        <div class="rank-line"><span class="rank-badge">#<?= (int)$selected['position'] ?></span> <?= ucfirst(DemonlistCatalog::category((int)$selected['position'])) ?> list</div>
        <h1><?= $h($selected['name']) ?></h1>
        <p class="muted">By <?= $h($selected['creator'] ?? 'Unknown') ?></p>
        <dl class="facts">
            <div><dt>Level ID</dt><dd><?= $selectedId ?></dd></div>
            <div><dt>Points</dt><dd><?= DemonlistCatalog::points((int)$selected['position']) ?></dd></div>
            <div><dt>Required</dt><dd>100%</dd></div>
            <div><dt>Verifier</dt><dd><?= $h($metadata['verifier'] ?? 'Not specified') ?></dd></div>
        </dl>
        <?php if (!empty($metadata['creators'])): ?>
        <p><strong>Co-creators:</strong> <?= $h(implode(', ',array_column($metadata['creators'],'username'))) ?></p>
        <?php endif ?>
        <?php if (!empty($metadata['description'])): ?><p class="description"><?= $h($metadata['description']) ?></p><?php endif ?>
        <?php if (!empty($metadata['verification_video_id'])): ?>
        <a class="button" href="https://www.youtube.com/watch?v=<?= $h($metadata['verification_video_id']) ?>">Watch verification</a>
        <?php endif ?>
    </section>
    <aside class="panel submission"><h2>Submit a record</h2>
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

    </aside>
</div>
<section class="panel"><div class="section-title"><h2>Verified records</h2><span class="muted"><?= count($records) ?> shown</span></div>
<?php if (!$records): ?><p class="empty">No verified records yet.</p><?php endif ?>
<ul class="entries">
<?php foreach ($records as $record): ?>
<li><strong><?= $h($record['username']) ?></strong><span>100%</span><a href="https://www.youtube.com/watch?v=<?= $h($record['video_id']) ?>">Watch run</a></li>
<?php endforeach ?>
</ul></section>
<?php elseif ($view === 'players'): ?>
<h1>Player ranking</h1><p class="muted">Top 100 players by points from approved Main and Extended records.</p>
<section class="panel leaderboard">
<?php if (!$leaderboard): ?><p class="empty">No ranked completions yet.</p><?php else: ?>
<div class="table-wrap"><table><thead><tr><th>Rank</th><th>Player</th><th>Completions</th><th>Hardest</th><th>Points</th></tr></thead><tbody>
<?php foreach ($leaderboard as $index=>$player): ?>
<tr><td>#<?= $index+1 ?></td><td><?= $h($player['username']) ?></td><td><?= (int)$player['completions'] ?></td><td>#<?= (int)$player['hardest'] ?></td><td class="points"><?= (int)$player['points'] ?></td></tr>
<?php endforeach ?>
</tbody></table></div><?php endif ?>
</section>
<?php elseif ($view === 'history'): ?>
<h1>Position history</h1><p class="muted">Recent changes for currently public levels.</p>
<section class="panel"><ul class="entries history">
<?php foreach ($history as $event): ?>
<li><div><a href="?level=<?= (int)$event['level_id'] ?>"><?= $h($event['name']) ?></a><small><?= $h($event['created_at']) ?></small></div><span><?= $event['previous_position'] === null ? 'Unranked' : '#'.(int)$event['previous_position'] ?> &rarr; <?= $event['new_position'] === null ? 'Unranked' : '#'.(int)$event['new_position'] ?></span></li>
<?php endforeach ?>
</ul><?php if (!$history): ?><p class="empty">No position changes recorded yet.</p><?php endif ?></section>
<?php elseif ($view === 'rules'): ?>
<h1>Record rules</h1>
<section class="panel rules"><h2>Submission requirements</h2><ol>
<li>Use your own GDPS account and submit your own 100% completion.</li>
<li>Provide an HTTPS YouTube link showing the complete run.</li>
<li>A moderator must approve the record before points are awarded.</li>
<li>Rejected or revoked records do not contribute to the ranking.</li>
</ol><h2>Scoring</h2><p>Rank 1 awards <?= DemonlistCatalog::points(1) ?> points. Each subsequent rank awards one point less, through rank <?= DemonlistCatalog::EXTENDED_END ?>. Legacy records award no points. Position changes automatically recalculate scores.</p></section>
<?php else: ?>
<div class="page-heading"><div><h1>Ranked demons</h1><p class="muted">The hardest published levels on this server.</p></div><div class="total"><strong><?= count($levels) ?></strong><span>Listed levels</span></div></div>
<section class="panel catalog">
<form method="get" class="filter"><input type="hidden" name="category" value="<?= $h($category) ?>"><label for="q">Find a demon</label><div class="submit"><input id="q" name="q" type="search" maxlength="120" value="<?= $h($search) ?>" placeholder="Name, creator or level ID"><button>Search</button></div></form>
<nav class="categories" aria-label="List categories">
<?php foreach (['all'=>'All levels','main'=>'Main','extended'=>'Extended','legacy'=>'Legacy'] as $key=>$label): ?>
<a href="?category=<?= $key ?>&amp;q=<?= $h(rawurlencode($search)) ?>" <?= $category === $key ? 'aria-current="page"' : '' ?>><?= $label ?></a>
<?php endforeach ?>
</nav>
<div class="section-title"><span class="muted"><?= count($matches) ?> levels</span><span class="muted">Points</span></div>
<?php if (!$matches): ?><p class="empty">No matching demons.</p><?php endif ?>
<ol class="level-list">
<?php foreach ($matches as $level): $position = (int)$level['position']; ?>
<li><a class="level-row" href="?level=<?= (int)$level['level_id'] ?>"><span class="rank-badge"><?= '#'.$position ?></span><span class="level-name"><strong><?= $h($level['name']) ?></strong><small>By <?= $h($level['creator'] ?? 'Unknown') ?> · <?= ucfirst(DemonlistCatalog::category($position)) ?></small></span><span class="points"><?= DemonlistCatalog::points($position) ?></span><span class="chevron" aria-hidden="true">&rsaquo;</span></a></li>
<?php endforeach ?>
</ol>
</section>
<?php endif ?>
</main>
</body>
</html>
