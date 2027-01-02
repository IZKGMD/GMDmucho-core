<?php
declare(strict_types=1);

use MuchoCore\Core\Environment;
use MuchoCore\Universe\Catalog;

const MUCHO_V2_RATE_LIMIT_ENDPOINT = '/api/v2/universe.php';
require_once __DIR__ . '/api/v2/bootstrap.php';
muchoV2RequireMethod('GET');

$directory = Environment::get('MUCHO_UNIVERSE_DIR', '') ?? '';
if ($directory === '') {
    muchoV2Fail('universe_disabled', 404);
}
$query = $_GET['q'] ?? '';
$page = filter_var($_GET['page'] ?? '0', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 0, 'max_range' => 256],
]);
if (!is_string($query) || strlen($query) > 100 || preg_match('/\p{Cc}/u', $query) !== 0 || $page === false) {
    muchoV2Fail('invalid_query', 400);
}
try {
    $result = (new Catalog($directory))->search(trim($query), $page, time());
} catch (Throwable $error) {
    error_log('[MuchoUniverse] ' . get_class($error));
    muchoV2Fail('universe_unavailable', 503);
}
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('Content-Security-Policy: default-src \'none\'; style-src \'self\'; form-action \'self\'; base-uri \'none\'; frame-ancestors \'none\'');
$escape = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$link = static fn(int $number): string => '?' . http_build_query(['q' => $query, 'page' => $number]);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MuchoUniverse</title>
<link rel="stylesheet" href="muchocore/universe.css">
</head>
<body>
<main>
    <header>
        <a class="brand" href="universe.php">MuchoUniverse</a>
        <p>Discover public levels from independent GDPS servers.</p>
    </header>
    <form method="get" action="universe.php">
        <label for="q">Find a level</label>
        <div class="search">
            <input id="q" name="q" maxlength="100" placeholder="Level name" value="<?= $escape($query) ?>">
            <button type="submit">Search</button>
        </div>
    </form>
    <section aria-labelledby="servers">
        <h2 id="servers">Connected servers <span><?= count($result['servers']) ?></span></h2>
        <?php if (!$result['servers']): ?><p>No active servers have published a catalog yet.</p><?php endif; ?>
        <div class="servers">
            <?php foreach ($result['servers'] as $server): ?>
            <a class="server" href="<?= $escape($server['origin']) ?>" rel="noreferrer noopener">
                <strong><?= $escape($server['name']) ?></strong>
                <span><?= $escape($server['level_count']) ?> indexed levels</span>
            </a>
            <?php endforeach; ?>
        </div>
    </section>
    <section aria-labelledby="levels">
        <h2 id="levels">Levels <span><?= $escape($result['total']) ?></span></h2>
        <?php if (!$result['levels']): ?><p>No matching levels.</p><?php endif; ?>
        <?php foreach ($result['levels'] as $level): ?>
        <article class="level">
            <div>
                <h3><?= $escape($level['name']) ?></h3>
                <p><a href="<?= $escape($level['server']['origin']) ?>" rel="noreferrer noopener"><?= $escape($level['server']['name']) ?></a> · ID <?= $escape($level['id']) ?></p>
            </div>
            <strong><?= $escape($level['stars']) ?> stars</strong>
        </article>
        <?php endforeach; ?>
        <nav aria-label="Pagination">
            <?php if ($page > 0): ?><a href="<?= $escape($link($page - 1)) ?>">Previous</a><?php endif; ?>
            <?php if ($result['next_page'] !== null): ?><a href="<?= $escape($link($result['next_page'])) ?>">Next</a><?php endif; ?>
        </nav>
    </section>
</main>
</body>
</html>
