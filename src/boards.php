<?php
/* Personal and corporation boards: who can see them, who runs them, notes, Discord. */

const KIND_OF = ['character' => 'char', 'corporation' => 'corp'];

function board_get(string $kind, int $entity): ?array {
    return db_one('SELECT * FROM boards WHERE kind = ? AND entity_id = ?', [$kind, $entity]);
}
function board_by_id(int $id): ?array { return db_one('SELECT * FROM boards WHERE id = ?', [$id]); }

/* ---------- accounts: a main character and its linked alts ---------- */
function account_ids_of(int $main): array {
    return array_values(array_unique(array_merge([$main], array_map('intval', array_column(db_all('SELECT character_id FROM users WHERE main_id = ?', [$main]), 'character_id')))));
}
function account_ids(?array $u): array { return $u ? account_ids_of((int)$u['character_id']) : []; }
function account_corps(?array $u): array {
    if (!$u) return [];
    $ids = account_ids($u);
    return array_values(array_unique(array_filter(array_map('intval', array_column(db_all('SELECT corp_id FROM users WHERE character_id IN (' . implode(',', $ids) . ')'), 'corp_id')))));
}

/** Link a character that just proved itself through SSO to the logged-in account. */
function link_alt(array $main, int $alt): void {
    $mainId = (int)($main['main_id'] ?: $main['character_id']);
    if ($alt === $mainId) return;
    db_q('UPDATE users SET main_id = ? WHERE main_id = ?', [$mainId, $alt]);   // an account folded into this one brings its alts
    db_q('UPDATE users SET main_id = ? WHERE character_id = ?', [$mainId, $alt]);
    $mb = board_get('char', $mainId);
    if ($mb && !board_get('char', $alt)) db_q('INSERT INTO boards (kind, entity_id, visibility, created_by, created) VALUES (?, ?, ?, ?, ?)', ['char', $alt, 'members', $mainId, time()]);
}
function unlink_alt(array $u, int $alt): void {
    if ($alt === (int)$u['character_id'] || !in_array($alt, account_ids($u), true)) throw new RuntimeException('That character is not one of your alts.');
    db_q('UPDATE users SET main_id = NULL WHERE character_id = ?', [$alt]);
}

/* ---------- who may log in at all (set by the site admin) ---------- */
function access_rule(): array { return kv_get('access', ['mode' => 'any', 'ids' => []]); }
function access_allowed(array $u): bool {
    $r = access_rule();
    if ($r['mode'] !== 'list' || !empty($u['is_admin'])) return true;
    if ($u['main_id']) { $m = db_one('SELECT * FROM users WHERE character_id = ?', [$u['main_id']]); if ($m && $m['character_id'] != $u['character_id'] && access_allowed($m)) return true; }
    return in_array((int)$u['corp_id'], $r['ids'], true) || ($u['ally_id'] && in_array((int)$u['ally_id'], $r['ids'], true));
}

/** Is the viewer a member of this board: one of their own characters, or someone in the corp. */
function board_is_member(array $b, ?array $u): bool {
    if (!$u) return false;
    return $b['kind'] === 'char' ? in_array((int)$b['entity_id'], account_ids($u), true) : in_array((int)$b['entity_id'], account_corps($u), true);
}
function board_can_view(array $b, ?array $u): bool {
    return $b['visibility'] === 'public' || board_is_member($b, $u);
}
function board_can_admin(array $b, ?array $u): bool {
    if (!$u) return false;
    if ($b['kind'] === 'char') return in_array((int)$b['entity_id'], account_ids($u), true);
    if ((int)$u['corp_id'] !== (int)$b['entity_id']) {
        // a director alt on the same login can run the corp board too
        foreach (db_all('SELECT * FROM users WHERE corp_id = ? AND character_id IN (' . implode(',', account_ids($u)) . ')', [$b['entity_id']]) as $alt)
            if ((int)$alt['character_id'] !== (int)$u['character_id'] && board_can_admin($b, $alt)) return true;
        return false;
    }
    if ((int)$b['created_by'] === (int)$u['character_id'] || user_is_director($u)) return true;   // the site admin has no say over a corp's board
    $ci = kv_get("corpinfo:{$b['entity_id']}");
    return $ci && (int)($ci['ceo'] ?? 0) === (int)$u['character_id'];
}

function board_create(array $u, string $kind): array {
    if ($kind === 'char') $entity = (int)$u['character_id'];
    elseif ($kind === 'corp') {
        $entity = (int)$u['corp_id'];
        if ($entity < 98000000) throw new RuntimeException('NPC corporations cannot have a board. Join a player corporation first.');
    } else throw new RuntimeException('Unknown board type.');
    if ($b = board_get($kind, $entity)) return $b;
    db_q('INSERT INTO boards (kind, entity_id, visibility, created_by, created) VALUES (?, ?, ?, ?, ?)', [$kind, $entity, 'public', $u['character_id'], time()]);
    // a personal board covers every character on the login; alts start private so the link stays yours
    if ($kind === 'char') foreach (account_ids($u) as $alt) if ($alt !== $entity && !board_get('char', $alt))
        db_q('INSERT INTO boards (kind, entity_id, visibility, created_by, created) VALUES (?, ?, ?, ?, ?)', ['char', $alt, 'members', $u['character_id'], time()]);
    if ($kind === 'corp') entity_info('corporation', $entity);
    keep_mark($kind === 'char' ? 'character' : 'corporation', $entity);
    return board_get($kind, $entity);
}

function board_update(array $b, array $in): array {
    $vis = in_array($in['visibility'] ?? '', ['public', 'members'], true) ? $in['visibility'] : $b['visibility'];
    $hook = trim((string)($in['webhook'] ?? $b['webhook'] ?? ''));
    if ($hook !== '' && !preg_match(DISCORD_HOOK_RE, $hook))
        throw new RuntimeException('That does not look like a Discord webhook link.');
    $min = max(0, (float)($in['webhook_min'] ?? $b['webhook_min']));
    $blurb = mb_substr(trim((string)($in['blurb'] ?? $b['blurb'] ?? '')), 0, 400);
    db_q('UPDATE boards SET visibility = ?, webhook = ?, webhook_min = ?, blurb = ? WHERE id = ?', [$vis, $hook ?: null, $min, $blurb ?: null, $b['id']]);
    if ($hook && !$b['webhook']) db_q('UPDATE boards SET last_notified = ? WHERE id = ?', [time(), $b['id']]);
    if (array_key_exists('digest', $in)) {
        if ($in['digest']) kv_set('digest:' . $b['id'], kv_get('digest:' . $b['id']) ?: ['on' => true, 'week' => gmdate('o-W')]);
        else db_q('DELETE FROM kv WHERE k = ?', ['digest:' . $b['id']]);
    }
    return board_by_id((int)$b['id']);
}

/** Boards whose private mails and notes this viewer can see, as [kind => [entity_id => board]] */
function viewer_boards(?array $u): array {
    $out = ['char' => [], 'corp' => []];
    if (!$u) return $out;
    // notes live on the main character's board and on each corp board the account belongs to
    $corps = account_corps($u) ?: [0];
    foreach (db_all("SELECT * FROM boards WHERE (kind = 'char' AND entity_id = ?) OR (kind = 'corp' AND entity_id IN (" . implode(',', $corps) . "))", [$u['character_id']]) as $b)
        $out[$b['kind']][(int)$b['entity_id']] = $b;
    return $out;
}

/** Can this viewer open this killmail? Public mails yes; private ones only for the boards they belong to. */
function kill_visible(array $k, ?array $u): bool {
    if ($k['public']) return true;
    if (!$u) return false;
    $ids = [(int)$k['v_char'], (int)$k['v_corp']];
    foreach (attackers_of([(int)$k['id']])[(int)$k['id']] as $a) { $ids[] = (int)($a['character_id'] ?? 0); $ids[] = (int)($a['corporation_id'] ?? 0); }
    if (array_intersect(account_ids($u), $ids)) return true;
    foreach (account_corps($u) as $cid) if (in_array($cid, $ids, true) && board_get('corp', $cid)) return true;
    // public boards share what they synced
    foreach (array_unique($ids) as $id) {
        if (!$id) continue;
        foreach (['char', 'corp'] as $kind) { $b = board_get($kind, $id); if ($b && $b['visibility'] === 'public') return true; }
    }
    return false;
}

/* ---------- notes ---------- */
const NOTE_TAGS = ['Fleet op', 'Solo', 'Bait', 'Gate camp', 'Review', 'Whelp', 'Good fight'];

function notes_for(int $killId, ?array $u): array {
    $vb = viewer_boards($u);
    $out = [];
    foreach ($vb as $kind => $list) foreach ($list as $b) {
        $n = db_one('SELECT * FROM notes WHERE kill_id = ? AND board_id = ?', [$killId, $b['id']]);
        $out[] = ['board' => (int)$b['id'], 'kind' => $kind, 'label' => $kind === 'char' ? 'My notes' : (count($vb['corp']) > 1 ? 'Notes · ' . (names_map([$b['entity_id']])[(int)$b['entity_id']] ?? 'corp') : 'Corp notes'),
            'body' => $n['body'] ?? '', 'tags' => $n ? (json_decode((string)$n['tags'], true) ?: []) : [],
            'author' => $n ? (names_map([$n['author']])[(int)$n['author']] ?? '') : '', 'updated' => $n['updated'] ?? null];
    }
    return $out;
}
function note_save(array $u, int $killId, int $boardId, string $body, array $tags): void {
    $b = board_by_id($boardId);
    if (!$b || !board_is_member($b, $u)) throw new RuntimeException('You can only write notes on your own boards.');
    $tags = array_values(array_intersect($tags, NOTE_TAGS));
    db_upsert('notes', ['kill_id' => $killId, 'board_id' => $boardId, 'author' => $u['character_id'], 'body' => mb_substr($body, 0, 4000), 'tags' => json_encode($tags), 'updated' => time()], ['kill_id', 'board_id']);
}

/* ---------- Discord ---------- */
function discord_notify(): void {
    foreach (db_all('SELECT * FROM boards WHERE webhook IS NOT NULL') as $b) {
        $col = $b['kind'] === 'char' ? ['v_char', 'char_id'] : ['v_corp', 'corp_id'];
        $rows = db_all('SELECT * FROM killmails WHERE added > ? AND value >= ? AND id IN (SELECT kid FROM inv WHERE eid = ?) ORDER BY t LIMIT 10',
            [$b['last_notified'], $b['webhook_min'], $b['entity_id']]);
        $last = (int)$b['last_notified'];
        foreach ($rows as $k) {
            $loss = (int)$k[$col[0]] === (int)$b['entity_id'];
            $r = discord_post($b['webhook'], discord_embed($k, ($loss ? 'Loss: ' : 'Kill: '), $loss));
            if ($r['status'] === 429) break;
            $last = max($last, (int)$k['added']);
            usleep(600000);
        }
        if ($last > (int)$b['last_notified']) db_q('UPDATE boards SET last_notified = ? WHERE id = ?', [$last, $b['id']]);
    }
}
/** One killmail as a Discord embed. */
function discord_embed(array $k, string $prefix, bool $loss, ?string $note = null): array {
    $tm = types_map([$k['ship_type_id']]); $nm = names_map([$k['v_char'], $k['v_corp'], $k['fb_char']]); $sys = system_info((int)$k['system_id']);
    $ship = $tm[(int)$k['ship_type_id']]['n'] ?? 'Ship';
    return [
        'title' => $prefix . $ship,
        'url' => page_url('kill/' . $k['id']),   // a clean address: Discord previews it as the kill
        'color' => $loss ? 0xd0533a : 0x62ad6a,
        'thumbnail' => ['url' => "https://images.evetech.net/types/{$k['ship_type_id']}/render?size=128"],
        'description' => ($note ? "$note\n" : '') . sprintf("%s (%s) in %s\nFinal blow: %s · %d involved", $nm[(int)$k['v_char']] ?? 'Unknown pilot', $nm[(int)$k['v_corp']] ?? '', $sys['name'] ?? '?', $nm[(int)$k['fb_char']] ?? 'NPC', $k['n_att']),
        'fields' => [['name' => 'Value', 'value' => isk_text((float)$k['value']) . ' ISK', 'inline' => true]],
        'timestamp' => gmdate('c', (int)$k['t']),
    ];
}
function discord_post(string $hook, array $embed, ?string $content = null): array {
    $body = ['username' => site_name(), 'embeds' => [$embed]];
    if ($content) $body['content'] = $content;
    return http_req('POST', $hook, ['Content-Type: application/json'], json_encode($body));
}
const DISCORD_HOOK_RE = '~^https://(?:canary\.|ptb\.)?discord(?:app)?\.com/api/webhooks/\d+/[\w-]+$~';

/** Monday's weekly summary for boards that asked for one: last week's kills, losses, ISK, best kill and top pilots. */
function board_digests(bool $force = false): int {
    $sent = 0;
    $week = gmdate('o-W');
    if (!$force && (int)gmdate('N') !== 1) return 0;
    foreach (db_all("SELECT k, v FROM kv WHERE k LIKE 'digest:%'") as $row) {
        $d = json_decode($row['v'], true) ?: [];
        if (!$force && ($d['week'] ?? '') === $week) continue;
        $b = board_by_id((int)substr($row['k'], 7));
        if (!$b || !$b['webhook']) continue;
        $kind = $b['kind'] === 'char' ? 'character' : 'corporation'; $id = (int)$b['entity_id'];
        $end = time() - (time() % 86400) - ((int)gmdate('N') - 1) * 86400; $start = $end - 7 * 86400;
        if ($force) { $end = time(); $start = $end - 7 * 86400; }
        $c = ent_window(ent_spec($kind, $id), $start, $end);
        $k = db_one('SELECT COUNT(*) n, COALESCE(SUM(k.value), 0) isk FROM killmails k WHERE k.t BETWEEN ? AND ? AND k.npc = 0 AND ' . inv_where($c, 'kills'), [$start, $end]);
        $l = db_one('SELECT COUNT(*) n, COALESCE(SUM(k.value), 0) isk FROM killmails k WHERE k.t BETWEEN ? AND ? AND k.npc = 0 AND ' . inv_where($c, 'losses'), [$start, $end]);
        $best = db_one('SELECT * FROM killmails k WHERE k.t BETWEEN ? AND ? AND k.npc = 0 AND ' . inv_where($c, 'kills') . ' ORDER BY k.value DESC LIMIT 1', [$start, $end]);
        $worst = db_one('SELECT * FROM killmails k WHERE k.t BETWEEN ? AND ? AND k.npc = 0 AND ' . inv_where($c, 'losses') . ' ORDER BY k.value DESC LIMIT 1', [$start, $end]);
        $pil = [];
        if ($kind === 'corporation') {
            $ids = array_map('intval', array_column(db_all('SELECT k.id FROM killmails k WHERE k.t BETWEEN ? AND ? AND k.npc = 0 AND ' . inv_where($c, 'kills') . ' ORDER BY k.id DESC LIMIT 3000', [$start, $end]), 'id'));
            foreach (att_rows($ids) as $a) if ((int)$a['corp_id'] === $id && $a['char_id']) $pil[(int)$a['char_id']] = ($pil[(int)$a['char_id']] ?? 0) + 1;
            arsort($pil); $pil = array_slice($pil, 0, 5, true);
        }
        $nm = names_map(array_merge([$id], array_keys($pil)));
        $tm = types_map(array_filter([(int)($best['ship_type_id'] ?? 0), (int)($worst['ship_type_id'] ?? 0)]));
        $eff = $k['isk'] + $l['isk'] > 0 ? round($k['isk'] / ($k['isk'] + $l['isk']) * 100, 1) . '%' : '–';
        $url = rtrim((string)cfg('site_url'), '/');
        $fields = [['name' => 'Kills', 'value' => number_format((int)$k['n']) . ' · ' . isk_text((float)$k['isk']) . ' ISK', 'inline' => true],
            ['name' => 'Losses', 'value' => number_format((int)$l['n']) . ' · ' . isk_text((float)$l['isk']) . ' ISK', 'inline' => true],
            ['name' => 'Efficiency', 'value' => $eff, 'inline' => true]];
        if ($best) $fields[] = ['name' => 'Best kill', 'value' => '[' . ($tm[(int)$best['ship_type_id']]['n'] ?? 'Ship') . ' · ' . isk_text((float)$best['value']) . "]($url/share.php?p=" . rawurlencode('/kill/' . $best['id']) . ')', 'inline' => true];
        if ($worst) $fields[] = ['name' => 'Worst loss', 'value' => '[' . ($tm[(int)$worst['ship_type_id']]['n'] ?? 'Ship') . ' · ' . isk_text((float)$worst['value']) . "]($url/share.php?p=" . rawurlencode('/kill/' . $worst['id']) . ')', 'inline' => true];
        if ($pil) $fields[] = ['name' => 'Top pilots', 'value' => implode("
", array_map(fn($p, $n) => ($nm[$p] ?? $p) . " · $n", array_keys($pil), $pil)), 'inline' => false];
        $embed = ['title' => ($nm[$id] ?? 'Board') . ': week of ' . gmdate('j M', $start), 'url' => "$url/share.php?p=" . rawurlencode("/$kind/$id"), 'color' => 0x5fb4d6,
            'thumbnail' => ['url' => $kind === 'character' ? "https://images.evetech.net/characters/$id/portrait?size=128" : "https://images.evetech.net/corporations/$id/logo?size=128"],
            'fields' => $fields, 'footer' => ['text' => site_name() . ' weekly summary']];
        $r = discord_post($b['webhook'], $embed);
        if ($r['status'] >= 200 && $r['status'] < 300) { $sent++; $d['week'] = $week; kv_set($row['k'], $d); }
    }
    return $sent;
}

function isk_text(float $v): string {
    foreach ([[1e12, 't'], [1e9, 'b'], [1e6, 'm'], [1e3, 'k']] as [$d, $s]) if ($v >= $d) return number_format($v / $d, 2) . $s;
    return number_format($v, 0);
}
