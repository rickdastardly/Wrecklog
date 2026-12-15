<?php
/* Monthly reports and the hall of fame, for any pilot, corp or alliance (and so for every hosted board).
   A month is a calendar month in EVE time (UTC). 'all' is the hall of fame: everything stored, all time.
   Finished months never change, so they're cached for a long time; the current month for 10 minutes. */

/** [start, end, label] for 'YYYY-MM' or 'all'. Throws on anything else. */
function report_period(string $p): array {
    if ($p === 'all') return [0, PHP_INT_MAX, 'all'];
    if (!preg_match('/^(20\d\d)-(0[1-9]|1[0-2])$/', $p, $m)) throw new RuntimeException('Pick a month like 2026-11.');
    $s = gmmktime(0, 0, 0, (int)$m[2], 1, (int)$m[1]);
    if ($s > time()) throw new RuntimeException("That month hasn't happened yet.");
    return [$s, gmmktime(0, 0, 0, (int)$m[2] + 1, 1, (int)$m[1]), $p];
}
function report_month_of(int $t): string { return gmdate('Y-m', $t); }
function report_prev_month(string $p): string { [$s] = report_period($p); return gmdate('Y-m', $s - 86400); }

function report_build(string $kind, int $id, string $period): array {
    if (!isset(ENT_COL[$kind])) throw new RuntimeException('Unknown kind.');
    [$s, $e, $label] = report_period($period);
    $ck = "report:$kind:$id:$label";
    $c = kv_get($ck);
    $done = $label !== 'all' && $e <= time() - 3600;
    $ttl = $label === 'all' ? 3600 : ($done ? 30 * 86400 : 600);
    if ($c && $c['at'] > time() - $ttl && array_key_exists('firstMonth', $c['d'])) return $c['d'];   // (older copies lack the full month list)

    $info = entity_info($kind, $id);
    if (!$info) throw new RuntimeException('Not found.');
    $spec = ent_spec($kind, $id);
    $rng = 'k.public = 1 AND k.t >= ? AND k.t < ?';
    $args = [$s, min($e, PHP_INT_MAX)];
    $win = fn(int $a, int $b) => $label === 'all' ? $spec : ent_window($spec, $a, min($b, time() + 86400));
    $kw = inv_where($win($s, $e), 'kills'); $lw = inv_where($win($s, $e), 'losses');
    $sum = function (int $a, int $b) use ($spec, $win, $rng) {
        $kw = inv_where($win($a, $b), 'kills'); $lw = inv_where($win($a, $b), 'losses');
        $k = db_one("SELECT COUNT(*) n, COALESCE(SUM(k.value), 0) isk, COALESCE(SUM(k.solo), 0) solo, COALESCE(SUM(k.points), 0) pts FROM killmails k WHERE $rng AND k.npc = 0 AND $kw", [$a, $b]);
        $l = db_one("SELECT COUNT(*) n, COALESCE(SUM(k.value), 0) isk FROM killmails k WHERE $rng AND $lw", [$a, $b]);
        $tot = (float)$k['isk'] + (float)$l['isk'];
        return ['kills' => (int)$k['n'], 'isk' => (float)$k['isk'], 'solo' => (int)$k['solo'], 'points' => (int)$k['pts'], 'losses' => (int)$l['n'], 'lisk' => (float)$l['isk'],
            'eff' => $tot > 0 ? round((float)$k['isk'] / $tot * 100, 1) : null];
    };
    $out = ['kind' => $kind, 'id' => $id, 'name' => $info['name'], 'ticker' => $info['ticker'] ?? null, 'period' => $label,
        'start' => $s, 'end' => $label === 'all' ? time() : $e, 'totals' => $sum($s, $label === 'all' ? PHP_INT_MAX : $e)];
    if ($label !== 'all') {
        $pp = report_prev_month($label); [$ps, $pe] = report_period($pp);
        $out['prev'] = ['period' => $pp, 'totals' => $sum($ps, $pe)];
        $out['next'] = $e <= time() ? gmdate('Y-m', $e) : null;
        // day by day
        $days = [];
        for ($d = $s; $d < $e; $d += 86400) $days[$d] = ['d' => $d, 'k' => 0, 'l' => 0, 'ik' => 0.0];
        foreach (db_all("SELECT (k.t - (k.t % 86400)) d, COUNT(*) n, COALESCE(SUM(k.value), 0) isk FROM killmails k WHERE $rng AND k.npc = 0 AND $kw GROUP BY (k.t - (k.t % 86400))", $args) as $r)
            if (isset($days[(int)$r['d']])) { $days[(int)$r['d']]['k'] = (int)$r['n']; $days[(int)$r['d']]['ik'] = (float)$r['isk']; }
        foreach (db_all("SELECT (k.t - (k.t % 86400)) d, COUNT(*) n FROM killmails k WHERE $rng AND $lw GROUP BY (k.t - (k.t % 86400))", $args) as $r)
            if (isset($days[(int)$r['d']])) $days[(int)$r['d']]['l'] = (int)$r['n'];
        $out['days'] = array_values($days);
    } else {
        // the hall of fame: month by month since the first kill, best month and busiest day
        // the oldest mail is the lowest id: read up from the bottom of their index rows, not all of them
        [$jf, $jw] = inv_join($spec, 'any');
        $first = (int)db_val("SELECT k.t FROM $jf WHERE $jw AND k.public = 1 ORDER BY i.kid LIMIT 1");
        $n = $first ? min(240, stat_month(time()) - stat_month($first) + 1) : 12;
        $months = stat_months($kind, $id, max(1, $n));
        $out['months'] = $months;
        $best = null; foreach ($months as $m) if ($m['k'] && (!$best || $m['ik'] > $best['ik'])) $best = $m;
        $out['bestMonth'] = $best;
        $bd = db_one("SELECT (k.t - (k.t % 86400)) d, COUNT(*) n FROM killmails k WHERE k.public = 1 AND k.npc = 0 AND $kw GROUP BY (k.t - (k.t % 86400)) ORDER BY n DESC LIMIT 1");
        $out['bestDay'] = $bd ? ['d' => (int)$bd['d'], 'n' => (int)$bd['n']] : null;
        $out['first'] = $first ?: null;
    }
    $top = fn(string $w, int $lim = 3) => kill_rows(db_all("SELECT * FROM killmails k WHERE $rng AND k.npc = 0 AND $w ORDER BY k.value DESC LIMIT $lim", $args), [$kind, $id]);
    $out['bestKills'] = $top($kw, $label === 'all' ? 5 : 3);
    $out['worstLosses'] = kill_rows(db_all("SELECT * FROM killmails k WHERE $rng AND $lw ORDER BY k.value DESC LIMIT " . ($label === 'all' ? 5 : 3), $args), [$kind, $id]);

    // who did it, in what, against whom: from each kill's attackers (the newest 6000 in the period)
    $col = ENT_COL[$kind]['a'];
    $kills = db_all("SELECT k.id, k.value, k.solo FROM killmails k WHERE $rng AND k.npc = 0 AND $kw ORDER BY k.id DESC LIMIT 6000", $args);
    $val = []; $solo = []; foreach ($kills as $k) { $val[(int)$k['id']] = (float)$k['value']; $solo[(int)$k['id']] = (int)$k['solo']; }
    $pil = []; $ships = []; $seen = [];
    foreach (att_rows(array_keys($val)) as $a) {
        if ((int)$a[$col] !== $id) continue;
        if ($a['ship_type_id']) $ships[(int)$a['ship_type_id']] = ($ships[(int)$a['ship_type_id']] ?? 0) + 1;
        $p = (int)$a['char_id']; if (!$p || $kind === 'character') continue;
        $key = $a['kill_id'] . ':' . $p; if (isset($seen[$key])) continue; $seen[$key] = 1;
        $pil[$p] ??= ['id' => $p, 'kills' => 0, 'isk' => 0.0, 'fb' => 0, 'solo' => 0, 'dmg' => 0];
        $pil[$p]['kills']++; $pil[$p]['isk'] += $val[$a['kill_id']] ?? 0; $pil[$p]['dmg'] += $a['damage'];
        if ($a['final_blow']) $pil[$p]['fb']++;
        if ($solo[$a['kill_id']] ?? 0) $pil[$p]['solo']++;
    }
    $nm = names_map(array_keys($pil));
    $pil = array_values($pil);
    foreach ($pil as &$p) $p['name'] = $nm[$p['id']] ?? '';
    unset($p);
    $by = function (string $f) use ($pil) { $x = $pil; usort($x, fn($a, $b) => $b[$f] <=> $a[$f] ?: $b['kills'] <=> $a['kills']); return array_values(array_filter(array_slice($x, 0, 10), fn($r) => $r[$f] > 0)); };
    $out['pilots'] = $by('kills');
    $out['awards'] = $kind === 'character' ? [] : array_values(array_filter([
        ($a = $by('kills')[0] ?? null) ? ['title' => $label === 'all' ? 'Most kills, all time' : 'Pilot of the month', 'why' => "{$a['kills']} kills", 'p' => $a] : null,
        ($a = $by('isk')[0] ?? null) ? ['title' => 'Most ISK destroyed', 'why' => isk_text($a['isk']) . ' ISK', 'p' => $a] : null,
        ($a = $by('fb')[0] ?? null) ? ['title' => 'Most final blows', 'why' => "{$a['fb']} final blows", 'p' => $a] : null,
        ($a = $by('solo')[0] ?? null) ? ['title' => 'Most solo kills', 'why' => "{$a['solo']} solo", 'p' => $a] : null,
    ]));
    arsort($ships);
    $tm = types_map(array_keys(array_slice($ships, 0, 8, true)));
    $out['ships'] = array_map(fn($t, $n) => ['id' => $t, 'name' => $tm[$t]['n'] ?? '', 'n' => $n], array_keys(array_slice($ships, 0, 8, true)), array_slice($ships, 0, 8, true));
    $grp = function (string $sql) use ($args) { return db_all($sql, $args); };
    $vt = $grp("SELECT k.ship_type_id id, COUNT(*) n FROM killmails k WHERE $rng AND k.npc = 0 AND $kw GROUP BY k.ship_type_id ORDER BY n DESC LIMIT 8");
    $lt = $grp("SELECT k.ship_type_id id, COUNT(*) n FROM killmails k WHERE $rng AND $lw GROUP BY k.ship_type_id ORDER BY n DESC LIMIT 8");
    $tm2 = types_map(array_merge(array_column($vt, 'id'), array_column($lt, 'id')));
    $named = fn($rows) => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $tm2[(int)$r['id']]['n'] ?? '', 'n' => (int)$r['n']], $rows);
    $out['killed'] = $named($vt); $out['lost'] = $named($lt);
    $sys = $grp("SELECT k.system_id id, COUNT(*) n FROM killmails k WHERE $rng AND (" . inv_where($win($s, $e), 'any') . ") GROUP BY k.system_id ORDER BY n DESC LIMIT 6");
    $out['systems'] = array_map(function ($r) { $s = system_info((int)$r['id']); return ['id' => (int)$r['id'], 'name' => $s['name'] ?? '?', 'sec' => (float)($s['sec'] ?? 0), 'region' => $s['region'] ?? '', 'n' => (int)$r['n']]; }, $sys);
    // enemies: whose ships we killed most, and who killed ours
    $vict = $grp("SELECT COALESCE(k.v_ally, k.v_corp) id, COUNT(*) n FROM killmails k WHERE $rng AND k.npc = 0 AND $kw AND k.v_corp IS NOT NULL GROUP BY COALESCE(k.v_ally, k.v_corp) ORDER BY n DESC LIMIT 6");
    $lossIds = array_map('intval', array_column(db_all("SELECT k.id FROM killmails k WHERE $rng AND $lw ORDER BY k.id DESC LIMIT 4000", $args), 'id'));
    $killers = []; $sk = [];
    foreach (att_rows($lossIds) as $a) {
        if (!$a['char_id'] || !$a['corp_id']) continue;
        $g = (int)($a['ally_id'] ?: $a['corp_id']);
        if (isset($sk[$a['kill_id'] . ':' . $g])) continue; $sk[$a['kill_id'] . ':' . $g] = 1;
        $killers[$g] = ($killers[$g] ?? 0) + 1;
    }
    arsort($killers); $killers = array_slice($killers, 0, 6, true);
    $nm2 = names_map(array_merge(array_column($vict, 'id'), array_keys($killers)));
    $cat = fn($i) => db_val('SELECT cat FROM names WHERE id = ?', [$i]) ?: ($i >= 99000000 ? 'alliance' : 'corporation');
    $out['targets'] = array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $nm2[(int)$r['id']] ?? '', 'cat' => $cat((int)$r['id']), 'n' => (int)$r['n']], $vict);
    $out['killers'] = array_map(fn($i, $n) => ['id' => $i, 'name' => $nm2[$i] ?? '', 'cat' => $cat($i), 'n' => $n], array_keys($killers), $killers);
    $hours = array_fill(0, 24, 0);
    foreach ($grp("SELECT ((k.t % 86400) - (k.t % 3600)) / 3600 h, COUNT(*) n FROM killmails k WHERE $rng AND k.npc = 0 AND $kw GROUP BY ((k.t % 86400) - (k.t % 3600)) / 3600") as $r) $hours[(int)$r['h']] = (int)$r['n'];
    $out['hours'] = $hours;
    // months that have anything, for the month picker
    $out['months'] = $out['months'] ?? null;
    // every month back to the first one with anything stored (it used to stop at three years, and leave out quiet months)
    $all = stat_months($kind, $id, 240);
    $active = array_values(array_map(fn($m) => $m['m'], array_filter($all, fn($m) => $m['k'] || $m['l'])));
    $out['available'] = $active;
    $out['firstMonth'] = $active[0] ?? null;
    kv_set($ck, ['at' => time(), 'd' => $out]);
    return $out;
}

/** A report as a Discord message: the headline numbers, best kill, pilot of the month, and a link. */
function report_embed(array $r, string $url, string $site): array {
    $t = $r['totals'];
    $mname = $r['period'] === 'all' ? 'All time' : gmdate('F Y', $r['start']);
    $chg = function ($now, $was) { if (!$was) return ''; $d = round(($now - $was) / $was * 100); return ' (' . ($d >= 0 ? '+' : '') . $d . '%)'; };
    $pv = $r['prev']['totals'] ?? null;
    $fields = [
        ['name' => 'Kills', 'value' => number_format($t['kills']) . ($pv ? $chg($t['kills'], $pv['kills']) : '') . "\n" . isk_text($t['isk']) . ' ISK', 'inline' => true],
        ['name' => 'Losses', 'value' => number_format($t['losses']) . "\n" . isk_text($t['lisk']) . ' ISK', 'inline' => true],
        ['name' => 'Efficiency', 'value' => $t['eff'] === null ? '–' : $t['eff'] . '%', 'inline' => true],
    ];
    if ($r['awards']) $fields[] = ['name' => $r['awards'][0]['title'], 'value' => $r['awards'][0]['p']['name'] . ' · ' . $r['awards'][0]['why'], 'inline' => false];
    if ($r['bestKills']) { $b = $r['bestKills'][0]; $fields[] = ['name' => 'Best kill', 'value' => "{$b['ship']['name']} · " . isk_text((float)$b['value']) . ' ISK', 'inline' => true]; }
    if ($r['worstLosses']) { $w = $r['worstLosses'][0]; $fields[] = ['name' => 'Worst loss', 'value' => "{$w['ship']['name']} · " . isk_text((float)$w['value']) . ' ISK', 'inline' => true]; }
    $img = ['character' => 'characters', 'corporation' => 'corporations', 'alliance' => 'alliances'][$r['kind']];
    return ['title' => "{$r['name']}: $mname", 'url' => $url, 'color' => 0xd6a446, 'fields' => $fields,
        'thumbnail' => ['url' => "https://images.evetech.net/$img/{$r['id']}/" . ($r['kind'] === 'character' ? 'portrait' : 'logo') . '?size=128'],
        'footer' => ['text' => "$site monthly report"]];
}

/** On the first days of a month, post last month's report to each hosted board's Discord (unless switched off). */
function sites_monthly(bool $force = false): int {
    if (!$force && (int)gmdate('j') > 3) return 0;
    $last = gmdate('Y-m', gmmktime(0, 0, 0, (int)gmdate('n'), 1, (int)gmdate('Y')) - 86400);
    $sent = 0;
    foreach (db_all("SELECT * FROM sites WHERE status = 'active' AND webhook IS NOT NULL") as $s) {
        $set = site_settings($s);
        if (!$set['discord']['monthly'] || kv_get('sitemonth:' . $s['id']) === $last) continue;
        try { $r = report_build($s['kind'], (int)$s['eid'], $last); } catch (Throwable $e) { continue; }
        if (!$r['totals']['kills'] && !$r['totals']['losses']) { kv_set('sitemonth:' . $s['id'], $last); continue; }
        $res = discord_post($s['webhook'], report_embed($r, site_url($s) . '/#/report/' . $last, site_public($s)['name']));
        if ($res['status'] >= 200 && $res['status'] < 300) { kv_set('sitemonth:' . $s['id'], $last); $sent++; }
    }
    return $sent;
}
