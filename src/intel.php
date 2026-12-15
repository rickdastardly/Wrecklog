<?php
/* Intel on anyone: public ESI records plus what their killmails say about them. */

/** ESI details cached for a day: birthday and security status, founding dates, CEO, histories. */
function esi_cached(string $key, string $path, int $ttl = 86400) {
    $c = kv_get("esi:$key");
    if ($c && $c['at'] > time() - $ttl) return $c['d'];
    $d = esi('GET', $path);
    if ($d === null) return $c['d'] ?? null;
    kv_set("esi:$key", ['at' => time(), 'd' => $d]);
    return $d;
}

/**
 * Pilots and corporations in an alliance, as DOTLAN counts them (it reads every member corp from ESI each day). When
 * DOTLAN can't be reached, its last count is kept for up to 3 days; after that (or with none) ESI's corp list, and the
 * corps' member counts added up when there are no more than 50 of them.
 */
function alliance_size(int $id): array {
    $r = http_req('GET', "https://evemaps.dotlan.net/alliance/$id", ['Accept: text/html'], null, 15);
    if ($r['status'] === 200 && preg_match('~<b>Members</b>\s*</td>\s*<td>\s*([\d,.]+)\s*</td>~i', $r['body'], $m)
        && preg_match('~<b>Corporations</b>\s*</td>\s*<td>\s*([\d,.]+)\s*</td>~i', $r['body'], $c))
        return ['pilots' => (int)preg_replace('/\D/', '', $m[1]), 'corps' => (int)preg_replace('/\D/', '', $c[1]), 'src' => 'dotlan', 'at' => time()];
    wl_log("dotlan alliance $id: HTTP {$r['status']}" . ($r['status'] === 200 ? ' (no member count on the page)' : ''));
    $prev = swr_read("size:alliance:$id:0:0")['d'] ?? null;
    if (is_array($prev) && ($prev['src'] ?? '') === 'dotlan' && ($prev['at'] ?? 0) > time() - 3 * 86400) return $prev;
    $corps = esi_cached("allycorps:$id", "/alliances/$id/corporations", 21600);
    if (!is_array($corps)) return ['pilots' => null, 'corps' => null, 'src' => null, 'at' => time()];
    $pilots = null;
    if (count($corps) <= 50) {
        $pilots = 0;
        foreach ($corps as $cid) {
            $d = esi_cached('corp:' . (int)$cid, '/corporations/' . (int)$cid);
            if (!isset($d['member_count'])) { $pilots = null; break; }
            $pilots += (int)$d['member_count'];
        }
    }
    return ['pilots' => $pilots, 'corps' => count($corps), 'src' => 'esi', 'at' => time()];
}

function intel(string $kind, int $id, bool $private): array {
    $c = ent_spec($kind, $id); $in = $c['in'];
    $pub = $private ? '' : ' AND k.public = 1';
    $since = time() - 180 * 86400;
    $out = ['kind' => $kind, 'id' => $id];

    /* public record */
    if ($kind === 'character') {
        $d = esi_cached("char:$id", "/characters/$id");
        if ($d) $out['record'] = ['born' => isset($d['birthday']) ? strtotime($d['birthday']) : null, 'sec' => isset($d['security_status']) ? round((float)$d['security_status'], 2) : null, 'title' => $d['title'] ?? null];
        $h = esi_cached("charhist:$id", "/characters/$id/corporationhistory");
        if (is_array($h)) {
            usort($h, fn($a, $b) => strcmp($b['start_date'], $a['start_date']));
            $nm = names_map(array_column($h, 'corporation_id'));
            $prev = null; $rows = [];
            foreach ($h as $r) {
                $start = strtotime($r['start_date']);
                $rows[] = ['id' => (int)$r['corporation_id'], 'name' => $nm[(int)$r['corporation_id']] ?? (string)$r['corporation_id'], 'from' => $start, 'to' => $prev, 'npc' => (int)$r['corporation_id'] < 98000000];
                $prev = $start;
            }
            $out['history'] = array_slice($rows, 0, 30);
            $out['historyCount'] = count($rows);
        }
    } elseif ($kind === 'corporation') {
        $d = esi_cached("corp:$id", "/corporations/$id");
        if ($d) {
            $nm = names_map([$d['ceo_id'] ?? 0, $d['creator_id'] ?? 0]);
            $out['record'] = ['founded' => isset($d['date_founded']) ? strtotime($d['date_founded']) : null, 'members' => $d['member_count'] ?? null, 'tax' => isset($d['tax_rate']) ? round($d['tax_rate'] * 100, 1) : null,
                'ceo' => ent_ref($nm, $d['ceo_id'] ?? 0), 'url' => $d['url'] ?? null, 'war' => !empty($d['war_eligible'])];
        }
        $h = esi_cached("corphist:$id", "/corporations/$id/alliancehistory");
        if (is_array($h)) {
            usort($h, fn($a, $b) => strcmp($b['start_date'], $a['start_date']));
            $nm = names_map(array_column($h, 'alliance_id'));
            $prev = null; $rows = [];
            foreach ($h as $r) {
                $start = strtotime($r['start_date']);
                $rows[] = ['id' => (int)($r['alliance_id'] ?? 0), 'name' => isset($r['alliance_id']) ? ($nm[(int)$r['alliance_id']] ?? '') : 'No alliance', 'from' => $start, 'to' => $prev];
                $prev = $start;
            }
            $out['history'] = array_slice($rows, 0, 30);
            $out['historyCount'] = count($rows);
        }
    } elseif ($kind === 'alliance') {
        $d = esi_cached("ally:$id", "/alliances/$id");
        $corps = esi_cached("allycorps:$id", "/alliances/$id/corporations", 21600);
        if ($d) {
            $nm = names_map([$d['executor_corporation_id'] ?? 0]);
            $out['record'] = ['founded' => isset($d['date_founded']) ? strtotime($d['date_founded']) : null, 'executor' => ent_ref($nm, $d['executor_corporation_id'] ?? 0), 'corps' => is_array($corps) ? count($corps) : null];
        }
        if (is_array($corps) && $corps) {
            $nm = names_map(array_slice($corps, 0, 200));
            $out['corps'] = array_map(fn($x) => ['id' => (int)$x, 'name' => $nm[(int)$x] ?? (string)$x], array_slice($corps, 0, 200));
            usort($out['corps'], fn($a, $b) => strcasecmp($a['name'], $b['name']));
        }
    }

    /* what the killmails say (last 180 days) */
    $cs = ent_since($c, $since);
    $col = ['character' => 'char_id', 'corporation' => 'corp_id', 'alliance' => 'ally_id', 'account' => 'char_id'][$kind];
    [$lf, $lw] = inv_join($c, 'any');
    $last = db_one("SELECT k.* FROM $lf WHERE $lw$pub ORDER BY i.kid DESC LIMIT 1");
    if ($last) {
        $sy = system_info((int)$last['system_id']);
        $ship = 0;
        if (in_array((int)$last[['character' => 'v_char', 'corporation' => 'v_corp', 'alliance' => 'v_ally', 'account' => 'v_char'][$kind]], $c['ids'], true) && $c['code'] === INV_CHAR) $ship = (int)$last['ship_type_id'];
        else foreach (att_rows([(int)$last['id']]) as $a) if (in_array((int)$a[$col], $c['ids'], true) && $a['ship_type_id']) { $ship = (int)$a['ship_type_id']; break; }
        $tm = $ship ? types_map([$ship]) : [];
        $out['last'] = ['kill' => (int)$last['id'], 't' => (int)$last['t'], 'sys' => $sy ? ['id' => (int)$sy['id'], 'name' => $sy['name'], 'sec' => (float)$sy['sec'], 'region' => $sy['region']] : null,
            'ship' => $ship ? ['id' => $ship, 'name' => $tm[$ship]['n'] ?? ''] : null];
    }
    // the newest 3000 kills in the window answer the rest. Read by walking the index newest first (inv_join), which stops
    // at the limit: "every kill in 180 days" was 100,000+ mails on a big alliance and took over a minute on a home server.
    [$kf, $kwj] = inv_join($cs, 'kills');
    $sample = db_all("SELECT k.id, k.t, k.n_att, k.solo, k.v_char, k.v_corp, k.v_ally, k.ship_type_id, k.value FROM $kf WHERE $kwj AND k.t >= ?$pub GROUP BY i.kid ORDER BY i.kid DESC LIMIT 3000", [$since]);
    $nS = count($sample);
    // how many kills in all: counted on the index alone (no mail is read), so it's quick on any size
    $total = $nS < 3000 ? $nS : (int)db_val('SELECT COUNT(DISTINCT kid) FROM (' . inv_sql($cs, 'att') . ') x');
    $sum = 0; $solo = 0; $small = 0; $big = 0;
    foreach ($sample as $r) { $n = (int)$r['n_att']; $sum += $n; $solo += (int)$r['solo']; if ($n <= 5) $small++; if ($n >= 30) $big++; }
    // solo, small and big are shares of the sample, scaled to the total so the page's percentages stay right
    $sc = $nS ? $total / $nS : 0;
    $out['gang'] = ['kills' => $total, 'avg' => $nS ? round($sum / $nS, 1) : null, 'solo' => (int)round($solo * $sc), 'small' => (int)round($small * $sc), 'big' => (int)round($big * $sc), 'sample' => $nS];

    // weekday × hour heatmap, from zKillboard's all-time activity when it has it, else from the stored kills above
    $heat = array_fill(0, 7, array_fill(0, 24, 0)); $src = 'local';
    $z = $kind !== 'account' ? zkb_stats($kind, $id, false) : null;
    if (!empty($z['activity'])) {
        foreach ($z['activity'] as $day => $hours) if (is_numeric($day) && is_array($hours)) foreach ($hours as $h => $n) if (is_numeric($h)) $heat[(int)$day][(int)$h] = (int)$n;
        $src = 'zkb';
    } else {
        foreach ($sample as $r) $heat[(int)gmdate('w', (int)$r['t'])][(int)gmdate('G', (int)$r['t'])]++;
    }
    $out['heat'] = ['src' => $src, 'grid' => $heat];
    $hours = array_fill(0, 24, 0);
    foreach ($heat as $row) foreach ($row as $h => $n) $hours[$h] += $n;
    $out['peak'] = array_sum($hours) ? peak_window($hours) : null;

    $recent = array_map(fn($r) => (int)$r['id'], $sample);
    $att = att_rows($recent);
    $ships = []; $mates = []; $corpOf = []; $active = [];
    $byKill = [];
    $groups = []; $gKind = []; $gPilots = []; $nMine = 0;
    $mCorps = []; $cPilots = []; $cAlly = []; $nMineC = 0;
    // an alliance's member corps today (ESI) are its own, even on a mail from before they joined
    $members = $kind === 'alliance' ? array_flip(array_map('intval', array_column($out['corps'] ?? [], 'id'))) : [];
    foreach ($att as $a) $byKill[$a['kill_id']][] = $a;
    foreach ($byKill as $kid => $list) {
        $mine = array_filter($list, fn($a) => in_array((int)$a[$col], $c['ids'], true));
        foreach ($mine as $a) {
            if ($a['ship_type_id']) $ships[$a['ship_type_id']] = ($ships[$a['ship_type_id']] ?? 0) + 1;
            if ($a['char_id'] && $a['t'] >= time() - 30 * 86400) $active[$a['char_id']] = 1;
        }
        // corps and alliances: the other groups on their kills (an alliance, or a corp outside any), each counted once a mail
        if ($mine) {
            $own = [];
            foreach ($mine as $a) { if ($a['corp_id']) $own[(int)$a['corp_id']] = 1; if ($a['ally_id']) $own[(int)$a['ally_id']] = 1; }
            $here = [];
            foreach ($list as $a) {
                if (!$a['char_id'] || !$a['corp_id'] || (int)$a['corp_id'] < 98000000) continue;   // NPCs and NPC corps
                $g = (int)($a['ally_id'] ?: $a['corp_id']);
                if (isset($own[$g]) || isset($own[(int)$a['corp_id']]) || isset($members[(int)$a['corp_id']])) continue;   // their own corp or alliance
                $here[$g] ??= $a['ally_id'] ? 'alliance' : 'corporation';
                $gPilots[$g][(int)$a['char_id']] = 1;
            }
            foreach ($here as $g => $gk) { $groups[$g] = ($groups[$g] ?? 0) + 1; $gKind[$g] = $gk; }
            $nMine++;
        }
        if ($c['code'] === INV_CHAR) {
            $hereC = [];
            foreach ($list as $a) {
                if (!$a['char_id'] || in_array((int)$a['char_id'], $c['ids'], true)) continue;
                $mates[$a['char_id']] = ($mates[$a['char_id']] ?? 0) + 1;
                $corpOf[$a['char_id']] ??= (int)$a['corp_id'];   // newest first, so this is their latest corp
                // the corps of everyone else on the mail, their own corp included, each counted once a mail
                if ((int)$a['corp_id'] >= 98000000) { $hereC[(int)$a['corp_id']] = 1; $cPilots[(int)$a['corp_id']][(int)$a['char_id']] = 1; $cAlly[(int)$a['corp_id']] ??= (int)$a['ally_id']; }
            }
            if ($mine) { foreach ($hereC as $cid => $_) $mCorps[$cid] = ($mCorps[$cid] ?? 0) + 1; $nMineC++; }
        }
    }
    arsort($ships);
    $ships = array_slice($ships, 0, 8, true);
    $tm = types_map(array_keys($ships));
    $out['ships'] = array_map(fn($id, $n) => ['id' => (int)$id, 'name' => $tm[(int)$id]['n'] ?? '', 'group' => $tm[(int)$id]['g'] ?? '', 'n' => $n], array_keys($ships), $ships);
    $regs = []; $syss = [];
    [$af, $aw] = inv_join($cs, 'any');
    foreach (db_all("SELECT k.system_id FROM $af WHERE $aw AND k.t >= ?$pub GROUP BY i.kid ORDER BY i.kid DESC LIMIT 3000", [$since]) as $r) {
        $sy = system_info((int)$r['system_id']);
        $key = $sy['region'] ?? '?';
        $regs[$key] = ($regs[$key] ?? 0) + 1;
        if ($sy) $syss[(int)$sy['id']] = ($syss[(int)$sy['id']] ?? 0) + 1;
    }
    arsort($syss);
    $out['systems'] = [];
    foreach (array_slice($syss, 0, 6, true) as $sid => $n) { $sy = system_info($sid); $out['systems'][] = ['id' => $sid, 'name' => $sy['name'], 'sec' => (float)$sy['sec'], 'region' => $sy['region'], 'n' => $n]; }
    arsort($regs);
    $out['regions'] = array_map(fn($k, $v) => ['name' => $k, 'n' => $v], array_keys(array_slice($regs, 0, 6, true)), array_slice($regs, 0, 6, true));

    if ($c['code'] === INV_CHAR) {
        arsort($mates);
        $mates = array_slice($mates, 0, 12, true);
        $nm = names_map(array_merge(array_keys($mates), array_values(array_intersect_key($corpOf, $mates))));
        $out['associates'] = array_map(fn($id, $n) => ['id' => (int)$id, 'name' => $nm[(int)$id] ?? '', 'n' => $n, 'corp' => ent_ref($nm, $corpOf[$id] ?? 0)], array_keys($mates), $mates);
        // the corps they fly with most: their wingmen's corps, their own included and marked
        arsort($mCorps);
        $mCorps = array_slice($mCorps, 0, 12, true);
        $myCorp = $kind === 'character' ? (int)db_val('SELECT corp_id FROM names WHERE id = ?', [$id]) : 0;
        $nm = names_map(array_merge(array_keys($mCorps), array_filter(array_values(array_intersect_key($cAlly, $mCorps)))));
        $out['corps'] = ['kills' => $nMineC, 'list' => array_map(fn($g, $n) => ['id' => (int)$g, 'name' => $nm[(int)$g] ?? '', 'n' => $n, 'share' => $nMineC ? round($n / $nMineC * 100) : 0,
            'pilots' => count($cPilots[$g] ?? []), 'ally' => ent_ref($nm, $cAlly[$g] ?? 0), 'own' => (int)$g === $myCorp], array_keys($mCorps), $mCorps)];
        $out += intel_pilot($c, $att);
    } else $out['active'] = count($active);
    $out += intel_fights($c, $kind, $sample, $since, $pub, $members);
    // the corps and alliances on their kills outside their own (for a pilot: outside their corp and alliance on that mail)
    arsort($groups);
    $groups = array_slice($groups, 0, 15, true);
    $nm = names_map(array_keys($groups));
    $out['flies'] = ['kills' => $nMine, 'groups' => array_map(fn($g, $n) => ['id' => (int)$g, 'kind' => $gKind[$g], 'name' => $nm[(int)$g] ?? '', 'n' => $n,
        'share' => $nMine ? round($n / $nMine * 100) : 0, 'pilots' => count($gPilots[$g] ?? [])], array_keys($groups), $groups)];
    $out['totals'] = intel_totals($kind, $id);
    $out['threat'] = threat_profile($kind, $id, $private);
    return $out;
}

/**
 * Kills, losses and ISK either way over the last six calendar months, from the monthly totals (stat): read in one
 * small query, whatever the size.
 */
function intel_totals(string $kind, int $id): ?array {
    if (!isset(STAT_KIND[$kind])) return null;
    $p = (int)gmdate('Y') * 12 + (int)gmdate('n') - 1;
    $r = db_one('SELECT SUM(k) k, SUM(ki) ki, SUM(l) l, SUM(li) li, SUM(ks) ks, SUM(kf) kf FROM stat WHERE kind = ? AND eid = ? AND p > ?', [STAT_KIND[$kind], $id, $p - 6]);
    if (!$r) return null;
    $ki = (float)$r['ki']; $li = (float)$r['li'];
    return ['kills' => (int)$r['k'], 'losses' => (int)$r['l'], 'iskKilled' => $ki, 'iskLost' => $li, 'solo' => (int)$r['ks'], 'final' => (int)$r['kf'],
        'eff' => $ki + $li > 0 ? round($ki / ($ki + $li) * 100, 1) : null];
}

/**
 * Who they fight, for a pilot, corp or alliance, from the same newest 3000 kills and their newest 1000 losses: the
 * groups, pilots and ships they shoot most, and who kills them most and in what. A corp or alliance's own pilots
 * (awoxing, or a member corp of the alliance) are left out of both sides.
 */
function intel_fights(array $c, string $kind, array $sample, int $since, string $pub, array $members = []): array {
    $pilot = $c['code'] === INV_CHAR;
    $ids = array_flip($c['ids']);
    $top = function (array $n, int $max) { arsort($n); return array_slice($n, 0, $max, true); };
    $grp = fn($corp, $ally) => (int)$corp >= 98000000 || $ally ? (int)($ally ?: $corp) : 0;   // an alliance, or a player corp outside any
    // one of their own: for a corp its pilots, for an alliance its pilots and its member corps
    $own = fn($corp, $ally) => !$pilot && (isset($ids[(int)$corp]) || ($ally && isset($ids[(int)$ally])) || isset($members[(int)$corp]));
    $gk = [];
    // who they shoot: the victims' groups, pilots and ships
    $vG = []; $vGisk = []; $vP = []; $vPc = []; $vS = []; $isk = 0; $nK = 0;
    foreach ($sample as $r) {
        if ($own($r['v_corp'], $r['v_ally'])) continue;
        $nK++;
        $isk += (float)$r['value'];
        if ($g = $grp($r['v_corp'], $r['v_ally'])) { $vG[$g] = ($vG[$g] ?? 0) + 1; $vGisk[$g] = ($vGisk[$g] ?? 0) + (float)$r['value']; $gk[$g] = $r['v_ally'] ? 'alliance' : 'corporation'; }
        if ($r['v_char']) { $vP[(int)$r['v_char']] = ($vP[(int)$r['v_char']] ?? 0) + 1; $vPc[(int)$r['v_char']] ??= (int)$r['v_corp']; }
        $vS[(int)$r['ship_type_id']] = ($vS[(int)$r['ship_type_id']] ?? 0) + 1;
    }
    // who kills them: their newest 1000 losses in the window
    $cl = ent_since($c, $since);
    [$lf, $lw] = inv_join($cl, 'losses');
    $losses = db_all("SELECT k.id, k.ship_type_id, k.value, k.n_att FROM $lf WHERE $lw AND k.t >= ?$pub GROUP BY i.kid ORDER BY i.kid DESC LIMIT 1000", [$since]);
    $lS = []; $lisk = 0;
    foreach ($losses as $r) { $lS[(int)$r['ship_type_id']] = ($lS[(int)$r['ship_type_id']] ?? 0) + 1; $lisk += (float)$r['value']; }
    $kG = []; $kP = []; $kPc = []; $kS = []; $seen = [];
    foreach (att_rows(array_map(fn($r) => (int)$r['id'], $losses)) as $a) {
        if (!$a['char_id'] || $own($a['corp_id'], $a['ally_id'])) continue;   // NPCs, and their own pilots
        $kid = (int)$a['kill_id'];
        if ($g = $grp($a['corp_id'], $a['ally_id'])) if (!isset($seen["g$kid:$g"])) { $seen["g$kid:$g"] = 1; $kG[$g] = ($kG[$g] ?? 0) + 1; $gk[$g] = $a['ally_id'] ? 'alliance' : 'corporation'; }
        $p = (int)$a['char_id'];
        if (!isset($seen["p$kid:$p"])) { $seen["p$kid:$p"] = 1; $kP[$p] = ($kP[$p] ?? 0) + 1; $kPc[$p] ??= (int)$a['corp_id']; }
        if ($a['ship_type_id']) $kS[(int)$a['ship_type_id']] = ($kS[(int)$a['ship_type_id']] ?? 0) + 1;
    }
    $vG = $top($vG, 10); $vP = $top($vP, 10); $vS = $top($vS, 8);
    $kG = $top($kG, 10); $kP = $top($kP, 10); $kS = $top($kS, 8); $lS = $top($lS, 8);
    $nm = names_map(array_merge(array_keys($vG), array_keys($vP), array_keys($kG), array_keys($kP),
        array_values(array_intersect_key($vPc, $vP)), array_values(array_intersect_key($kPc, $kP))));
    $tm = types_map(array_merge(array_keys($vS), array_keys($kS), array_keys($lS)));
    $gl = fn($a, $isk = []) => array_map(fn($g, $n) => ['id' => (int)$g, 'kind' => $gk[$g] ?? 'corporation', 'name' => $nm[(int)$g] ?? '', 'n' => $n] + (isset($isk[$g]) ? ['isk' => $isk[$g]] : []), array_keys($a), $a);
    $pl = fn($a, $corp) => array_map(fn($p, $n) => ['id' => (int)$p, 'name' => $nm[(int)$p] ?? '', 'n' => $n, 'corp' => ent_ref($nm, $corp[$p] ?? 0)], array_keys($a), $a);
    return [
        'shoots' => ['kills' => $nK, 'isk' => $isk, 'groups' => $gl($vG, $vGisk), 'pilots' => $pl($vP, $vPc), 'ships' => intel_types($vS, $tm)],
        'killedBy' => ['losses' => count($losses), 'isk' => $lisk, 'groups' => $gl($kG), 'pilots' => $pl($kP, $kPc), 'ships' => intel_types($kS, $tm), 'lost' => intel_types($lS, $tm)],
    ];
}

function intel_types(array $a, array $tm): array {
    return array_map(fn($t, $n) => ['id' => (int)$t, 'name' => $tm[(int)$t]['n'] ?? '', 'group' => $tm[(int)$t]['g'] ?? '', 'n' => $n], array_keys($a), $a);
}

/** A pilot's own rows on their newest 3000 kills: the weapons they use, how often they land the final blow, their share of the damage. */
function intel_pilot(array $c, array $att): array {
    $me = array_flip($c['ids']);
    $wp = []; $fb = 0; $dmgMine = 0; $dmgAll = 0; $kills = [];
    $dmgByKill = [];
    foreach ($att as $a) $dmgByKill[$a['kill_id']] = ($dmgByKill[$a['kill_id']] ?? 0) + (int)$a['damage'];
    foreach ($att as $a) {
        if (!$a['char_id'] || !isset($me[(int)$a['char_id']])) continue;
        $kills[$a['kill_id']] = 1;
        if ($a['final_blow']) $fb++;
        $w = (int)$a['weapon_type_id'];
        if ($w && $w !== (int)$a['ship_type_id']) $wp[$w] = ($wp[$w] ?? 0) + 1;
        $dmgMine += (int)$a['damage']; $dmgAll += $dmgByKill[$a['kill_id']] ?? 0;
    }
    arsort($wp); $wp = array_slice($wp, 0, 8, true);
    return ['weapons' => intel_types($wp, types_map(array_keys($wp))),
        'blows' => ['final' => $fb, 'kills' => count($kills), 'dmg' => $dmgAll ? round($dmgMine / $dmgAll * 100) : null]];
}

/** Busiest four-hour stretch of the day, as [start hour, share of activity]. */
function peak_window(array $hours): array {
    $tot = array_sum($hours); $best = 0; $at = 0;
    for ($h = 0; $h < 24; $h++) { $s = 0; for ($i = 0; $i < 4; $i++) $s += $hours[($h + $i) % 24]; if ($s > $best) { $best = $s; $at = $h; } }
    return ['from' => $at, 'to' => ($at + 4) % 24, 'share' => $tot ? round($best / $tot * 100) : 0];
}

/* ---------- watchlists: keep an eye on anyone ---------- */
function watching(?array $u, string $kind, int $id): bool {
    return $u && (bool)db_val('SELECT 1 FROM watches WHERE user_id = ? AND kind = ? AND entity_id = ?', [$u['character_id'], $kind, $id]);
}
function watch_set(array $u, string $kind, int $id, bool $on): void {
    if (!isset(ENT_COL[$kind]) || $id <= 0) throw new RuntimeException('Cannot watch that.');
    if (!$on) { db_q('DELETE FROM watches WHERE user_id = ? AND kind = ? AND entity_id = ?', [$u['character_id'], $kind, $id]); return; }
    if ((int)db_val('SELECT COUNT(*) FROM watches WHERE user_id = ?', [$u['character_id']]) >= 200) throw new RuntimeException('Your watchlist is full (200).');
    if (!entity_info($kind, $id)) throw new RuntimeException('Nobody by that id.');
    db_insert_ignore('watches', ['user_id' => $u['character_id'], 'kind' => $kind, 'entity_id' => $id, 'created' => time()]);
    keep_mark($kind, $id);
    tracked(true);
    if (pulls_wanted()) pull_request($kind, $id);
}

/** SQL condition for "touches anything on this user's watchlist", or null when the list is empty. */
function watch_where(array $u): ?string {
    $w = db_all('SELECT entity_id FROM watches WHERE user_id = ?', [$u['character_id']]);
    if (!$w) return null;
    // pilot, corp and alliance ids never collide, so one lookup covers them all
    return 'k.id IN (SELECT kid FROM inv WHERE eid IN (' . implode(',', array_map(fn($r) => (int)$r['entity_id'], $w)) . '))';
}
function watch_feed(array $u, int $before, string $filter): array {
    $w = watch_where($u);
    if (!$w) return [];
    $bt = $before ? ' AND k.id < ' . (int)$before : '';
    return kill_rows(db_all("SELECT k.* FROM killmails k WHERE $w AND k.public = 1" . list_filter_sql($filter) . "$bt ORDER BY k.id DESC LIMIT 50"));
}
function watch_list(array $u): array {
    $out = [];
    foreach (db_all('SELECT * FROM watches WHERE user_id = ? ORDER BY created DESC', [$u['character_id']]) as $w) {
        $kind = $w['kind']; $id = (int)$w['entity_id']; $c = ent_spec($kind, $id);
        $info = db_one('SELECT name, corp_id, ally_id FROM names WHERE id = ?', [$id]);
        $week = time() - 7 * 86400;
        $cw = ent_since($c, $week);
        $k7 = (int)db_val('SELECT COUNT(*) FROM killmails k WHERE k.t >= ? AND k.public = 1 AND ' . inv_where($cw, 'kills'), [$week]);
        $l7 = (int)db_val('SELECT COUNT(*) FROM killmails k WHERE k.t >= ? AND k.public = 1 AND ' . inv_where($cw, 'losses'), [$week]);
        [$lf, $lw] = inv_join($c, 'any');
        $last = db_one("SELECT k.t, k.system_id FROM $lf WHERE $lw AND k.public = 1 ORDER BY i.kid DESC LIMIT 1");
        $sy = $last ? system_info((int)$last['system_id']) : null;
        $corp = $kind === 'character' && $info && $info['corp_id'] ? names_map([$info['corp_id']])[(int)$info['corp_id']] ?? null : null;
        $out[] = ['kind' => $kind, 'id' => $id, 'name' => $info['name'] ?? (string)$id, 'corp' => $corp, 'k7' => $k7, 'l7' => $l7,
            'last' => $last ? ['t' => (int)$last['t'], 'sys' => $sy ? ['id' => (int)$sy['id'], 'name' => $sy['name'], 'sec' => (float)$sy['sec'], 'region' => $sy['region']] : null] : null];
    }
    usort($out, fn($a, $b) => ($b['last']['t'] ?? 0) <=> ($a['last']['t'] ?? 0));
    return $out;
}

/** zKillboard's search box, for partial names nobody here has seen yet. */
function zkb_autocomplete(string $q): array {
    $key = 'ac:' . strtolower($q);
    $c = kv_get($key);
    if ($c && $c['at'] > time() - 3600) return $c['d'];
    $r = http_req('GET', ZKB . '/autocomplete/' . rawurlencode($q) . '/', ['Accept: application/json'], null, 4);
    $j = $r['status'] === 200 ? json_decode($r['body'], true) : null;
    $out = [];
    $rows = is_array($j) ? ($j['suggestions'] ?? $j) : [];
    foreach ($rows as $s) {
        if (!is_array($s)) continue;
        $type = $s['type'] ?? $s['data']['type'] ?? null; $id = (int)($s['id'] ?? $s['data']['id'] ?? 0);
        $name = $s['name'] ?? $s['value'] ?? '';
        $type = ['character' => 'character', 'corporation' => 'corporation', 'alliance' => 'alliance', 'system' => 'system', 'solarSystem' => 'system', 'ship' => 'ship', 'shipType' => 'ship'][$type] ?? null;
        if (!$type || !$id || $name === '') continue;
        $name = trim(preg_replace('/\s*\((Closed|Deleted)\)$/', '', strip_tags($name)));
        $out[] = ['id' => $id, 'name' => $name, 'cat' => $type];
    }
    kv_set($key, ['at' => time(), 'd' => $out]);
    return $out;
}

/* ---------- watchlist alerts on Discord ---------- */
function alerts_get(array $u): array {
    $a = kv_get('alerts:' . $u['character_id'], []);
    return ['webhook' => $a['webhook'] ?? '', 'min' => (float)($a['min'] ?? 0), 'kills' => $a['kills'] ?? true, 'losses' => $a['losses'] ?? true, 'sent' => (int)($a['sent'] ?? 0), 'lastSent' => $a['lastSent'] ?? null];
}
function alerts_set(array $u, array $in): array {
    $hook = trim((string)($in['webhook'] ?? ''));
    if ($hook !== '' && !preg_match(DISCORD_HOOK_RE, $hook)) throw new RuntimeException('That does not look like a Discord webhook link.');
    $key = 'alerts:' . $u['character_id'];
    if ($hook === '') { db_q('DELETE FROM kv WHERE k = ?', [$key]); return alerts_get($u); }
    $old = kv_get($key, []);
    // start from now: nothing already stored gets posted
    $cur = $old['cur'] ?? [(int)db_val('SELECT MAX(added) FROM killmails'), (int)db_val('SELECT MAX(id) FROM killmails')];
    kv_set($key, ['webhook' => $hook, 'min' => max(0, (float)($in['min'] ?? 0)), 'kills' => !empty($in['kills']), 'losses' => !empty($in['losses']),
        'cur' => $cur, 'sent' => (int)($old['sent'] ?? 0), 'lastSent' => $old['lastSent'] ?? null]);
    return alerts_get($u);
}
function alerts_test(array $u): bool {
    $a = kv_get('alerts:' . $u['character_id']);
    if (!$a) throw new RuntimeException('Save a webhook first.');
    $r = http_req('POST', $a['webhook'], ['Content-Type: application/json'], json_encode(['username' => site_name(),
        'content' => "Watchlist alerts for {$u['name']} are set up. Kills and losses of the pilots, corps and alliances you watch will show up here."]));
    return $r['status'] >= 200 && $r['status'] < 300;
}
/** Post new watchlist kills to each user's webhook. Only fresh kills (3 hours), at most 10 per user per run. */
function alerts_run(): int {
    $sent = 0;
    foreach (db_all("SELECT k, v FROM kv WHERE k LIKE 'alerts:%'") as $row) {
        $uid = (int)substr($row['k'], 7); $a = json_decode($row['v'], true);
        if (!$uid || empty($a['webhook'])) continue;
        $w = array_map(fn($r) => (int)$r['entity_id'], db_all('SELECT entity_id FROM watches WHERE user_id = ?', [$uid]));
        if (!$w) continue;
        $in = implode(',', $w);
        [$ca, $ci] = $a['cur'] ?? [0, 0];
        $rows = db_all("SELECT * FROM killmails WHERE (added > ? OR (added = ? AND id > ?)) AND public = 1 AND npc = 0 AND value >= ? AND t >= ?
            AND id IN (SELECT kid FROM inv WHERE eid IN ($in)) ORDER BY added, id LIMIT 10", [$ca, $ca, $ci, (float)($a['min'] ?? 0), time() - 3 * 3600]);
        $cur = [$ca, $ci];
        foreach ($rows as $k) {
            $hit = db_all("SELECT eid, r FROM inv WHERE kid = ? AND eid IN ($in)", [$k['id']]);
            $lost = array_values(array_filter($hit, fn($h) => (int)$h['r'] % 4 === ROLE_VICTIM));
            $loss = (bool)$lost;
            $who = array_unique(array_map(fn($h) => (int)$h['eid'], $loss ? $lost : $hit));
            if (($loss && empty($a['losses'])) || (!$loss && empty($a['kills']))) { $cur = [(int)$k['added'], (int)$k['id']]; continue; }
            $nm = names_map($who);
            $note = ($loss ? 'Lost by ' : 'Killed by ') . implode(', ', array_map(fn($i) => $nm[$i] ?? (string)$i, array_slice($who, 0, 4))) . ' (watchlist)';
            $r = discord_post($a['webhook'], discord_embed($k, $loss ? 'Watchlist loss: ' : 'Watchlist kill: ', $loss, $note));
            if ($r['status'] === 429) break;
            if ($r['status'] === 404 || $r['status'] === 401) { wl_log("alerts: webhook for $uid is gone, turning alerts off"); db_q('DELETE FROM kv WHERE k = ?', [$row['k']]); continue 2; }
            $cur = [(int)$k['added'], (int)$k['id']]; $sent++;
            $a['sent'] = (int)($a['sent'] ?? 0) + 1; $a['lastSent'] = time();
            usleep(400000);
        }
        // nothing new: keep the cursor near now so a burst of late, old mails (history import) never posts
        if (!$rows && $ca < time() - 3 * 3600) $cur = [time() - 3 * 3600, 0];
        if ($cur !== [$ca, $ci]) { $a['cur'] = $cur; kv_set($row['k'], $a); }
    }
    return $sent;
}

/* ---------- common fits for a hull ---------- */
/** What people fly in this hull, from its newest 400 losses. Cached for 6 hours. */
function hull_fits(int $ship, bool $fresh = false): array {
    $key = "fits:$ship";
    $c = $fresh ? null : kv_get($key);
    if ($c && $c['at'] > time() - 21600) return $c['d'];
    // older than 6 hours: shown as it is, and worked out again in the background (reading a few hundred mails off the
    // disk took seconds); only a hull nobody has looked at yet waits for it
    if ($c && PHP_SAPI !== 'cli') { bg_refresh("fits:$ship"); return $c['d']; }
    $rows = db_all('SELECT * FROM killmails WHERE ship_type_id = ? AND public = 1 ORDER BY id DESC LIMIT 300', [$ship]);
    $mails = [];
    $types = [];
    foreach ($rows as $k) {
        $km = km_unpack($k);
        $fit = [];
        foreach ($km['victim']['items'] ?? [] as $it) {
            $slot = slot_of((int)$it['flag']);
            if (!isset(SLOT_FLAGS[$slot])) continue;
            $fit[] = [$slot, (int)$it['item_type_id'], (int)$it['flag']];
            $types[] = (int)$it['item_type_id'];
        }
        if ($fit) $mails[] = ['k' => $k, 'fit' => $fit];
    }
    $tm = types_map($types);
    $mods = []; $sigs = [];
    foreach ($mails as $m) {
        $seen = []; $parts = [];
        foreach ($m['fit'] as [$slot, $tid, $flag]) {
            if (($tm[$tid]['c'] ?? 0) === 8) continue;   // loaded charges share the module's slot
            if (isset($parts["$flag"])) continue;
            $parts["$flag"] = "$slot:$tid";
            $mods[$slot][$tid] = ($mods[$slot][$tid] ?? 0) + (isset($seen["$slot:$tid"]) ? 0 : 1);
            $seen["$slot:$tid"] = 1;
        }
        if (!$parts) continue;
        $p = array_values($parts); sort($p);
        $sig = md5(implode(',', $p));
        $sigs[$sig] ??= ['n' => 0, 'parts' => $p, 'kill' => (int)$m['k']['id'], 't' => (int)$m['k']['t'], 'value' => 0];
        $sigs[$sig]['n']++; $sigs[$sig]['value'] += (float)$m['k']['fitted'] ?: (float)$m['k']['value'];
    }
    $n = count($mails);
    $slots = [];
    foreach (['hi', 'mid', 'lo', 'rig', 'sub'] as $s) {
        if (empty($mods[$s])) continue;
        arsort($mods[$s]);
        $slots[] = ['slot' => $s, 'mods' => array_map(fn($tid, $c) => ['id' => $tid, 'name' => $tm[$tid]['n'] ?? (string)$tid, 'share' => $n ? round($c / $n * 100) : 0], array_keys(array_slice($mods[$s], 0, 8, true)), array_slice($mods[$s], 0, 8, true))];
    }
    uasort($sigs, fn($a, $b) => [$b['n'], $b['t']] <=> [$a['n'], $a['t']]);
    $fits = [];
    foreach (array_slice($sigs, 0, 5) as $f) {
        if ($f['n'] < 2 && $fits) break;
        $count = [];
        foreach ($f['parts'] as $pt) $count[$pt] = ($count[$pt] ?? 0) + 1;
        $by = [];
        foreach ($count as $pt => $q) { [$s, $tid] = explode(':', $pt); $by[$s][] = ['id' => (int)$tid, 'name' => $tm[(int)$tid]['n'] ?? $tid, 'q' => $q]; }
        $fits[] = ['n' => $f['n'], 'share' => $n ? round($f['n'] / $n * 100) : 0, 'kill' => $f['kill'], 't' => $f['t'], 'value' => round($f['value'] / $f['n']),
            'slots' => array_values(array_filter(array_map(fn($s) => isset($by[$s]) ? ['slot' => $s, 'mods' => $by[$s]] : null, ['hi', 'mid', 'lo', 'rig', 'sub'])))];
    }
    $d = ['n' => $n, 'slots' => $slots, 'fits' => $fits];
    kv_set($key, ['at' => time(), 'd' => $d]);
    return $d;
}

/* ---------- threat profile: capitals, hot drops, cynos, cloaks, ganking ---------- */
const THREAT_DAYS = 60;
const BLOPS_GROUP = 'Black Ops';

/** What their recent kills and losses say about how they fight. Cached for two hours. */
function threat_profile(string $kind, int $id, bool $private): array {
    $key = "threat:$kind:$id:" . (int)$private;
    $c = kv_get($key);
    if ($c && $c['at'] > time() - 7200) return $c['d'];
    $spec = ent_spec($kind, $id);
    $mine = array_flip($spec['ids']);
    $col = ['character' => 'char_id', 'corporation' => 'corp_id', 'alliance' => 'ally_id', 'account' => 'char_id'][$kind];
    $pub = $private ? '' : ' AND k.public = 1';
    $since = time() - THREAT_DAYS * 86400;
    $spec = ent_since($spec, $since);
    // newest first along the index, stopping at the limit (see intel)
    [$kf, $kwj] = inv_join($spec, 'kills');
    $kids = array_map('intval', array_column(db_all("SELECT k.id FROM $kf WHERE $kwj AND k.t >= ? AND k.npc = 0$pub GROUP BY i.kid ORDER BY i.kid DESC LIMIT 2500", [$since]), 'id'));
    $att = att_rows($kids);
    $types = array_values(array_unique(array_filter(array_map(fn($a) => (int)$a['ship_type_id'], $att))));
    $tm = types_map($types);
    $isCap = fn($t) => in_array(hull_class_of($t), ['cap', 'super', 'titan'], true);
    $isBlops = fn($t) => ($tm[$t]['g'] ?? '') === BLOPS_GROUP;
    $byKill = [];
    foreach ($att as $a) $byKill[(int)$a['kill_id']][] = $a;
    $flew = []; $capFlown = []; $capPilots = []; $blopsFlown = 0; $capKills = 0; $drops = 0; $dropCaps = []; $blopsDrops = 0; $lastDrop = 0;
    foreach ($byKill as $kid => $list) {
        $ownCap = false; $ownBlops = false; $capOnMail = false; $blopsOnMail = false; $t = (int)$list[0]['t'];
        foreach ($list as $a) {
            $st = (int)$a['ship_type_id'];
            $isMe = $a[$col] && isset($mine[(int)$a[$col]]);
            if ($st && $isCap($st)) { $capOnMail = true; $dropCaps[$st] = ($dropCaps[$st] ?? 0) + 1; }
            if ($st && $isBlops($st)) $blopsOnMail = true;
            if ($isMe && $st) {
                if ($isCap($st)) { $ownCap = true; $capFlown[$st] = ($capFlown[$st] ?? 0) + 1; $capPilots[(int)$a['char_id']] = 1; }
                if ($isBlops($st)) $ownBlops = true;
            }
        }
        if ($ownCap) $capKills++;
        if ($ownBlops) $blopsFlown++;
        if ($capOnMail) { $drops++; $lastDrop = max($lastDrop, $t); }
        if ($blopsOnMail) { $blopsDrops++; $lastDrop = max($lastDrop, $t); }
    }
    // losses: what they fitted
    [$lf, $lwj] = inv_join($spec, 'losses');
    $loss = db_all("SELECT k.* FROM $lf WHERE $lwj AND k.t >= ? AND k.npc = 0$pub GROUP BY i.kid ORDER BY i.kid DESC LIMIT 800", [$since]);
    $itemTypes = []; $mails = [];
    foreach ($loss as $r) {
        $km = km_unpack($r);
        $its = [];
        foreach ($km['victim']['items'] ?? [] as $it) if (isset(SLOT_FLAGS[slot_of((int)$it['flag'])])) $its[] = (int)$it['item_type_id'];
        $mails[] = [$r, $its]; $itemTypes = array_merge($itemTypes, $its);
    }
    $itm = types_map(array_merge(array_values(array_unique($itemTypes)), array_map(fn($r) => (int)$r['ship_type_id'], $loss)));
    $cyno = ['normal' => 0, 'covert' => 0, 'industrial' => 0]; $cynoHulls = []; $cynoPilots = []; $cloak = 0; $lastCyno = 0;
    foreach ($mails as [$r, $its]) {
        $hasC = null; $hasCloak = false;
        foreach ($its as $t) {
            $n = $itm[$t]['n'] ?? '';
            if (stripos($n, 'Cynosural Field Generator') !== false) $hasC = stripos($n, 'Covert') !== false ? 'covert' : (stripos($n, 'Industrial') !== false ? 'industrial' : 'normal');
            if (stripos($n, 'Cloaking Device') !== false) $hasCloak = true;
        }
        if ($hasC) {
            $cyno[$hasC]++; $hs = (int)$r['ship_type_id']; $cynoHulls[$hs] = ($cynoHulls[$hs] ?? 0) + 1;
            if ($r['v_char']) $cynoPilots[(int)$r['v_char']] = 1;
            $lastCyno = max($lastCyno, (int)$r['t']);
        }
        if ($hasCloak) $cloak++;
    }
    $lids = array_map(fn($r) => (int)$r['id'], $loss);
    $concord = 0;
    foreach (array_chunk($lids, 500) as $ch) $concord += (int)db_val('SELECT COUNT(DISTINCT kid) FROM inv WHERE eid = ' . CONCORD_CORP . ' AND r IN (' . (INV_CORP * 4) . ',' . (INV_CORP * 4 + 1) . ') AND kid IN (' . implode(',', $ch) . ')');
    $nK = count($byKill); $nL = count($loss);
    $list = function (array $m, array $names) { arsort($m); return array_map(fn($t, $n) => ['id' => $t, 'name' => $names[$t]['n'] ?? (string)$t, 'n' => $n], array_keys(array_slice($m, 0, 6, true)), array_slice($m, 0, 6, true)); };
    $cynoTotal = array_sum($cyno);
    $tags = [];
    if ($capKills) $tags[] = ['Flies capitals', 'hot'];
    if ($nK && $drops / $nK >= 0.2) $tags[] = ['Hot-drops with capitals', 'hot'];
    elseif ($drops && !$capKills) $tags[] = ['Seen with capitals', ''];
    if ($blopsFlown || ($nK && $blopsDrops / $nK >= 0.2)) $tags[] = ['Black ops dropper', 'hot'];
    if ($cyno['covert']) $tags[] = ['Covert cyno', 'hot'];
    if ($kind !== 'character' && $cynoTotal) $tags[] = ['Fields cyno pilots', 'hot'];
    elseif ($cyno['normal'] || $cyno['industrial']) $tags[] = ['Cyno pilot', 'hot'];
    if ($nL && $cloak / $nL >= 0.3) $tags[] = ['Flies cloaky', ''];
    if ($concord >= 2) $tags[] = ['Suicide ganker', 'hot'];
    $d = ['days' => THREAT_DAYS, 'kills' => $nK, 'losses' => $nL, 'tags' => array_map(fn($t) => ['label' => $t[0], 'hot' => $t[1] === 'hot'], $tags),
        'capKills' => $capKills, 'capFlown' => $list($capFlown, $tm), 'capPilots' => count($capPilots),
        'drops' => $drops, 'dropShare' => $nK ? round($drops / $nK * 100) : 0, 'dropCaps' => $list($dropCaps, $tm), 'blopsDrops' => $blopsDrops, 'blopsFlown' => $blopsFlown, 'lastDrop' => $lastDrop ?: null,
        'cyno' => $cyno, 'cynoTotal' => $cynoTotal, 'cynoHulls' => $list($cynoHulls, $itm), 'cynoPilots' => count($cynoPilots), 'lastCyno' => $lastCyno ?: null,
        'cloak' => $cloak, 'concord' => $concord];
    kv_set($key, ['at' => time(), 'd' => $d]);
    return $d;
}
