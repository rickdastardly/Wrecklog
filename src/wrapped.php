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
    $d = kv_cached("wrapped:$id:$year", $ttl, fn() => wrapped_make($id, $year, $s, $e));
    $d['rank'] = $d['kills'] ? wrapped_rank($id, $year) : null;   // read each time: the sync job keeps the ranking apart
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
        $sec = (float)$y['sec'];
        $z = $sid >= 31000000 && $sid < 32000000 ? 'W-space' : ($sec >= .45 ? 'High-sec' : ($sec > 0 ? 'Low-sec' : 'Null-sec'));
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
 * every pilot's months, so the sync job makes them (wrapped_ranks_run) and a page only reads what's there.
 */
function wrapped_rank(int $id, int $year): ?int {
    $top = $year >= (int)gmdate('Y') - 1 ? (kv_get("wraprank:$year")['d'] ?? []) : kv_cached("wraprank:$year", 30 * 86400, fn() => wrapped_top($year));
    $i = array_search($id, $top, true);
    return $i === false ? null : $i + 1;
}
function wrapped_top(int $year): array {
    return array_map('intval', array_column(db_all('SELECT eid, SUM(ki) x FROM stat WHERE p BETWEEN ? AND ? AND kind = ? GROUP BY eid HAVING SUM(ki) > 0 ORDER BY SUM(ki) DESC LIMIT 100',
        [$year * 12, $year * 12 + 11, STAT_CHAR]), 'eid'));
}
/** From the sync job: this year's list every six hours; last year's too in January, while late mails come in, then once a month. */
function wrapped_ranks_run(): void {
    $y = (int)gmdate('Y');
    foreach ([$y => 6 * 3600, $y - 1 => gmdate('n') === '1' ? 6 * 3600 : 30 * 86400] as $year => $ttl)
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
