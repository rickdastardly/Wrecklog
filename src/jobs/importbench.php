<?php
// php cron/importbench.php — times the history import's saves on a copy of this server's database, a few different
// ways, to find what makes them slow here. Changes nothing: it works on data/bench/*.sqlite and deletes them after.
require __DIR__ . '/../bootstrap.php';
if (PHP_SAPI !== 'cli') exit("Run from the command line.\n");
@set_time_limit(0); gc_disable(); ini_set('memory_limit', '4096M');
if (!db_is_sqlite()) exit("This test is for SQLite.\n");

// one prepared chunk to save (the import's workers leave them in data/history/work): from the oldest day there, the
// last the import will get to, so the copy surely doesn't have its mails yet
$chunks = array_filter(glob(WL_ROOT . '/data/history/work/*.0*') ?: [], fn($f) => preg_match('/\.\d{4}$/', $f));
sort($chunks);
$pick = null; $pickN = 0;
foreach ($chunks as $f) { $c = @unserialize((string)file_get_contents($f)); if (is_array($c) && ($n = count($c['rows'])) >= 2000) { $pick = $c; $pickN = $n; break; } }
if (!$pick) exit("No prepared chunk to test with: let the import run a minute first (data/history/work).\n");
echo "Testing with $pickN mails, " . count($pick['inv']) / 3 . " index rows and " . count($pick['stat']) . " counts.\n";

$src = preg_replace('/^sqlite:/', '', (string)cfg('db_dsn'));
$dir = WL_ROOT . '/data/bench'; @mkdir($dir, 0775, true);
$base = "$dir/base.sqlite"; @unlink($base);
echo "Copying the database (", round(filesize($src) / 1073741824, 1), " GB)… ";
$t = microtime(true);
db()->exec("VACUUM INTO '" . str_replace("'", "''", $base) . "'");
printf("%.0f s\n\n", microtime(true) - $t);

// the chunk's mails are new to the copy as long as the copy doesn't have them yet
$ids = array_map(fn($r) => (int)$r[0], $pick['rows']);

$run = function (string $name, array $pragmas, bool $dropIdx = false, bool $feed = false) use ($base, $dir, $pick) {
    $f = "$dir/run.sqlite";
    foreach (['', '-wal', '-shm'] as $x) @unlink("$f$x");
    copy($base, $f);
    $p = new PDO("sqlite:$f", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $p->exec('PRAGMA journal_mode = WAL'); $p->exec('PRAGMA busy_timeout = 60000'); $p->exec('PRAGMA temp_store = MEMORY');
    foreach ($pragmas as $k => $v) $p->exec("PRAGMA $k = $v");
    if ($dropIdx) foreach (array_keys(DB_LATE_INDEXES) as $ix) $p->exec("DROP INDEX IF EXISTS $ix");
    $fp = null;
    if ($feed) {   // another process saving something every second, like the live feed does
        $fp = proc_open([PHP_BINARY, '-r', '$p = new PDO("sqlite:' . addslashes($f) . '"); $p->exec("PRAGMA busy_timeout = 60000"); for ($i = 0; $i < 600; $i++) { $p->exec("INSERT OR REPLACE INTO kv (k, v) VALUES (\'benchfeed\', \'$i\')"); usleep(1000000); }'],
            [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r']], $pipes);
        usleep(1500000);
    }
    $T = []; $t0 = $tt = microtime(true);
    $lap = function (string $k) use (&$T, &$tt) { $T[$k] = microtime(true) - $tt; $tt = microtime(true); };
    $p->exec('BEGIN IMMEDIATE'); $lap('lock');
    $raw = []; $pk = $p->prepare('INSERT INTO packs (data) VALUES (?)');
    foreach ($pick['packs'] as [$data, $kids, $single]) {
        if ($data === null) { $raw[$kids[0]] = $single; continue; }
        $pk->execute([$data]); $pid = (int)$p->lastInsertId();
        foreach ($kids as $i => $kid) $raw[$kid] = "\x03" . vint($pid) . vint($i);
    }
    $lap('packs');
    $cols = implode(',', KM_COLS); $ph = '(' . implode(',', array_fill(0, count(KM_COLS), '?')) . ')';
    foreach (array_chunk($pick['rows'], 40) as $ch) {
        $args = []; foreach ($ch as $r) { array_push($args, ...$r); $args[] = $raw[(int)$r[0]]; }
        $p->prepare("INSERT OR IGNORE INTO killmails ($cols) VALUES " . implode(',', array_fill(0, count($ch), $ph)))->execute($args);
    }
    $lap('killmails');
    $inv = $pick['inv'];
    foreach (array_chunk($inv, 900) as $ch) $p->prepare('INSERT OR IGNORE INTO inv (eid, kid, r) VALUES ' . implode(',', array_fill(0, count($ch) / 3, '(?,?,?)')))->execute($ch);
    $lap('inv');
    $sc = implode(', ', STAT_COLS);
    $st = $p->prepare("INSERT INTO stat (p, kind, eid, $sc) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT(p, kind, eid) DO UPDATE SET " . implode(', ', array_map(fn($c) => "$c = $c + excluded.$c", STAT_COLS)));
    foreach ($pick['stat'] as $key => $row) { [$a, $b, $c] = explode(':', $key); $st->execute([(int)$a, (int)$b, (int)$c, ...$row]); }
    $lap('counts');
    $p->exec('COMMIT'); $lap('commit');
    $all = microtime(true) - $t0;
    if ($fp) { proc_terminate($fp); proc_close($fp); }
    $p = null;
    printf("%-46s %6.1f s  %6.0f mails/s   (packs %.1f, killmails %.1f, inv %.1f, counts %.1f, commit %.1f)\n", $name, $all, count($pick['rows']) / $all, $T['packs'], $T['killmails'], $T['inv'], $T['counts'], $T['commit']);
};

$now = ['cache_size' => -16777216, 'mmap_size' => 268435456, 'synchronous' => 'OFF', 'wal_autocheckpoint' => 0];
$run('1. as the import runs now', $now);
$run('2. no memory-mapped reads (mmap 0)', ['mmap_size' => 0] + $now);
$run('3. memory-mapped reads, 8 GB', ['mmap_size' => 8589934592] + $now);
$run('4. smaller cache (2 GB)', ['cache_size' => -2097152] + $now);
$run('5. without the three page indexes', $now, true);
$run('6. with another process saving every second', $now, false, true);
$run('7. the usual settings (sync on, checkpoints)', ['cache_size' => -2000, 'mmap_size' => 268435456, 'synchronous' => 'NORMAL', 'wal_autocheckpoint' => 1000]);
foreach (glob("$dir/*") as $f) @unlink($f);
@rmdir($dir);
echo "\nDone (the copies are deleted). Send this to whoever is looking into it.\n";
