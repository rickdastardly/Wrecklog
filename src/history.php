<?php
/* Full killmail history, from EVE Ref's daily archives (data.everef.net/killmails).
   Each archive is one day of ESI killmails. We work backwards from yesterday to history_from,
   one day at a time, so recent history is there first. Safe to stop and restart at any point. */

const EVEREF = 'https://data.everef.net/killmails';

function hist_state(): array {
    $s = kv_get('hist', []);
    $from = (string)cfg('history_from', '2007-12-05');
    return $s + ['enabled' => (bool)cfg('history_import', true), 'paused' => false, 'from' => $from, 'cursor' => null,
        'newest' => null, 'oldest' => null, 'days' => 0, 'kills' => 0, 'error' => null, 'errorAt' => 0, 'day' => null, 'at' => 0];
}
function hist_save(array $s): void { kv_set('hist', $s); }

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

/** Day counts from EVE Ref, cached for a day: ['20071205' => 107, ...] */
function hist_totals(): array {
    $c = kv_get('hist_totals');
    if ($c && $c['at'] > time() - 86400) return $c['d'];
    $j = http_json('GET', EVEREF . '/totals.json', [], null, 30);
    if (!is_array($j)) return $c['d'] ?? [];
    kv_set('hist_totals', ['at' => time(), 'd' => $j]);
    return $j;
}

/** Store a batch of ESI killmails in one transaction. Values come from current market prices. */
function hist_insert(array $kms): int {
    if (!$kms) return 0;
    prices_refresh();
    $ids = array_map(fn($k) => (int)$k['killmail_id'], $kms);
    $have = [];
    foreach (array_chunk($ids, 500) as $chunk) foreach (db_all('SELECT id FROM killmails WHERE id IN (' . implode(',', $chunk) . ')') as $r) $have[(int)$r['id']] = 1;
    $pdo = db(); $n = 0;
    db_begin(); $t0 = microtime(true);
    try {
        foreach ($kms as $km) {
            // keep each transaction short (a quarter of a second), then let pages save what they need
            if (microtime(true) - $t0 > 0.25) { stat_flush(); db_commit(); db_yield(); db_begin(); $t0 = microtime(true); }
            $id = (int)$km['killmail_id'];
            if (isset($have[$id]) || empty($km['victim']) || empty($km['killmail_time'])) continue;
            $att = $km['attackers'] ?? [];
            $players = count(array_filter($att, fn($a) => !empty($a['character_id'])));
            [$hull, $fit, $drop, $dest] = km_value($km);
            if (km_put($km, ['hash' => (string)($km['_hash'] ?? ''), 'value' => $drop + $dest, 'fitted' => $fit, 'dropped' => $drop, 'destroyed' => $dest,
                'points' => 0, 'solo' => $players === 1 ? 1 : 0, 'npc' => $players === 0 ? 1 : 0, 'public' => 1, 'src' => 'everef', 'keep' => 1])) $n++;
        }
        // whole days arrive at once, so pack them straight away
        pack_ids(array_map(fn($k) => (int)$k['killmail_id'], array_filter($kms, fn($k) => !isset($have[(int)$k['killmail_id']]))));
        stat_flush();
        db_commit();
    } catch (Throwable $e) { db_rollback(); throw $e; }
    db_yield();
    return $n;
}

/** Work through days until $until. Returns the state. */
function hist_run(float $until): array {
    $s = hist_state();
    if (!$s['enabled'] || $s['paused']) return $s;
    $how = hist_extractor();
    if (!$how) { $s['error'] = 'This server cannot unpack .tar.bz2 files: it needs PHP\'s bz2 extension, or the tar command with proc_open allowed.'; $s['errorAt'] = time(); hist_save($s); return $s; }
    $tmp = WL_ROOT . '/data/history';
    @mkdir($tmp, 0775, true);
    $s['cursor'] ??= gmdate('Y-m-d', time() - 86400);
    while (microtime(true) < $until) {
        $day = $s['cursor'];
        if ($day < $s['from']) { $s['day'] = null; break; }   // reached the start date: done
        $dir = "$tmp/$day";
        if (!is_dir($dir)) {
            // download and unpack the day
            $totals = hist_totals();
            $key = str_replace('-', '', $day);
            if ($totals && $key <= max(array_keys($totals)) && empty($totals[$key])) { $s = hist_advance($s, $day, 0); hist_save($s); continue; }   // no kills that day
            $url = EVEREF . '/' . substr($day, 0, 4) . "/killmails-$day.tar.bz2";
            $r = http_req('GET', $url, [], null, 120);
            if ($r['status'] === 404) { $s = hist_advance($s, $day, 0); hist_save($s); continue; }
            if ($r['status'] !== 200 || strlen($r['body']) < 20) {
                $s['error'] = "Could not download $day (HTTP {$r['status']}). Will retry."; $s['errorAt'] = time(); hist_save($s); break;
            }
            $file = "$tmp/$day.tar.bz2";
            file_put_contents($file, $r['body']);
            $ok = hist_extract($file, $dir, $how);
            @unlink($file);
            if (!$ok) { hist_rmdir($dir); $s['error'] = "Could not unpack $day."; $s['errorAt'] = time(); hist_save($s); break; }
        }
        $s['day'] = $day; hist_save($s);
        // insert in batches, deleting files as they are stored, so a run can stop anywhere
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) if (str_ends_with($f->getFilename(), '.json')) $files[] = $f->getPathname();
        $stored = 0;
        foreach (array_chunk($files, 200) as $chunk) {   // short transactions, so the site never waits long on the database
            if (microtime(true) >= $until) break;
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
        }
        $s['kills'] += $stored;
        $left = false;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) if (str_ends_with($f->getFilename(), '.json')) { $left = true; break; }
        if ($left) { hist_save($s); break; }   // out of time mid-day; carry on next run
        hist_rmdir($dir);
        $s = hist_advance($s, $day, $stored);
        $s['error'] = null;
        hist_save($s);
    }
    $s['at'] = time();
    hist_save($s);
    return $s;
}
function hist_advance(array $s, string $day, int $n): array {
    $s['newest'] = max($s['newest'] ?? $day, $day);
    $s['oldest'] = $s['oldest'] === null ? $day : min($s['oldest'], $day);
    $s['days']++;
    $s['cursor'] = gmdate('Y-m-d', strtotime("$day -1 day"));
    return $s;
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
    return $s + ['extractor' => hist_extractor(), 'totalDays' => $total, 'expected' => $expected, 'complete' => $s['cursor'] !== null && $s['cursor'] < $s['from']];
}
