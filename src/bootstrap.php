<?php
declare(strict_types=1);

const WL_ROOT = __DIR__ . '/..';
const WL_VERSION = '1.65.0';

$cfgFile = getenv('WRECKLOG_CONFIG') ?: __DIR__ . '/config.php';
if (!is_file($cfgFile)) {
    http_response_code(500);
    header('Content-Type: text/plain');
    exit("Wrecklog is not configured yet. Copy src/config.sample.php to src/config.php and fill it in (see README.md).\n");
}
$GLOBALS['WL_CFG'] = require $cfgFile;

function cfg(string $k, $def = null) { return $GLOBALS['WL_CFG'][$k] ?? $def; }
/** The site's name; a blank setting means the default. */
function site_name(): string { return trim((string)cfg('site_name', '')) ?: 'Wrecklog'; }

date_default_timezone_set('UTC');
@mkdir(WL_ROOT . '/data', 0775, true);

require __DIR__ . '/db.php';
require __DIR__ . '/http.php';
require __DIR__ . '/esi.php';
require __DIR__ . '/prices.php';
require __DIR__ . '/sso.php';
require __DIR__ . '/store.php';
require __DIR__ . '/ingest.php';
require __DIR__ . '/boards.php';
require __DIR__ . '/views.php';
require __DIR__ . '/admin.php';
require __DIR__ . '/intel.php';
require __DIR__ . '/history.php';
require __DIR__ . '/update.php';
require __DIR__ . '/stats.php';
require __DIR__ . '/trophies.php';
require __DIR__ . '/campaigns.php';
require __DIR__ . '/comments.php';
require __DIR__ . '/wars.php';
require __DIR__ . '/sites.php';
require __DIR__ . '/boardadmin.php';
require __DIR__ . '/looks.php';
require __DIR__ . '/supporters.php';
require __DIR__ . '/reports.php';
require __DIR__ . '/wrapped.php';
require __DIR__ . '/push.php';
require __DIR__ . '/scan.php';
require __DIR__ . '/fitsave.php';
require __DIR__ . '/hardpoints.php';
require __DIR__ . '/cloudflare.php';
require __DIR__ . '/serverstats.php';
require __DIR__ . '/keepalive.php';
require __DIR__ . '/backup.php';
require __DIR__ . '/downtime.php';
require __DIR__ . '/histpar.php';
require __DIR__ . '/share.php';

/**
 * The server log: data/logs/server-<year>-<month>.log, a line for each thing the server did on its own to stay quick
 * (write-ahead log checkpoints, easing off an import while pages were slow). A new file each month; none are deleted.
 */
function srv_note(string $msg): void {
    $d = WL_ROOT . '/data/logs';
    if (!is_dir($d)) @mkdir($d, 0775, true);
    @file_put_contents("$d/server-" . gmdate('Y-m') . '.log', gmdate('Y-m-d H:i:s') . " $msg\n", FILE_APPEND | LOCK_EX);
}
function srv_note_file(): string { return WL_ROOT . '/data/logs/server-' . gmdate('Y-m') . '.log'; }
function wl_log(string $msg): void {
    $line = gmdate('Y-m-d H:i:s') . ' ' . $msg . "\n";
    @file_put_contents(WL_ROOT . '/data/wrecklog.log', $line, FILE_APPEND);
    if (PHP_SAPI === 'cli') fwrite(STDERR, $line);
}

/**
 * What a visitor may be told about an error. Wrecklog's own messages (a plain RuntimeException, written for people)
 * are shown as they are; anything else (a database error, say) could reveal file paths, SQL or the server's setup,
 * so it goes to the log and the visitor gets a plain sentence.
 */
function user_msg(Throwable $e): string {
    if (get_class($e) === RuntimeException::class) return $e->getMessage();
    wl_log('error: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    return 'Something went wrong on the server. It has been logged.';
}
if (PHP_SAPI !== 'cli') {
    // never show PHP's own warnings or errors to visitors, whatever php.ini says: they name files and settings
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    // with no error_log set, PHP writes errors to stderr, and IIS's FastCGI hands stderr to the visitor as the page (a
    // request that ran out of time showed its stack trace, with the server's paths). Into a file instead.
    if ((string)ini_get('error_log') === '' && (is_dir(WL_ROOT . '/data/logs') || @mkdir(WL_ROOT . '/data/logs', 0775, true))) ini_set('error_log', WL_ROOT . '/data/logs/php-errors.log');
    set_exception_handler(function (Throwable $e) {
        wl_log('uncaught: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
        if (!headers_sent()) { http_response_code(500); header('Content-Type: text/plain; charset=utf-8'); }
        echo "Something went wrong on the server. It has been logged.\n";
    });
}

/**
 * The visitor's address. Behind Cloudflare (the tunnel, or a proxy on this machine or network) that's the
 * CF-Connecting-IP header; from anywhere else the header could be made up, so the connection's own address counts.
 */
function client_ip(): string {
    $ra = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $cf = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
    $near = $ra === '' || filter_var($ra, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    return $near && filter_var($cf, FILTER_VALIDATE_IP) ? $cf : $ra;
}
/** A simple counter per minute (or other window) in kv: true while under $max. Old counters are cleared by the sync job. */
/**
 * At most $max of $what from $who in each $window seconds. Counted in small files in data/run/rl, not the database:
 * a count kept in kv was a write on every Intel, calendar and Top request, and while the history import held the
 * write lock each of those waited up to 10 seconds for it (the "slowest requests" table in Site admin).
 */
function rate_ok(string $what, string $who, int $max, int $window = 60): bool {
    $dir = WL_ROOT . '/data/run/rl';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $f = "$dir/" . preg_replace('/\W/', '', $what) . '-' . substr(hash('sha256', $who), 0, 24) . "-$window-" . intdiv(time(), $window);
    $h = @fopen($f, 'c+');
    if (!$h) return true;   // can't count: let it through rather than refuse everyone
    flock($h, LOCK_EX);
    $n = (int)stream_get_contents($h);
    $ok = $n < $max;
    if ($ok) { ftruncate($h, 0); rewind($h); fwrite($h, (string)($n + 1)); }
    flock($h, LOCK_UN); fclose($h);
    return $ok;
}
/** From the sync job: counts from earlier windows (and the kv rows older versions kept). */
function rate_prune(): void {
    foreach (glob(WL_ROOT . '/data/run/rl/*') ?: [] as $f) {
        $p = explode('-', basename($f)); $slot = (int)array_pop($p); $win = (int)array_pop($p);
        if ($win <= 0 || $slot < intdiv(time(), $win)) @unlink($f);
    }
    db_q("DELETE FROM kv WHERE k LIKE 'rl:%'");
}

function session_boot(): void {
    if (PHP_SAPI === 'cli' || session_status() === PHP_SESSION_ACTIVE) return;
    $https = str_starts_with((string)cfg('site_url'), 'https://');
    session_name('wl_sess');
    // keep sessions with the site's data, so logins survive restarts and containers
    $sp = WL_ROOT . '/data/sessions';
    if ((is_dir($sp) || @mkdir($sp, 0770, true)) && is_writable($sp)) session_save_path($sp);
    session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 30, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 30));
    session_start();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

function current_user(): ?array {
    static $u = false;
    if ($u !== false) return $u;
    $id = (int)($_SESSION['cid'] ?? 0);
    $u = $id ? db_one('SELECT * FROM users WHERE character_id = ?', [$id]) : null;
    if ($u) $u['is_admin'] = site_admin_ok($u) ? 1 : 0;   // decided here, once, for the whole site
    if ($u && !access_allowed($u)) $u = null;   // left the corps this site is for
    return $u;
}

/* ---------- who is the site admin ---------- */
/** The one character allowed into Site admin, from the config file (OWNER_ID). 0: the older rule, see below. */
function site_owner_id(): int { return max(0, (int)cfg('owner_id', 0)); }

/**
 * With OWNER_ID set, Site admin belongs to that one character and nobody else, however the database is changed:
 *  - this session must have logged in with that exact character (not an alt, not another pilot on the same account),
 *  - and the character must still be on the EVE account it was on when it first logged in here. CCP changes that
 *    account marker (the owner hash) when a character is sold or transferred, so a sold character loses access.
 * Without OWNER_ID, the first pilot to log in is admin and can make others admin (the behaviour before 1.15).
 */
function site_admin_ok(array $u): bool {
    $o = site_owner_id();
    if (!$o) return !empty($u['is_admin']);
    if ((int)$u['character_id'] !== $o || (int)($_SESSION['login_char'] ?? 0) !== $o) return false;
    $now = (string)db_val('SELECT owner_hash FROM users WHERE character_id = ?', [$o]);
    $pin = (string)kv_get('owner_hash', '');
    if ($pin === '' && $now !== '') { kv_set('owner_hash', $now); $pin = $now; }
    if ($pin === '' || !hash_equals($pin, $now)) { wl_log('site admin refused: the owner character is on a different EVE account than when it was pinned'); return false; }
    return true;
}
/** Site admin pages also need a login from the last 12 hours, so an old or stolen session can't be used for them. */
const ADMIN_FRESH = 12 * 3600;
function admin_fresh(): bool { return !site_owner_id() || (int)($_SESSION['login_at'] ?? 0) > time() - ADMIN_FRESH; }

/* ---------- small crypto helpers for stored refresh tokens ---------- */
function app_key(): string {
    $k = (string)cfg('app_key');
    if (strlen($k) < 32) throw new RuntimeException('Set app_key in src/config.php to at least 32 random characters.');
    return hash('sha256', $k, true);
}
function seal(string $plain): string {
    $iv = random_bytes(12);
    $ct = openssl_encrypt($plain, 'aes-256-gcm', app_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $ct);
}
function unseal(?string $box): ?string {
    if (!$box) return null;
    $raw = base64_decode($box, true);
    if ($raw === false || strlen($raw) < 29) return null;
    $out = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', app_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $out === false ? null : $out;
}
