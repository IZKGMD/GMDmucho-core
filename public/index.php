<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use MuchoCore\Core\Application;
use MuchoCore\Core\Environment;
use MuchoCore\Diagnostics\RequestProfiler;
use MuchoCore\Http\Request;
use MuchoCore\Http\Response;
use MuchoCore\Routing\Router;
use MuchoCore\Security\MuchoProtect;

$__muchoEntryStartedAt = hrtime(true);
require_once dirname(__DIR__) . '/src/Http/Response.php';
ob_start();

/*
 * Shared-hosting PHP can terminate the request with a fatal error before the
 * normal Throwable handler gets a chance to run (for example memory exhaustion
 * or a startup/parse failure from an autoloaded class). Keep the HTTP endpoint
 * alive and write the exact fatal to the provider's PHP error log instead of
 * exposing a generic server 500 page.
 */
register_shutdown_function(static function (): void {
    $error = error_get_last();
    if (!is_array($error)) {
        return;
    }

    $fatalTypes = [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE];
    if (!in_array((int)($error['type'] ?? 0), $fatalTypes, true)) {
        return;
    }

    $requestId = (string)($_SERVER['MUCHO_REQUEST_ID'] ?? bin2hex(random_bytes(8)));
    $message = (string)($error['message'] ?? 'Unknown fatal error');
    $file = (string)($error['file'] ?? 'unknown');
    $line = (int)($error['line'] ?? 0);

    error_log(sprintf(
        '[MuchoCore Fatal] request=%s %s | %s:%d',
        $requestId,
        $message,
        $file,
        $line
    ));

    Response::clearOutputBuffers();

    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
    }

    echo '-1';
});

//
// Keep the legacy liveness endpoints independent from the database/application
// bootstrap. Installers, load balancers, and Geometry Dash clients use these
// endpoints to determine whether the HTTP service itself is alive.
//
$__muchoLivenessPath = parse_url(
    (string)($_SERVER['REQUEST_URI'] ?? '/'),
    PHP_URL_PATH
);
$__muchoLivenessPath = is_string($__muchoLivenessPath)
    ? strtolower(rtrim($__muchoLivenessPath, '/'))
    : '/';

if (
    $__muchoLivenessPath === '/health' ||
    $__muchoLivenessPath === '/checkifserveronline'
) {
    Response::clearOutputBuffers();

    http_response_code(200);
    header('Content-Type: text/plain; charset=utf-8');
    echo '1';
    exit;
}

if ($__muchoLivenessPath === '/clients') {
    $query = http_build_query($_GET);
    header('Location: /clients.php' . ($query !== '' ? '?' . $query : ''), true, 302);
    exit;
}

$root = dirname(__DIR__);

try {
    require_once $root . '/vendor/autoload.php';

    if (file_exists($root . '/.env')) {
        Dotenv::createImmutable($root)->safeLoad();
    }
} catch (\Throwable $e) {
    error_log(sprintf(
        '[MuchoCore Config] %s: %s | %s:%d',
        $e::class,
        $e->getMessage(),
        $e->getFile(),
        $e->getLine()
    ));

    Response::clearOutputBuffers();

    http_response_code(200);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo '-1';
    exit;
}

$newsPath = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
if (preg_match('~^/(?:gd-content/)?news/(?:news\.dat|news_version\.txt)$~iD', $newsPath)) {
    header('Cache-Control: no-store');
}

// Native news images also work when Apache/Caddy sends non-PHP paths through
// this front controller. These bytes must never become a GD "-1" response.
if (preg_match('~^/(?:gd-content/)?news/(mcnews_[a-f0-9]{64}\.jpg)$~D',
    $newsPath,$newsImageMatch)) {
    $_GET['file']=$newsImageMatch[1];
    require __DIR__.'/news/image.php';
    exit;
}

/* MUCHO CONTROL FLAGS */
$__muchoControl = Environment::get('MUCHO_CONTROL_DIR', $root . '/storage/control') ?? ($root . '/storage/control');
$__muchoUri = strtolower((string)($_SERVER['REQUEST_URI'] ?? ''));

if (!is_dir($__muchoControl)) {
    @mkdir($__muchoControl, 0770, true);
}

if (is_file($__muchoControl . '/maintenance.flag')) {
    Response::clearOutputBuffers();
    echo '-1';
    exit;
}

if (
    is_file($__muchoControl . '/registrations-disabled.flag') &&
    str_contains($__muchoUri, 'registergjaccount')
) {
    Response::clearOutputBuffers();
    echo '-1';
    exit;
}
/* END MUCHO CONTROL FLAGS */

$requestId = bin2hex(random_bytes(8));
$_SERVER['MUCHO_REQUEST_ID'] = $requestId;

try {
    $request = Request::fromGlobals();

    $router = new Router();
    $path = strtolower($router->normalizePath($request->path));
    if (in_array($path, ['/restoregjitems', '/getgjsongusage', '/activate'], true)) {
        header('Cache-Control: private, no-store');
        if ($path === '/activate') {
            header('Referrer-Policy: no-referrer');
        }
    }
    // Staging-only metadata for the native private-message upload path.
    // This runs before rate-limit inspection, so a pre-handler denial can
    // be distinguished from an unreceived or misrouted client request.
    if ($path === '/uploadgjmessage20') {
        \MuchoCore\Social\MessageTrace::emit('entry', 'seen');
    }

    // No work or logging on other routes; explicit opt-in for level search only.
    RequestProfiler::begin($path, $__muchoEntryStartedAt);

    // Apply the unified protection layer before constructing Application/DB state.
    $guard = new MuchoProtect();
    $protection = $guard->inspect(
        $request,
        $path
    );
    RequestProfiler::phase('protection');
    if ($path === '/uploadgjmessage20') {
        \MuchoCore\Social\MessageTrace::emit(
            'protection',
            $protection['decision'] === 'block' ? 'blocked' : 'allowed'
        );
    }

    if ($protection['decision'] === 'block') {
        $_SERVER['MUCHO_PROTECT_PRECHECKED'] = '1';
        Response::text('-1')->send();
        exit;
    }

    $_SERVER['MUCHO_PROTECT_PRECHECKED'] = '1';

    // The guard's DB-backed storage and the application share a connection
    // for this request. File-based protection supplies null as before.
    (new Application($guard->storageConnection(), $request))->run($request);

} catch (\Throwable $e) {
    error_log(sprintf(
        '[MuchoCore FrontController] %s %s | %s: %s | %s:%d',
        (string)($_SERVER['REQUEST_METHOD'] ?? '?'),
        (string)($_SERVER['REQUEST_URI'] ?? '?'),
        $e::class,
        $e->getMessage(),
        $e->getFile(),
        $e->getLine()
    ));

    Response::clearOutputBuffers();
    http_response_code(200);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo '-1';
}
