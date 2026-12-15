<?php
/*
 * Setup check: says what is working and what is left to do, in plain words.
 *   Windows:  C:\php\php.exe cron\check.php
 *   Docker:   docker compose exec -u www-data web php cron/check.php
 *   Linux:    php cron/check.php
 * Add --offline to skip the checks that go out to the internet.
 * Exit code 0 when nothing needs fixing, 1 otherwise. Nothing is changed.
 */
if (PHP_SAPI !== 'cli') exit("Run from the command line.\n");
$offline = in_array('--offline', $argv, true);

$cfgFile = getenv('WRECKLOG_CONFIG') ?: __DIR__ . '/../config.php';
$docker = str_ends_with($cfgFile, 'config.docker.php');
$out = fn(string $s) => fwrite(STDOUT, $s . "\n");
$fails = 0; $warns = 0;
$line = function (string $mark, string $what, string $info = '', string $fix = '') use ($out, &$fails, &$warns) {
    if ($mark === 'FIX') $fails++;
    if ($mark === 'NOTE') $warns++;
    $tag = ['OK' => '[ok]  ', 'FIX' => '[FIX] ', 'NOTE' => '[note]', 'INFO' => '      '][$mark];
    $out("  $tag $what" . ($info !== '' ? ": $info" : ''));
    if ($fix !== '') foreach (explode("\n", wordwrap($fix, 92)) as $l) $out("          $l");
};
$head = fn(string $s) => $out("\n$s");

$out('Wrecklog setup check');
if (!is_file($cfgFile)) {
    $head('Settings');
    $line('FIX', 'No settings file', $cfgFile,
        'Copy src/config.sample.php to src/config.php and fill it in. On Windows, windows\\setup.ps1 creates it for you.');
    exit(1);
}
require __DIR__ . '/../bootstrap.php';
$out('Version ' . WL_VERSION . ', PHP ' . PHP_VERSION . ' on ' . PHP_OS_FAMILY . ($docker ? ' (Docker)' : ''));

/* where a setting is changed, in the words of this install */
$set = fn(string $key, string $env) => $docker ? "$env in .env, then: docker compose up -d" : "'$key' in src/config.php";

/* ---------- settings ---------- */
$head('Settings (' . ($docker ? '.env' : (realpath($cfgFile) === realpath(__DIR__ . '/../config.php') ? 'src/config.php' : $cfgFile)) . ')');
$url = (string)cfg('site_url', '');
if ($url === '' || preg_match('~//(localhost|127\.|example\.)~', $url)) $line('FIX', 'Site address', $url ?: 'empty', 'Set ' . $set('site_url', 'SITE_URL') . ' to the public address, e.g. https://kb.gurista.co.uk');
elseif (!str_starts_with($url, 'https://')) $line('NOTE', 'Site address', $url, 'Use the https:// address. Phones only allow notifications and installing the app over https, and logins are safer.');
else $line('OK', 'Site address', $url);
if (cfg('eve_client_id') && cfg('eve_client_secret')) $line('OK', 'EVE application', 'client ID ' . substr((string)cfg('eve_client_id'), 0, 6) . '…');
else $line('FIX', 'EVE application', 'client ID or secret is empty', 'Create it at https://developers.eveonline.com/applications (see "EVE application" below), then set ' . $set('eve_client_id', 'EVE_CLIENT_ID') . ' and the secret next to it.');
if (strlen((string)cfg('app_key')) >= 32) $line('OK', 'App key', 'set');
else $line('FIX', 'App key', 'missing or too short', 'Generate one with: php -r "echo bin2hex(random_bytes(32));"  and put it in ' . $set('app_key', 'APP_KEY') . '. Keep it private.');
$contact = trim((string)cfg('contact', ''));
if ($contact === '' || str_contains($contact, 'example.')) $line('FIX', 'Contact', $contact ?: 'empty', 'CCP and zKillboard ask for a way to reach you: an email address or your character name, in ' . $set('contact', 'CONTACT') . '.');
else $line('OK', 'Contact', $contact);
if (site_owner_id() > 0) $line('OK', 'Site admin locked to character', (string)site_owner_id());
else $line('NOTE', 'Site admin is not locked to one character', '', 'Set ' . $set('owner_id', 'OWNER_ID') . ' to your character ID (Rick Dastardly is 825291091).');
if (trim((string)cfg('update_repo', '')) !== '') $line('OK', 'Updates from GitHub', (string)cfg('update_repo'));
else $line('INFO', 'Updates from GitHub', 'off (set ' . $set('update_repo', 'UPDATE_REPO') . ' to owner/name to update from Site admin)');

/* ---------- PHP and storage ---------- */
$head('PHP and storage');
$line(version_compare(PHP_VERSION, '8.1.0', '>=') ? 'OK' : 'FIX', 'PHP version', PHP_VERSION, version_compare(PHP_VERSION, '8.1.0', '>=') ? '' : 'Wrecklog needs PHP 8.1 or newer (8.3 recommended).');
foreach (['curl', 'openssl', 'mbstring'] as $e) $line(extension_loaded($e) ? 'OK' : 'FIX', "$e extension", '', extension_loaded($e) ? '' : "Turn on extension=$e in php.ini" . (PHP_OS_FAMILY === 'Windows' ? ' (windows\\setup.ps1 does this)' : '') . '.');
$drv = db()->getAttribute(PDO::ATTR_DRIVER_NAME);
$line('OK', 'Database', $drv . ', schema ' . (string)db_val("SELECT v FROM kv WHERE k = 'schema'"));
if (hist_state()['enabled']) {
    $x = hist_can_pipe() ? (extension_loaded('bz2') ? 'read straight from the archive (PHP bz2)' : 'read straight from the archive (bzip2)') : hist_extractor();
    $line($x ? 'OK' : 'FIX', 'Reading the history archives', $x ?: 'neither PHP bz2 nor tar works', $x ? '' : 'Turn on extension=bz2 in php.ini, or install tar.');
}
$line(extension_loaded('Zend OPcache') && ini_get('opcache.enable') ? 'OK' : 'NOTE', 'OPcache', extension_loaded('Zend OPcache') ? (ini_get('opcache.enable') ? 'on' : 'off') : 'not loaded',
    extension_loaded('Zend OPcache') && ini_get('opcache.enable') ? '' : 'Pages are faster with zend_extension=opcache and opcache.enable=1 in php.ini (this is the command-line PHP; the web PHP may differ).');
$dataDir = realpath(WL_ROOT . '/data') ?: WL_ROOT . '/data';
$line(is_writable($dataDir) ? 'OK' : 'FIX', 'data folder writable', $dataDir, is_writable($dataDir) ? '' : 'PHP must be able to write here' . (PHP_OS_FAMILY === 'Windows' ? ': give IIS_IUSRS Modify on it (windows\\setup.ps1 does this).' : '.'));
$free = @disk_free_space($dataDir);
if ($free !== false) {
    $gb = $free / 1073741824;
    $from = (string)(hist_state()['from'] ?? '2007-12-05');
    $years = max(0, (time() - strtotime($from)) / 31557600);
    $need = hist_state()['enabled'] ? $years * 6 : 5;
    $line($gb > $need * 1.2 ? 'OK' : 'NOTE', 'Free disk space', sprintf('%.0f GB', $gb), $gb > $need * 1.2 ? '' : sprintf('Importing history back to %s takes roughly %.0f GB. Free some space, or set a later history start date.', $from, $need));
}
$n = (int)db_val('SELECT COUNT(*) FROM killmails');
$line('INFO', 'Killmails stored', number_format($n));
if (backup_on()) {
    $bl = array_values(array_filter(backup_list(), fn($b) => $b['complete'])); $bf = kv_get('backup_last');
    if ($bf && !$bf['ok']) $line('FIX', 'Backups', $bf['error'] ?? 'the last one failed', 'See Site admin › Backups.');
    elseif (!$bl) $line('NOTE', 'Backups', 'none yet', 'The sync job makes the first one within a day (or press Back up now in Site admin › Backups).');
    else $line($bl[0]['at'] > time() - 36 * 3600 ? 'OK' : 'NOTE', 'Backups', count($bl) . ' kept in ' . backup_dir() . ', newest ' . gmdate('Y-m-d H:i', $bl[0]['at']) . ' EVE',
        $bl[0]['at'] > time() - 36 * 3600 ? '' : 'The newest backup is over a day and a half old: is the sync job running?');
    if (preg_match('~[\\\\/]data[\\\\/]backups$~', backup_dir())) $line('NOTE', 'Backups are on the same drive as the site', '', 'To survive a failed drive, set ' . $set('backup_dir', 'BACKUP_DIR') . ' to a folder on another drive.');
} else $line('NOTE', 'Backups', 'off', 'Set ' . $set('backups', 'BACKUPS') . ' to true for a nightly backup.');

/* ---------- background jobs ---------- */
$head('Background jobs');
$ago = fn(int $t) => $t ? (time() - $t < 120 ? (time() - $t) . ' seconds ago' : round((time() - $t) / 60) . ' minutes ago') : 'never';
$howJobs = fn(string $script) => $docker ? 'Check the jobs container: docker compose logs jobs' : (PHP_OS_FAMILY === 'Windows' ? "Open Task Scheduler and check the three \"Wrecklog\" tasks (windows\\setup.ps1 creates them), or run it by hand to see any error: cd to the wrecklog folder, then C:\\php\\php.exe cron\\$script" : 'Add the cron lines from README.md, section 3.');
$jobs = [['Live feed (feed.php)', 'feed.php', 'cron_feed_at', 300], ['Sync (sync.php)', 'sync.php', 'cron_sync_at', 1800]];
if (hist_state()['enabled']) $jobs[] = ['History import (history.php)', 'history.php', 'cron_history_at', 300];
foreach ($jobs as [$name, $script, $k, $max]) {
    $t = (int)kv_get($k, 0);
    $line($t > time() - $max ? 'OK' : 'FIX', $name, 'last ran ' . $ago($t), $t > time() - $max ? '' : $howJobs($script));
}

/* ---------- the internet ---------- */
if (!$offline) {
    $head('Reaching the services Wrecklog uses');
    $probe = function (string $name, string $u, array $h = []) use ($line) {
        $t = microtime(true); $r = http_req('GET', $u, $h, null, 15); $ms = round((microtime(true) - $t) * 1000);
        $ok = $r['status'] >= 200 && $r['status'] < 400;
        $line($ok ? 'OK' : 'FIX', $name, $r['status'] ? "HTTP {$r['status']}, {$ms} ms" : 'no answer: ' . substr((string)$r['body'], 0, 80),
            $ok ? '' : 'The server cannot reach this. Check its internet connection, firewall and (on Windows) that php.ini has curl.cainfo pointing at cacert.pem.');
        return $r;
    };
    $s = $probe('EVE ESI', 'https://esi.evetech.net/status/?datasource=tranquility');
    if ($s['status'] === 200 && ($j = json_decode($s['body'], true))) $line('INFO', 'Tranquility', number_format((int)($j['players'] ?? 0)) . ' players online');
    $probe('EVE login (SSO)', 'https://login.eveonline.com/oauth/jwks');
    $probe('zKillboard', ZKB . '/api/stats/characterID/' . (site_owner_id() ?: 825291091) . '/', ['Accept: application/json']);
    if (hist_state()['enabled']) $probe('EVE Ref history archives', EVEREF . '/totals.json');
    $probe('3D ship models (GitHub)', rtrim((string)cfg('model_source'), '/') . '/models/587_lite.glb');   // a Rifter: small
    if (trim((string)cfg('update_repo', '')) !== '') {
        try { upd_gh('/repos/' . upd_repo()); $line('OK', 'Update repository', (string)upd_repo()); }
        catch (Throwable $e) { $line('FIX', 'Update repository', $e->getMessage(), 'Check the name (owner/name). A private repo also needs ' . $set('update_token', 'UPDATE_TOKEN') . '.'); }
    }
    if (cf_token() !== '') {
        try {
            // a token made under My Profile is checked at /user; one made under the account (Account API tokens)
            // can't use that, so seeing the zones is the test for it
            try { $v = cf_api('GET', '/user/tokens/verify'); }
            catch (Throwable $e) { $zs = cf_api('GET', '/zones?per_page=5'); if (!$zs) throw new RuntimeException('Cloudflare: the token works but can\'t see any zone'); $v = ['status' => 'valid (account token)']; }
            $cs = kv_get('cfsetup');
            $line('OK', 'Cloudflare token', ($v['status'] ?? 'valid') . ($cs && $cs['ok'] ? '; hosted boards are set up, so you can now delete the token' : '; the sync job sets up hosted boards within 15 minutes'));
        } catch (Throwable $e) { $line('FIX', 'Cloudflare token', $e->getMessage(), 'It needs Zone:Zone Read, Zone:DNS Edit and Account:Cloudflare Tunnel Edit.'); }
    }

    /* the real test: the public address answers with this site, through DNS and the tunnel */
    if ($url !== '' && !preg_match('~//(localhost|127\.)~', $url)) {
        $r = http_req('GET', $url . '/api.php?a=me', ['Accept: application/json'], null, 20);
        $j = json_decode((string)$r['body'], true);
        if ($r['status'] === 200 && is_array($j)) $line('OK', 'The site answers at its public address', $url);
        else {
            $why = !$r['status'] ? 'no answer (' . substr((string)$r['body'], 0, 60) . ')' : "HTTP {$r['status']}";
            $hint = !$r['status'] ? 'The name may not exist yet: check the public hostname in the Cloudflare tunnel and that cloudflared is running.'
                : ($r['status'] === 502 || $r['status'] === 530 || $r['status'] === 1033 ? 'Cloudflare reached the tunnel but not the site. The tunnel route must point at ' . ($docker ? 'http://web:80' : (PHP_OS_FAMILY === 'Windows' ? 'http://127.0.0.1:8080 (not localhost, which Windows may send to IPv6, where IIS is not listening)' : 'the address the web server listens on')) . ', and the site must be running.'
                : 'Something answered, but not Wrecklog. Check the tunnel route and that the site folder is wrecklog\\public.');
            $line('FIX', 'The site answers at its public address', $why, $hint);
        }
    }
}

/* ---------- what to register with CCP ---------- */
$head('EVE application (https://developers.eveonline.com/applications)');
$line('INFO', 'Callback URL', ($url ?: 'https://YOUR-ADDRESS') . '/callback.php');
$line('INFO', 'Scopes', implode(', ', array_values(array_unique(array_merge(SCOPES_PILOT, SCOPES_DIRECTOR, [SCOPE_FITS, SCOPE_WALLET])))));

$out('');
$out($fails ? "$fails thing" . ($fails === 1 ? '' : 's') . ' to fix' . ($warns ? ", $warns note" . ($warns === 1 ? '' : 's') : '') . '.' : ($warns ? "All working, with $warns note" . ($warns === 1 ? '' : 's') . '.' : 'All working.'));
exit($fails ? 1 : 0);
