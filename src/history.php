<?php
/* Full killmail history, from EVE Ref's daily archives (data.everef.net/killmails).
   Each archive is one day of ESI killmails. We work backwards from yesterday to history_from,
   one day at a time, so recent history is there first. Safe to stop and restart at any point. */

const EVEREF = 'https://data.everef.net/killmails';

function hist_state(): array {
    $s = kv_get('hist', []);
    $from = (string)cfg('history_from', '2007-12-05');
    return $s + ['enabled' => (bool)cfg('history_import', true), 'paused' => false, 'from' => $from, 'cursor' => null,
        'newest' => null, 'oldest' => null, 'days' => 0, 'kills' => 0, 'error' => null, 'errorAt' => 0, 'day' => null, 'at' => 0, 'fast' => false, 'pos' => 0, 'rate' => null];
}
function hist_save(array $s): void {
    kv_set('hist', $s);
    static $prog = 0;   // the downtime page's copy of the progress (dt_progress), every few seconds
    if (time() - $prog >= 5) { $prog = time(); dt_progress($s); }
    // a long fast-import run still counts as the history job checking in
    static $beat = 0;
    if (PHP_SAPI === 'cli' && time() - $beat >= 30) { $beat = time(); kv_set('cron_history_at', $beat); }
}

/** How this server can unpack .tar.bz2: PHP's Phar with bz2, or the tar command. */
function hist_extractor(): ?string {
    if (class_exists('PharData') && extension_loaded('bz2')) return 'phar';
    if (function_exists('proc_open') && !in_array('proc_open', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) {
        $p = @proc_open(['tar', '--version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (is_resource($p)) { $out = stream_get_contents($pipes[1]); proc_close($p); if ($out) return 'tar'; }
    }
    return null;
}

function hist_extract(string $file, string $dir, string $how): bool {
    @mkdir($dir, 0775, true);
    if ($how === 'phar') {
        try { (new PharData($file))->extractTo($dir, null, true); return true; }
        catch (Throwable $e) { wl_log('history: phar could not unpack ' . basename($file) . ': ' . $e->getMessage()); return false; }
    }
    $p = proc_open(['tar', '-xjf', $file, '-C', $dir], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) return false;
    $err = stream_get_contents($pipes[2]);
    $code = proc_close($p);
    if ($code !== 0) wl_log('history: tar failed on ' . basename($file) . ': ' . trim($err));
    return $code === 0;
}

/**
 * Read a day's .tar.bz2 straight from the archive, without unpacking thousands of small files to disk first (slow on
 * Windows, where every new file is scanned). Calls $fn(name, json) for each killmail file after the first $skip; $fn
 * returns false to stop. Returns how many killmail files were passed over or handled, or null when the archive can't be read.
 */
function hist_tar_each(string $file, int $skip, callable $fn): ?int {
    // PHP's bz2 extension reads it directly; without it, the bzip2 command decompresses it into a pipe
    $proc = null;
    if (extension_loaded('bz2')) $h = @fopen('compress.bzip2://' . $file, 'rb');
    else {
        $proc = hist_can_pipe() ? @proc_open(['bzip2', '-dc', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes) : null;
        $h = is_resource($proc) ? $pipes[1] : null;
    }
    if (!$h) return null;
    $read = function (int $n) use ($h): ?string {
        $buf = '';
        while (strlen($buf) < $n) { $c = fread($h, $n - strlen($buf)); if ($c === false || $c === '') return null; $buf .= $c; }
        return $buf;
    };
    $i = 0; $long = null;
    try {
        while (true) {
            $hdr = $read(512);
            if ($hdr === null) return $i ? $i : null;
            if (trim($hdr, "\0") === '') return $i;   // end of archive
            $size = (int)octdec(trim(substr($hdr, 124, 12), " \0"));
            $type = $hdr[156];
            $name = $long ?? rtrim(substr($hdr, 0, 100), "\0");
            $long = null;
            if (substr($hdr, 257, 5) === 'ustar' && ($pre = rtrim(substr($hdr, 345, 155), "\0")) !== '' && $name === rtrim(substr($hdr, 0, 100), "\0")) $name = "$pre/$name";
            $data = $size ? $read($size) : '';
            if ($data === null) return null;
            if ($size % 512 && $read(512 - $size % 512) === null) return null;
            if ($type === 'L') { $long = rtrim($data, "\0"); continue; }   // GNU long name for the next entry
            if (($type !== '0' && $type !== "\0") || !str_ends_with($name, '.json')) continue;
            if ($i++ < $skip) continue;
            if ($fn($name, $data) === false) return $i;
        }
    } finally { fclose($h); if (is_resource($proc)) { @fclose($pipes[2]); proc_terminate($proc); proc_close($proc); } }
}
/** Can this server read an archive as a stream: PHP's bz2 extension, or the bzip2 command? */
function hist_can_pipe(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    if (extension_loaded('bz2')) return $ok = true;
    if (!function_exists('proc_open') || in_array('proc_open', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) return $ok = false;
    $p = @proc_open(['bzip2', '--help'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) return $ok = false;
    stream_get_contents($pipes[1]); $e = stream_get_contents($pipes[2]); proc_close($p);
    return $ok = stripos($e, 'bzip2') !== false;
}

/** Day counts from EVE Ref, cached for a day: ['20071205' => 107, ...] */
function hist_totals(): array {
    static $failed = 0;
    $c = kv_get('hist_totals');
    if ($c && $c['at'] > time() - 86400) return $c['d'];
    if ($failed > time() - 600) return $c['d'] ?? [];   // EVE Ref didn't answer: ask again in 10 minutes, not for every day
    $j = http_json('GET', EVEREF . '/totals.json', [], null, 30);
    if (!is_array($j)) { $failed = time(); return $c['d'] ?? []; }
    kv_set('hist_totals', ['at' => time(), 'd' => $j]);
    return $j;
}

/** Store a batch of ESI killmails in one transaction. Values come from Jita prices at each kill's date (prices.php). */
function hist_insert(array $kms): int {
    if (!$kms) return 0;
    prices_refresh();
    $ids = array_map(fn($k) => (int)$k['killmail_id'], $kms);
    $have = [];
    foreach (array_chunk($ids, 500) as $chunk) foreach (db_all('SELECT id FROM killmails WHERE id IN (' . implode(',', $chunk) . ')') as $r) $have[(int)$r['id']] = 1;
    $pdo = db(); $n = 0;
    // keep each transaction short (a quarter of a second), then let pages save what they need. Fast import takes
    // a second at a time and barely pauses: the site's pages still read freely, and saves wait their turn
    $fast = !empty($GLOBALS['WL_HIST_FAST']);
    $slice = $fast ? 1.0 : 0.25; $pause = $fast ? 10 : 40;
    if (!empty($GLOBALS['WL_HIST_MAX'])) { $slice = 2.0; $pause = 0; }   // downtime: nobody is waiting (bar the live feed, which still goes first)
    $level = $fast ? 6 : 9;   // packs: level 6 is about as small and a good deal quicker
    db_begin(); $t0 = microtime(true);
    try {
        // whole days arrive at once, so mails go in already packed, 32 to a pack in id order: no deflating each mail on
        // its own and then reading it back to pack it (that was a third of the work)
        $todo = [];
        foreach ($kms as $km) {
            $id = (int)$km['killmail_id'];
            if (!isset($have[$id]) && !empty($km['victim']) && !empty($km['killmail_time'])) $todo[$id] = $km;
        }
        ksort($todo);
        foreach (array_chunk($todo, PACK_SIZE, true) as $chunk) {
            // end the slice on time, or early when the live feed is waiting to save a kill
            if (($el = microtime(true) - $t0) > $slice || ($el > .02 && db_prio_wanted())) { stat_flush(); db_commit(); db_yield($pause); db_begin(); $t0 = microtime(true); }
            $raws = count($chunk) > 1 ? pack_bodies(array_map('km_pack_body', array_values($chunk)), $level) : [null];
            $i = 0;
            foreach ($chunk as $km) {
                $raw = $raws[$i++];
                $players = 0; foreach ($km['attackers'] ?? [] as $a) if (!empty($a['character_id'])) $players++;
                [$hull, $fit, $drop, $dest] = km_value($km);
                $m = ['hash' => (string)($km['_hash'] ?? ''), 'value' => $drop + $dest, 'fitted' => $fit, 'dropped' => $drop, 'destroyed' => $dest,
                    'points' => 0, 'solo' => $players === 1 ? 1 : 0, 'npc' => $players === 0 ? 1 : 0, 'public' => 1, 'src' => 'everef', 'keep' => 1];
                if ($raw !== null) $m['raw'] = $raw;
                if (km_put($km, $m)) $n++;
            }
        }
        stat_flush();
        db_commit();
    } catch (Throwable $e) { db_rollback(); throw $e; }
    db_yield($pause);
    return $n;
}

/** Work through days until $until. Returns the state. */
function hist_run(float $until): array {
    $s = hist_state();
    if (!$s['enabled'] || $s['paused']) return $s;
    $stream = hist_can_pipe();
    $how = $stream ? 'stream' : hist_extractor();
    if (!$how) { $s['error'] = 'This server cannot unpack .tar.bz2 files: it needs PHP\'s bz2 extension, or the tar command with proc_open allowed.'; $s['errorAt'] = time(); hist_save($s); return $s; }
    $tmp = WL_ROOT . '/data/history';
    @mkdir($tmp, 0775, true);
    $s['cursor'] ??= gmdate('Y-m-d', time() - 86400);
    $s['pos'] ??= 0;
    $batchN = !empty($GLOBALS['WL_HIST_MAX']) ? 2000 : (!empty($s['fast']) ? 400 : 200);
    $t0 = microtime(true); $k0 = $s['kills'];
    while (microtime(true) < $until) {
        $day = $s['cursor'];
        $redo = false;
        if ($day < $s['from']) {
            // reached the start date: the import is done, bar any days the gap check found short (hist_audit)
            if (empty($s['redo'])) { $s['day'] = null; break; }
            $day = $s['redo'][0]; $redo = true;
        }
        // how far into a day a run got is kept for that day only
        if (($s['posDay'] ?? null) !== $day) { $s['pos'] = 0; $s['posDay'] = $day; }
        $totals = hist_totals();
        $key = str_replace('-', '', $day);
        if ($totals && $key <= max(array_keys($totals)) && empty($totals[$key])) { $s = hist_day_done($s, $day, 0, $redo); hist_save($s); continue; }   // no kills that day
        // the next few days download while this one is stored
        $ahead = !empty($GLOBALS['WL_HIST_MAX']) ? 4 : 2;
        hist_prefetch($tmp, $redo ? array_slice($s['redo'], 1, $ahead) : hist_next_days($day, $s['from'], $totals, $ahead));
        $dir = "$tmp/$day";
        if ($stream && is_dir($dir)) hist_rmdir($dir);   // half-unpacked by an older version: read the archive again instead
        if ($stream || !is_dir($dir)) {
            $got = hist_fetch_wait($tmp, $day, $until, true);
            if ($got === 'none') { $s = hist_day_done($s, $day, 0, $redo); hist_save($s); continue; }
            if ($got === 'wait') break;
            if ($got !== 'ok') {
                // tried a few times over a few minutes and still not there: go on, and the gap check comes back to it
                $s['tries'] = ($s['tries'] ?? []) + [$day => 0]; $s['tries'][$day]++;
                if ($s['tries'][$day] >= 5) { wl_log("history: gave up on $day for now ($got)"); unset($s['tries'][$day]); $s = hist_day_done($s, $day, 0, $redo); hist_save($s); continue; }
                $s['error'] = "Could not download $day ($got). Will retry."; $s['errorAt'] = time(); hist_save($s); break;
            }
        }
        $s['day'] = $day; hist_save($s);
        $file = "$tmp/$day.tar.bz2";
        if ($stream) {
            // read the archive as a stream, storing in batches and remembering how far it got, so a run can stop anywhere
            $batch = []; $stored = 0; $out = false;
            $flush = function () use (&$batch, &$stored, &$s) { $stored += hist_insert(array_values(array_filter($batch, fn($k) => $k['killmail_id'] > 0))); $s['pos'] += count($batch); $batch = []; hist_save($s); };
            $n = hist_tar_each($file, (int)$s['pos'], function ($name, $json) use (&$batch, $batchN, $until, $flush, &$out) {
                $km = json_decode($json, true);
                if (is_array($km) && isset($km['killmail_id'])) {
                    if (empty($km['_hash']) && preg_match('/([0-9a-f]{40})/', basename($name), $m)) $km['_hash'] = $m[1];
                    $batch[] = $km;
                } else $batch[] = ['killmail_id' => 0];   // keeps the count of files read right
                if (count($batch) >= $batchN) { $flush(); hist_pump(); if (microtime(true) >= $until) { $out = true; return false; } }
                return true;
            });
            if ($batch) $flush();
            $s['kills'] += $stored;
            if ($n === null) { @unlink($file); $s['pos'] = 0; $s['error'] = "Could not read the archive for $day. Will download it again."; $s['errorAt'] = time(); hist_save($s); break; }
            if ($out) { hist_save($s); break; }   // out of time mid-day; carry on next run
        } else {
            if (!is_dir($dir)) {
                $ok = hist_extract($file, $dir, $how);
                @unlink($file);
                if (!$ok) { hist_rmdir($dir); $s['error'] = "Could not unpack $day."; $s['errorAt'] = time(); hist_save($s); break; }
            }
            $files = [];
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) if (str_ends_with($f->getFilename(), '.json')) $files[] = $f->getPathname();
            $stored = 0; $left = false;
            foreach (array_chunk($files, $batchN) as $chunk) {   // short transactions, so the site never waits long on the database
                if (microtime(true) >= $until) { $left = true; break; }
                $batch = [];
                foreach ($chunk as $path) {
                    $km = json_decode((string)file_get_contents($path), true);
                    if (is_array($km) && isset($km['killmail_id'])) {
                        if (empty($km['_hash']) && preg_match('/([0-9a-f]{40})/', basename($path), $m)) $km['_hash'] = $m[1];
                        $batch[] = $km;
                    }
                }
                $stored += hist_insert($batch);
                foreach ($chunk as $path) @unlink($path);
                hist_pump();
            }
            $s['kills'] += $stored;
            if ($left) { hist_save($s); break; }
            hist_rmdir($dir);
        }
        @unlink($file);
        unset($s['tries'][$day]);
        $s = hist_day_done($s, $day, $stored, $redo);
        $s['error'] = null;
        hist_save($s);
    }
    // how fast it's going, for the admin page's estimate: killmails a second over this run, smoothed
    $dt = microtime(true) - $t0;
    if ($dt > 5 && $s['kills'] > $k0) { $r = ($s['kills'] - $k0) / $dt; $s['rate'] = $s['rate'] ? round($s['rate'] * .7 + $r * .3, 1) : round($r, 1); }
    $s['at'] = time();
    hist_save($s);
    return $s;
}

/** The days after $day (going back in time) that have kills, for downloading ahead. */
function hist_next_days(string $day, string $from, array $totals, int $n): array {
    $out = []; $d = $day;
    for ($i = 0; $i < 40 && count($out) < $n; $i++) {
        $d = gmdate('Y-m-d', strtotime("$d -1 day"));
        if ($d < $from) break;
        $k = str_replace('-', '', $d);
        if ($totals && $k <= max(array_keys($totals)) && empty($totals[$k])) continue;
        $out[] = $d;
    }
    return $out;
}

/* ---------- downloading days in the background, while others are stored ---------- */
function &hist_dl(): array { static $st = ['multi' => null, 'jobs' => []]; return $st; }

/** Start downloading these days, unless they're on disk or already coming. */
function hist_prefetch(string $tmp, array $days): void {
    if (getenv('WRECKLOG_FIXTURES') || !function_exists('curl_multi_init')) return;   // tests answer from files, one at a time
    $st = &hist_dl();
    $st['multi'] ??= curl_multi_init();
    foreach ($days as $day) {
        if (isset($st['jobs'][$day]) || is_file("$tmp/$day.tar.bz2") || is_file("$tmp/$day.none")) continue;
        $part = "$tmp/$day.tar.bz2.part";
        $fh = @fopen($part, 'wb');
        if (!$fh) continue;
        $ch = curl_init(EVEREF . '/' . substr($day, 0, 4) . "/killmails-$day.tar.bz2");
        curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_TIMEOUT => 300, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_USERAGENT => http_ua(), CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3]);
        curl_multi_add_handle($st['multi'], $ch);
        $st['jobs'][$day] = ['ch' => $ch, 'fh' => $fh, 'part' => $part, 'tmp' => $tmp];
    }
    hist_pump();
}

/** Move the background downloads along without waiting, and file away the finished ones. */
function hist_pump(): void {
    $st = &hist_dl();
    if (!$st['multi'] || !$st['jobs']) return;
    do { $r = curl_multi_exec($st['multi'], $running); } while ($r === CURLM_CALL_MULTI_PERFORM);
    while ($m = curl_multi_info_read($st['multi'])) {
        foreach ($st['jobs'] as $day => $j) if ($j['ch'] === $m['handle']) {
            $code = (int)curl_getinfo($j['ch'], CURLINFO_RESPONSE_CODE);
            fclose($j['fh']);
            curl_multi_remove_handle($st['multi'], $j['ch']); curl_close($j['ch']);
            if ($m['result'] === CURLE_OK && $code === 200 && filesize($j['part']) > 20) rename($j['part'], "{$j['tmp']}/$day.tar.bz2");
            else { @unlink($j['part']); if ($code === 404) @touch("{$j['tmp']}/$day.none"); }
            unset($st['jobs'][$day]);
        }
    }
}

/**
 * The day's archive, ready on disk: 'ok', 'none' (no archive that day), 'wait' (out of time) or why it failed.
 * $strict: a "not found" for a day EVE Ref's own counts say had kills is a failure to retry, not a day with none
 * (those days used to be passed over for good, leaving holes in the history).
 */
function hist_fetch_wait(string $tmp, string $day, float $until, bool $strict = false): string {
    $file = "$tmp/$day.tar.bz2";
    $none = function () use ($strict, $day): string {
        $n = $strict ? (int)(hist_totals()[str_replace('-', '', $day)] ?? 0) : 0;
        return $n > 0 ? "not found, though EVE Ref counts $n kills that day" : 'none';
    };
    if (is_file("$tmp/$day.none")) { @unlink("$tmp/$day.none"); return $none(); }
    if (is_file($file)) return 'ok';
    $st = &hist_dl();
    if (isset($st['jobs'][$day])) {
        // already coming: wait for it, up to the end of this run
        while (isset($st['jobs'][$day]) && microtime(true) < $until) { curl_multi_select($st['multi'], 0.5); hist_pump(); }
        if (isset($st['jobs'][$day])) return 'wait';
        if (is_file("$tmp/$day.none")) { @unlink("$tmp/$day.none"); return $none(); }
        if (is_file($file)) return 'ok';
    }
    $r = http_req('GET', EVEREF . '/' . substr($day, 0, 4) . "/killmails-$day.tar.bz2", [], null, 300);
    if ($r['status'] === 404) return $none();
    if ($r['status'] !== 200 || strlen($r['body']) < 20) return 'HTTP ' . $r['status'];
    file_put_contents("$file.part", $r['body']); rename("$file.part", $file);
    return 'ok';
}

function hist_advance(array $s, string $day, int $n): array {
    $s['newest'] = max($s['newest'] ?? $day, $day);
    $s['oldest'] = $s['oldest'] === null ? $day : min($s['oldest'], $day);
    $s['days']++;
    $s['cursor'] = gmdate('Y-m-d', strtotime("$day -1 day"));
    $s['pos'] = 0;
    return $s;
}
/** A day finished: the import moves on to the day before, or a day imported again comes off the list. */
function hist_day_done(array $s, string $day, int $n, bool $redo): array {
    if (!$redo) return hist_advance($s, $day, $n);
    $s['redo'] = array_values(array_filter($s['redo'] ?? [], fn($d) => $d !== $day));
    $s['pos'] = 0; $s['posDay'] = null;
    $s['redone'] = ($s['redone'] ?? 0) + 1;
    $s['recovered'] = ($s['recovered'] ?? 0) + $n;
    if ($n) {
        wl_log("history: $day imported again, $n missing kills stored");
        // finished months' reports are kept for a month: these have new kills now
        db_q("DELETE FROM kv WHERE k LIKE ?", ['report:%:' . substr($day, 0, 7)]);
        db_q("DELETE FROM kv WHERE k LIKE ?", ['report:%:all']);
        db_q("DELETE FROM kv WHERE k LIKE ?", ['wrapped:%:' . substr($day, 0, 4)]);
        db_q('DELETE FROM kv WHERE k = ?', ['evewrapm:' . substr($day, 0, 7)]);
    }
    return $s;
}

/* ---------- checking the import for holes ----------
 * Day by day, the killmails stored here are counted against EVE Ref's own count for that day. A day well short is
 * imported again (mails already stored are passed over, so only the missing ones go in, with their pilot rows and
 * monthly counts). Holes came from a "not found" for a day's archive (taken as a day with no kills), an archive cut off
 * part way, and the live feed being away longer than zKillboard keeps its files once the import was complete.
 * The whole history is checked once, newest first, a few seconds a minute; then the last 30 days every 6 hours.
 * php cron/history.php 50 --recheck checks the whole history again.
 */
const HIST_GAP_MIN = 10;   // a day counts as short when at least this many mails, and over half a percent, are missing
function hist_audit_state(): array {
    return (array)kv_get('hist_audit', []) + ['cursor' => null, 'checked' => 0, 'found' => 0, 'recentAt' => 0, 'done' => false, 'doneAt' => 0, 'short' => 0];
}
/** How many of a day's killmails (by EVE Ref's count) aren't stored here, when that's enough to import it again; else 0. */
function hist_day_short(string $day, array $totals): int {
    $want = (int)($totals[str_replace('-', '', $day)] ?? 0);
    if ($want < HIST_GAP_MIN) return 0;
    $a = (int)strtotime("$day 00:00:00 UTC");
    $have = (int)db_val('SELECT COUNT(*) FROM killmails WHERE t >= ? AND t < ?', [$a, $a + 86400]);
    $short = $want - $have;
    return $short >= HIST_GAP_MIN && $short > $want * 0.005 ? $short : 0;
}
/** Check days for holes until $until, and put the short ones on the import's list. Only once the import is complete. */
function hist_audit(float $until): void {
    $h = hist_state();
    if (!$h['enabled'] || $h['paused'] || $h['cursor'] === null || $h['cursor'] >= $h['from']) return;
    $totals = hist_totals();
    if (!$totals) return;
    $a = hist_audit_state();
    // EVE Ref's newest days are still filling in: leave the last two, and anything it hasn't counted yet
    $mk = (string)max(array_keys($totals));
    $last = min(gmdate('Y-m-d', time() - 2 * 86400), substr($mk, 0, 4) . '-' . substr($mk, 4, 2) . '-' . substr($mk, 6, 2));
    // with keep_days set, older kills nobody follows are deleted on purpose: don't import them again
    $floor = $h['from'];
    if (($kd = (int)cfg('keep_days', 0)) > 0) $floor = max($floor, gmdate('Y-m-d', time() - $kd * 86400));
    $redo = $h['redo'] ?? []; $new = [];
    $add = function (string $d, int $short) use (&$redo, &$new, &$a) {
        if (in_array($d, $redo, true) || count($redo) >= 3000) return;
        $redo[] = $d; $new[] = $d; $a['found']++; $a['short'] += $short;
    };
    $prev = fn(string $d) => gmdate('Y-m-d', strtotime("$d -1 day"));
    if ($a['recentAt'] < time() - 6 * 3600) {
        for ($d = $last, $i = 0; $i < 30 && $d >= $floor; $i++, $d = $prev($d)) if ($n = hist_day_short($d, $totals)) $add($d, $n);
        $a['recentAt'] = time();
    }
    if (!$a['done']) {
        $a['cursor'] ??= $last;
        while (microtime(true) < $until) {
            if ($a['cursor'] < $floor) { $a['done'] = true; $a['doneAt'] = time(); srv_note(sprintf('History check: %s days checked, %d found short and queued to import again', number_format($a['checked']), $a['found'])); break; }
            if ($n = hist_day_short($a['cursor'], $totals)) $add($a['cursor'], $n);
            $a['checked']++;
            $a['cursor'] = $prev($a['cursor']);
        }
    }
    kv_set('hist_audit', $a);
    if ($new) {
        $h = hist_state();   // as it is now
        $h['redo'] = array_values(array_unique(array_merge($h['redo'] ?? [], $new)));
        rsort($h['redo']);   // newest first
        hist_save($h);
        wl_log('history check: ' . count($new) . ' short days to import again: ' . implode(', ', array_slice($new, 0, 12)) . (count($new) > 12 ? ' …' : ''));
    }
}
/** Check the whole history again from the newest day. */
function hist_audit_restart(): void {
    $a = hist_audit_state();
    kv_set('hist_audit', ['cursor' => null, 'checked' => 0, 'found' => 0, 'short' => 0, 'recentAt' => 0, 'done' => false, 'doneAt' => 0, 'passes' => ($a['passes'] ?? 0) + 1]);
}

function hist_rmdir(string $dir): void {
    if (!is_dir($dir)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    @rmdir($dir);
}

/** What the admin page shows. */
function hist_status(): array {
    $s = hist_state();
    $total = max(1, (int)((strtotime(gmdate('Y-m-d', time() - 86400)) - strtotime($s['from'])) / 86400) + 1);
    $totals = kv_get('hist_totals')['d'] ?? [];
    $expected = 0;
    foreach ($totals as $d => $n) if ($d >= str_replace('-', '', $s['from'])) $expected += (int)$n;
    $a = hist_audit_state();
    return $s + ['extractor' => hist_extractor(), 'totalDays' => $total, 'expected' => $expected, 'complete' => $s['cursor'] !== null && $s['cursor'] < $s['from'],
        'audit' => ['checked' => (int)$a['checked'], 'done' => (bool)$a['done'], 'doneAt' => (int)$a['doneAt'], 'found' => (int)$a['found'], 'short' => (int)$a['short'], 'at' => $a['cursor'],
            'redo' => count($s['redo'] ?? []), 'redone' => (int)($s['redone'] ?? 0), 'recovered' => (int)($s['recovered'] ?? 0)]];
}
