<?php
/* Push notifications: kills and losses on a phone or desktop, sent by Wrecklog itself.
   Standard web push (RFC 8291 encryption, RFC 8292 VAPID signing); the keys are made on first use and kept in the database.
   Each device that turns notifications on is one subscription, kept in kv as push:<sha256 of its endpoint>. */

const PUSH_HOSTS = '~^https://(fcm\.googleapis\.com|android\.googleapis\.com|updates\.push\.services\.mozilla\.com|[a-z0-9.-]+\.push\.services\.mozilla\.com|web\.push\.apple\.com|[a-z0-9.-]+\.push\.apple\.com|[a-z0-9.-]+\.notify\.windows\.com)/~';
const PUSH_FRESH = 3 * 3600;   // only kills from the last 3 hours, so a history import never buzzes anyone's phone
const PUSH_BURST = 3;          // more than this many at once: one summary instead

function b64u_enc(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

/** The site's VAPID key pair: the public key as browsers want it, and the private key. */
function push_keys(): array {
    $k = kv_get('push_vapid');
    if ($k && !empty($k['pem'])) return $k;
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    if (!$key) throw new RuntimeException('This server cannot make the keys for notifications (OpenSSL without EC support).');
    openssl_pkey_export($key, $pem);
    $k = ['pub' => b64u_enc(push_point($key)), 'pem' => $pem];
    kv_set('push_vapid', $k);
    return $k;
}
/** An EC P-256 key's public point, uncompressed (65 bytes). */
function push_point($key): string {
    $d = openssl_pkey_get_details($key)['ec'];
    return "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT);
}
/** A raw 65-byte public point as a PEM key OpenSSL can use. */
function push_pem(string $point): string {
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/** Encrypt a message for one browser (aes128gcm, RFC 8291). */
function push_encrypt(string $payload, string $uaPub, string $auth, $eph = null, ?string $salt = null): string {   // $eph and $salt: only for checking against the RFC's worked example
    $eph ??= openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $asPub = push_point($eph);
    $secret = openssl_pkey_derive(openssl_pkey_get_public(push_pem($uaPub)), $eph, 32);
    if ($secret === false) throw new RuntimeException('Could not agree a key with this browser.');
    $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0" . $uaPub . $asPub, $auth);
    $salt ??= random_bytes(16);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    return $salt . pack('N', 4096) . chr(65) . $asPub . $ct . $tag;
}

/** The VAPID header: a short-lived ES256 token for the push service, signed with the site's key. */
function push_vapid(string $endpoint): string {
    $k = push_keys();
    $p = parse_url($endpoint);
    $site = (string)cfg('site_url', '');
    $claims = ['aud' => $p['scheme'] . '://' . $p['host'], 'exp' => time() + 12 * 3600, 'sub' => str_starts_with($site, 'https://') ? $site : 'mailto:admin@' . ($p['host'] ?? 'localhost')];
    $data = b64u_enc(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])) . '.' . b64u_enc(json_encode($claims, JSON_UNESCAPED_SLASHES));
    openssl_sign($data, $der, $k['pem'], OPENSSL_ALGO_SHA256);
    return 'vapid t=' . $data . '.' . b64u_enc(push_der2raw($der)) . ', k=' . $k['pub'];
}
/** OpenSSL signs ECDSA in DER; JWT wants r and s side by side, 32 bytes each. */
function push_der2raw(string $der): string {
    $p = 2; if (ord($der[1]) & 0x80) $p += ord($der[1]) & 0x7f;
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        $len = ord($der[$p + 1]); $int = substr($der, $p + 2, $len); $p += 2 + $len;
        $out .= str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
    }
    return $out;
}

/** Send one message to one device. Returns the push service's status: 201 sent, 404/410 the device has gone. */
function push_send(array $sub, array $msg): int {
    $body = push_encrypt(json_encode($msg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), b64url($sub['p256dh']), b64url($sub['auth']));
    $r = http_req('POST', $sub['endpoint'], ['Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 86400', 'Urgency: normal', 'Authorization: ' . push_vapid($sub['endpoint'])], $body, 15);
    return (int)$r['status'];
}

/* ---------- subscriptions ---------- */
function push_key(string $endpoint): string { return 'push:' . hash('sha256', $endpoint); }
function push_prefs(array $in): array {
    return ['mine' => !empty($in['mine']), 'corp' => !empty($in['corp']), 'watch' => !empty($in['watch']), 'kills' => !empty($in['kills']), 'losses' => !empty($in['losses']), 'min' => max(0, (float)($in['min'] ?? 0))];
}
function push_public(?array $s): ?array {
    return $s ? ['prefs' => $s['prefs'], 'sent' => (int)($s['sent'] ?? 0), 'lastSent' => $s['lastSent'] ?? null, 'created' => (int)$s['created']] : null;
}
/** Turn notifications on (or change what they cover) for one of this user's devices. */
function push_subscribe(array $u, array $sub, array $prefs): array {
    $ep = (string)($sub['endpoint'] ?? '');
    if (!preg_match(PUSH_HOSTS, $ep) || strlen($ep) > 1000) throw new RuntimeException('That browser uses a push service Wrecklog does not know.');
    $pk = b64url((string)($sub['keys']['p256dh'] ?? '')); $au = b64url((string)($sub['keys']['auth'] ?? ''));
    if (strlen($pk) !== 65 || $pk[0] !== "\x04" || strlen($au) < 16) throw new RuntimeException('The browser sent an incomplete subscription. Try turning notifications off and on again.');
    $key = push_key($ep);
    $old = kv_get($key);
    if ($old && (int)$old['uid'] !== (int)$u['character_id']) $old = null;   // a shared device now belongs to whoever signed in last
    $s = ['uid' => (int)$u['character_id'], 'endpoint' => $ep, 'p256dh' => $sub['keys']['p256dh'], 'auth' => $sub['keys']['auth'], 'prefs' => push_prefs($prefs),
        'cur' => $old['cur'] ?? [(int)db_val('SELECT MAX(added) FROM killmails'), (int)db_val('SELECT MAX(id) FROM killmails')],
        'created' => $old['created'] ?? time(), 'sent' => (int)($old['sent'] ?? 0), 'lastSent' => $old['lastSent'] ?? null];
    kv_set($key, $s);
    return push_public($s);
}
function push_get(array $u, string $endpoint): ?array {
    $s = kv_get(push_key($endpoint));
    return $s && (int)$s['uid'] === (int)$u['character_id'] ? $s : null;
}
function push_unsubscribe(array $u, string $endpoint): void {
    if (push_get($u, $endpoint)) db_q('DELETE FROM kv WHERE k = ?', [push_key($endpoint)]);
}
function push_test(array $u, string $endpoint): bool {
    $s = push_get($u, $endpoint);
    if (!$s) throw new RuntimeException('Turn notifications on first.');
    $st = push_send($s, ['title' => 'Notifications are on', 'body' => "Kills and losses will show up here, {$u['name']}.", 'url' => '#/watch', 'tag' => 'wl-test']);
    return $st >= 200 && $st < 300;
}

/** What one device should hear about: the pilot, their corp and their watchlist, as chosen. */
function push_eids(array $s): array {
    $p = $s['prefs']; $u = db_one('SELECT character_id, corp_id FROM users WHERE character_id = ?', [$s['uid']]);
    if (!$u) return [];
    $ids = [];
    if ($p['mine']) $ids[] = (int)$u['character_id'];
    if ($p['corp'] && $u['corp_id']) $ids[] = (int)$u['corp_id'];
    if ($p['watch']) foreach (db_all('SELECT entity_id FROM watches WHERE user_id = ?', [$s['uid']]) as $w) $ids[] = (int)$w['entity_id'];
    return array_values(array_unique(array_filter($ids)));
}
/** One kill as a notification. */
function push_message(array $k, array $who, bool $loss): array {
    $tm = types_map([$k['ship_type_id']]); $nm = names_map($who); $sys = system_info((int)$k['system_id']);
    $ship = $tm[(int)$k['ship_type_id']]['n'] ?? 'ship';
    $names = implode(', ', array_map(fn($i) => $nm[$i] ?? (string)$i, array_slice($who, 0, 2))) . (count($who) > 2 ? ' and others' : '');
    $where = $sys ? $sys['name'] . ($sys['region'] ? ', ' . $sys['region'] : '') : '';
    return ['title' => $loss ? "$names lost a $ship" : "$names killed a $ship", 'body' => isk_text((float)$k['value']) . " ISK · $where · " . (int)$k['n_att'] . ' involved',
        'url' => '#/kill/' . $k['id'], 'icon' => "https://images.evetech.net/types/{$k['ship_type_id']}/render?size=128", 'tag' => 'wl-kill-' . $k['id']];
}

/** Send new kills and losses to every device that asked. Runs every minute from the feed job. */
function push_run(): int {
    $sent = 0;
    foreach (db_all("SELECT k, v FROM kv WHERE k LIKE 'push:%'") as $row) {
        $s = json_decode($row['v'], true);
        if (!$s || empty($s['endpoint'])) continue;
        $p = $s['prefs']; [$ca, $ci] = $s['cur'] ?? [0, 0];
        $ids = push_eids($s);
        $rows = $ids ? db_all('SELECT * FROM killmails WHERE (added > ? OR (added = ? AND id > ?)) AND public = 1 AND npc = 0 AND value >= ? AND t >= ?
            AND id IN (SELECT kid FROM inv WHERE eid IN (' . implode(',', $ids) . ')) ORDER BY added, id LIMIT 60', [$ca, $ca, $ci, (float)$p['min'], time() - PUSH_FRESH]) : [];
        $msgs = []; $kills = [0, 0.0]; $losses = [0, 0.0]; $cur = [$ca, $ci];
        foreach ($rows as $k) {
            $cur = [(int)$k['added'], (int)$k['id']];
            $hit = db_all('SELECT eid, r FROM inv WHERE kid = ? AND eid IN (' . implode(',', $ids) . ')', [$k['id']]);
            $lost = array_values(array_filter($hit, fn($h) => (int)$h['r'] % 4 === ROLE_VICTIM));
            $loss = (bool)$lost;
            if ($loss ? empty($p['losses']) : empty($p['kills'])) continue;
            if ($loss) { $losses[0]++; $losses[1] += (float)$k['value']; } else { $kills[0]++; $kills[1] += (float)$k['value']; }
            $msgs[] = push_message($k, array_values(array_unique(array_map(fn($h) => (int)$h['eid'], $loss ? $lost : $hit))), $loss);
        }
        if (count($msgs) > PUSH_BURST) {
            $bits = [];
            if ($kills[0]) $bits[] = $kills[0] . ' kill' . ($kills[0] > 1 ? 's' : '') . ' (' . isk_text($kills[1]) . ' ISK)';
            if ($losses[0]) $bits[] = $losses[0] . ' loss' . ($losses[0] > 1 ? 'es' : '') . ' (' . isk_text($losses[1]) . ' ISK)';
            $msgs = [['title' => count($msgs) . ' new kills and losses', 'body' => implode(' and ', $bits), 'url' => '#/watch', 'tag' => 'wl-burst']];
        }
        $gone = false;
        foreach ($msgs as $m) {
            $st = push_send($s, $m);
            if ($st === 404 || $st === 410) { $gone = true; break; }
            if ($st >= 200 && $st < 300) { $sent++; $s['sent'] = (int)($s['sent'] ?? 0) + 1; $s['lastSent'] = time(); }
        }
        if ($gone) { wl_log('push: a device stopped accepting notifications, removing it'); db_q('DELETE FROM kv WHERE k = ?', [$row['k']]); continue; }
        // nothing new: keep the cursor near now, so a burst of late, old mails never buzzes anyone
        if (!$rows && $ca < time() - PUSH_FRESH) $cur = [time() - PUSH_FRESH, 0];
        if ($cur !== [$ca, $ci] || $msgs) { $s['cur'] = $cur; kv_set($row['k'], $s); }
    }
    return $sent;
}
