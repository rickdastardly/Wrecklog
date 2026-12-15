<?php
/*
 * Server statistics for Site admin.
 *  - Every page and API request adds one line to data/stats/req-<UTC hour>.tsv: when, what, how long, the status, and
 *    whether a save was skipped because the database was busy. Appending to a small file never waits on the database.
 *  - The feed job takes a sample of the machine every 5 minutes (CPU, memory, disk, database size, killmails stored)
 *    and keeps the last 24 hours in kv.
 */
const SRV_KEEP = 288;          // samples: 24 hours at one per 5 minutes
const SRV_EVERY = 290;         // seconds between samples (a little under 5 minutes, so a run every minute catches it)

function srv_dir(): string { return WL_ROOT . '/data/stats'; }

/** One line per request, written as the request ends. $what: 'page' or 'api:<action>'. */
function req_log(string $what): void {
    $ms = (microtime(true) - (float)($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) * 1000;
    $what = substr(preg_replace('/[^\w:]/', '', $what), 0, 28);
    $dir = srv_dir();
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    if ($ms > 1200) { $sf = "$dir/slow"; if (@filemtime($sf) < time()) @file_put_contents($sf, "$what " . (int)round($ms)); }   // background jobs ease off (db_yield)
    @file_put_contents("$dir/req-" . gmdate('YmdH') . '.tsv',
        time() . "\t$what\t" . (int)round($ms) . "\t" . (int)(http_response_code() ?: 200) . "\t" . (int)($GLOBALS['WL_SOFT_SKIPS'] ?? 0) . "\n", FILE_APPEND | LOCK_EX);
}

/** The machine right now. Windows asks PowerShell (from the feed job, which runs as SYSTEM); Linux and Docker read /proc. */
function srv_machine(): array {
    $m = [];
    if (PHP_OS_FAMILY === 'Windows') {
        $ps = '$c=(Get-CimInstance Win32_Processor | Measure-Object -Property LoadPercentage -Average).Average;'
            . '$o=Get-CimInstance Win32_OperatingSystem;'
            . 'Write-Output ("{0} {1} {2} {3} {4}" -f [int]$c,$o.TotalVisibleMemorySize,$o.FreePhysicalMemory,[int]((Get-Date)-$o.LastBootUpTime).TotalSeconds,$env:NUMBER_OF_PROCESSORS)';
        $out = function_exists('shell_exec') ? @shell_exec('powershell -NoProfile -NonInteractive -EncodedCommand ' . base64_encode(mb_convert_encoding($ps, 'UTF-16LE', 'UTF-8')) . ' 2>NUL') : null;
        if (preg_match('/(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)/', (string)$out, $x))
            $m = ['cpu' => (int)$x[1], 'memT' => (int)$x[2] * 1024, 'memU' => ((int)$x[2] - (int)$x[3]) * 1024, 'up' => (int)$x[4], 'cores' => (int)$x[5]];
    } elseif (is_readable('/proc/stat')) {
        $ticks = function () { $l = explode(' ', preg_replace('/\s+/', ' ', trim((string)strtok((string)@file_get_contents('/proc/stat'), "\n")))); array_shift($l); $l = array_map('intval', $l); return [array_sum($l), ($l[3] ?? 0) + ($l[4] ?? 0)]; };
        [$t0, $i0] = $ticks(); usleep(500000); [$t1, $i1] = $ticks();
        $m['cpu'] = $t1 > $t0 ? (int)round(100 * (1 - ($i1 - $i0) / ($t1 - $t0))) : null;
        $mi = (string)@file_get_contents('/proc/meminfo');
        if (preg_match('/MemTotal:\s+(\d+)/', $mi, $a) && preg_match('/MemAvailable:\s+(\d+)/', $mi, $b)) { $m['memT'] = (int)$a[1] * 1024; $m['memU'] = ((int)$a[1] - (int)$b[1]) * 1024; }
        $m['up'] = (int)(float)@file_get_contents('/proc/uptime');
        $m['cores'] = substr_count((string)@file_get_contents('/proc/cpuinfo'), "\nprocessor") + 1;
        if (function_exists('sys_getloadavg')) $m['load'] = round(sys_getloadavg()[0], 2);
    }
    $d = realpath(WL_ROOT . '/data') ?: WL_ROOT . '/data';
    $m['diskF'] = (int)@disk_free_space($d); $m['diskT'] = (int)@disk_total_space($d);
    return $m;
}

/** Database size in bytes, and the size of SQLite's write-ahead log (it should stay small; a big one slows reads). */
function srv_db_size(): array {
    if (db_is_sqlite()) {
        $f = preg_replace('/^sqlite:/', '', (string)cfg('db_dsn'));
        return ['db' => (int)@filesize($f), 'wal' => (int)@filesize("$f-wal")];
    }
    try { return ['db' => (int)db_val('SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = DATABASE()'), 'wal' => 0]; }
    catch (Throwable $e) { return ['db' => 0, 'wal' => 0]; }
}

/** From the feed job: a sample every 5 minutes. */
function srv_sample(): void {
    $all = kv_get('srv_samples', []);
    if ($all && (int)end($all)['t'] > time() - SRV_EVERY) return;
    $c = admin_counts(true);
    $s = ['t' => time()] + srv_machine() + srv_db_size() + ['kills' => $c['killmails']];
    $all[] = $s;
    kv_set('srv_samples', array_slice($all, -SRV_KEEP));
}

/**
 * How many killmails, private mails, queued mails, users and boards there are. Counting millions of rows takes a
 * while, so the feed job counts every 5 minutes and Site admin shows the last count.
 */
/**
 * The sync job's count of every stored killmail (every 6 hours: it reads a whole index), taken in one moment together
 * with the newest id then, so the count can be brought up to date at any time by adding the mails since (km_count_now).
 */
function km_count(): array {
    $p = db(); $sq = db_is_sqlite();
    if ($sq) $p->exec('BEGIN');   // one snapshot for all three (a read: it never holds anyone up)
    try {
        $r = ['maxid' => (int)db_val('SELECT MAX(id) FROM killmails'), 'n' => (int)db_val('SELECT COUNT(*) FROM killmails'),
            'private' => (int)db_val('SELECT COUNT(*) FROM killmails WHERE public = 0'), 'at' => time()];
    } finally { if ($sq) $p->exec('COMMIT'); }
    return $r;
}
/** Killmails stored now: the last count plus the mails stored since (by id: a quick look at the newest end of the table). */
function km_count_now(): int {
    $kt = kv_get('km_total') ?: [];
    $n = (int)($kt['n'] ?? 0);
    if ($n && !empty($kt['maxid'])) $n += (int)db_val('SELECT COUNT(*) FROM killmails WHERE id > ?', [(int)$kt['maxid']]);
    return max($n, (int)(hist_state()['kills'] ?? 0));
}
function admin_counts(bool $fresh = false): array {
    $c = kv_get('admin_counts');
    if (!$fresh && $c && $c['at'] > time() - 900) return $c['d'];
    // killmails aren't counted here: with the full history that's 96 million rows, 10+ s each time, and it held up
    // Site admin and the feed. The sync job counts them in the background every 6 hours (km_total).
    $kt = kv_get('km_total') ?: [];
    $hk = (int)(hist_state()['kills'] ?? 0);
    // not counted by the sync job yet: a small board (no history import of millions) is quick to count here
    if (!$kt && $hk < 1000000) $kt = ['n' => (int)db_val('SELECT COUNT(*) FROM killmails'), 'private' => (int)db_val('SELECT COUNT(*) FROM killmails WHERE public = 0')];
    $d = ['killmails' => !empty($kt['maxid']) ? km_count_now() : max((int)($kt['n'] ?? 0), $hk), 'private' => (int)($kt['private'] ?? 0),
        'queue' => (int)db_val('SELECT COUNT(*) FROM queue'), 'users' => (int)db_val('SELECT COUNT(*) FROM users'), 'boards' => (int)db_val('SELECT COUNT(*) FROM boards')];
    db_soft(fn() => kv_set('admin_counts', ['at' => time(), 'd' => $d]));
    return $d;
}

/** From the sync job: request logs older than two days go. A WAL that keeps growing is folded back into the database. */
function srv_prune(): void {
    foreach (glob(srv_dir() . '/req-*.tsv') ?: [] as $f) if (filemtime($f) < time() - 2 * 86400) @unlink($f);
    foreach (glob(WL_ROOT . '/data/logs/slow-*.log') ?: [] as $f) if (filemtime($f) < time() - 14 * 86400) @unlink($f);
    // the log keeps its last megabyte once it passes five
    $lf = WL_ROOT . '/data/wrecklog.log';
    if (is_file($lf) && filesize($lf) > 5242880 && ($h = @fopen($lf, 'rb'))) {
        fseek($h, -1048576, SEEK_END); $keep = (string)fread($h, 1048576); fclose($h);
        @file_put_contents($lf, substr($keep, (int)strpos($keep, "\n") + 1));
    }
    db_wal_tend(true);
}

/* ---------- live numbers while someone has the Server panel open ---------- */
const SRV_LIVE_EVERY = 10, SRV_LIVE_KEEP = 90;   // a sample every 10 seconds, the last 15 minutes

/**
 * From the feed job, every few seconds while it listens: if the Server panel is open somewhere (it says so through
 * data/stats/watch), take a fresh reading of the machine. Asking Windows means starting PowerShell, so nothing is
 * read while nobody is looking.
 */
function srv_live_tick(): void {
    static $last = 0;
    if (time() - $last < SRV_LIVE_EVERY) return;
    $w = srv_dir() . '/watch';
    clearstatcache(true, $w);
    if (@filemtime($w) < time() - 30) return;
    $last = time();
    $m = srv_machine();
    $live = kv_get('srv_live', []);
    $live[] = ['t' => time(), 'cpu' => $m['cpu'] ?? null, 'mem' => !empty($m['memT']) ? round($m['memU'] / $m['memT'] * 100, 1) : null, 'memU' => $m['memU'] ?? null, 'memT' => $m['memT'] ?? null,
        'diskF' => $m['diskF'] ?? null, 'load' => $m['load'] ?? null];
    kv_set('srv_live', array_slice(array_values(array_filter($live, fn($x) => $x['t'] > time() - SRV_LIVE_EVERY * SRV_LIVE_KEEP)), -SRV_LIVE_KEEP));
}

/** What the Server panel polls every few seconds: the machine readings, requests in 10-second steps, the jobs. Quick. */
function admin_live(): array {
    $dir = srv_dir();
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    @touch("$dir/watch");
    $now = time(); $from = $now - 300;
    $b = [];   // 10-second buckets over the last 5 minutes
    for ($t = intdiv($from, 10) * 10; $t <= $now; $t += 10) $b[$t] = ['t' => $t, 'n' => 0, 'ms' => 0, 'max' => 0];
    foreach ([gmdate('YmdH', $now - 3600), gmdate('YmdH', $now)] as $key) {
        $f = "$dir/req-$key.tsv";
        if (!is_file($f) || !($h = @fopen($f, 'rb'))) continue;
        $size = filesize($f); $take = min($size, 262144);
        fseek($h, $size - $take); $chunk = (string)fread($h, $take); fclose($h);
        foreach (explode("\n", $chunk) as $line) {
            $c = explode("\t", $line);
            if (count($c) < 5 || ($t = (int)$c[0]) < $from || $c[1] === 'api:admin_live') continue;
            $k = intdiv($t, 10) * 10;
            if (!isset($b[$k])) continue;
            $b[$k]['n']++; $b[$k]['ms'] += (int)$c[2]; $b[$k]['max'] = max($b[$k]['max'], (int)$c[2]);
        }
    }
    $hs = hist_state();
    return ['now' => $now, 'live' => kv_get('srv_live', []), 'reqs' => array_values(array_map(fn($x) => ['t' => $x['t'], 'n' => $x['n'], 'avg' => $x['n'] ? (int)round($x['ms'] / $x['n']) : null, 'max' => $x['max']], $b)),
        'jobs' => ['feed' => (int)kv_get('cron_feed_at', 0), 'sync' => (int)kv_get('cron_sync_at', 0), 'history' => (int)kv_get('cron_history_at', 0), 'wire' => ww_on() ? 'Wreckwire' : 'RedisQ', 'run' => job_running(), 'limit' => JOB_LIMIT],
        'history' => ['on' => !empty($hs['enabled']) && empty($hs['paused']), 'done' => ($hs['cursor'] ?? null) !== null && $hs['cursor'] < ($hs['from'] ?? ''), 'day' => $hs['day'] ?? null, 'kills' => (int)($hs['kills'] ?? 0), 'rate' => $hs['rate'] ?? null, 'fast' => !empty($hs['fast'])],
        'queue' => (int)db_val('SELECT COUNT(*) FROM queue'), 'db' => srv_db_size()];
}

/** Everything the Server panel in Site admin shows. */
function admin_server(): array {
    $p95 = function (array $v) { if (!$v) return null; sort($v); return $v[max(0, (int)ceil(0.95 * count($v)) - 1)]; };
    $hours = []; $act = []; $now = time(); $slow = [];
    for ($i = 23; $i >= 0; $i--) {
        $ht = $now - $i * 3600; $key = gmdate('YmdH', $ht);
        $h = ['t' => intdiv($ht, 3600) * 3600, 'n' => 0, 'ms' => [], 'err' => 0, 'busy' => 0, 'pages' => 0];
        $f = srv_dir() . "/req-$key.tsv";
        if (is_file($f) && ($fh = @fopen($f, 'r'))) {
            while (($line = fgets($fh)) !== false) {
                $c = explode("\t", rtrim($line, "\n"));
                if (count($c) < 5) continue;
                [$t, $what, $ms, $st, $sk] = [(int)$c[0], $c[1], (int)$c[2], (int)$c[3], (int)$c[4]];
                $h['n']++; if (count($h['ms']) < 50000) $h['ms'][] = $ms;
                if ($st >= 500) $h['err']++;
                if ($sk) $h['busy']++;
                if ($what === 'page') $h['pages']++;
                if ($t > $now - 3600) {
                    $a = &$act[$what]; $a ??= ['n' => 0, 'ms' => [], 'max' => 0]; $a['n']++; $a['ms'][] = $ms; $a['max'] = max($a['max'], $ms); unset($a);
                    if ($ms >= 1000) $slow[] = ['t' => $t, 'what' => $what, 'ms' => $ms, 'st' => $st];
                }
            }
            fclose($fh);
        }
        $h['avg'] = $h['ms'] ? (int)round(array_sum($h['ms']) / count($h['ms'])) : null;
        $h['p95'] = $p95($h['ms']); unset($h['ms']);
        $hours[] = $h;
    }
    $acts = [];
    foreach ($act as $w => $a) $acts[] = ['what' => $w, 'n' => $a['n'], 'avg' => (int)round(array_sum($a['ms']) / $a['n']), 'p95' => $p95($a['ms']), 'max' => $a['max']];
    usort($acts, fn($x, $y) => $y['p95'] <=> $x['p95']);
    usort($slow, fn($x, $y) => $y['t'] <=> $x['t']);
    $samples = kv_get('srv_samples', []);
    $op = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
    $hs = hist_state();
    return [
        'samples' => $samples, 'hours' => $hours, 'actions' => array_slice($acts, 0, 12), 'slow' => array_slice($slow, 0, 15),
        'now' => end($samples) ?: null, 'db' => srv_db_size() + ['driver' => db()->getAttribute(PDO::ATTR_DRIVER_NAME), 'queue' => (int)db_val('SELECT COUNT(*) FROM queue'),
            'pulls' => (int)db_val('SELECT COUNT(*) FROM pulls WHERE done = 0')],
        'php' => ['version' => PHP_VERSION, 'os' => PHP_OS_FAMILY . ' ' . php_uname('r'), 'sapi' => PHP_SAPI, 'memory' => ini_get('memory_limit'),
            'opcache' => $op ? ['on' => !empty($op['opcache_enabled']), 'hit' => round((float)($op['opcache_statistics']['opcache_hit_rate'] ?? 0), 1),
                'mem' => (int)($op['memory_usage']['used_memory'] ?? 0), 'scripts' => (int)($op['opcache_statistics']['num_cached_scripts'] ?? 0)] : null],
        'jobs' => ['feed' => (int)kv_get('cron_feed_at', 0), 'sync' => (int)kv_get('cron_sync_at', 0), 'history' => (int)kv_get('cron_history_at', 0), 'wire' => ww_on() ? 'Wreckwire' : 'RedisQ', 'run' => job_running(), 'limit' => JOB_LIMIT],
        'history' => ['on' => !empty($hs['enabled']) && empty($hs['paused']), 'done' => ($hs['cursor'] ?? null) !== null && $hs['cursor'] < ($hs['from'] ?? ''), 'day' => $hs['day'] ?? null, 'oldest' => $hs['oldest'] ?? null, 'kills' => (int)($hs['kills'] ?? 0)],
    ];
}

/* ---------- background jobs: which are running, and stopping one from Site admin ---------- */
/*
 * Each job writes data/run/<name>.json (its process id, the machine or container it runs on, and when it started) and
 * removes it when it ends, so Site admin can show what's running and for how long. "Stop" in Site admin leaves a
 * request (data/run/stop-<name>); the next job to start on the same machine carries it out, because the web server
 * isn't allowed to end processes that the Task Scheduler started. On Windows the whole process tree goes (taskkill /T),
 * which takes a job's helpers with it.
 *
 * With Docker the site and the jobs run in two containers, each with its own process numbers: a number written in one
 * means nothing (or another process) in the other. So a job is only ever checked or ended by number from where it
 * runs; from elsewhere, its lock (data/<name>.lock, held for as long as it runs) says whether it's still going.
 */
const JOB_LIMIT = ['feed' => 240, 'sync' => 1800, 'history' => 7200, 'front' => 600, 'warm' => 600, 'backup' => 6 * 3600];
/*
 * Ended automatically past these. PHP's own time limit (set_time_limit) counts only the processor time PHP itself uses
 * on Linux, so a job waiting on the disk or inside one long database query ran on for hours: a warm job for 2 hours
 * (it gives itself 4 minutes), a backup for 11. The feed and the history import aren't on the list: the feed may be
 * installing an update, and a downtime import runs for an hour at a time on purpose.
 */
const JOB_HARD = ['sync' => 3600, 'front' => 1200, 'warm' => 1200, 'backup' => 12 * 3600];
function job_dir(): string { $d = WL_ROOT . '/data/run'; if (!is_dir($d)) @mkdir($d, 0775, true); return $d; }
/** Which machine (or Docker container) this is: process numbers only mean something there. */
function job_host(): string { static $h = null; return $h ??= (string)(gethostname() ?: php_uname('n')); }
/** Was this run file written here (or by a version from before hosts were noted)? */
function job_here(array $j): bool { return !isset($j['host']) || $j['host'] === job_host(); }
function job_lock_file(string $name): string { return WL_ROOT . "/data/$name.lock"; }
/**
 * A job's one-at-a-time lock, or null when another copy of it holds it. Carries out stop requests first, so a job stuck
 * past its time is ended by the next copy that tries to start (that's how a stuck warm job started by a page goes).
 * Opened close-on-exec ('e'): without it, every process a job starts (the backup and the warm job from the sync, the
 * front page builder and the warm job from the feed) inherited the lock and kept it until it ended. A backup running
 * for hours kept the sync from starting all that time, and the feed skipped its runs while the front page was built.
 */
function job_lock(string $name) {
    try { if (job_stops()) usleep(300000); } catch (Throwable $e) {}   // (a process just ended lets go of its lock a moment later)
    $f = @fopen(job_lock_file($name), 'ce');
    if (!$f) return null;
    if (!flock($f, LOCK_EX | LOCK_NB)) { fclose($f); return null; }
    return $f;
}
/** Is the job's lock held right now (so it's running, wherever it runs)? null when that can't be told. */
function job_lock_held(string $name): ?bool {
    $p = job_lock_file($name);
    if (!is_file($p)) return false;
    $f = @fopen($p, 're');
    if (!$f) return null;
    $free = flock($f, LOCK_SH | LOCK_NB);
    if ($free) flock($f, LOCK_UN);
    fclose($f);
    return !$free;
}
function job_start(string $name): void {
    $f = job_dir() . "/$name.json"; $pid = getmypid();
    $tmp = "$f.$pid.tmp";   // written whole, then put in place: Site admin never reads half a file (it took an empty one as a job that had ended, and removed it)
    if (@file_put_contents($tmp, json_encode(['pid' => $pid, 'start' => time(), 'host' => job_host()])) !== false) @rename($tmp, $f) || @unlink($tmp);
    register_shutdown_function(function () use ($f, $pid, $name) {
        // a job that died of a PHP error said so only to its console, which nobody sees (the jobs' output goes nowhere)
        $e = error_get_last();
        if ($e && in_array($e['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true))
            wl_log("$name job stopped by an error: {$e['message']} @ " . basename($e['file']) . ":{$e['line']}");
        $j = json_decode((string)@file_get_contents($f), true); if ((int)($j['pid'] ?? 0) === $pid) @unlink($f);
    });
    // and one that ended on an exception (a busy database, say): in the log, where Site admin shows it
    set_exception_handler(function (Throwable $e) use ($name) {
        wl_log("$name job stopped: " . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    });
}
function job_alive(int $pid): bool {
    if ($pid <= 0) return false;
    if (PHP_OS_FAMILY === 'Windows') { $o = []; @exec('tasklist /FI "PID eq ' . $pid . '" /NH 2>NUL', $o); return (bool)preg_grep('/\b' . $pid . '\b/', $o); }
    return function_exists('posix_kill') ? @posix_kill($pid, 0) : is_dir("/proc/$pid");
}
function job_kill(int $pid): bool {
    if ($pid <= 0 || $pid === getmypid()) return false;
    if (PHP_OS_FAMILY === 'Windows') { $o = []; $rc = 1; @exec('taskkill /PID ' . $pid . ' /T /F 2>&1', $o, $rc); return $rc === 0; }
    if (function_exists('posix_kill')) return @posix_kill($pid, 9);
    $o = []; $rc = 1; @exec('kill -9 ' . $pid . ' 2>&1', $o, $rc); return $rc === 0;   // (exec's own answer is the last line printed: none when it worked)
}
/** Running jobs (stale files from a job that was ended from outside are cleared). */
function job_running(): array {
    $r = [];
    foreach (glob(job_dir() . '/*.json') ?: [] as $f) {
        $name = basename($f, '.json'); $j = json_decode((string)@file_get_contents($f), true);
        if (!$j) { if (@filemtime($f) < time() - 60) @unlink($f); continue; }
        if (!job_is_running($name, $j)) { @unlink($f); continue; }
        $r[$name] = ['pid' => (int)$j['pid'], 'start' => (int)$j['start'], 'stopping' => is_file(job_dir() . "/stop-$name")];
    }
    return $r;
}
/** Is the job in this run file still going? By its process where it runs, by its lock from anywhere else. */
function job_is_running(string $name, array $j): bool {
    $held = isset(JOB_LIMIT[$name]) ? job_lock_held($name) : null;
    if (!job_here($j)) return $held ?? true;   // another container: its process number means nothing here
    if (!job_alive((int)($j['pid'] ?? 0))) return false;
    return $held !== false;   // the number is in use, but the job's lock is free: the job ended and the number went to another process
}
function job_stop_request(string $name): void {
    if (!isset(JOB_LIMIT[$name])) throw new RuntimeException('Unknown job.');
    $j = json_decode((string)@file_get_contents(job_dir() . "/$name.json"), true);
    if (!$j) throw new RuntimeException('That job isn\'t running.');
    @file_put_contents(job_dir() . "/stop-$name", json_encode(['pid' => (int)$j['pid'], 'at' => time()]));
}
/** Should a copy of this job be started here to end the running one (asked to stop, or past its time)? */
function job_wants_stop(string $name): bool {
    $j = json_decode((string)@file_get_contents(job_dir() . "/$name.json"), true);
    if (!$j || !job_here($j)) return false;
    return is_file(job_dir() . "/stop-$name") || (isset(JOB_HARD[$name]) && time() - (int)$j['start'] > JOB_HARD[$name]);
}
/** Carry out stop requests, and end jobs past their time (any job, as it starts). Only jobs on this machine. How many ended. */
function job_stops(): int {
    $n = 0;
    foreach (glob(job_dir() . '/stop-*') ?: [] as $sf) {
        $name = substr(basename($sf), 5); $req = json_decode((string)@file_get_contents($sf), true);
        $j = json_decode((string)@file_get_contents(job_dir() . "/$name.json"), true);
        if (!$j || (int)$j['pid'] !== (int)($req['pid'] ?? 0)) { @unlink($sf); continue; }   // it ended by itself meanwhile
        if (!job_here($j)) continue;   // a job in the other container: a job there carries this out
        @unlink($sf);
        if (!job_is_running($name, $j)) { @unlink(job_dir() . "/$name.json"); continue; }
        $ok = job_kill((int)$j['pid']);
        if ($ok) { @unlink(job_dir() . "/$name.json"); $n++; }
        srv_note(sprintf('%s job (process %d, running %d min) %s from Site admin', ucfirst($name), $j['pid'], (time() - (int)$j['start']) / 60, $ok ? 'stopped' : 'could not be stopped'));
    }
    foreach (JOB_HARD as $name => $limit) {
        $f = job_dir() . "/$name.json";
        $j = json_decode((string)@file_get_contents($f), true);
        if (!$j || !job_here($j) || time() - (int)$j['start'] <= $limit || (int)$j['pid'] === getmypid()) continue;
        if (!job_is_running($name, $j)) { @unlink($f); continue; }
        if ((int)($j['killfail'] ?? 0) > time() - 3600) continue;   // tried and failed: say so once an hour, not every minute
        $ok = job_kill((int)$j['pid']);
        if ($ok) { @unlink($f); $n++; } else @file_put_contents($f, json_encode($j + ['killfail' => time()]));
        srv_note(sprintf('%s job (process %d) ran for %d min, past its %d min limit: %s', ucfirst($name), $j['pid'], (time() - (int)$j['start']) / 60, $limit / 60, $ok ? 'stopped' : 'could not be stopped'));
        if ($ok) wl_log(sprintf('%s job stopped after %d min (limit %d min)', $name, (time() - (int)$j['start']) / 60, $limit / 60));
    }
    return $n;
}
