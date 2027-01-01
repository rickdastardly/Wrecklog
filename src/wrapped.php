<?php
/* Wrapped: a pilot's calendar year (EVE time) as a set of cards to tap through. Public kills only, as on their page.
   A finished year is kept for a month (a day while it's fresh, as late mails still come in); the running one for six hours. */

/**
 * How many of the year's mails are opened, on each side, to see who flew what with whom. Opening one means reading and
 * unpacking the 32 it is stored with, so 6,000 of them (as 1.64.0 did) kept a busy pilot waiting. The mails are spread
 * evenly over the year; with more than this, ships and wingmates are shares, a few percent either way. The counts
 * themselves cover every mail.
 */
const WRAP_READ = 500;
/** Up to $n of these, spread evenly from first to last. */
function wrapped_spread(array $l, int $n = WRAP_READ): array {
    $c = count($l); if ($c <= $n) return $l;
    $out = []; for ($i = 0; $i < $n; $i++) $out[] = $l[intdiv($i * $c, $n)];
    return $out;
}

function wrapped_build(int $id, int $year): array {
    if ($year < 2007 || $year > (int)gmdate('Y')) throw new RuntimeException('Pick a year like ' . gmdate('Y') . '.');
    $s = gmmktime(0, 0, 0, 1, 1, $year); $e = gmmktime(0, 0, 0, 1, 1, $year + 1);
    $ttl = $e > time() ? 6 * 3600 : ($e > time() - 30 * 86400 ? 86400 : 30 * 86400);
    $d = kv_cached("wrapped:2:$id:$year", $ttl, fn() => wrapped_make($id, $year, $s, $e));
    $d['rank'] = $d['kills'] ? wrapped_rank($id, $year) : null;   // read each time: the wrapped job keeps the ranking apart
    return $d;
}

function wrapped_make(int $id, int $year, int $s, int $e): array {
    $info = entity_info('character', $id);
    if (!$info) throw new RuntimeException('Not found.');
    $spec = ent_spec('character', $id);
    $rows = function (string $side, int $a, int $b, string $cols) use ($spec) {
        [$f, $w] = inv_join(ent_window($spec, $a, min($b, time() + 86400)), $side);
        return db_all("SELECT $cols FROM $f WHERE $w AND k.public = 1 AND k.t >= ? AND k.t < ?" . ($side === 'losses' ? '' : ' AND k.npc = 0') . ' ORDER BY i.kid DESC', [$a, $b]);
    };
    $cols = 'k.id, k.t, k.value, k.solo, k.n_att, k.system_id, k.ship_type_id, k.v_corp, k.v_ally, i.r';
    $kills = $rows('kills', $s, $e, $cols);
    $losses = $rows('losses', $s, $e, $cols);
    $out = ['id' => $id, 'name' => $info['name'], 'year' => $year, 'done' => $e <= time(), 'kills' => count($kills), 'losses' => count($losses)];

    /* the counts, from every kill */
    $isk = 0.0; $lisk = 0.0; $solo = 0; $fb = 0; $att = 0;
    $months = array_fill(0, 12, 0); $hours = array_fill(0, 24, 0); $days = []; $sys = []; $foes = [];
    $best = null; $worst = null;
    foreach ($kills as $k) {
        $t = (int)$k['t']; $isk += (float)$k['value']; $solo += (int)$k['solo']; $att += (int)$k['n_att'];
        if ((int)$k['r'] === INV_CHAR * 4 + ROLE_FB) $fb++;
        $months[(int)gmdate('n', $t) - 1]++; $hours[intdiv($t % 86400, 3600)]++;
        $d = intdiv($t, 86400); $days[$d] = ($days[$d] ?? 0) + 1;
        $y = (int)$k['system_id']; $sys[$y] = ($sys[$y] ?? 0) + 1;
        if ($g = (int)($k['v_ally'] ?: $k['v_corp'])) $foes[$g] = ($foes[$g] ?? 0) + 1;
        if (!$best || (float)$k['value'] > (float)$best['value']) $best = $k;
    }
    foreach ($losses as $k) { $lisk += (float)$k['value']; if (!$worst || (float)$k['value'] > (float)$worst['value']) $worst = $k; }
    $n = count($kills);
    $out += ['isk' => $isk, 'lisk' => $lisk, 'eff' => $isk + $lisk > 0 ? round($isk / ($isk + $lisk) * 100, 1) : null,
        'solo' => $solo, 'fb' => $fb, 'gang' => $n ? (int)round($att / $n) : null, 'months' => $months];
    // the year before is one number, so it comes from the monthly totals, not from every mail again
    $out['prev'] = (int)db_val('SELECT COALESCE(SUM(k), 0) FROM stat WHERE eid = ? AND kind = ? AND p BETWEEN ? AND ?', [$id, STAT_CHAR, ($year - 1) * 12, $year * 12 - 1]);
    if ($n) {
        // days in a row with a kill
        ksort($days); $run = 0; $long = 0; $last = null;
        foreach ($days as $d => $c) { $run = $last === $d - 1 ? $run + 1 : 1; $long = max($long, $run); $last = $d; }
        $out['active'] = count($days); $out['streak'] = $long;
        arsort($hours); arsort($days);
        $d = array_key_first($days);
        $out['hour'] = array_key_first($hours); $out['day'] = ['t' => $d * 86400, 'n' => $days[$d]];
    }

    /* where: the systems with the most kills, the region they add up to, and the kind of space */
    arsort($sys);
    $regs = []; $space = [];
    foreach ($sys as $sid => $c) {
        $y = system_info($sid); if (!$y) continue;
        if (!isset($out['system'])) $out['system'] = ['id' => $sid, 'name' => $y['name'], 'n' => $c];
        if ($y['region'] !== '') $regs[$y['region']] = ($regs[$y['region']] ?? 0) + $c;
        $z = wrapped_space($sid, (float)$y['sec']);
        $space[$z] = ($space[$z] ?? 0) + $c;
    }
    arsort($regs); arsort($space);
    $out['systems'] = count($sys); $out['region'] = array_key_first($regs); $out['space'] = array_key_first($space);

    /* who and what: from the attackers on up to WRAP_READ mails of each side */
    $ships = []; $mates = []; $killers = [];
    $ids = fn(array $l) => array_map(fn($k) => (int)$k['id'], wrapped_spread($l));
    $read = $ids($kills); $lread = $ids($losses);
    $seen = [];
    foreach (att_rows($read) as $a) {
        $p = (int)$a['char_id']; if (!$p || isset($seen[$a['kill_id'] . ':' . $p])) continue;
        $seen[$a['kill_id'] . ':' . $p] = 1;
        if ($p !== $id) $mates[$p] = ($mates[$p] ?? 0) + 1;
        elseif ($x = (int)$a['ship_type_id']) $ships[$x] = ($ships[$x] ?? 0) + 1;
    }
    $seen = [];
    foreach (att_rows($lread) as $a) {
        $p = (int)$a['char_id']; if (!$p || $p === $id || isset($seen[$a['kill_id'] . ':' . $p])) continue;
        $seen[$a['kill_id'] . ':' . $p] = 1; $killers[$p] = ($killers[$p] ?? 0) + 1;
    }
    arsort($ships); arsort($mates); arsort($killers); arsort($foes);
    unset($ships[670], $ships[33328]);   // a capsule is not a ship of the year
    $out['read'] = count($read); $out['lread'] = count($lread);
    $tm = types_map(array_merge(array_keys($ships), array_column(array_filter([$best, $worst]), 'ship_type_id')));
    $out['ships'] = array_map(fn($t, $c) => ['id' => $t, 'name' => $tm[$t]['n'] ?? '', 'n' => $c], array_keys(array_slice($ships, 0, 3, true)), array_slice($ships, 0, 3, true));
    // once is chance: it takes two to be a wingmate, a rival or a nemesis
    $first = fn(array $x) => $x && reset($x) > 1 ? [array_key_first($x), reset($x)] : null;
    [$mate, $foe, $nem] = [$first($mates), $first($foes), $first($killers)];
    $nm = names_map(array_filter([$mate[0] ?? 0, $foe[0] ?? 0, $nem[0] ?? 0]));
    $who = fn(?array $x, string $cat) => $x && ($nm[$x[0]] ?? '') !== '' ? ['id' => $x[0], 'cat' => $cat, 'name' => $nm[$x[0]], 'n' => $x[1]] : null;
    $out['mate'] = $who($mate, 'character'); $out['nemesis'] = $who($nem, 'character');
    $out['foe'] = $foe ? $who($foe, (string)(db_val('SELECT cat FROM names WHERE id = ?', [$foe[0]]) ?: ($foe[0] >= 99000000 ? 'alliance' : 'corporation'))) : null;

    /* the biggest kill and the worst loss */
    $mail = function (?array $k) use ($tm) {
        if (!$k) return null;
        $y = system_info((int)$k['system_id']);
        return ['id' => (int)$k['id'], 't' => (int)$k['t'], 'value' => (float)$k['value'], 'n' => (int)$k['n_att'], 'sys' => $y['name'] ?? '?',
            'ship' => ['id' => (int)$k['ship_type_id'], 'name' => $tm[(int)$k['ship_type_id']]['n'] ?? 'Unknown']];
    };
    $out['best'] = $mail($best); $out['worst'] = $mail($worst);
    if ($best) {
        $mine = 0; $all = 0;
        foreach (att_rows([(int)$best['id']]) as $a) { $all += $a['damage']; if ((int)$a['char_id'] === $id) $mine += $a['damage']; }
        $out['best'] += ['dmg' => $all ? round($mine / $all * 100, 1) : 0, 'fb' => (int)$best['r'] === INV_CHAR * 4 + ROLE_FB];
    }
    $out['style'] = $n ? wrapped_style($ships, $tm, $out) : null;
    return $out;
}

/**
 * Place among all pilots by ISK destroyed that year, or null outside the top 100. This year's and last year's lists add up
 * every pilot's months, so the wrapped job makes them (wrapped_ranks_run) and a page only reads what's there.
 */
function wrapped_rank(int $id, int $year): ?int {
    $top = $year >= (int)gmdate('Y') - 1 ? (kv_get("wraprank:$year")['d'] ?? []) : kv_cached("wraprank:$year", 30 * 86400, fn() => wrapped_top($year));
    $i = array_search($id, $top, true);
    return $i === false ? null : $i + 1;
}
function wrapped_top(int $year): array {
    return array_map('intval', array_column(db_all('SELECT eid, SUM(ki) x FROM stat WHERE ' . wrapped_months($year) . ' AND kind = ? GROUP BY eid HAVING SUM(ki) > 0 ORDER BY SUM(ki) DESC LIMIT 100', [STAT_CHAR]), 'eid'));
}
/** A year's months in stat, one by one: its key is (p, kind, eid), and "p BETWEEN" read every kind's rows (items too) to find one. */
function wrapped_months(int $year): string { return 'p IN (' . implode(', ', range($year * 12, $year * 12 + 11)) . ')'; }
/** The lists to keep and for how long: this year's six hours; last year's too in January, while late mails come in, then a month. */
function wrapped_rank_years(): array { $y = (int)gmdate('Y'); return [$y => 6 * 3600, $y - 1 => gmdate('n') === '1' ? 6 * 3600 : 30 * 86400]; }
function wrapped_ranks_run(): void {
    foreach (wrapped_rank_years() as $year => $ttl)
        if ((kv_get("wraprank:$year")['at'] ?? 0) < time() - $ttl) kv_set("wraprank:$year", ['at' => time(), 'd' => wrapped_top($year)]);
}

/** Their style in two parts: how many they fly with, and what they fly most (by hull group, over every kill read). */
function wrapped_style(array $ships, array $tm, array $o): array {
    $size = $o['solo'] >= $o['kills'] * .4 ? 'Solo' : ($o['gang'] <= 15 ? 'Small-gang' : ($o['gang'] < 50 ? 'Fleet' : 'Big-fleet'));
    $role = [];
    foreach ($ships as $t => $c) {
        $g = $tm[$t]['g'] ?? '';
        $r = match (true) {
            in_array($g, ['Interdictor', 'Heavy Interdiction Cruiser', 'Interceptor', 'Electronic Attack Ship'], true) => 'tackler',
            $g === 'Stealth Bomber' => 'bomber',
            in_array($g, ['Covert Ops', 'Force Recon Ship', 'Combat Recon Ship', 'Black Ops'], true) => 'hunter',
            default => match (hull_class_of($t)) { 'cap', 'super', 'titan' => 'capital pilot', 'bs' => 'battleship pilot', 'frig', 'dessie' => 'frigate pilot', 'cruiser', 'bc' => 'cruiser pilot', default => 'brawler' },
        };
        $role[$r] = ($role[$r] ?? 0) + $c;
    }
    arsort($role);
    return ['size' => $size, 'role' => array_key_first($role) ?? 'brawler'];
}

/* ---------- all of EVE: the year in New Eden, on the front page for the first week of January ----------
   Millions of mails, so nothing here is worked out while a page waits: the wrapped job reads the year a month at a time
   (from 20 December, so only December is left when the new year starts) and keeps the finished answer in kv. */
const EVE_WRAP_DAYS = 7;   // days of January the front page shows it

/** The year to get ready or keep fresh now, or null outside 20 December to 7 January (EVE time). */
function eve_wrapped_year(?int $now = null): ?int {
    $now ??= time(); $y = (int)gmdate('Y', $now); $md = (int)gmdate('nd', $now);
    return $md >= 1220 ? $y : ($md <= 100 + EVE_WRAP_DAYS ? $y - 1 : null);
}
/** The year the front page links to: only in the first week of January, and only once it's worked out. */
function eve_wrapped_banner(?int $now = null): ?int {
    $now ??= time();
    if ((int)gmdate('nd', $now) > 100 + EVE_WRAP_DAYS) return null;
    $y = (int)gmdate('Y', $now) - 1;
    return kv_get("evewrap:$y") ? $y : null;
}
function eve_wrapped(int $year): array {
    if (!$d = kv_get("evewrap:$year")) throw new RuntimeException("All of EVE's $year Wrapped isn't ready yet.");
    return $d;
}

/**
 * What's left to do for all of EVE's year: [year, months to read, work the year out?], or null outside 20 December to
 * 7 January. December is read again every 12 hours, as its last days go on filling in for a while; an older month
 * only when the import has added to it (it forgets the month, hist_day_done).
 */
function eve_wrapped_todo(?int $now = null): ?array {
    $now ??= time();
    if (!$year = eve_wrapped_year($now)) return null;
    $read = []; $newest = 0;
    for ($m = 1; $m <= 12; $m++) {
        if (gmmktime(0, 0, 0, $m + 1, 1, $year) > $now) return [$year, $read, false];   // this month isn't over
        $at = (int)(kv_get(sprintf('evewrapm:%04d-%02d', $year, $m))['at'] ?? 0);
        if (!$at || ($m === 12 && $at <= $now - 43200)) $read[] = $m;
        $newest = max($newest, $at);
    }
    $y = kv_get("evewrap:$year");
    return [$year, $read, $read || !$y || (int)$y['at'] < $newest];
}
/** From the wrapped job: the months to read, one at a time until $until, then the year. True when the year was worked out. */
function eve_wrapped_run(float $until, ?int $now = null): bool {
    $now ??= time();
    if (!$todo = eve_wrapped_todo($now)) return false;
    [$year, $read, $make] = $todo;
    foreach ($read as $m) {
        if (microtime(true) >= $until || upd_busy()) return false;   // the months read so far are kept: the next run goes on from here
        db_ckpt_wait();
        kv_set(sprintf('evewrapm:%04d-%02d', $year, $m), ['at' => $now] + eve_wrapped_month(gmmktime(0, 0, 0, $m, 1, $year), gmmktime(0, 0, 0, $m + 1, 1, $year)));
    }
    if (!$make) return false;
    kv_set("evewrap:$year", ['at' => $now] + eve_wrapped_make($year));
    return true;
}

/* ---------- the job ----------
   In its own process (src/jobs/wrapped.php), started by the feed job. It used to be the last thing but one in the sync
   job, so on a big database, where a sync could run into its time limit first, neither the rankings nor all of EVE's
   year were ever worked out, and the front page had nothing to show on 1 January. */
function wrapped_due(?int $now = null): bool {
    if (dt_import() || !stat_ready()['ready']) return false;
    foreach (wrapped_rank_years() as $year => $ttl) if ((kv_get("wraprank:$year")['at'] ?? 0) < time() - $ttl) return true;
    $t = eve_wrapped_todo($now);
    return $t && ($t[1] || $t[2]);
}
/** From the feed job, every minute: start it when there's something to do, at most every 10 minutes if it keeps failing. */
function wrapped_start(): void {
    if (!function_exists('proc_open') || upd_busy() || (int)kv_get('wrapped_try', 0) > time() - 600 || !wrapped_due() || job_locked('wrapped')) return;
    kv_set('wrapped_try', time());
    job_spawn([PHP_BINARY, WL_ROOT . '/src/jobs/wrapped.php'], WL_ROOT . '/data/logs/front-errors.log');   // left to run; it ends by itself
}
/** All of it, all of EVE's year first: that's what the front page waits for. */
function wrapped_run(float $until): void {
    if (!wrapped_due()) return;
    $t = microtime(true);
    if (eve_wrapped_run($until)) wl_log(sprintf("wrapped: all of EVE's year worked out in %.0f s", microtime(true) - $t));
    wrapped_ranks_run();
}

/** One month of killmails: by the hour, and the most valuable. 'all' counts every mail stored, to compare with EVE Ref's count. */
function eve_wrapped_month(int $a, int $b): array {
    $days = []; $hours = array_fill(0, 24, 0);
    // all of it from the slim km_tv index: a month is some 400,000 mails, and reading those off the disk takes minutes
    foreach (db_all('SELECT (k.t - (k.t % 3600)) h, COUNT(*) c, SUM(CASE WHEN k.public = 1 AND k.npc = 0 THEN 1 ELSE 0 END) n,
        SUM(CASE WHEN k.public = 1 AND k.npc = 0 THEN k.value ELSE 0 END) isk
        FROM killmails k' . km_tvix() . ' WHERE k.t >= ? AND k.t < ? GROUP BY (k.t - (k.t % 3600))', [$a, $b]) as $r) {
        $d = gmdate('Ymd', (int)$r['h']);
        $days[$d] ??= [0, 0.0, 0];
        $days[$d][0] += (int)$r['n']; $days[$d][1] += (float)$r['isk']; $days[$d][2] += (int)$r['c'];
        $hours[intdiv((int)$r['h'] % 86400, 3600)] += (int)$r['n'];
    }
    // km_tv has no solo column; a solo kill has one pilot on it, so the pilots' monthly totals add up to the same
    $solo = (int)db_val('SELECT SUM(ks) FROM stat WHERE p = ? AND kind = ?', [stat_month($a), STAT_CHAR]);
    $best = km_best('public = 1 AND npc = 0 AND t >= ? AND t < ?', [$a, $b], 'value DESC', 1, true)[0] ?? null;
    return ['days' => $days, 'hours' => $hours, 'solo' => $solo, 'best' => $best ? array_intersect_key($best, array_flip(['id', 't', 'value', 'n_att', 'system_id', 'ship_type_id'])) : null];
}

function eve_wrapped_make(int $year): array {
    $months = []; $days = []; $hours = array_fill(0, 24, 0); $solo = 0; $best = null;
    for ($m = 1; $m <= 12; $m++) {
        $x = kv_get(sprintf('evewrapm:%04d-%02d', $year, $m));
        $months[] = array_sum(array_column($x['days'], 0)); $days += $x['days']; $solo += $x['solo'];
        foreach ($x['hours'] as $h => $n) $hours[$h] += $n;
        if ($x['best'] && (!$best || (float)$x['best']['value'] > (float)$best['value'])) $best = $x['best'];
    }
    $out = ['eve' => true, 'year' => $year, 'kills' => array_sum($months), 'isk' => array_sum(array_column($days, 1)), 'solo' => $solo, 'months' => $months];
    // how much of the year is here: day by day against EVE Ref's own count of public killmails
    $want = 0; $got = 0;
    foreach (hist_totals() as $d => $n) if (str_starts_with((string)$d, (string)$year)) { $want += (int)$n; $got += min((int)$n, $days[$d][2] ?? 0); }
    $out['cover'] = $want ? floor($got / $want * 1000) / 10 : null;
    if ($days) {
        uasort($days, fn($a, $b) => $b[0] <=> $a[0]); $d = (string)array_key_first($days);
        $out['day'] = ['t' => (int)strtotime("$d 00:00:00 UTC"), 'n' => $days[$d][0], 'isk' => $days[$d][1]];
        arsort($hours); $out['hour'] = array_key_first($hours);
    }
    // who, what and where: the monthly totals behind the rankings
    $in = wrapped_months($year) . ' AND kind = ?';
    $sum = fn(int $kind, string $col, int $lim) => array_map(fn($r) => ['id' => (int)$r['eid'], 'n' => (int)$r['n']],
        db_all("SELECT eid, SUM($col) n FROM stat WHERE $in GROUP BY eid HAVING SUM($col) > 0 ORDER BY SUM($col) DESC LIMIT $lim", [$kind]));
    $out['pilots'] = (int)db_val("SELECT COUNT(DISTINCT eid) FROM stat WHERE $in AND k > 0", [STAT_CHAR]);
    $notPod = fn(array $l) => array_slice(array_values(array_filter($l, fn($r) => !in_array($r['id'], [670, 33328], true))), 0, 3);
    $flown = $notPod($sum(STAT_SHIP, 'k', 5)); $lost = $notPod($sum(STAT_SHIP, 'l', 5));
    $who = ['pilot' => $sum(STAT_CHAR, 'k', 1)[0] ?? null, 'alliance' => $sum(STAT_ALLY, 'k', 1)[0] ?? null,
        'corp' => array_values(array_filter($sum(STAT_CORP, 'k', 20), fn($r) => $r['id'] >= 98000000 || $r['id'] < 1000000))[0] ?? null];
    $tm = types_map(array_merge(array_column($flown, 'id'), array_column($lost, 'id'), $best ? [(int)$best['ship_type_id']] : []));
    $nm = names_map(array_column(array_filter($who), 'id'));
    $named = fn(array $l) => array_map(fn($r) => $r + ['name' => $tm[$r['id']]['n'] ?? ''], $l);
    $out['flown'] = $named($flown); $out['lost'] = $named($lost);
    foreach ($who as $k => $r) $out[$k] = $r && ($nm[$r['id']] ?? '') !== '' ? $r + ['name' => $nm[$r['id']]] : null;
    $regs = []; $space = [];
    foreach ($sum(STAT_SYS, 'k', 10000) as $r) {
        $y = system_info($r['id']); if (!$y) continue;
        $out['system'] ??= $r + ['name' => $y['name']];
        if ($y['region'] !== '') $regs[$y['region']] = ($regs[$y['region']] ?? 0) + $r['n'];
        $z = wrapped_space($r['id'], (float)$y['sec']); $space[$z] = ($space[$z] ?? 0) + $r['n'];
    }
    arsort($regs); arsort($space);
    $out['region'] = array_key_first($regs);
    $out['space'] = array_map(fn($n) => (int)round($n / max(1, array_sum($space)) * 100), $space);
    $y = $best ? system_info((int)$best['system_id']) : null;
    $out['best'] = $best ? ['id' => (int)$best['id'], 't' => (int)$best['t'], 'value' => (float)$best['value'], 'n' => (int)$best['n_att'], 'sys' => $y['name'] ?? '?',
        'ship' => ['id' => (int)$best['ship_type_id'], 'name' => $tm[(int)$best['ship_type_id']]['n'] ?? 'Unknown']] : null;
    return $out;
}
function wrapped_space(int $sid, float $sec): string {
    return $sid >= 31000000 && $sid < 32000000 ? 'W-space' : ($sec >= .45 ? 'High-sec' : ($sec > 0 ? 'Low-sec' : 'Null-sec'));
}
