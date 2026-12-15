<?php
/* Faction themes and the pilots who unlock them.
   Wrecklog's own theme and the four empire themes (Amarr, Caldari, Gallente, Minmatar) are free for everyone.
   The other faction themes unlock, for every character on the pilot's login, once the pilot has given SUPPORT_ISK
   or more in total to the site's donation character in game. Wrecklog reads that character's wallet journal
   (ESI, after the site admin connects it in Site admin › Supporters) once an hour and keeps every donation it sees,
   because EVE only shows the last 30 days of a journal. The site admin can also mark a pilot as a supporter by hand.
   Each visitor picks their own theme in Display settings; it is kept in a cookie and checked here on every page. */

const THEMES_FREE = ['wrecklog', 'amarr', 'caldari', 'gallente', 'minmatar'];
const SUPPORT_ISK = 50000000;
const SCOPE_WALLET = 'esi-wallet.read_character_wallet.v1';
/** Google Fonts each faction theme draws its text and headings in (loaded only while that theme is showing). */
const THEME_FONTS = [
    'amarr' => 'family=Spectral:wght@400;600&family=Cinzel:wght@400;700',
    'caldari' => 'family=Titillium+Web:wght@400;600&family=Rajdhani:wght@500;700',
    'gallente' => '',   // Exo 2 comes with Wrecklog (assets/fonts, @font-face in app.css)
    'minmatar' => 'family=Barlow:wght@400;600&family=Barlow+Condensed:wght@500;700',
    'angel' => 'family=Hind:wght@400;600&family=Teko:wght@400;600',
    'bloodraiders' => 'family=Alegreya+Sans:wght@400;700&family=Grenze:wght@400;700',
    'concord' => 'family=Source+Sans+3:wght@400;600&family=Oswald:wght@400;600',
    'drifters' => 'family=IBM+Plex+Sans:wght@400;600&family=Syncopate:wght@400;700',
    'edencom' => 'family=Rubik:wght@400;600&family=Electrolize',
    'guristas' => 'family=Saira:wght@400;600&family=Saira+Condensed:wght@400;600',
    'jove' => 'family=Quicksand:wght@400;600&family=Comfortaa:wght@400;700',
    'mordus' => 'family=Roboto+Condensed:wght@400;700',
    'ore' => 'family=Archivo:wght@400;600&family=Staatliches',
    'sansha' => 'family=Chakra+Petch:wght@400;600&family=Orbitron:wght@500;700',
    'serpentis' => 'family=Mulish:wght@400;600&family=Audiowide',
    'sisters' => 'family=Nunito+Sans:wght@400;600&family=Philosopher:wght@400;700',
    'triglavian' => 'family=Jura:wght@400;600&family=Tektur:wght@400;600',
    'photon' => 'family=Barlow+Semi+Condensed:wght@500;600;700',
];
const THEME_COOKIE = 'wl_theme', SCENE_COOKIE = 'wl_scene';

function theme_locked(string $t): bool { return isset(THEMES[$t]) && !in_array($t, THEMES_FREE, true); }
function theme_ok(string $t, ?array $u): bool { return isset(THEMES[$t]) && (!theme_locked($t) || user_supporter($u)); }

/** Every supporter: character id => ['isk' => given in total, 'grant' => marked by the site admin, 'since' => first seen]. */
function supporters_all(): array { $s = kv_get('supporters'); return is_array($s) ? $s : []; }

/** Has this login (the character, its main or any of its alts) unlocked the faction themes? The site owner always has. */
function user_supporter(?array $u): bool {
    if (!$u) return false;
    $o = site_owner_id();
    if ($o ? (int)$u['character_id'] === $o : !empty($u['is_admin'])) return true;
    $all = supporters_all();
    if (!$all) return false;
    $ids = account_ids_of((int)($u['main_id'] ?: $u['character_id']));
    $isk = 0.0;
    foreach ($ids as $id) {
        $r = $all[$id] ?? null;
        if (!$r) continue;
        if (!empty($r['grant'])) return true;
        $isk += (float)($r['isk'] ?? 0);
    }
    return $isk >= SUPPORT_ISK;
}

/** The character players give ISK to: the connected wallet, else the site owner. */
function donate_target(): ?array {
    $id = (int)kv_get('donate_char', 0) ?: site_owner_id();
    if (!$id) return null;
    $n = names_map([$id]);
    return ['id' => $id, 'name' => $n[$id] ?? (string)db_val('SELECT name FROM users WHERE character_id = ?', [$id])];
}
function support_how(): string {
    $t = donate_target();
    $isk = number_format(SUPPORT_ISK / 1e6) . 'm ISK';
    return $t && $t['name'] !== '' ? "Give $isk in game to {$t['name']} to unlock every theme." : "Ask the site admin how to unlock every theme.";
}

/*
 * A visitor's own look, from Display settings: a theme, and an animated scene ('' = the site's, 'theme' = their theme's
 * own, 'off', or one by name). Saved in this browser (cookies), and for a logged-in pilot on their login too, so it follows
 * them to every page, every browser and every board. A saved login wins over the cookies.
 */
function my_look_key(array $u): string { return 'vlook:' . (int)($u['main_id'] ?: $u['character_id']); }
function my_look(?array $u): ?array {
    if (!$u) return null;
    $l = kv_get(my_look_key($u));
    return is_array($l) ? ['theme' => (string)($l['theme'] ?? ''), 'scene' => (string)($l['scene'] ?? '')] : null;
}
function my_scene_ok(string $s, ?array $u): bool { return in_array($s, ['', 'theme', 'off'], true) || (isset(ANIM_ART[$s]) && (!theme_locked($s) || user_supporter($u))); }
/** Save a pilot's own look on their login. Locked themes and scenes only once they've unlocked them. */
function my_look_save(array $u, array $in): array {
    $t = (string)($in['theme'] ?? ''); $s = (string)($in['scene'] ?? '');
    if ($t !== '' && !theme_ok($t, $u)) throw new RuntimeException(isset(THEMES[$t]) ? THEMES[$t] . ' is a supporter theme. ' . support_how() : 'Unknown theme.');
    if (!my_scene_ok($s, $u)) throw new RuntimeException(isset(ANIM_ART[$s]) ? (THEMES[$s] ?? $s) . "'s scene is for supporters. " . support_how() : 'Unknown scene.');
    $l = ['theme' => $t, 'scene' => $s];
    kv_set(my_look_key($u), $l);
    return $l;
}

/** The theme this visitor picked for themselves in Display settings, if they may use it. */
function viewer_theme(?array $u): ?string {
    $m = my_look($u);
    $t = $m ? $m['theme'] : (string)($_COOKIE[THEME_COOKIE] ?? '');
    return $t !== '' && theme_ok($t, $u) ? $t : null;
}
/** The animated scene this visitor picked: null for the site's own, '' for none, 'theme' or a scene's key. */
function viewer_scene(?array $u): ?string {
    $m = my_look($u);
    $s = $m ? $m['scene'] : (string)($_COOKIE[SCENE_COOKIE] ?? '');
    if ($s === '' || !my_scene_ok($s, $u)) return null;
    return $s === 'off' ? '' : $s;
}

/** What Display settings needs to offer themes: the list, which are free, and whether this pilot has unlocked the rest. */
function theme_choices(?array $u): array {
    $t = donate_target();
    return ['list' => THEMES, 'free' => THEMES_FREE, 'unlocked' => user_supporter($u), 'fonts' => THEME_FONTS,
        'isk' => SUPPORT_ISK, 'to' => $t ? $t['name'] : '', 'toId' => $t ? $t['id'] : 0, 'wallet' => (bool)kv_get('donate_char', 0),
        'anim' => anim_list(), 'mine' => my_look($u), 'login' => (bool)$u];
}

/* ---------- donations, read from the donation character's wallet journal ---------- */

/**
 * New donations to the connected character since the last look. Runs from the sync job at most once an hour
 * ($force: the site admin pressed Check now). Returns how many new donations it found.
 */
function donations_sync(bool $force = false): int {
    $cid = (int)kv_get('donate_char', 0);
    if (!$cid) return 0;
    if (!$force && (int)kv_get('donate_at', 0) > time() - 3600) return 0;
    kv_set('donate_at', time());
    $u = db_one('SELECT * FROM users WHERE character_id = ?', [$cid]);
    if (!$u || !user_has_scope($u, SCOPE_WALLET)) { kv_set('donate_err', "Wrecklog can't read this character's wallet any more. Connect it again."); return 0; }
    $tok = sso_access_for($u);
    if (!$tok) { kv_set('donate_err', 'EVE refused the wallet permission (it was revoked or the password changed). Connect it again.'); return 0; }
    $seen = kv_get('donations');
    if (!is_array($seen)) $seen = [];
    $new = 0;
    for ($p = 1, $pages = 1; $p <= $pages && $p <= 50; $p++) {
        $h = null;
        $rows = esi('GET', "/characters/$cid/wallet/journal?page=$p", null, $tok, $h);
        if (!is_array($rows)) { kv_set('donate_err', 'EVE did not answer when asked for the wallet journal. Trying again within the hour.'); return $new; }
        $pages = max(1, (int)($h['x-pages'] ?? 1));
        foreach ($rows as $r) {
            if (!is_array($r) || ($r['ref_type'] ?? '') !== 'player_donation' || (float)($r['amount'] ?? 0) <= 0) continue;
            if ((int)($r['second_party_id'] ?? 0) !== $cid || !(int)($r['first_party_id'] ?? 0)) continue;
            $id = (string)(int)$r['id'];
            if (isset($seen[$id])) continue;
            $seen[$id] = [(int)$r['first_party_id'], (float)$r['amount'], strtotime((string)($r['date'] ?? '')) ?: time()];
            $new++;
        }
    }
    kv_set('donate_err', '');
    if ($new) {
        kv_set('donations', $seen);
        supporters_tally($seen);
        wl_log("donations: $new new");
    }
    return $new;
}

/** Add up each pilot's donations into the supporter list. Hand-marked supporters stay as they are. */
function supporters_tally(array $don): void {
    $sum = []; $first = [];
    foreach ($don as $d) { [$who, $amt, $t] = $d; $sum[$who] = ($sum[$who] ?? 0) + $amt; $first[$who] = min($first[$who] ?? PHP_INT_MAX, $t); }
    $all = supporters_all();
    foreach ($all as $id => $r) $all[$id]['isk'] = $sum[$id] ?? 0;
    foreach ($sum as $id => $isk) $all[$id] = ['isk' => $isk, 'grant' => !empty($all[$id]['grant']), 'since' => min((int)($all[$id]['since'] ?? PHP_INT_MAX), $first[$id])];
    $all = array_filter($all, fn($r) => !empty($r['grant']) || $r['isk'] > 0);
    kv_set('supporters', $all);
    names_need(array_keys($sum));
}

/** Mark (or unmark) a pilot as a supporter by hand, by name or id. Returns their name. */
function supporter_grant(string $who, bool $on): string {
    $id = ctype_digit(trim($who)) ? (int)trim($who) : 0;
    if (!$id) {
        $hit = array_values(array_filter(esi_ids(trim($who)), fn($x) => $x['cat'] === 'character'));
        if (!$hit) throw new RuntimeException('No character is called that. Check the spelling.');
        $id = $hit[0]['id'];
        db_upsert('names', ['id' => $id, 'cat' => 'character', 'name' => $hit[0]['name'], 'updated' => time()], ['id']);
    }
    $all = supporters_all();
    $r = $all[$id] ?? ['isk' => 0, 'grant' => false, 'since' => time()];
    $r['grant'] = $on;
    if ($on || $r['isk'] > 0) $all[$id] = $r; else unset($all[$id]);
    kv_set('supporters', $all);
    names_need([$id]);
    return names_map([$id])[$id] ?? "Character $id";
}

/** Site admin › Supporters. */
function supporters_page(): array {
    $all = supporters_all();
    $don = kv_get('donations');
    $don = is_array($don) ? $don : [];
    uasort($don, fn($a, $b) => $b[2] <=> $a[2]);
    $recent = array_slice($don, 0, 20, true);
    $names = names_map(array_merge(array_keys($all), array_map(fn($d) => $d[0], $recent), [(int)kv_get('donate_char', 0)]));
    $nm = fn($id) => $names[$id] ?? "Character $id";
    $cid = (int)kv_get('donate_char', 0);
    $wu = $cid ? db_one('SELECT * FROM users WHERE character_id = ?', [$cid]) : null;
    $list = [];
    foreach ($all as $id => $r) $list[] = ['id' => (int)$id, 'name' => $nm((int)$id), 'isk' => (float)$r['isk'], 'grant' => !empty($r['grant']), 'since' => (int)($r['since'] ?? 0),
        'ok' => !empty($r['grant']) || $r['isk'] >= SUPPORT_ISK];
    usort($list, fn($a, $b) => $b['isk'] <=> $a['isk'] ?: strcmp($a['name'], $b['name']));
    return [
        'isk' => SUPPORT_ISK, 'free' => THEMES_FREE, 'themes' => THEMES,
        'wallet' => $cid ? ['id' => $cid, 'name' => $nm($cid), 'ok' => $wu && user_has_scope($wu, SCOPE_WALLET), 'at' => (int)kv_get('donate_at', 0), 'error' => (string)kv_get('donate_err', '')] : null,
        'target' => donate_target(),
        'supporters' => $list,
        'recent' => array_values(array_map(fn($d) => ['id' => $d[0], 'name' => $nm($d[0]), 'isk' => $d[1], 't' => $d[2]], $recent)),
    ];
}
