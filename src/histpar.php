<?php
/*
 * The history import in parallel, for when the site is down for it (Site admin › Downtime).
 *
 * SQLite takes one writer at a time, and most of the work of importing a killmail isn't writing: unpacking the archive,
 * reading the JSON, valuing it, packing it, working out its index rows and its rankings counts. So worker processes
 * (src/jobs/histwork.php, one per day, several days at once) do all of that and leave each 5,000 mails as a ready-made
 * chunk file in data/history/work; this process, the only writer, inserts the chunks in order and does nothing else.
 *
 *   DAY.0001, DAY.0002 …   chunks: packs (deflated, 32 mails each), killmails rows, inv rows, rankings counts
 *   DAY.done               the worker finished: {"chunks": n, "kills": k}
 *   DAY.lock               held by the worker while it runs
 *
 * Chunks come from the archive's own order, so a worker that's started again over the same day makes the same
 * chunks; it leaves out mails already stored, so a chunk written before (and its counts) never goes in twice.
 * The last ROLL_DAYS days, whose kills also feed the front page counters, go the usual way (hist_run).
 */

const HIST_CHUNK = 15000;   // big enough that the same pilots and corps come up many times, so their counts go in once
const KM_COLS = ['id', 'hash', 't', 'system_id', 'ship_type_id', 'v_char', 'v_corp', 'v_ally', 'damage', 'value', 'fitted', 'dropped', 'destroyed', 'points',
    'solo', 'npc', 'n_att', 'fb_char', 'fb_corp', 'fb_ally', 'fb_ship', 'public', 'src', 'location_id', 'added', 'keep', 'raw'];

/** The machine's memory in MB, or 0 if it can't be told (asked once, then remembered for a day). */
function sys_ram_mb(): int {
    $c = kv_get('ram_mb');
    if ($c && $c['at'] > time() - 86400) return (int)$c['mb'];
    $mb = 0;
    if (is_readable('/proc/meminfo') && preg_match('/MemTotal:\s+(\d+)/', (string)@file_get_contents('/proc/meminfo'), $m)) $mb = intdiv((int)$m[1], 1024);
    elseif (PHP_OS_FAMILY === 'Windows' && function_exists('proc_open')) {
        $p = @proc_open(['powershell', '-NoProfile', '-NonInteractive', '-Command', '(Get-CimInstance Win32_ComputerSystem).TotalPhysicalMemory'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (is_resource($p)) { $out = trim((string)stream_get_contents($pipes[1])); proc_close($p); if (ctype_digit($out)) $mb = intdiv((int)$out, 1048576); }
    }
    kv_set('ram_mb', ['at' => time(), 'mb' => $mb]);
    return $mb;
}
/** The database cache for a downtime import, in MB: import_cache_mb if set, else a fifth of the machine's memory (1 to 32 GB). */
function hist_cache_mb(): int {
    $set = (int)cfg('import_cache_mb', 0);
    if ($set > 0) return max(256, $set);
    $ram = sys_ram_mb();
    return $ram ? max(1024, min(32768, intdiv($ram, 5))) : 4096;
}
/** How many worker processes: import_workers in the config, else the machine's threads less two (one for the writer, one spare), 2 to 8. */
function hist_par_workers(): int {
    $n = (int)cfg('import_workers', 0);
    if ($n > 0) return min(16, $n);
    $cpu = (int)getenv('NUMBER_OF_PROCESSORS');
    if (!$cpu && is_readable('/proc/cpuinfo')) $cpu = substr_count((string)@file_get_contents('/proc/cpuinfo'), "\nprocessor") + 1;
    return max(2, min(8, ($cpu ?: 4) - 2));
}
function hist_par_dir(): string { $d = WL_ROOT . '/data/history/work'; if (!is_dir($d)) @mkdir($d, 0775, true); return $d; }

/**
 * Every index on killmails is updated for every mail stored. The three that only make pages quicker (DB_LATE_INDEXES)
 * cost the import about a fifth of its speed, so a downtime import drops them, and builds them again in one go at the
 * end (a sorted build, much quicker than millions of single updates), before the site comes back.
 */
function hist_par_hold_indexes(): void {
    if (!db_is_sqlite() || kv_get('late_ix_held')) return;
    foreach (array_keys(DB_LATE_INDEXES) as $ix) db()->exec("DROP INDEX IF EXISTS $ix");
    kv_set('late_ix', []); kv_set('late_ix_held', time());
    srv_note('Downtime import: page indexes (' . implode(', ', array_keys(DB_LATE_INDEXES)) . ') set aside until the import is done');
}
function hist_par_release_indexes(): void {
    if (!kv_get('late_ix_held')) return;
    $t = microtime(true);
    $n = db_late_indexes(true);
    db_q("DELETE FROM kv WHERE k = 'late_ix_held'");
    srv_note(sprintf('Downtime import: page indexes built again (%d) in %.0f s', $n, microtime(true) - $t));
}

/* ---------- who was on which kill, held back during a downtime import ---------- */
/*
 * inv is kept in pilot order, so a kill's dozen rows go into a dozen different places of a table that ends up with
 * over a billion rows, and each place has to be read in (on spinning disks, a few milliseconds each) and written out
 * again. That was nearly all of the writer's time. During a downtime import they go onto the end of inv_hold instead,
 * in the order they come (nothing to look up, nothing moved), and are put in pilot order once, when the import is
 * done: a new inv is built from the old one and the held rows, front to back (inv_hold_merge). Until then the
 * imported kills are on the board but not yet on pilot, corp and alliance pages, which nobody sees while it's down.
 */
function inv_hold_on(): bool {
    return db_is_sqlite() && !empty($GLOBALS['WL_HIST_MAX']) && dt_import();
}
function inv_hold_make(): void {
    db()->exec('CREATE TABLE IF NOT EXISTS inv_hold (eid INTEGER NOT NULL, kid INTEGER NOT NULL, r INTEGER NOT NULL)');   // cheap: once per chunk
}
function inv_hold_exists(): bool {
    return db_is_sqlite() && (bool)db_val("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'inv_hold'");
}
/** Roughly how many rows are held (rows only ever go on the end and come off the front, so the rowids say). */
function inv_hold_count(): int {
    if (!inv_hold_exists()) return 0;
    // two queries: SQLite finds a lone MIN or MAX of the rowid at once, but both in one query read the whole table
    $hi = db_val('SELECT MAX(rowid) FROM inv_hold');
    return $hi !== null ? (int)$hi - (int)db_val('SELECT MIN(rowid) FROM inv_hold') + 1 : 0;
}
/**
 * Entity-id boundaries that split the rows into about $n equal parts: from a sample of the held rows (they're numbered
 * in the order they came, so picking numbers at random is a fair sample). First and last bounds take in everything.
 */
function inv_merge_bounds(int $n): array {
    $lo = (int)db_val('SELECT MIN(rowid) FROM inv_hold'); $hi = (int)db_val('SELECT MAX(rowid) FROM inv_hold');   // apart: see inv_hold_count
    $ids = [];
    if ($hi > $lo) {
        $pick = []; for ($k = 0; $k < 20000; $k++) $pick[] = mt_rand($lo, $hi);
        foreach (array_chunk(array_unique($pick), 500) as $c)
            foreach (db_all('SELECT eid FROM inv_hold WHERE rowid IN (' . implode(',', array_fill(0, count($c), '?')) . ')', $c) as $x) $ids[] = (int)$x['eid'];
    }
    sort($ids);
    $b = [PHP_INT_MIN];
    for ($k = 1; $k < $n && $ids; $k++) {
        $v = $ids[intdiv(count($ids) * $k, $n)];
        if ($v > end($b)) $b[] = $v;
    }
    $b[] = PHP_INT_MAX;
    return $b;
}
/**
 * The tables the import's last step set aside (inv_trash_old: the pilot rows from before it; inv_trash_hold: the held
 * rows, now in inv): emptied a slice at a time, each slice a short save, so the live feed and pages never wait long,
 * then dropped once empty (dropping an empty table is instant). From the history job, a few seconds every minute.
 * Their space goes back to the database for new rows as it's freed.
 */
function inv_trash_clear(float $until): bool {
    if (!db_is_sqlite()) return true;
    $left = false;
    foreach (['inv_trash_hold', 'inv_trash_old'] as $t) {
        if (!db_val("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?", [$t])) continue;
        while (microtime(true) < $until) {
            if ($t === 'inv_trash_hold') {
                $lo = db_val('SELECT MIN(rowid) FROM inv_trash_hold');
                if ($lo === null) { db()->exec('DROP TABLE inv_trash_hold'); srv_note('Old held pilot rows cleared out'); continue 2; }
                db_q('DELETE FROM inv_trash_hold WHERE rowid < ?', [(int)$lo + 5000]);   // small: each slice holds up every other save while it runs
            } else {
                $cut = db_val('SELECT eid FROM inv_trash_old ORDER BY eid LIMIT 1 OFFSET 5000');
                if ($cut === null) { db()->exec('DELETE FROM inv_trash_old'); db()->exec('DROP TABLE inv_trash_old'); srv_note('Old pilot rows table cleared out'); continue 2; }
                db_q('DELETE FROM inv_trash_old WHERE eid < ?', [(int)$cut]);
            }
            db_wal_tend();
            db_yield(100);
        }
        $left = true; break;
    }
    return !$left;
}
/** For the downtime page: what the last step is doing. */
function inv_merge_note(?array $m): void {
    $f = WL_ROOT . '/data/stats/merge.json';
    if ($m === null) { @unlink($f); return; }
    if (!is_dir(dirname($f))) @mkdir(dirname($f), 0775, true);
    @file_put_contents("$f.tmp", json_encode($m)) !== false && @rename("$f.tmp", $f);
}
/**
 * The held rows into inv. $all (the end of a downtime import, nobody else writing): a new inv, built in one go from the
 * old one and the held rows merged in pilot order, then swapped in; stopped part way, it starts again next time.
 * Otherwise (the downtime ended before the import did) a slice at a time into inv as it is, until $until, so the
 * live feed gets its turns. True once nothing is held.
 */
function inv_hold_merge(bool $all, float $until = 0): bool {
    if (!inv_hold_exists()) { inv_merge_note(null); return true; }
    $p = db();
    if ($all) {
        /*
         * In parts, by pilot (entity id) range, each part saved on its own: the new inv is built front to back, one
         * range at a time (the old rows for the range, plus the held rows sorted, merged as they go in), and how far
         * it got is saved with each part. Six parts: each one reads through all the held rows to find its range, so more parts would mean more reading. Done in one go it was a single sort of nearly a billion rows that showed no
         * progress for hours, and when the run was stopped it started again from nothing.
         */
        $held = inv_hold_count(); $t = microtime(true);
        $p->exec('PRAGMA cache_size = -' . (hist_cache_mb() * 1024));
        $p->exec('PRAGMA synchronous = OFF');
        try { $p->exec('PRAGMA threads = 4'); } catch (Throwable $e) {}   // the sorts can use more than one core
        $st = kv_get('inv_merge');
        $hasNew = (bool)db_val("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'inv_new'");
        if (!is_array($st) || !$hasNew) {
            $p->exec('DROP TABLE IF EXISTS inv_new');
            $p->exec('CREATE TABLE inv_new (eid INTEGER NOT NULL, kid INTEGER NOT NULL, r SMALLINT NOT NULL, PRIMARY KEY (eid, kid, r)) WITHOUT ROWID');
            $st = ['bounds' => inv_merge_bounds(6), 'next' => 0, 'start' => time(), 'rows' => $held];
            kv_set('inv_merge', $st);
            srv_note(sprintf('Downtime import: putting %s held pilot rows in order (the last step), in %d parts…', number_format($held), count($st['bounds']) - 1));
        } else {
            $np = count($st['bounds']) - 1;
            srv_note($st['next'] >= $np ? "Downtime import: all $np parts of the last step are done; putting the new table in place" : sprintf('Downtime import: the last step carries on from part %d of %d', $st['next'] + 1, $np));
        }
        $b = $st['bounds']; $parts = count($b) - 1;
        for ($i = (int)$st['next']; $i < $parts; $i++) {
            inv_merge_note(['rows' => (int)$st['rows'], 'start' => (int)$st['start'], 'part' => $i, 'parts' => $parts]);
            $tp = microtime(true);
            db_begin();
            try {
                // inv is in order already (its key); the held rows for the range are found by one pass and sorted
                // the bounds written into the query as numbers: compared as text they cost a conversion for every row
                $lo = (int)$b[$i]; $hi = (int)$b[$i + 1];
                $p->exec("INSERT OR IGNORE INTO inv_new (eid, kid, r) SELECT eid, kid, r FROM inv WHERE eid >= $lo AND eid < $hi UNION ALL SELECT eid, kid, r FROM inv_hold WHERE eid >= $lo AND eid < $hi ORDER BY 1, 2, 3");
                $st['next'] = $i + 1;
                kv_set('inv_merge', $st);
                db_commit();
            } catch (Throwable $e) {
                db_rollback();
                srv_note("Downtime import: part " . ($i + 1) . " of the last step stopped (" . $e->getMessage() . "); it carries on from there next run");
                throw $e;
            }
            db_wal_tend(true);
            srv_note(sprintf('Downtime import: last step, part %d of %d done in %.1f min', $i + 1, $parts, (microtime(true) - $tp) / 60));
        }
        inv_merge_note(['rows' => (int)$st['rows'], 'start' => (int)$st['start'], 'part' => $parts, 'parts' => $parts]);
        db_begin();
        try {
            // renamed, not dropped: dropping a table makes SQLite read every page of it, which for the 18 GB of held
            // rows, scattered over spinning disks, took hours with the site still down. The old ones are emptied
            // a slice at a time in the background once the site is back (inv_trash_clear).
            $p->exec('DROP TABLE IF EXISTS inv_trash_old');   // left over only if a clear-out was never started
            $p->exec('DROP TABLE IF EXISTS inv_trash_hold');
            $p->exec('ALTER TABLE inv RENAME TO inv_trash_old');
            $p->exec('ALTER TABLE inv_new RENAME TO inv');
            $p->exec('ALTER TABLE inv_hold RENAME TO inv_trash_hold');
            db_q("DELETE FROM kv WHERE k = 'inv_merge'");
            db_commit();
        } catch (Throwable $e) { db_rollback(); throw $e; }
        inv_merge_note(null);
        db_wal_tend(true);
        srv_note(sprintf('Downtime import: %s pilot rows put in order in %.0f min', number_format((int)$st['rows']), (microtime(true) - $t) / 60));
        return true;
    }
    do {
        $lo = db_val('SELECT MIN(rowid) FROM inv_hold');
        if ($lo === null) { $p->exec('DROP TABLE IF EXISTS inv_hold'); inv_merge_note(null); return true; }
        $hi = (int)$lo + 199999;
        db_begin();
        try {
            db_q('INSERT OR IGNORE INTO inv (eid, kid, r) SELECT eid, kid, r FROM inv_hold WHERE rowid BETWEEN ? AND ? ORDER BY 1, 2, 3', [(int)$lo, $hi]);
            db_q('DELETE FROM inv_hold WHERE rowid BETWEEN ? AND ?', [(int)$lo, $hi]);
            db_commit();
        } catch (Throwable $e) { db_rollback(); throw $e; }
        db_wal_tend();
        db_yield(200);
    } while (microtime(true) < $until);
    return false;
}

/* ---------- a worker: one day into chunk files ---------- */
function hist_work_day(string $day): int {
    gc_disable();
    $GLOBALS['WL_STAT_HOLD'] = true;   // counts go in the chunk files, never straight into the database
    $tmp = WL_ROOT . '/data/history'; $dir = hist_par_dir();
    $lk = fopen("$dir/$day.lock", 'c');
    if (!flock($lk, LOCK_EX | LOCK_NB)) return 0;   // another worker has this day
    @unlink("$dir/$day.done");
    // prices for every type, once: valuing reads them hundreds of thousands of times
    $GLOBALS['WL_PRICE_MAP'] = [];
    foreach (db_all('SELECT type_id, price FROM prices') as $r) $GLOBALS['WL_PRICE_MAP'][(int)$r['type_id']] = (float)$r['price'];
    $got = hist_fetch_wait($tmp, $day, microtime(true) + 900);
    if ($got === 'none') { file_put_contents("$dir/$day.done", json_encode(['chunks' => 0, 'kills' => 0])); return 0; }
    if ($got !== 'ok') { file_put_contents("$dir/$day.fail", $got); return 0; }
    $file = "$tmp/$day.tar.bz2";
    $buf = []; $n = 0; $kills = 0;
    $emit = function () use (&$buf, &$n, &$kills, $dir, $day) {
        $n++;
        $c = hist_work_chunk($buf);
        $kills += count($c['rows']);
        $f = sprintf('%s/%s.%04d', $dir, $day, $n);
        file_put_contents("$f.part", serialize($c)); rename("$f.part", $f);
        $buf = [];
    };
    $read = hist_tar_each($file, 0, function ($name, $json) use (&$buf, $emit) {
        $km = json_decode($json, true);
        if (is_array($km) && isset($km['killmail_id']) && !empty($km['victim']) && !empty($km['killmail_time'])) {
            if (empty($km['_hash']) && preg_match('/([0-9a-f]{40})/', basename($name), $m)) $km['_hash'] = $m[1];
            $buf[] = $km;
        } else $buf[] = null;   // keeps the chunks the same however often the day is read
        if (count($buf) >= HIST_CHUNK) $emit();
        return true;
    });
    if ($read === null) { @unlink($file); file_put_contents("$dir/$day.fail", 'unreadable archive'); return 0; }
    if ($buf) $emit();
    file_put_contents("$dir/$day.done", json_encode(['chunks' => $n, 'kills' => $kills]));
    return $kills;
}

/** Everything the writer needs for these mails, mails already stored left out. */
function hist_work_chunk(array $kms): array {
    global $STAT_BUF;
    $GLOBALS['WL_STAT_HOLD'] = true;
    $kms = array_values(array_filter($kms));
    $have = [];
    foreach (array_chunk(array_map(fn($k) => (int)$k['killmail_id'], $kms), 900) as $ids)
        foreach (db_all('SELECT id FROM killmails WHERE id IN (' . implode(',', $ids) . ')') as $r) $have[(int)$r['id']] = 1;
    $todo = [];
    foreach ($kms as $km) if (!isset($have[(int)$km['killmail_id']])) $todo[(int)$km['killmail_id']] = $km;
    ksort($todo);
    $STAT_BUF = [];
    $packs = []; $rows = []; $inv = [];
    foreach (array_chunk($todo, PACK_SIZE, true) as $group) {
        $bodies = [];
        foreach ($group as $id => $km) {
            $bodies[] = km_pack_body($km);
            $players = 0; foreach ($km['attackers'] ?? [] as $a) if (!empty($a['character_id'])) $players++;
            [$hull, $fit, $drop, $dest] = km_value($km);
            $m = ['hash' => (string)($km['_hash'] ?? ''), 'value' => $drop + $dest, 'fitted' => $fit, 'dropped' => $drop, 'destroyed' => $dest,
                'points' => 0, 'solo' => $players === 1 ? 1 : 0, 'npc' => $players === 0 ? 1 : 0, 'public' => 1, 'src' => 'everef', 'keep' => 1];
            $r = km_row($km, $m);
            $rows[] = array_map(fn($c) => $r[$c] ?? null, array_slice(KM_COLS, 0, -1));
            foreach (inv_rows($km) as [$eid, $role]) { $inv[] = $eid; $inv[] = $id; $inv[] = $role; }
            stat_add($km, $m);
        }
        $data = count($bodies) > 1 ? gzdeflate(vint(count($bodies)) . implode('', array_map(fn($b) => vint(strlen($b)), $bodies)) . implode('', $bodies), 6) : null;
        $packs[] = [$data, array_keys($group), $data === null ? km_pack(reset($group)) : null];
    }
    $stat = $STAT_BUF; $STAT_BUF = [];
    // in the order they're kept on disk (inv by pilot or corp, stat by month, kind and id): the writer then goes through
    // each table front to back once, instead of jumping all over a database much bigger than memory. Sorting is the
    // workers' job: they have CPU to spare, the writer doesn't
    $tri = []; for ($i = 0, $m = count($inv); $i < $m; $i += 3) $tri[] = [$inv[$i], $inv[$i + 1], $inv[$i + 2]];
    usort($tri, fn($a, $b) => $a[0] <=> $b[0] ?: $a[1] <=> $b[1] ?: $a[2] <=> $b[2]);
    $inv = []; foreach ($tri as $t) { $inv[] = $t[0]; $inv[] = $t[1]; $inv[] = $t[2]; }
    ksort($stat, SORT_NATURAL);
    return ['packs' => $packs, 'rows' => $rows, 'inv' => $inv, 'stat' => $stat];
}

/* ---------- the writer ---------- */
/** Insert one chunk in one transaction. Returns how many mails went in. */
function hist_par_apply(array $c): int {
    if (!$c['rows']) { if ($c['stat']) { db_begin(); try { hist_par_stat($c['stat']); db_commit(); } catch (Throwable $e) { db_rollback(); throw $e; } } return 0; }
    $p = db();
    $verb = db_is_sqlite() ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
    // anything stored since the worker looked (the live feed, a lookup) stays as it is
    $ids = array_map(fn($r) => (int)$r[0], $c['rows']);
    $have = [];
    foreach (array_chunk($ids, 900) as $ch) foreach (db_all('SELECT id FROM killmails WHERE id IN (' . implode(',', $ch) . ')') as $r) $have[(int)$r['id']] = 1;
    $T = &$GLOBALS['WL_PAR_T']; $T ??= []; $tt = microtime(true);
    db_begin();
    $T['lock'] = ($T['lock'] ?? 0) + microtime(true) - $tt; $tt = microtime(true);
    try {
        $raw = [];
        $pk = $p->prepare('INSERT INTO packs (data) VALUES (?)');
        foreach ($c['packs'] as [$data, $kids, $single]) {
            if ($data === null) { $raw[$kids[0]] = $single; continue; }
            $pk->execute([$data]);
            $pid = (int)$p->lastInsertId();
            foreach ($kids as $i => $kid) $raw[$kid] = "\x03" . vint($pid) . vint($i);
        }
        $cols = implode(',', KM_COLS); $ph = '(' . implode(',', array_fill(0, count(KM_COLS), '?')) . ')';
        $n = 0;
        foreach (array_chunk($c['rows'], 40) as $ch) {
            $args = [];
            foreach ($ch as $r) { if (isset($have[(int)$r[0]])) continue; array_push($args, ...$r); $args[] = $raw[(int)$r[0]]; $n++; }
            if ($args) $p->prepare("$verb INTO killmails ($cols) VALUES " . implode(',', array_fill(0, count($args) / count(KM_COLS), $ph)))->execute($args);
        }
        // who was on each kill: during a downtime import, onto the end of inv_hold (see inv_hold_on)
        $into = "$verb INTO inv";
        if (inv_hold_on()) { inv_hold_make(); $into = 'INSERT INTO inv_hold'; }
        $inv = $c['inv']; $args = []; $k = 0;
        $put = function () use (&$args, &$k, $p, $into) { if ($k) $p->prepare("$into (eid, kid, r) VALUES " . implode(',', array_fill(0, $k, '(?,?,?)')))->execute($args); $args = []; $k = 0; };
        for ($i = 0, $m = count($inv); $i < $m; $i += 3) {
            if (isset($have[$inv[$i + 1]])) continue;
            $args[] = $inv[$i]; $args[] = $inv[$i + 1]; $args[] = $inv[$i + 2];
            if (++$k === 300) $put();
        }
        $put();
        $T['rows'] = ($T['rows'] ?? 0) + microtime(true) - $tt; $tt = microtime(true);
        hist_par_stat($c['stat']);
        $T['stats'] = ($T['stats'] ?? 0) + microtime(true) - $tt; $tt = microtime(true);
        db_commit();
        $T['commit'] = ($T['commit'] ?? 0) + microtime(true) - $tt;
    } catch (Throwable $e) { db_rollback(); throw $e; }
    return $n;
}
function hist_par_stat(array $buf): void {
    global $STAT_BUF;
    $STAT_BUF = $buf;
    stat_flush();
}

/**
 * The writer's real cost on a big database is reading: every mail adds a dozen rows to inv, each in a different place
 * (it's ordered by pilot), and every page it lands on has to come off the disk the first time. Reading the whole
 * database file through once, start to end, is quick (it's one long read, not millions of small ones) and leaves it
 * in the machine's memory, so after a few minutes the inserts stop waiting on the disk. A worker does it (--warm)
 * when a downtime import starts, if there's memory for it; the writer carries on meanwhile.
 */
function hist_warm(): void {
    $db = preg_replace('/^sqlite:/', '', (string)cfg('db_dsn'));
    $t = microtime(true); $n = 0;
    foreach ([$db, "$db-wal"] as $f) {
        $h = @fopen($f, 'rb');
        if (!$h) continue;
        while (!feof($h)) { $b = fread($h, 16 << 20); if ($b === false || $b === '') break; $n += strlen($b); }
        fclose($h);
    }
    echo gmdate('H:i:s'), sprintf(" database read into memory: %.1f GB in %.0f s\n", $n / 1073741824, microtime(true) - $t);
}
function hist_warm_start(): void {
    // every time a run starts (at most every 10 minutes): Windows drops files from memory when it needs the room,
    // and on spinning disks a database read back a page at a time is the slowest thing the import can do
    if (!db_is_sqlite() || (int)kv_get('hist_warm_at', 0) > time() - 600) return;
    $size = (int)@filesize(preg_replace('/^sqlite:/', '', (string)cfg('db_dsn')));
    $ram = sys_ram_mb();
    $log = hist_par_dir() . '/workers.log';
    if ($ram && $size / 1048576 > $ram * 0.6) {   // wouldn't fit: it would only push other things out
        @file_put_contents($log, gmdate('H:i:s') . sprintf(" database not read into memory: %.1f GB is more than 60%% of the %.0f GB here\n", $size / 1073741824, $ram / 1024), FILE_APPEND);
        return;
    }
    kv_set('hist_warm_at', time());
    @file_put_contents($log, gmdate('H:i:s') . sprintf(" reading the database (%.1f GB) into memory…\n", $size / 1073741824), FILE_APPEND);
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $p = @proc_open([PHP_BINARY, WL_ROOT . '/src/jobs/histwork.php', '--warm'], [0 => ['file', $null, 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, WL_ROOT);
    if (is_resource($p)) $GLOBALS['WL_WARM'] = $p;   // left to run; it ends by itself
}

/*
 * The checkpointer: copying the write-ahead log into the database file (a checkpoint) took the writer about 3 s in
 * every 7. SQLite lets another connection do it while the writer carries on adding to the log, so during a downtime
 * import a process of its own does it, every second or so, and the writer never stops for it (db_wal_tend only
 * steps in if the log gets past 1 GB). It stops by itself when the run it was started for ends or the downtime does.
 */
function hist_ckpt_file(): string { return hist_par_dir() . '/checkpointer'; }
function hist_ckpt_alive(): bool { clearstatcache(true, hist_ckpt_file()); return @filemtime(hist_ckpt_file()) >= time() - 30; }
function hist_ckpt_start(float $until): void {
    if (!db_is_sqlite()) return;
    // running already? Its lock says so (a stopped one's heartbeat file can still look fresh)
    $lk = @fopen(hist_par_dir() . '/checkpointer.lock', 'c');
    if ($lk && !flock($lk, LOCK_EX | LOCK_NB)) { fclose($lk); return; }
    if ($lk) { flock($lk, LOCK_UN); fclose($lk); }
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'; $log = hist_par_dir() . '/workers.log';
    $p = @proc_open([PHP_BINARY, WL_ROOT . '/src/jobs/histwork.php', '--ckpt', (string)(int)($until + 30)], [0 => ['file', $null, 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, WL_ROOT);
    if (is_resource($p)) $GLOBALS['WL_CKPT'] = $p;   // left to run; it ends by itself
}
function hist_ckpt_run(int $until): void {
    $lk = fopen(hist_par_dir() . '/checkpointer.lock', 'c');
    if (!flock($lk, LOCK_EX | LOCK_NB)) return;   // one at a time
    $p = db();
    $p->exec('PRAGMA synchronous = OFF');   // like the writer: the operating system writes it out moments later
    $p->exec('PRAGMA busy_timeout = 0');    // never waits: anything in the way, it tries again half a second later
    $wal = preg_replace('/^sqlite:/', '', (string)cfg('db_dsn')) . '-wal';
    $n = 0; $took = 0.0; $since = time(); $chk = 0; $resets = 0; $failed = 0; $big = 0;
    echo gmdate('H:i:s'), " checkpointer started\n";
    while (time() < $until) {
        @touch(hist_ckpt_file());
        if (time() - $chk >= 10) { $chk = time(); dt_get(true); if (!dt_import()) break; }
        clearstatcache(true, $wal);
        $w = (int)@filesize($wal); $big = max($big, $w);
        if ($w > 33554432) {
            $t = microtime(true);
            $r = null;
            try { $r = $p->query('PRAGMA wal_checkpoint(PASSIVE)')->fetch(PDO::FETCH_NUM); $n++; } catch (Throwable $e) {}
            @touch(hist_ckpt_file());
            // the log only starts over once all of it is in the database and nothing is reading it: past 768 MB, once
            // it's all copied, try (a moment's wait at most: it holds the writer up while it waits)
            if ($w > 805306368 && $r && (int)$r[0] === 0 && (int)$r[1] === (int)$r[2]) {
                $p->exec('PRAGMA busy_timeout = 1000');
                try { $r = $p->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetch(PDO::FETCH_NUM); if ((int)$r[0]) $failed++; else $resets++; } catch (Throwable $e) { $failed++; }
                $p->exec('PRAGMA busy_timeout = 0');
            }
            $took += microtime(true) - $t;
        }
        if (time() - $since >= 600) {
            clearstatcache(true, $wal);
            echo gmdate('H:i:s'), sprintf(" checkpointer: %d checkpoints in the last %d min (%.0f s), log started over %d times, %d tries found it still being read; log now %.0f MB, largest %.0f MB\n",
                $n, round((time() - $since) / 60), $took, $resets, $failed, (int)@filesize($wal) / 1048576, $big / 1048576);
            $n = 0; $took = 0.0; $since = time(); $resets = 0; $failed = 0; $big = 0;
        }
        usleep(500000);
    }
    @unlink(hist_ckpt_file());
}

/** Start a worker on a day (unless one has it already). */
function hist_par_spawn(string $day) {
    $dir = hist_par_dir();
    $lk = @fopen("$dir/$day.lock", 'c');
    if ($lk && !flock($lk, LOCK_EX | LOCK_NB)) { fclose($lk); return true; }   // already running (from an earlier run, say)
    if ($lk) { flock($lk, LOCK_UN); fclose($lk); }
    @unlink("$dir/$day.fail");
    $cmd = [PHP_BINARY, '-d', 'memory_limit=2048M', '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=tracing', '-d', 'opcache.jit_buffer_size=64M', WL_ROOT . '/src/jobs/histwork.php', $day];
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $log = WL_ROOT . '/data/history/work/workers.log';
    $p = @proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, WL_ROOT, getenv() + ['WL_JIT' => '1']);
    return is_resource($p) ? $p : null;
}
function hist_par_running($p, string $day = ''): bool {
    if (is_resource($p)) return proc_get_status($p)['running'];
    if ($p !== true) return false;
    // started by an earlier run: running while it holds its lock
    $lk = @fopen(hist_par_dir() . "/$day.lock", 'c');
    if (!$lk) return false;
    $free = flock($lk, LOCK_EX | LOCK_NB);
    if ($free) flock($lk, LOCK_UN);
    fclose($lk);
    return !$free;
}

/** Work through days with workers until $until. Returns the state. */
function hist_run_par(float $until): array {
    $s = hist_state();
    if (!$s['enabled'] || $s['paused']) return $s;
    $dir = hist_par_dir();
    $W = hist_par_workers();
    $s['cursor'] ??= gmdate('Y-m-d', time() - 86400);
    $recent = gmdate('Y-m-d', time() - (ROLL_DAYS + 1) * 86400);
    $procs = []; $t0 = microtime(true); $k0 = $s['kills']; $saved = 0; $fails = [];
    unset($s['pchunk']);
    hist_warm_start();
    hist_ckpt_start($until);
    try {
        $chk = time();
        while (microtime(true) < $until) {
            // downtime over (ended in Site admin, or its end time came): stop, so the page indexes go back now
            if (time() - $chk >= 10) { $chk = time(); dt_get(true); if (!dt_import()) break; }
            $day = $s['cursor'];
            if ($day < $s['from']) { $s['day'] = null; break; }
            if ($day > $recent) {   // the last couple of weeks: one at a time, with the front page counters
                hist_save($s);
                $s = hist_run(min($until, microtime(true) + 60));
                if (($s['cursor'] ?? '') > $recent && ($s['error'] ?? null)) break;
                continue;
            }
            $totals = hist_totals();
            $key = str_replace('-', '', $day);
            if ($totals && $key <= max(array_keys($totals)) && empty($totals[$key])) { $s = hist_advance($s, $day, 0); continue; }
            // keep the workers busy: this day and the next ones
            $want = array_merge([$day], hist_next_days($day, $s['from'], $totals, $W - 1));
            foreach ($want as $d) {
                if (is_file("$dir/$d.done") || hist_par_running($procs[$d] ?? null, $d)) continue;
                if (is_file("$dir/$d.fail")) {
                    $fails[$d] = ($fails[$d] ?? 0) + 1;
                    if ($fails[$d] > 3) { $s['error'] = "Could not import $d: " . trim((string)@file_get_contents("$dir/$d.fail")) . '. Will retry.'; $s['errorAt'] = time(); hist_save($s); break 2; }
                }
                if (isset($procs[$d]) && is_resource($procs[$d])) proc_close($procs[$d]);
                $procs[$d] = hist_par_spawn($d);
                if ($procs[$d] === null) { $s['error'] = 'Could not start an import worker (proc_open).'; $s['errorAt'] = time(); hist_save($s); break 2; }
            }
            $s['day'] = $day;
            live_spool_drain(microtime(true) + 5);   // the live kills the feed kept for us go in first
            // this day's chunks, in order, as they come
            // (whatever chunks are there, lowest first: each stands on its own, and one written twice adds nothing twice)
            $did = false;
            $chunks = array_filter(glob("$dir/$day.0*") ?: [], fn($f) => preg_match('/\.\d{4}$/', $f));
            sort($chunks);
            foreach ($chunks as $f) {
                $ta = microtime(true);
                $c = @unserialize((string)file_get_contents($f));
                if (!is_array($c)) continue;
                $tr = microtime(true) - $ta;
                $GLOBALS['WL_PAR_T'] = [];
                $got = hist_par_apply($c);
                $s['kills'] += $got;
                @unlink($f); $did = true;
                $ty = microtime(true);
                db_yield(0);   // the live feed goes first
                // where the writer's time goes, for each chunk (workers.log)
                $T = $GLOBALS['WL_PAR_T'];
                @file_put_contents("$dir/workers.log", gmdate('H:i:s') . sprintf(" wrote %s: %d kills in %.1f s (read %.1f, wait for lock %.1f, rows %.1f, counts %d in %.1f, commit %.1f, then feed and log %.1f)\n",
                    basename($f), $got, microtime(true) - $ta, $tr, $T['lock'] ?? 0, $T['rows'] ?? 0, count($c['stat']), $T['stats'] ?? 0, $T['commit'] ?? 0, microtime(true) - $ty), FILE_APPEND);
                if (time() - $saved >= 5) { $saved = time(); hist_par_rate($s, $t0, $k0); hist_save($s); }
                if (microtime(true) >= $until) break 2;
            }
            $done = is_file("$dir/$day.done") ? json_decode((string)@file_get_contents("$dir/$day.done"), true) : null;
            if ($done && !$did && !array_filter(glob("$dir/$day.0*") ?: [], fn($f) => preg_match('/\.\d{4}$/', $f))) {
                foreach (glob("$dir/$day.*") ?: [] as $f) if (!str_ends_with($f, '.lock')) @unlink($f);
                @unlink("$dir/$day.lock"); @unlink(WL_ROOT . "/data/history/$day.tar.bz2");
                $s = hist_advance($s, $day, (int)$done['kills']);
                continue;
            }
            if (!$did) usleep(25000);
        }
    } finally {
        // workers left running finish their day; the next run picks up their chunks
        foreach ($procs as $p) if (is_resource($p) && !proc_get_status($p)['running']) proc_close($p);
        hist_par_rate($s, $t0, $k0);
        hist_save($s);
    }
    return $s;
}
function hist_par_rate(array &$s, float $t0, int $k0): void {
    $dt = microtime(true) - $t0;
    if ($dt > 5 && $s['kills'] > $k0) { $r = ($s['kills'] - $k0) / $dt; $s['rate'] = $s['rate'] ? round($s['rate'] * .5 + $r * .5, 1) : round($r, 1); }
}
