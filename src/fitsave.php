<?php
/* Save a kill's fit into the pilot's own saved fittings in EVE (ESI fittings), like zKillboard's "save fit".
   Needs one more EVE permission, asked for only when a pilot first saves a fit. */

const SCOPE_FITS = 'esi-fittings.write_fittings.v1';

/** A killmail slot number as the fittings endpoint names it; null for places a saved fit has no room for (implants and the like). */
function fit_flag(int $f): ?string {
    if ($f >= 11 && $f <= 18) return 'LoSlot' . ($f - 11);
    if ($f >= 19 && $f <= 26) return 'MedSlot' . ($f - 19);
    if ($f >= 27 && $f <= 34) return 'HiSlot' . ($f - 27);
    if ($f >= 92 && $f <= 99) return 'RigSlot' . ($f - 92);
    if ($f >= 125 && $f <= 128) return 'SubSystemSlot' . ($f - 125);
    return [87 => 'DroneBay', 158 => 'FighterBay', 5 => 'Cargo'][$f] ?? null;
}

/** The fitting ESI wants, built from a stored kill: modules in their slots, loaded charges, drones and cargo. */
function fit_from_kill(array $k): array {
    $km = km_unpack($k);
    $items = $km['victim']['items'] ?? [];
    $tm = types_map(array_map(fn($i) => (int)$i['item_type_id'], $items));
    $slots = []; $bags = [];
    foreach ($items as $i) {
        $flag = fit_flag((int)$i['flag']);
        if ($flag === null) continue;
        $tid = (int)$i['item_type_id']; $q = (int)($i['quantity_destroyed'] ?? 0) + (int)($i['quantity_dropped'] ?? 0);
        if ($q < 1) continue;
        $charge = ($tm[$tid]['c'] ?? 0) === 8;
        if (str_contains($flag, 'Slot') && !$charge) { $slots[$flag] = ['type_id' => $tid, 'flag' => $flag, 'quantity' => 1]; continue; }
        $bag = $charge && str_contains($flag, 'Slot') ? 'Cargo' : $flag;   // charges loaded in a module travel as cargo in a saved fit
        $bags[$bag . ':' . $tid] = ['type_id' => $tid, 'flag' => $bag, 'quantity' => ($bags[$bag . ':' . $tid]['quantity'] ?? 0) + $q];
    }
    $ship = $tm[(int)$k['ship_type_id']]['n'] ?? types_map([(int)$k['ship_type_id']])[(int)$k['ship_type_id']]['n'] ?? 'Ship';
    $who = names_map([(int)$k['v_char']])[(int)$k['v_char']] ?? '';
    $name = mb_substr(($who !== '' ? "$who's " : '') . $ship, 0, 50);
    $url = rtrim((string)cfg('site_url', ''), '/');
    return ['name' => $name, 'ship_type_id' => (int)$k['ship_type_id'], 'items' => array_values(array_merge($slots, $bags)),
        'description' => mb_substr("Saved from Wrecklog, kill {$k['id']}" . ($url ? ': ' . page_url('kill/' . $k['id']) : '') . '. Lost ' . date('Y-m-d', (int)$k['t']) . ', worth ' . isk_text((float)$k['value']) . ' ISK.', 0, 500)];
}

/** Save it. Returns ['ok' => true, 'name' => ...], or ['need' => 'scope'] when the pilot has not allowed saving fits yet. */
function fit_save(array $u, int $kid): array {
    $k = db_one('SELECT * FROM killmails WHERE id = ? AND public = 1', [$kid]);
    if (!$k) throw new RuntimeException('That kill is not here.');
    if (!user_has_scope($u, SCOPE_FITS)) return ['need' => 'scope'];
    $fit = fit_from_kill($k);
    if (!$fit['items']) throw new RuntimeException('This kill has no fitted modules to save.');
    $tok = sso_access_for($u);
    if (!$tok) return ['need' => 'scope'];
    $r = http_req('POST', ESI . '/characters/' . (int)$u['character_id'] . '/fittings/', ['X-Compatibility-Date: ' . cfg('esi_compat_date', '2026-05-19'), 'Accept: application/json', 'Content-Type: application/json', 'Authorization: Bearer ' . $tok], json_encode($fit), 20);
    if ($r['status'] >= 200 && $r['status'] < 300) return ['ok' => true, 'name' => $fit['name'], 'id' => (int)(json_decode($r['body'], true)['fitting_id'] ?? 0)];
    if ($r['status'] === 401 || $r['status'] === 403) return ['need' => 'scope'];
    $why = (string)(json_decode((string)$r['body'], true)['error'] ?? '');
    wl_log("fit save for {$u['character_id']} failed: {$r['status']} $why");
    throw new RuntimeException(stripos($why, 'max') !== false || stripos($why, 'limit') !== false
        ? 'Your saved fittings in EVE are full. Delete one in game, then try again.'
        : 'EVE didn\'t accept the fit' . ($why !== '' ? ": $why" : '.') . ' Try again in a minute.');
}
