<?php
/* Database layer. Works on SQLite (default) and MySQL/MariaDB. */

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $dsn = (string)cfg('db_dsn');
    $pdo = new PDO($dsn, cfg('db_user'), cfg('db_pass'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if (db_is_sqlite($pdo)) {
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        // background jobs can wait longer for a busy database than a page someone is looking at
        $pdo->exec('PRAGMA busy_timeout = ' . (PHP_SAPI === 'cli' ? 60000 : 10000));
        $pdo->exec('PRAGMA foreign_keys = ON');
        // reads straight from memory-mapped pages and a bigger page cache: most page views only read
        $pdo->exec('PRAGMA mmap_size = 268435456');
        $pdo->exec('PRAGMA cache_size = ' . (PHP_SAPI === 'cli' ? -65536 : -16384));
        $pdo->exec('PRAGMA temp_store = MEMORY');
        $pdo->exec('PRAGMA journal_size_limit = 16777216');   // when the write-ahead log starts over, its file shrinks back to 16 MB
        // Downtime import: no checkpoint after every save; the importer makes them itself (db_wal_tend) once the log
        // passes 128 MB, without waiting for the disk (history job, synchronous OFF). Not bigger: every read looks
        // a page up in the log first, and a log of gigabytes made both the import and the pages slower as it grew.
        if (PHP_SAPI === 'cli' && function_exists('dt_import') && dt_import()) $pdo->exec('PRAGMA wal_autocheckpoint = 0');
    }
    db_migrate($pdo);
    return $pdo;
}
/*
 * Transactions. On SQLite a write transaction must take the write lock when it starts (BEGIN IMMEDIATE):
 * a plain BEGIN starts as a reader, and if another job writes before this one does, SQLite refuses the upgrade
 * at once with "database is locked", without waiting out busy_timeout. With IMMEDIATE it waits its turn instead.
 */
function db_begin(): void {
    $p = db();
    if (!db_is_sqlite($p)) { $p->beginTransaction(); return; }
    db_prio_mark(true);
    try { $p->exec('BEGIN IMMEDIATE'); } catch (Throwable $e) { db_prio_mark(false); throw $e; }
    $GLOBALS['WL_TX'] = true;
}
function db_commit(): void {
    $p = db();
    if (!db_is_sqlite($p)) { $p->commit(); return; }
    $p->exec('COMMIT');
    $GLOBALS['WL_TX'] = false;
    db_prio_mark(false);
}
function db_rollback(): void {
    $p = db();
    if (!db_is_sqlite($p)) { if ($p->inTransaction()) $p->rollBack(); return; }
    if (!empty($GLOBALS['WL_TX'])) { try { $p->exec('ROLLBACK'); } catch (Throwable $e) {} db_prio_mark(false); }
    $GLOBALS['WL_TX'] = false;
}
/*
 * Live kills come first. SQLite lets one job write at a time, and a job waiting for its turn only looks again every
 * 100 ms or so, so a history import that pauses for a few ms between long transactions can keep the live feed waiting
 * for minutes. So the feed job (WL_PRIO) leaves a mark (data/stats/prio) while it waits for or holds the write lock;
 * other jobs check for it between rows, commit early and stay out of the way until it's gone (db_yield).
 */
function db_prio_mark(bool $on): void {
    if (empty($GLOBALS['WL_PRIO'])) return;
    $depth = &$GLOBALS['WL_PRIO_DEPTH']; $depth ??= 0;
    $f = WL_ROOT . '/data/stats/prio';
    if ($on) { if ($depth++ === 0) { if (!is_dir(dirname($f))) @mkdir(dirname($f), 0775, true); @touch($f); } }
    elseif ($depth > 0 && --$depth === 0) @unlink($f);
}
/** A job that holds the mark for longer (the updater) keeps it fresh as it writes: a mark 20 s old counts as left over. */
function db_prio_keep(): void {
    static $at = 0;
    if (empty($GLOBALS['WL_PRIO_DEPTH']) || time() - $at < 5) return;
    $at = time(); @touch(WL_ROOT . '/data/stats/prio');
}
/** Run $f with the live feed's mark up (for its writes outside a transaction). */
function db_prio(callable $f) { db_prio_mark(true); try { return $f(); } finally { db_prio_mark(false); } }
/** Is the live feed waiting to write? Looked at most every 50 ms; a mark older than 20 s is left over from a stopped job. */
function db_prio_wanted(): bool {
    static $at = 0.0, $v = false;
    if (!empty($GLOBALS['WL_PRIO']) || PHP_SAPI !== 'cli') return false;
    $t = microtime(true);
    if ($t - $at < .05) return $v;
    $at = $t; $f = WL_ROOT . '/data/stats/prio'; clearstatcache(true, $f);
    $m = @filemtime($f);
    return $v = $m !== false && $m >= time() - 20;
}
/** Several writes in one transaction from background jobs (one turn at the write lock); pages save as before. */
function db_batch(callable $f): void {
    if (PHP_SAPI !== 'cli' || !db_is_sqlite() || db_in_tx()) { $f(); return; }
    db_begin();
    try { $f(); db_commit(); } catch (Throwable $e) { db_rollback(); throw $e; }
}
function db_in_tx(): bool { return db_is_sqlite() ? !empty($GLOBALS['WL_TX']) : db()->inTransaction(); }
function db_is_sqlite(?PDO $p = null): bool { return ($p ?? db())->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'; }

/*
 * Arguments go to the database typed: PDO's own execute($args) sends every value as text, and SQLite then converts it
 * for each row it compares against an integer column, which made a scan with "eid >= ?" about nine times slower.
 */
function db_exec_typed(PDOStatement $s, array $args): void {
    if (!$args) { $s->execute(); return; }
    $i = 0;
    foreach ($args as $k => $v) {
        $key = is_int($k) ? ++$i : (str_starts_with((string)$k, ':') ? $k : ":$k");
        $s->bindValue($key, $v, is_int($v) ? PDO::PARAM_INT : (is_bool($v) ? PDO::PARAM_INT : ($v === null ? PDO::PARAM_NULL : PDO::PARAM_STR)));
    }
    $s->execute();
}
function db_q(string $sql, array $args = []): PDOStatement { db_prio_keep(); $t = hrtime(true); $s = db()->prepare($sql); db_exec_typed($s, $args); db_slow($sql, $t); return $s; }
function db_all(string $sql, array $args = []): array { $t = hrtime(true); $s = db()->prepare($sql); db_exec_typed($s, $args); $r = $s->fetchAll(); db_slow($sql, $t); return $r; }
function db_one(string $sql, array $args = []): ?array { $r = db_all_first($sql, $args); return $r ?: null; }
function db_val(string $sql, array $args = []) { $t = hrtime(true); $s = db()->prepare($sql); db_exec_typed($s, $args); $r = $s->fetchColumn(); db_slow($sql, $t); return $r === false ? null : $r; }
function db_all_first(string $sql, array $args): array|false { $t = hrtime(true); $s = db()->prepare($sql); db_exec_typed($s, $args); $r = $s->fetch(); db_slow($sql, $t); return $r; }
/*
 * Slow queries: one a page waited over 300 ms for goes in data/logs/slow-<date>.log (kept 14 days) with the page or
 * API call that asked, so a slow board can be looked into. Background jobs aren't timed (their queries are long on purpose).
 */
function db_slow(string $sql, int $t0): void {
    static $lim = null;
    // pages: over 300 ms; background jobs: over 5 s (theirs are long on purpose, but not that long)
    $lim ??= getenv('WL_SLOW_MS') !== false ? (int)getenv('WL_SLOW_MS') : (PHP_SAPI === 'cli' ? 5000 : 300);
    if (!$lim || ($ms = (hrtime(true) - $t0) / 1e6) < $lim) return;
    $d = WL_ROOT . '/data/logs';
    if (!is_dir($d)) @mkdir($d, 0775, true);
    $what = (string)($GLOBALS['WL_WHAT'] ?? (PHP_SAPI === 'cli' ? basename((string)($_SERVER['argv'][0] ?? 'cli')) : 'page'));
    @file_put_contents("$d/slow-" . gmdate('Y-m-d') . '.log', gmdate('H:i:s') . sprintf(' %6d ms  %s  ', $ms, $what) . substr(preg_replace('/\s+/', ' ', $sql), 0, 400) . "\n", FILE_APPEND | LOCK_EX);
}

/** Insert or update on primary/unique key. $keys are the conflict columns. */
function db_upsert(string $table, array $row, array $keys): void {
    $cols = array_keys($row);
    $ph = implode(',', array_fill(0, count($cols), '?'));
    $upd = array_values(array_diff($cols, $keys));
    if (db_is_sqlite()) {
        $set = $upd ? 'DO UPDATE SET ' . implode(',', array_map(fn($c) => "$c = excluded.$c", $upd)) : 'DO NOTHING';
        $sql = "INSERT INTO $table (" . implode(',', $cols) . ") VALUES ($ph) ON CONFLICT(" . implode(',', $keys) . ") $set";
    } else {
        $set = $upd ? implode(',', array_map(fn($c) => "$c = VALUES($c)", $upd)) : $keys[0] . ' = ' . $keys[0];
        $sql = "INSERT INTO $table (" . implode(',', $cols) . ") VALUES ($ph) ON DUPLICATE KEY UPDATE $set";
    }
    db_soft(fn() => db_q($sql, array_values($row)));
}
/*
 * Page views that only read still save small things on the way: caches, and names and types fetched from ESI. While a
 * background job is writing, those saves would wait their turn and hold the page up (up to busy_timeout). Reads on the
 * web (GET) run in soft mode: such a save waits a moment at most, and if the database is still busy it is skipped (it's a
 * cache, made again next time). Changes people make (POST), background jobs and anything in a transaction always wait.
 */
function db_soft(callable $f): void {
    if (empty($GLOBALS['WL_SOFT']) || db_in_tx() || !db_is_sqlite()) { $f(); return; }
    $p = db();
    $p->exec('PRAGMA busy_timeout = ' . (empty($GLOBALS['WL_SOFT_SKIPS']) ? 400 : 0));   // once busy, the rest of this page doesn't wait at all
    try { $f(); }
    catch (PDOException $e) { if (!preg_match('/locked|busy/i', $e->getMessage())) throw $e; $GLOBALS['WL_SOFT_SKIPS'] = ($GLOBALS['WL_SOFT_SKIPS'] ?? 0) + 1; }
    finally { $p->exec('PRAGMA busy_timeout = 10000'); }
}
/** A cached answer in kv: the stored one while younger than $ttl seconds, else $build()'s, saved without making a page wait. */
function kv_cached(string $key, int $ttl, callable $build) {
    $c = kv_get($key);
    if (is_array($c) && isset($c['at']) && $c['at'] > time() - $ttl) return $c['d'];
    // the database was too busy to keep it last time (db_soft gives up rather than make a page wait): a file has it
    $f = WL_ROOT . '/data/cache/kv-' . md5($key) . '.json.gz';
    if (PHP_SAPI !== 'cli' && is_file($f) && @filemtime($f) > time() - $ttl && ($raw = @file_get_contents($f)) !== false && ($txt = @gzdecode($raw)) !== false
        && is_array($fc = json_decode($txt, true)) && ($fc['k'] ?? '') === $key) return $fc['d'];
    $d = $build();
    $skips = $GLOBALS['WL_SOFT_SKIPS'] ?? 0;
    db_soft(fn() => kv_set($key, ['at' => time(), 'd' => $d]));
    if (($GLOBALS['WL_SOFT_SKIPS'] ?? 0) > $skips) {
        if (!is_dir(dirname($f))) @mkdir(dirname($f), 0775, true);
        $tmp = "$f." . getmypid() . '.tmp';
        if (@file_put_contents($tmp, gzencode(json_encode(['k' => $key, 'd' => $d], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 3)) !== false) @rename($tmp, $f) || @unlink($tmp);
    }
    return $d;
}
/**
 * kv_cached for big answers (a large battle report runs to megabytes): gzipped files in data/cache, not database
 * rows. $fresh($d, $savedAt) says whether a stored answer is still good. The sync job clears files older than 2 days.
 */
function file_cached(string $key, callable $fresh, callable $build) {
    $dir = WL_ROOT . '/data/cache';
    $f = "$dir/" . preg_replace('/[^\w.-]/', '_', $key) . '.json.gz';
    if (is_file($f) && ($raw = @file_get_contents($f)) !== false && ($txt = @gzdecode($raw)) !== false
        && is_array($d = json_decode($txt, true)) && $fresh($d, (int)filemtime($f))) return $d;
    $d = $build();
    if (is_array($d)) {
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $tmp = "$f." . getmypid() . '.tmp';
        if (@file_put_contents($tmp, gzencode(json_encode($d, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 3)) !== false) @rename($tmp, $f) || @unlink($tmp);
    }
    return $d;
}
function file_cache_prune(): void {
    foreach (glob(WL_ROOT . '/data/cache/*.json.gz') ?: [] as $f) if (filemtime($f) < time() - 2 * 86400) @unlink($f);
}
/** Background jobs: after a write transaction, a short pause, so a page waiting to save something gets its turn. */
function db_yield(int $ms = 40): void {
    if (PHP_SAPI !== 'cli' || !db_is_sqlite()) return;
    // while people are using the site (a page asked for something in the last few seconds), pause long enough that a
    // page waiting to save gets in: SQLite's waiting writers look again only every 100 ms or so
    // the live feed wants to write: stay out until it has (15 s at most)
    if (db_prio_wanted()) { $end = microtime(true) + 15; do usleep(20000); while (db_prio_wanted() && microtime(true) < $end); }
    // downtime import (WL_HIST_MAX): visitors are on the maintenance page, so no easing off for pages
    if (!empty($GLOBALS['WL_HIST_MAX'])) { db_wal_tend(); if ($ms > 0) usleep($ms * 1000); return; }
    static $seen = 0, $busy = false, $slow = false;
    if (microtime(true) - $seen > 1) {
        $seen = microtime(true);
        $f = WL_ROOT . '/data/stats/live'; clearstatcache(true, $f); $busy = @filemtime($f) >= time() - 3;
        // a page took over 1.2 s in the last 15 s (req_log): give the machine back, about half the time, until pages are quick again
        $f = WL_ROOT . '/data/stats/slow'; clearstatcache(true, $f); $was = $slow; $slow = @filemtime($f) >= time() - 15;
        if ($slow && !$was) srv_note('Pages slow (' . trim((string)@file_get_contents($f)) . ' ms): background import eased off to about half speed');
        elseif ($was && !$slow) srv_note('Pages quick again: background import back to full speed');
    }
    db_wal_tend();
    usleep(($slow ? max($ms, 1000) : ($busy ? max($ms, 150) : $ms)) * 1000);
}
/*
 * SQLite's write-ahead log (wrecklog.sqlite-wal) holds new writes until a checkpoint copies them into the database. The
 * automatic checkpoints can't start the log over while anyone is reading, and on a busy board someone always is, so
 * during a big import it grows by gigabytes and every read gets slower. Background jobs call this between transactions:
 * past 64 MB it waits (2 s at most) for the readers of the moment to finish, copies the log in and starts it over.
 */
function db_wal_tend(bool $now = false): void {
    static $at = 0.0;
    if (PHP_SAPI !== 'cli' || !db_is_sqlite() || db_in_tx() || (!$now && microtime(true) - $at < 10)) return;
    $at = microtime(true);
    $f = preg_replace('/^sqlite:/', '', (string)cfg('db_dsn')) . '-wal';
    clearstatcache(true, $f);
    $w = (int)@filesize($f);
    $big = !empty($GLOBALS['WL_HIST_MAX']) && dt_import();   // downtime import: checkpoints are made here, not after every save (see db())
    // ...or rather by the checkpointer process alongside (hist_ckpt_run), while there is one: it copies the log into the
    // database as the writer goes and starts it over every 768 MB. The writer only steps in if the log passes 2 GB.
    $ck = $big && function_exists('hist_ckpt_alive') && hist_ckpt_alive();
    // A hard limit: past 3 GB the writer stops and waits for whatever is reading (up to 5 s) and starts the log over
    // itself. Readers that never let up once let it grow to 48 GB, and after a restart SQLite had to read all of it
    // back before anything could use the database.
    static $forcedAt = 0;
    $force = $big && $w > 3221225472 && time() - $forcedAt >= 120;
    if ($force) $forcedAt = time();
    if ($ck && $w < 2147483648) return;
    if ($w < ($big ? 134217728 : 67108864)) return;
    static $quiet = 0, $sum = ['n' => 0, 'big' => 0, 'long' => 0.0, 'since' => 0];
    // A downtime import never waits for readers (the feed job building the front page, a worker checking what's
    // stored): PASSIVE copies what it can and returns, and the log starts over by itself on the next save once nothing
    // is reading it. RESTART waited up to 15 s for those readers after every chunk. Only a log past 1 GB waits, briefly.
    $p = db(); $t = microtime(true); $r = null; $err = '';
    $mode = $big ? ($ck || $force || $w > 1073741824 ? 'TRUNCATE' : 'PASSIVE') : ($w > 536870912 ? 'TRUNCATE' : 'RESTART');
    // past 256 MB outside an import: ask the long background reads to make way, and wait longer for the ones still going
    $mark = !$big && $w > 268435456;
    if ($mark) { if (!is_dir(dirname(db_ckpt_file()))) @mkdir(dirname(db_ckpt_file()), 0775, true); @touch(db_ckpt_file()); }
    if ($force) srv_note(sprintf('Write-ahead log at %.1f GB: the import waits for readers to finish and starts it over', $w / 1073741824));
    try {
        $p->exec('PRAGMA busy_timeout = ' . ($force ? 5000 : ($big ? 0 : ($w > 1073741824 ? 15000 : 2000))));   // otherwise the import never waits for this: if it can't now, it tries again in 10 s
        $r = $p->query("PRAGMA wal_checkpoint($mode)")->fetch(PDO::FETCH_NUM);
    } catch (Throwable $e) { $err = $e->getMessage(); }
    finally { $p->exec('PRAGMA busy_timeout = 60000'); }
    // written down in the server log (srv_note). Nothing is lost: everything in the log is now in the database itself.
    // Big or slow ones get a line each; the everyday ones (every 10 s or so during an import) a line per 10 minutes.
    $mb = fn($b) => $b >= 1073741824 ? round($b / 1073741824, 2) . ' GB' : round($b / 1048576) . ' MB';
    $took = microtime(true) - $t;
    if ($r && !(int)$r[0]) {
        if ($mark) @unlink(db_ckpt_file());
        if ($w > 536870912 || $took > 2) srv_note(sprintf('Write-ahead log at %s: copied into the database and started over (%.1f s)', $mb($w), $took));
        else {
            if (!$sum['since']) {
                $sum['since'] = time();
                static $hooked = false;   // a job that ends before the 10 minutes are up still writes its line
                if (!$hooked) { $hooked = true; register_shutdown_function(function () use (&$sum, $mb) {
                    if ($sum['n']) srv_note(sprintf('Write-ahead log started over %d times in the last %d min (largest %s, longest %.1f s)', $sum['n'], max(1, round((time() - $sum['since']) / 60)), $mb($sum['big']), $sum['long']));
                }); }
            }
            $sum['n']++; $sum['big'] = max($sum['big'], $w); $sum['long'] = max($sum['long'], $took);
        }
        if ($sum['n'] && time() - $sum['since'] >= 600) {
            srv_note(sprintf('Write-ahead log started over %d times in the last %d min (largest %s, longest %.1f s)', $sum['n'], round((time() - $sum['since']) / 60), $mb($sum['big']), $sum['long']));
            $sum = ['n' => 0, 'big' => 0, 'long' => 0.0, 'since' => 0];
        }
    }
    elseif (time() - $quiet > 300) { $quiet = time(); srv_note('Write-ahead log at ' . $mb($w) . ': pages were still reading, so it couldn\'t start over yet; trying again every 10 s' . ($err ? " ($err)" : '')); }
}
/*
 * A big write-ahead log can only start over once no read that began before the copy is still going. Outside a downtime
 * import the long reads are the background ones (the front page's pieces, the warm job's panels for big alliances,
 * minutes each), and one always started before the last ended, so the log grew for good (2.4 GB). While a checkpoint is
 * waiting it leaves a mark (data/stats/ckpt); those jobs start nothing new until it's gone (30 s at most).
 */
function db_ckpt_file(): string { return WL_ROOT . '/data/stats/ckpt'; }
function db_ckpt_wanted(): bool { $f = db_ckpt_file(); clearstatcache(true, $f); $m = @filemtime($f); return $m !== false && $m >= time() - 30; }
function db_ckpt_wait(int $max = 30): void {
    if (PHP_SAPI !== 'cli' || !db_is_sqlite()) return;
    $end = microtime(true) + $max;
    while (db_ckpt_wanted() && microtime(true) < $end) usleep(250000);
}
/** Pages say they're here, for db_yield. Touched at most once a second. */
function db_page_live(): void {
    $f = WL_ROOT . '/data/stats/live';
    if (@filemtime($f) < time()) @touch($f);
}
function db_insert_ignore(string $table, array $row): bool {
    $cols = array_keys($row);
    $ph = implode(',', array_fill(0, count($cols), '?'));
    $verb = db_is_sqlite() ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
    return db_q("$verb INTO $table (" . implode(',', $cols) . ") VALUES ($ph)", array_values($row))->rowCount() > 0;
}

function kv_get(string $k, $def = null) { $v = db_val('SELECT v FROM kv WHERE k = ?', [$k]); return $v === null ? $def : json_decode($v, true); }
/** From a page that only reads (WL_SOFT), a save waits at most 400 ms for a busy database and is otherwise skipped (db_soft). */
function kv_set(string $k, $v): void {
    $row = ['k' => $k, 'v' => json_encode($v)];
    if (!empty($GLOBALS['WL_SOFT'])) { db_soft(fn() => db_upsert('kv', $row, ['k'])); return; }
    db_upsert('kv', $row, ['k']);
}

function db_migrate(PDO $pdo): void {
    $sqlite = db_is_sqlite($pdo);
    $have = 0;
    try { $have = (int)$pdo->query("SELECT v FROM kv WHERE k = 'schema'")->fetchColumn(); } catch (Throwable $e) {}
    if ($have >= 12) return;
    if ($have >= 1) {
        if ($have < 2) db_migrate_v2($pdo);
        if ($have < 3) db_migrate_v3($pdo);
        if ($have < 4) db_migrate_v4($pdo);
        if ($have < 5) db_migrate_v5($pdo);
        if ($have < 6) db_migrate_v6($pdo);
        if ($have < 7) db_migrate_v7($pdo);
        if ($have < 8) db_migrate_v8($pdo);
        if ($have < 9) db_migrate_v9($pdo);
        if ($have < 10) db_migrate_v10($pdo);
        if ($have < 11) db_migrate_v11($pdo);
        db_migrate_v12($pdo);
        return;
    }

    $big = $sqlite ? 'INTEGER' : 'BIGINT';
    $txt = $sqlite ? 'TEXT' : 'MEDIUMTEXT';
    $str = fn($n) => $sqlite ? 'TEXT' : "VARCHAR($n)";
    $eng = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $auto = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT PRIMARY KEY AUTO_INCREMENT';
    $blob = $sqlite ? 'BLOB' : 'MEDIUMBLOB';
    $hash = $sqlite ? 'BLOB' : 'VARBINARY(20)';
    $wr = $sqlite ? ' WITHOUT ROWID' : '';

    $stmts = [
        "CREATE TABLE IF NOT EXISTS kv (k {$str(190)} PRIMARY KEY, v $txt)$eng",
        // every id ESI can name: characters, corporations, alliances, factions
        "CREATE TABLE IF NOT EXISTS names (id $big PRIMARY KEY, cat {$str(20)} NOT NULL, name {$str(190)} NOT NULL, ticker {$str(10)}, corp_id $big, ally_id $big, updated $big NOT NULL DEFAULT 0)$eng",
        "CREATE INDEX IF NOT EXISTS names_name ON names (name)",
        "CREATE TABLE IF NOT EXISTS types (id $big PRIMARY KEY, name {$str(190)} NOT NULL, group_id $big NOT NULL DEFAULT 0, attrs $txt, updated $big NOT NULL DEFAULT 0)$eng",
        "CREATE TABLE IF NOT EXISTS groups_ (id $big PRIMARY KEY, name {$str(190)} NOT NULL, category_id $big NOT NULL DEFAULT 0)$eng",
        "CREATE TABLE IF NOT EXISTS systems (id $big PRIMARY KEY, name {$str(64)} NOT NULL, sec REAL NOT NULL DEFAULT 0, region_id $big NOT NULL DEFAULT 0, region {$str(64)} NOT NULL DEFAULT '')$eng",
        "CREATE TABLE IF NOT EXISTS prices (type_id $big PRIMARY KEY, price REAL NOT NULL, adj REAL NOT NULL DEFAULT 0, updated $big NOT NULL)$eng",
        // The Forge's daily average per item (d: days since 1970), and when each item's history was last fetched (prices.php)
        "CREATE TABLE IF NOT EXISTS price_days (type_id $big NOT NULL, d INTEGER NOT NULL, avg REAL NOT NULL, PRIMARY KEY (type_id, d))$wr$eng",
        "CREATE TABLE IF NOT EXISTS price_hist (type_id $big PRIMARY KEY, fetched $big NOT NULL, n INTEGER NOT NULL DEFAULT 0)$eng",
        "CREATE TABLE IF NOT EXISTS killmails (
            id $big PRIMARY KEY, hash $hash NOT NULL, t $big NOT NULL, system_id $big NOT NULL,
            ship_type_id $big NOT NULL, v_char $big, v_corp $big, v_ally $big, damage $big NOT NULL DEFAULT 0,
            value $big NOT NULL DEFAULT 0, fitted $big NOT NULL DEFAULT 0, dropped $big NOT NULL DEFAULT 0, destroyed $big NOT NULL DEFAULT 0,
            points INTEGER NOT NULL DEFAULT 0, solo INTEGER NOT NULL DEFAULT 0, npc INTEGER NOT NULL DEFAULT 0, n_att INTEGER NOT NULL DEFAULT 0,
            fb_char $big, fb_corp $big, fb_ally $big, fb_ship $big,
            public INTEGER NOT NULL DEFAULT 1, src {$str(10)} NOT NULL DEFAULT 'zkb', location_id $big, raw $blob NOT NULL, added $big NOT NULL, keep INTEGER NOT NULL DEFAULT 1)$eng",
        "CREATE INDEX IF NOT EXISTS km_t ON killmails (t)",
        "CREATE INDEX IF NOT EXISTS km_sys ON killmails (system_id, t)",
        // who was on which mail: one row per pilot, and per corp / alliance / faction once per mail
        "CREATE TABLE IF NOT EXISTS inv (eid $big NOT NULL, kid $big NOT NULL, r SMALLINT NOT NULL, PRIMARY KEY (eid, kid, r))$wr$eng",
        "CREATE TABLE IF NOT EXISTS packs (id $auto, data $blob NOT NULL)$eng",
        "CREATE TABLE IF NOT EXISTS roll (d INTEGER NOT NULL, c SMALLINT NOT NULL, eid $big NOT NULL, n INTEGER NOT NULL, v $big NOT NULL DEFAULT 0, PRIMARY KEY (d, c, eid))$wr$eng",
        // running totals per entity per month (p = 0 is all time), see stats.php
        "CREATE TABLE IF NOT EXISTS stat (p INTEGER NOT NULL, kind SMALLINT NOT NULL, eid $big NOT NULL, k INTEGER NOT NULL DEFAULT 0, ki $big NOT NULL DEFAULT 0, kp INTEGER NOT NULL DEFAULT 0, ks INTEGER NOT NULL DEFAULT 0, kf INTEGER NOT NULL DEFAULT 0, l INTEGER NOT NULL DEFAULT 0, li $big NOT NULL DEFAULT 0, PRIMARY KEY (p, kind, eid))$wr$eng",
        "CREATE INDEX IF NOT EXISTS stat_eid ON stat (eid, p)",
        "CREATE TABLE IF NOT EXISTS campaigns (id $auto, name {$str(120)} NOT NULL, blurb $txt, side_a $txt NOT NULL, side_b $txt NOT NULL, places $txt, start $big NOT NULL, end_t $big, visibility {$str(10)} NOT NULL DEFAULT 'public', created_by $big NOT NULL, created $big NOT NULL)$eng",
        "CREATE TABLE IF NOT EXISTS wars (id $big PRIMARY KEY, ag_kind {$str(12)}, ag_id $big, df_kind {$str(12)}, df_id $big, allies $txt, declared $big, started $big, finished $big, retracted $big, mutual INTEGER NOT NULL DEFAULT 0, open_allies INTEGER NOT NULL DEFAULT 0, ag_isk REAL NOT NULL DEFAULT 0, ag_ships INTEGER NOT NULL DEFAULT 0, df_isk REAL NOT NULL DEFAULT 0, df_ships INTEGER NOT NULL DEFAULT 0, updated $big NOT NULL DEFAULT 0, km_page INTEGER NOT NULL DEFAULT 0, km_at $big NOT NULL DEFAULT 0)$eng",
        "CREATE INDEX IF NOT EXISTS wars_ag ON wars (ag_id)",
        "CREATE INDEX IF NOT EXISTS wars_df ON wars (df_id)",
        "CREATE TABLE IF NOT EXISTS war_kills (war_id $big NOT NULL, kid $big NOT NULL, PRIMARY KEY (war_id, kid))$wr$eng",
        "CREATE TABLE IF NOT EXISTS sites (id $auto, slug {$str(40)} NOT NULL, kind {$str(12)} NOT NULL, eid $big NOT NULL, name {$str(120)}, banner $txt, webhook $txt, webhook_min REAL NOT NULL DEFAULT 0, last_notified $big NOT NULL DEFAULT 0, status {$str(10)} NOT NULL DEFAULT 'pending', requested_by $big, created $big NOT NULL, approved $big, settings $txt, logo {$str(80)}, note $txt, owner_hash {$str(64)})$eng",
        "CREATE TABLE IF NOT EXISTS site_admins (site_id $big NOT NULL, char_id $big NOT NULL, added_by $big, added $big NOT NULL, owner_hash {$str(64)}, PRIMARY KEY (site_id, char_id))$eng",
        "CREATE TABLE IF NOT EXISTS site_log (id $auto, site_id $big NOT NULL, char_id $big, what $txt NOT NULL, at $big NOT NULL)$eng",
        "CREATE INDEX IF NOT EXISTS site_log_site ON site_log (site_id, id)",
        "CREATE UNIQUE INDEX IF NOT EXISTS sites_slug ON sites (slug)",
        "CREATE UNIQUE INDEX IF NOT EXISTS sites_ent ON sites (kind, eid)",
        "CREATE TABLE IF NOT EXISTS comments (id $auto, kill_id $big NOT NULL, author $big NOT NULL, body $txt NOT NULL, created $big NOT NULL)$eng",
        "CREATE INDEX IF NOT EXISTS comments_kill ON comments (kill_id, id)",
        "CREATE INDEX IF NOT EXISTS comments_new ON comments (created)",
        "CREATE TABLE IF NOT EXISTS users (
            character_id $big PRIMARY KEY, name {$str(190)} NOT NULL, corp_id $big, ally_id $big, owner_hash {$str(64)},
            scopes $txt, refresh $txt, roles $txt, is_admin INTEGER NOT NULL DEFAULT 0,
            created $big NOT NULL, last_login $big NOT NULL, last_sync $big NOT NULL DEFAULT 0, main_id $big)$eng",
        "CREATE INDEX IF NOT EXISTS users_main ON users (main_id)",
        "CREATE TABLE IF NOT EXISTS boards (
            id $auto, kind {$str(10)} NOT NULL, entity_id $big NOT NULL, visibility {$str(10)} NOT NULL DEFAULT 'public',
            created_by $big NOT NULL, created $big NOT NULL, backfill_page INTEGER NOT NULL DEFAULT 0, backfill_done INTEGER NOT NULL DEFAULT 0,
            webhook $txt, webhook_min REAL NOT NULL DEFAULT 0, last_notified $big NOT NULL DEFAULT 0, blurb $txt)$eng",
        "CREATE UNIQUE INDEX IF NOT EXISTS boards_ent ON boards (kind, entity_id)",
        // killmails waiting to be fetched from ESI (backfills, private sync, RedisQ without the mail)
        "CREATE TABLE IF NOT EXISTS queue (kill_id $big PRIMARY KEY, hash {$str(64)} NOT NULL, zkb $txt, src {$str(10)} NOT NULL, prio INTEGER NOT NULL DEFAULT 5, tries INTEGER NOT NULL DEFAULT 0, added $big NOT NULL, tag {$str(40)})$eng",
        "CREATE INDEX IF NOT EXISTS queue_tag ON queue (tag)",
        "CREATE TABLE IF NOT EXISTS pulls (tag {$str(40)} PRIMARY KEY, kind {$str(12)} NOT NULL, entity_id $big NOT NULL, pages INTEGER NOT NULL DEFAULT 1, page INTEGER NOT NULL DEFAULT 0, found INTEGER NOT NULL DEFAULT 0, requested $big NOT NULL, done $big NOT NULL DEFAULT 0)$eng",
        "CREATE TABLE IF NOT EXISTS watches (user_id $big NOT NULL, kind {$str(12)} NOT NULL, entity_id $big NOT NULL, created $big NOT NULL, PRIMARY KEY (user_id, kind, entity_id))$eng",
        "CREATE INDEX IF NOT EXISTS watches_ent ON watches (kind, entity_id)",
        "CREATE INDEX IF NOT EXISTS queue_prio ON queue (prio, added)",
        "CREATE TABLE IF NOT EXISTS notes (kill_id $big NOT NULL, board_id $big NOT NULL, author $big NOT NULL, body $txt, tags $txt, updated $big NOT NULL, PRIMARY KEY (kill_id, board_id))$eng",
    ];
    foreach ($stmts as $s) {
        if (!$sqlite) $s = str_replace('CREATE INDEX IF NOT EXISTS', 'CREATE INDEX', str_replace('CREATE UNIQUE INDEX IF NOT EXISTS', 'CREATE UNIQUE INDEX', $s));
        try { $pdo->exec($s); } catch (PDOException $e) { if ($sqlite || !str_contains($e->getMessage(), 'Duplicate key name')) throw $e; }
    }
    $pdo->prepare($sqlite ? "INSERT OR REPLACE INTO kv (k, v) VALUES ('schema', '12')" : "REPLACE INTO kv (k, v) VALUES ('schema', '12')")->execute();
}

/**
 * Indexes added after a database has grown big are built by a background job, not by whichever page happens to
 * connect first (building one over millions of kills takes a while and holds the database). Until then pages work
 * without them, only slower.
 *  - km_ship: a hull's losses (common fits, ship pages) without reading the whole table
 *  - km_tv: the time, value and what died, side by side, so the front page, "since your last visit" and the battle
 *    lists read a slim index instead of every full killmail row in the period
 */
const DB_LATE_INDEXES = [
    'km_ship' => 'killmails (ship_type_id, id)',
    'km_tv' => 'killmails (t, public, npc, value, ship_type_id, system_id, dropped, src)',
    'km_sysid' => 'killmails (system_id, id)',   // a system's kills newest first, without sorting all of them
];
function db_late_indexes(bool $now = false): int {
    if (!$now && kv_get('late_ix_held')) return 0;   // a downtime import set them aside: it builds them at its end (hist_par_release_indexes)
    $made = (array)kv_get('late_ix', []);
    $n = 0;
    foreach (DB_LATE_INDEXES as $name => $on) {
        if (!empty($made[$name])) continue;
        $t = microtime(true);
        try { db()->exec((db_is_sqlite() ? 'CREATE INDEX IF NOT EXISTS ' : 'CREATE INDEX ') . "$name ON $on"); }
        catch (PDOException $e) { if (db_is_sqlite() || !str_contains($e->getMessage(), 'Duplicate key name')) { wl_log("index $name: " . $e->getMessage()); continue; } }
        $made[$name] = time(); kv_set('late_ix', $made); $n++;
        wl_log(sprintf('database: built index %s in %.1f s', $name, microtime(true) - $t));
    }
    return $n;
}

/** 11 → 12: values as zKillboard works them out: The Forge's daily price history, and CCP's adjusted prices. */
function db_migrate_v12(PDO $pdo): void {
    $sqlite = db_is_sqlite($pdo);
    $big = $sqlite ? 'INTEGER' : 'BIGINT';
    $eng = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $wr = $sqlite ? ' WITHOUT ROWID' : '';
    try { $pdo->exec('ALTER TABLE prices ADD COLUMN adj REAL NOT NULL DEFAULT 0'); } catch (Throwable $e) {}
    $pdo->exec("CREATE TABLE IF NOT EXISTS price_days (type_id $big NOT NULL, d INTEGER NOT NULL, avg REAL NOT NULL, PRIMARY KEY (type_id, d))$wr$eng");
    $pdo->exec("CREATE TABLE IF NOT EXISTS price_hist (type_id $big PRIMARY KEY, fetched $big NOT NULL, n INTEGER NOT NULL DEFAULT 0)$eng");
    $pdo->prepare($sqlite ? "INSERT OR REPLACE INTO kv (k, v) VALUES ('schema', '12')" : "REPLACE INTO kv (k, v) VALUES ('schema', '12')")->execute();
}

/** 10 → 11: board owners and admins are pinned to their EVE account, like the site owner. */
function db_migrate_v11(PDO $pdo): void {
    $sqlite = db_is_sqlite($pdo);
    $str = fn($n) => $sqlite ? 'TEXT' : "VARCHAR($n)";
    foreach (['sites', 'site_admins'] as $t) { try { $pdo->exec("ALTER TABLE $t ADD COLUMN owner_hash {$str(64)}"); } catch (Throwable $e) {} }
    $pdo->prepare($sqlite ? "INSERT OR REPLACE INTO kv (k, v) VALUES ('schema', '11')" : "REPLACE INTO kv (k, v) VALUES ('schema', '11')")->execute();
}

/** 9 → 10: board admin panels: settings, logos, extra admins, activity log. */
function db_migrate_v10(PDO $pdo): void {
    $sqlite = db_is_sqlite($pdo);
    $big = $sqlite ? 'INTEGER' : 'BIGINT'; $txt = $sqlite ? 'TEXT' : 'MEDIUMTEXT'; $str = fn($n) => $sqlite ? 'TEXT' : "VARCHAR($n)";
    $auto = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT AUTO_INCREMENT PRIMARY KEY';
    $eng = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    foreach (["settings $txt", "logo {$str(80)}", "note $txt"] as $col) { try { $pdo->exec("ALTER TABLE sites ADD COLUMN $col"); } catch (Throwable $e) {} }
    $pdo->exec("CREATE TABLE IF NOT EXISTS site_admins (site_id $big NOT NULL, char_id $big NOT NULL, added_by $big, added $big NOT NULL, PRIMARY KEY (site_id, char_id))$eng");
    $pdo->exec("CREATE TABLE IF NOT EXISTS site_log (id $auto, site_id $big NOT NULL, char_id $big, what $txt NOT NULL, at $big NOT NULL)$eng");
    try { $pdo->exec($sqlite ? 'CREATE INDEX IF NOT EXISTS site_log_site ON site_log (site_id, id)' : 'CREATE INDEX site_log_site ON site_log (site_id, id)'); } catch (Throwable $e) {}
    $pdo->prepare($sqlite ? "INSERT OR REPLACE INTO kv (k, v) VALUES ('schema', '10')" : "REPLACE INTO kv (k, v) VALUES ('schema', '10')")->execute();
}

/** 8 → 9: hosted boards on subdomains. */
function db_migrate_v9(PDO $pdo): void {
    $sqlite = db_is_sqlite($pdo);
    $big = $sqlite ? 'INTEGER' : 'BIGINT'; $txt = $sqlite ? 'TEXT' : 'MEDIUMTEXT'; $str = fn($n) => $sqlite ? 'TEXT' : "VARCHAR($n)";
    $auto = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT AUTO_INCREMENT PRIMARY KEY';
    $eng = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $pdo->exec("CREATE TABLE IF NOT EXISTS sites (id $auto, slug {$str(40)} NOT NULL, kind {$str(12)} NOT NULL, eid $big NOT NULL, name {$str(120)}, banner $txt, webhook $txt, webhook_min REAL NOT NULL DEFAULT 0, last_notified $big NOT NULL DEFAULT 0, status {$str(10)} NOT NULL DEFAULT 'pending', requested_by $big, created $big NOT NULL, approved $big)$eng");
    foreach (['sites_slug ON sites (slug)', 'sites_ent ON sites (kind, eid)'] as $ix) { try { $pdo->exec($sqlite ? "CREATE UNIQUE INDEX IF NOT EXISTS $ix" : "CREATE UNIQUE INDEX $ix"); } catch (Throwable $e) {} }
    $pdo->prepare($sqlite ? "INSERT OR REPLACE INTO kv (k, v) VALUES ('schema', '9')" : "REPLACE INTO kv (k, v) VALUES ('schema', '9')")->execute();
}

/** 7 → 8: wars. */
function db_migrate_v8(PDO $pdo): void {
    $sqlite = db_is_sqlite($pdo);
    $big = $sqlite ? 'INTEGER' : 'BIGINT'; $txt = $sqlite ? 'TEXT' : 'MEDIUMTEXT'; $str = fn($n) => $sqlite ? 'TEXT' : "VARCHAR($n)";
    $eng = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'; $wr = $sqlite ? ' WITHOUT ROWID' : '';
    $pdo->exec("CREATE TABLE IF NOT EXISTS wars (id $big PRIMARY KEY, ag_kind {$str(12)}, ag_id $big, df_kind {$str(12)}, df_id $big, allies $txt, declared $big, started $big, finished $big, retracted $big, mutual INTEGER NOT NULL DEFAULT 0, open_allies INTEGER NOT NULL DEFAULT 0, ag_isk REAL NOT NULL DEFAULT 0, ag_ships INTEGER NOT NULL DEFAULT 0, df_isk REAL NOT NULL DEFAULT 0, df_ships INTEGER NOT NULL DEFAULT 0, updated $big NOT NULL DEFAULT 0, km_page INTEGER NOT NULL DEFAULT 0, km_at $big NOT NULL DEFAULT 0)$eng");
    $pdo->exec("CREATE TABLE IF NOT EXISTS war_kills (war_id $big NOT NULL, kid $big NOT NULL, PRIMARY KEY (war_id, kid))$wr$eng");
    foreach (['wars_ag ON wars (ag_id)', 'wars_df ON wars (df_id)'] as $ix) { try { $pdo->exec($sqlite ? "CREATE INDEX IF NOT EXISTS $ix" : "CREATE INDEX $ix"); } catch (Throwable $e) {} }
    $pdo->prepare($sqlite ? "INSERT OR REPLACE INTO kv (k, v) VALUES ('schema', '8')" : "REPLACE INTO kv (k, v) VALUES ('schema', '8')")->execute();
}

/** 6 → 7: campaigns and kill comments. */
function db_migrate_v7(PDO $pdo): void {
    $sqlite = db_is_sqlite($pdo);
    $big = $sqlite ? 'INTEGER' : 'BIGINT'; $txt = $sqlite ? 'TEXT' : 'MEDIUMTEXT'; $str = fn($n) => $sqlite ? 'TEXT' : "VARCHAR($n)";
    $auto = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT PRIMARY KEY AUTO_INCREMENT'; $eng = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $pdo->exec("CREATE TABLE IF NOT EXISTS campaigns (id $auto, name {$str(120)} NOT NULL, blurb $txt, side_a $txt NOT NULL, side_b $txt NOT NULL, places $txt, start $big NOT NULL, end_t $big, visibility {$str(10)} NOT NULL DEFAULT 'public', created_by $big NOT NULL, created $big NOT NULL)$eng");
    $pdo->exec("CREATE TABLE IF NOT EXISTS comments (id $auto, kill_id $big NOT NULL, author $big NOT NULL, body $txt NOT NULL, created $big NOT NULL)$eng");
    foreach (['comments_kill ON comments (kill_id, id)', 'comments_new ON comments (created)'] as $ix) {
        try { $pdo->exec($sqlite ? "CREATE INDEX IF NOT EXISTS $ix" : "CREATE INDEX $ix"); } catch (Throwable $e) {}
    }
    $pdo->prepare($sqlite ? "INSERT OR REPLACE INTO kv (k, v) VALUES ('schema', '7')" : "REPLACE INTO kv (k, v) VALUES ('schema', '7')")->execute();
}

/** 5 → 6: running totals for rankings and the stats box. Older mails are counted later by the history job. */
function db_migrate_v6(PDO $pdo): void {
    $sqlite = db_is_sqlite($pdo);
    $big = $sqlite ? 'INTEGER' : 'BIGINT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS stat (p INTEGER NOT NULL, kind SMALLINT NOT NULL, eid $big NOT NULL, k INTEGER NOT NULL DEFAULT 0, ki $big NOT NULL DEFAULT 0, kp INTEGER NOT NULL DEFAULT 0, ks INTEGER NOT NULL DEFAULT 0, kf INTEGER NOT NULL DEFAULT 0, l INTEGER NOT NULL DEFAULT 0, li $big NOT NULL DEFAULT 0, PRIMARY KEY (p, kind, eid))" . ($sqlite ? ' WITHOUT ROWID' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'));
    try { $pdo->exec($sqlite ? 'CREATE INDEX IF NOT EXISTS stat_eid ON stat (eid, p)' : 'CREATE INDEX stat_eid ON stat (eid, p)'); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE roll ADD COLUMN v $big NOT NULL DEFAULT 0"); } catch (Throwable $e) {}
    $kv = fn($k, $v) => $pdo->prepare($sqlite ? 'INSERT OR REPLACE INTO kv (k, v) VALUES (?, ?)' : 'REPLACE INTO kv (k, v) VALUES (?, ?)')->execute([$k, $v]);
    $kv('stat_bf', json_encode(['t0' => time(), 'cur' => 0, 'n' => 0]));
    $kv('schema', '6');
}

/** 4 → 5: 1.6.0 had a scans table; it is gone again. */
function db_migrate_v5(PDO $pdo): void {
    $pdo->exec('DROP TABLE IF EXISTS scans');
    $sqlite = db_is_sqlite($pdo);
    $pdo->prepare($sqlite ? "INSERT OR REPLACE INTO kv (k, v) VALUES ('schema', '5')" : "REPLACE INTO kv (k, v) VALUES ('schema', '5')")->execute();
}

/** 3 → 4: compact storage. Packs every stored mail, builds `inv`, drops `attackers` and the victim indexes. */
function db_migrate_v4(PDO $pdo): void {
    @set_time_limit(0);
    $sqlite = db_is_sqlite($pdo);
    $big = $sqlite ? 'INTEGER' : 'BIGINT';
    $wr = $sqlite ? ' WITHOUT ROWID' : '';
    $eng = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $pdo->exec("CREATE TABLE IF NOT EXISTS inv (eid $big NOT NULL, kid $big NOT NULL, r SMALLINT NOT NULL, PRIMARY KEY (eid, kid, r))$wr$eng");
    $pdo->exec('CREATE TABLE IF NOT EXISTS packs (id ' . ($sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT PRIMARY KEY AUTO_INCREMENT') . ', data ' . ($sqlite ? 'BLOB' : 'MEDIUMBLOB') . " NOT NULL)$eng");
    $pdo->exec("CREATE TABLE IF NOT EXISTS roll (d INTEGER NOT NULL, c SMALLINT NOT NULL, eid $big NOT NULL, n INTEGER NOT NULL, PRIMARY KEY (d, c, eid))$wr$eng");
    if (!$sqlite) $pdo->exec('ALTER TABLE killmails MODIFY raw MEDIUMBLOB NOT NULL, MODIFY hash VARBINARY(64) NOT NULL');
    // repack in batches
    $last = 0;
    $sel = $pdo->prepare('SELECT * FROM killmails WHERE id > ? ORDER BY id LIMIT 1000');
    $upd = $pdo->prepare('UPDATE killmails SET raw = ?, hash = ? WHERE id = ?');
    $ins = $pdo->prepare(($sqlite ? 'INSERT OR IGNORE' : 'INSERT IGNORE') . ' INTO inv (eid, kid, r) VALUES (?, ?, ?)');
    while (true) {
        $sel->execute([$last]);
        $rows = $sel->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) break;
        $pdo->beginTransaction();
        foreach ($rows as $r) {
            $last = (int)$r['id'];
            $km = raw_unpack((string)$r['raw']);
            if (!$km) continue;
            $h = (string)$r['hash'];
            $upd->execute([km_pack($km), preg_match('/^[0-9a-f]{40}$/', $h) ? hex2bin($h) : $h, $r['id']]);
            foreach (inv_rows($km) as [$eid, $role]) $ins->execute([$eid, $r['id'], $role]);
        }
        $pdo->commit();
    }
    $pdo->exec('DROP TABLE IF EXISTS attackers');
    kv_set('pack_cursor', 0);
    pack_compact(microtime(true) + 86400, 0);
    foreach (['km_vchar', 'km_vcorp', 'km_vally', 'km_value', 'km_keep'] as $ix) {
        try { $pdo->exec($sqlite ? "DROP INDEX IF EXISTS $ix" : "DROP INDEX $ix ON killmails"); } catch (Throwable $e) {}
    }
    $pdo->prepare($sqlite ? "INSERT OR REPLACE INTO kv (k, v) VALUES ('schema', '4')" : "REPLACE INTO kv (k, v) VALUES ('schema', '4')")->execute();
    $pdo->prepare($sqlite ? "INSERT OR REPLACE INTO kv (k, v) VALUES ('vacuum', 'true')" : "REPLACE INTO kv (k, v) VALUES ('vacuum', 'true')")->execute();
}

/** 2 → 3: keep flag for retention, tagged queue, history pulls, watchlists. */
function db_migrate_v3(PDO $pdo): void {
    $sqlite = db_is_sqlite($pdo);
    $big = $sqlite ? 'INTEGER' : 'BIGINT';
    $str = fn($n) => $sqlite ? 'TEXT' : "VARCHAR($n)";
    $eng = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $ine = $sqlite ? 'IF NOT EXISTS ' : '';
    $pdo->exec('ALTER TABLE killmails ADD COLUMN keep INTEGER NOT NULL DEFAULT 1');
    $pdo->exec("CREATE INDEX {$ine}km_keep ON killmails (keep, t)");
    $pdo->exec("ALTER TABLE queue ADD COLUMN tag {$str(40)}");
    $pdo->exec("CREATE INDEX {$ine}queue_tag ON queue (tag)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS pulls (tag {$str(40)} PRIMARY KEY, kind {$str(12)} NOT NULL, entity_id $big NOT NULL, pages INTEGER NOT NULL DEFAULT 1, page INTEGER NOT NULL DEFAULT 0, found INTEGER NOT NULL DEFAULT 0, requested $big NOT NULL, done $big NOT NULL DEFAULT 0)$eng");
    $pdo->exec("CREATE TABLE IF NOT EXISTS watches (user_id $big NOT NULL, kind {$str(12)} NOT NULL, entity_id $big NOT NULL, created $big NOT NULL, PRIMARY KEY (user_id, kind, entity_id))$eng");
    $pdo->exec("CREATE INDEX {$ine}watches_ent ON watches (kind, entity_id)");
    $pdo->prepare($sqlite ? "INSERT OR REPLACE INTO kv (k, v) VALUES ('schema', '3')" : "REPLACE INTO kv (k, v) VALUES ('schema', '3')")->execute();
}

/** 1 → 2: alts (users.main_id). */
function db_migrate_v2(PDO $pdo): void {
    $sqlite = db_is_sqlite($pdo);
    $pdo->exec('ALTER TABLE users ADD COLUMN main_id ' . ($sqlite ? 'INTEGER' : 'BIGINT'));
    $pdo->exec('CREATE INDEX ' . ($sqlite ? 'IF NOT EXISTS ' : '') . 'users_main ON users (main_id)');
    $pdo->prepare($sqlite ? "INSERT OR REPLACE INTO kv (k, v) VALUES ('schema', '2')" : "REPLACE INTO kv (k, v) VALUES ('schema', '2')")->execute();
}
