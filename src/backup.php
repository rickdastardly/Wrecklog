<?php
/* Nightly backups. Each one is a folder named for its date holding:
     database.sqlite   a consistent copy of the database, taken while the site keeps running (SQLite's VACUUM INTO)
     config.php, .env  the settings (they hold your secrets: keep backups somewhere private)
     logos/, backgrounds/  boards' uploaded logos and backgrounds, and the ship cut-outs
   They go to backup_dir (default data/backups), one a night around backup_hour (EVE time), keeping the newest
   backup_keep (default 7). MySQL databases are left to mysqldump; the files are still copied.
   To restore: stop the site and the jobs, put database.sqlite back as data/wrecklog.sqlite (delete any
   wrecklog.sqlite-wal and -shm next to it), copy config.php and the folders back, and start everything again. */

function backup_dir(): string {
    $d = trim((string)cfg('backup_dir', ''));
    return rtrim($d !== '' ? $d : (realpath(WL_ROOT . '/data') ?: WL_ROOT . '/data') . DIRECTORY_SEPARATOR . 'backups', '/\\');
}
/** How many to keep: backup_keep if set; otherwise 7, or 3 once the database passes 10 GB (a full history is tens of GB a copy). */
function backup_keep(): int {
    if (cfg('backup_keep') !== null) return max(1, min(60, (int)cfg('backup_keep')));
    $f = db_is_sqlite() ? substr((string)cfg('db_dsn'), 7) : '';
    return $f && is_file($f) && filesize($f) > 10 * 1073741824 ? 3 : 7;
}
function backup_on(): bool { return (bool)cfg('backups', true); }

/** The backups there are, newest first: name, when, size in bytes. */
function backup_list(): array {
    $out = [];
    foreach (glob(backup_dir() . '/wrecklog-*', GLOB_ONLYDIR) ?: [] as $d) {
        if (!preg_match('/wrecklog-(\d{4}-\d{2}-\d{2})-(\d{4})$/', $d, $m)) continue;
        $size = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS)) as $f) $size += $f->getSize();
        $out[] = ['name' => basename($d), 'at' => (int)strtotime($m[1] . ' ' . substr($m[2], 0, 2) . ':' . substr($m[2], 2) . ' UTC'), 'size' => $size,
            'db' => is_file("$d/database.sqlite"), 'complete' => is_file("$d/done.txt")];
    }
    usort($out, fn($a, $b) => $b['at'] <=> $a['at']);
    return $out;
}

/** Make a backup now. Returns what happened; also kept in kv 'backup_last'. */
function backup_run(): array {
    $t0 = microtime(true);
    $dir = backup_dir();
    $r = ['ok' => false, 'at' => time(), 'dir' => $dir];
    try {
        $real = realpath(WL_ROOT . '/public');
        if (!is_dir($dir) && !@mkdir($dir, 0770, true)) throw new RuntimeException("Can't create the backup folder $dir.");
        backup_clear_unfinished();   // left by a run that was stopped: they only take up space
        // never anywhere the web server hands out files
        if ($real && str_starts_with(strtolower(str_replace('\\', '/', realpath($dir) ?: $dir)), strtolower(str_replace('\\', '/', $real)))) throw new RuntimeException('The backup folder is inside public/, where anyone could download it. Pick another folder.');
        $sqlite = db_is_sqlite();
        $dbFile = $sqlite ? substr((string)cfg('db_dsn'), 7) : null;
        // room for the copy, and a tenth of the drive left over afterwards, so backups never fill the disk the site runs on
        $need = ($dbFile && is_file($dbFile) ? filesize($dbFile) : 0) * 1.1 + max(50 * 1048576, (float)(@disk_total_space($dir) ?: 0) * 0.1);
        $free = @disk_free_space($dir);
        if ($free !== false && $free < $need) throw new RuntimeException(sprintf('Not enough free space in %s: a backup needs about %.1f GB (with a tenth of the drive kept free), there is %.1f GB. Keep fewer (backup_keep) or use another drive (backup_dir).', $dir, $need / 1073741824, $free / 1073741824));
        $name = 'wrecklog-' . gmdate('Y-m-d-Hi');
        $to = "$dir/$name";
        if (is_dir($to)) hist_rmdir($to);
        if (!@mkdir($to, 0770, true)) throw new RuntimeException("Can't write to $dir.");
        if ($sqlite) {
            // a copy that's consistent at one moment, made while pages and jobs carry on (it reads; it never locks writers out)
            $r['how'] = backup_sqlite($dbFile, "$to/database.sqlite");
            $chk = new PDO('sqlite:' . "$to/database.sqlite");
            if ((string)$chk->query('PRAGMA quick_check')->fetchColumn() !== 'ok') throw new RuntimeException('The copy of the database failed its check.');
            // (it counted the killmails in the copy too: on a full history that read all 96 million rows again, an
            // hour or more on spinning disks, for a number nothing showed)
            $chk = null;
        } else $r['note'] = 'MySQL: back the database up with mysqldump. Settings and uploads were copied.';
        foreach ([(getenv('WRECKLOG_CONFIG') ?: WL_ROOT . '/src/config.php') => 'config.php', WL_ROOT . '/.env' => '.env', WL_ROOT . '/data/installed.json' => 'installed.json'] as $from => $as)
            if (is_file($from)) copy($from, "$to/$as");
        foreach (['logos', 'backgrounds'] as $sub) backup_copy_dir(WL_ROOT . "/data/$sub", "$to/$sub");
        file_put_contents("$to/done.txt", 'Wrecklog ' . WL_VERSION . ' backup, finished ' . gmdate('Y-m-d H:i') . " EVE time\n");
        // keep the newest few
        $all = backup_list(); $gone = 0;
        foreach (array_slice($all, backup_keep()) as $old) { hist_rmdir($dir . '/' . $old['name']); $gone++; }
        $r = ['ok' => true, 'at' => time(), 'dir' => $dir, 'name' => $name, 'secs' => round(microtime(true) - $t0, 1), 'size' => backup_list()[0]['size'] ?? 0, 'removed' => $gone] + $r;
        wl_log(sprintf('backup: %s, %.1f MB in %.0f s%s', $name, $r['size'] / 1048576, $r['secs'], $gone ? ", $gone old one" . ($gone === 1 ? '' : 's') . ' removed' : ''));
    } catch (Throwable $e) {
        if (!empty($to) && is_dir($to) && !is_file("$to/done.txt")) hist_rmdir($to);
        $r['error'] = $e->getMessage();
        wl_log('backup failed: ' . $e->getMessage());
    }
    kv_set('backup_last', $r);
    return $r;
}
/**
 * Copy the SQLite database. SQLite's own backup (PHP's SQLite3 extension) copies it page by page, as it lies on the
 * disk; VACUUM INTO, the fallback, builds a new database row by row and every index again, which on a full history
 * (tens of gigabytes on spinning disks) took over 11 hours. Either way it's one read from start to finish, and while it
 * reads the write-ahead log can't start over, so the shorter the better.
 */
function backup_sqlite(string $from, string $to): string {
    if (class_exists('SQLite3') && method_exists('SQLite3', 'backup')) {
        $src = new SQLite3($from, SQLITE3_OPEN_READWRITE);
        $src->enableExceptions(true);
        $src->busyTimeout(60000);
        $dst = new SQLite3($to);
        $dst->enableExceptions(true);
        try {
            if (!$src->backup($dst)) throw new RuntimeException('SQLite could not copy the database: ' . $src->lastErrorMsg());
            $dst->exec('PRAGMA journal_mode = DELETE');   // one file on its own, without a -wal beside it
        } finally { $dst->close(); $src->close(); }
        return 'backup';
    }
    $pdo = new PDO('sqlite:' . $from);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA busy_timeout = 60000');
    $pdo->prepare('VACUUM INTO ?')->execute([$to]);
    $pdo = null;
    return 'vacuum';
}
function backup_copy_dir(string $from, string $to): void {
    if (!is_dir($from)) return;
    @mkdir($to, 0770, true);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
        $rel = substr($f->getPathname(), strlen($from) + 1);
        if ($f->isDir()) @mkdir("$to/$rel", 0770, true); else copy($f->getPathname(), "$to/$rel");
    }
}

/** From the sync job: one backup a night, at backup_hour EVE time (default 04), or straight away when asked for in Site admin. */
function backup_auto(): void {
    if (!backup_on()) return;
    $asked = (int)kv_get('backup_req', 0);
    $last = kv_get('backup_last');
    $lastOk = 0;
    foreach (backup_list() as $b) if ($b['complete']) { $lastOk = $b['at']; break; }
    $hour = max(0, min(23, (int)cfg('backup_hour', 4)));
    $due = $asked || ((int)gmdate('G') === $hour && $lastOk < time() - 20 * 3600)
        || $lastOk < time() - 36 * 3600 && (!$last || $last['at'] < time() - 6 * 3600);   // missed its hour: catch up, but don't retry a failure more than every 6 hours
    if (!$due || backup_busy()) return;
    kv_set('backup_req', 0);
    // tried now, whatever happens to it: a run that's stopped part way (it can take hours on a full history) isn't
    // started again on the next sync, only after the 6 hours above
    kv_set('backup_last', ['ok' => false, 'at' => time(), 'dir' => backup_dir(), 'running' => true] + array_intersect_key((array)$last, ['name' => 1]));
    // in its own process (src/jobs/backup.php): copying tens of gigabytes takes hours, and the sync job carries on meanwhile
    if (PHP_SAPI === 'cli' && function_exists('proc_open') && !defined('WL_BACKUP_INLINE')) {
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        if (!is_dir(WL_ROOT . '/data/logs')) @mkdir(WL_ROOT . '/data/logs', 0775, true);   // (without it the process can't start, and the backup ran here instead)
        $p = @proc_open([PHP_BINARY, WL_ROOT . '/src/jobs/backup.php'], [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', WL_ROOT . '/data/logs/front-errors.log', 'a']], $pipes, WL_ROOT);
        if (is_resource($p)) { unset($p); return; }
    }
    backup_run();
}
/** Is a backup being made right now (src/jobs/backup.php holds data/backup.lock)? */
function backup_busy(): bool {
    $f = @fopen(WL_ROOT . '/data/backup.lock', 'ce');
    if (!$f) return false;
    $free = flock($f, LOCK_EX | LOCK_NB);
    if ($free) flock($f, LOCK_UN);
    fclose($f);
    return !$free;
}
/** Copies that never finished (no done.txt: the process was stopped part way). Each can be tens of gigabytes. */
function backup_clear_unfinished(string $except = ''): int {
    $n = 0;
    foreach (glob(backup_dir() . '/wrecklog-*', GLOB_ONLYDIR) ?: [] as $d) {
        if (basename($d) === $except || is_file("$d/done.txt")) continue;
        hist_rmdir($d); $n++;
    }
    if ($n) wl_log("backup: removed $n unfinished cop" . ($n === 1 ? 'y' : 'ies'));
    return $n;
}

/** What Site admin shows. */
function backup_status(): array {
    return ['on' => backup_on(), 'dir' => backup_dir(), 'keep' => backup_keep(), 'hour' => max(0, min(23, (int)cfg('backup_hour', 4))),
        'list' => array_slice(backup_list(), 0, 20), 'last' => kv_get('backup_last'), 'asked' => (int)kv_get('backup_req', 0),
        'free' => @disk_free_space(is_dir(backup_dir()) ? backup_dir() : WL_ROOT . '/data') ?: null, 'sqlite' => db_is_sqlite()];
}
