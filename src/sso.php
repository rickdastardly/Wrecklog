<?php
/* EVE SSO (OAuth 2.0, v2 endpoints). */

const SSO_AUTH = 'https://login.eveonline.com/v2/oauth/authorize';
const SSO_TOKEN = 'https://login.eveonline.com/v2/oauth/token';
const SSO_JWKS = 'https://login.eveonline.com/oauth/jwks';

const SCOPES_PILOT = ['esi-killmails.read_killmails.v1'];
const SCOPES_DIRECTOR = ['esi-killmails.read_killmails.v1', 'esi-killmails.read_corporation_killmails.v1', 'esi-characters.read_corporation_roles.v1'];

function sso_redirect_url(array $scopes): string {
    $state = bin2hex(random_bytes(16));
    $_SESSION['sso_state'] = $state;
    return SSO_AUTH . '?' . http_build_query([
        'response_type' => 'code',
        'redirect_uri' => cfg('site_url') . '/callback.php',
        'client_id' => cfg('eve_client_id'),
        'scope' => implode(' ', $scopes),
        'state' => $state,
    ]);
}

function sso_token(array $form): ?array {
    $r = http_req('POST', SSO_TOKEN, [
        'Authorization: Basic ' . base64_encode(cfg('eve_client_id') . ':' . cfg('eve_client_secret')),
        'Content-Type: application/x-www-form-urlencoded',
        'Host: login.eveonline.com',
    ], http_build_query($form));
    $GLOBALS['WL_SSO_STATUS'] = $r['status'];   // (sso_access_for tells a refused token from EVE being down)
    if ($r['status'] !== 200) { wl_log("SSO token {$r['status']} " . substr($r['body'], 0, 200)); return null; }
    return json_decode($r['body'], true);
}

function b64url(string $s): string { return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }

/** Verify an SSO access token and return its claims, or null. */
function sso_verify(string $jwt): ?array {
    $p = explode('.', $jwt);
    if (count($p) !== 3) return null;
    [$h64, $c64, $s64] = $p;
    $head = json_decode(b64url($h64), true);
    $claims = json_decode(b64url($c64), true);
    if (!$head || !$claims || ($head['alg'] ?? '') !== 'RS256') return null;

    $jwks = kv_get('sso_jwks');
    if (!$jwks || ($jwks['at'] ?? 0) < time() - 86400 || !sso_find_key($jwks['keys'] ?? [], $head['kid'] ?? '')) {
        $fresh = http_json('GET', SSO_JWKS);
        if ($fresh && !empty($fresh['keys'])) { $jwks = ['at' => time(), 'keys' => $fresh['keys']]; kv_set('sso_jwks', $jwks); }
    }
    $jwk = sso_find_key($jwks['keys'] ?? [], $head['kid'] ?? '');
    if (!$jwk) return null;
    $pem = jwk_to_pem(b64url($jwk['n']), b64url($jwk['e']));
    if (openssl_verify("$h64.$c64", b64url($s64), $pem, OPENSSL_ALGO_SHA256) !== 1) return null;

    $iss = $claims['iss'] ?? '';
    if (!in_array($iss, ['login.eveonline.com', 'https://login.eveonline.com'], true)) return null;
    $aud = (array)($claims['aud'] ?? []);
    if (!in_array(cfg('eve_client_id'), $aud, true)) return null;
    if (($claims['exp'] ?? 0) < time() - 30) return null;
    if (!preg_match('/^CHARACTER:EVE:(\d+)$/', (string)($claims['sub'] ?? ''), $m)) return null;
    $claims['character_id'] = (int)$m[1];
    $claims['scopes'] = is_array($claims['scp'] ?? null) ? $claims['scp'] : array_filter([(string)($claims['scp'] ?? '')]);
    return $claims;
}
function sso_find_key(array $keys, string $kid): ?array {
    foreach ($keys as $k) if (($k['kid'] ?? '') === $kid && ($k['kty'] ?? '') === 'RSA') return $k;
    return null;
}

/* minimal DER encoder to turn a JWK modulus/exponent into a PEM public key */
function der_len(int $n): string {
    if ($n < 128) return chr($n);
    $b = ltrim(pack('N', $n), "\0");
    return chr(0x80 | strlen($b)) . $b;
}
function der_int(string $bin): string {
    $bin = ltrim($bin, "\0");
    if ($bin === '' || ord($bin[0]) > 0x7f) $bin = "\0" . $bin;
    return "\x02" . der_len(strlen($bin)) . $bin;
}
function jwk_to_pem(string $n, string $e): string {
    $rsa = der_int($n) . der_int($e);
    $rsa = "\x30" . der_len(strlen($rsa)) . $rsa;
    $algo = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
    $bits = "\x03" . der_len(strlen($rsa) + 1) . "\0" . $rsa;
    $spki = "\x30" . der_len(strlen($algo . $bits)) . $algo . $bits;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/** Exchange a login code; creates or updates the user row and returns it. */
function sso_login(string $code): ?array {
    $t = sso_token(['grant_type' => 'authorization_code', 'code' => $code]);
    if (!$t || empty($t['access_token'])) return null;
    $c = sso_verify($t['access_token']);
    if (!$c) return null;
    $id = $c['character_id'];
    $pub = esi('GET', "/characters/$id");
    $now = time();
    $prev = db_one('SELECT * FROM users WHERE character_id = ?', [$id]);
    $row = [
        'character_id' => $id,
        'name' => $c['name'] ?? ($pub['name'] ?? "Character $id"),
        'corp_id' => $pub['corporation_id'] ?? ($prev['corp_id'] ?? null),
        'ally_id' => $pub['alliance_id'] ?? null,
        'owner_hash' => $c['owner'] ?? null,
        'scopes' => implode(' ', $c['scopes']),
        'refresh' => !empty($t['refresh_token']) && $c['scopes'] ? seal($t['refresh_token']) : ($prev['refresh'] ?? null),
        'last_login' => $now,
        'created' => $prev['created'] ?? $now,
    ];
    // a different owner hash means the character changed hands: drop what the old owner granted
    if ($prev && $prev['owner_hash'] && $prev['owner_hash'] !== $row['owner_hash']) {
        $row['refresh'] = $c['scopes'] && !empty($t['refresh_token']) ? seal($t['refresh_token']) : null;
        $row['roles'] = null;
        db_q('DELETE FROM boards WHERE kind = ? AND entity_id = ?', ['char', $id]);
        // and from the old owner's login: still linked as their alt, the buyer's login would land on the seller's main
        // (callback.php logs in as main_id) with the seller's boards, notes and admin rights. A sold main lets go of
        // its alts the same way, so the buyer doesn't get the seller's other characters either
        db_q('UPDATE users SET main_id = NULL WHERE character_id = ? OR main_id = ?', [$id, $id]);
        db_q('DELETE FROM watches WHERE user_id = ?', [$id]);   // the seller's watchlist and its alerts (their Discord) stay theirs
        db_q('DELETE FROM kv WHERE k = ?', ['alerts:' . $id]);
        wl_log("login: character $id is on a different EVE account than before; unlinked it from its old login");
    }
    // a login asking for fewer permissions (a board login, say) keeps what the pilot granted before
    $had = array_filter(explode(' ', (string)($prev['scopes'] ?? '')));
    if ($prev && !empty($prev['refresh']) && $prev['owner_hash'] === $row['owner_hash'] && !array_diff($c['scopes'], $had) && array_diff($had, $c['scopes'])) {
        $row['scopes'] = $prev['scopes']; $row['refresh'] = $prev['refresh'];
    }
    if (!site_owner_id() && db_val('SELECT COUNT(*) FROM users') == 0) $row['is_admin'] = 1;   // only without OWNER_ID: see site_admin_ok
    db_upsert('users', $row, ['character_id']);
    db_upsert('names', ['id' => $id, 'cat' => 'character', 'name' => $row['name'], 'corp_id' => $row['corp_id'], 'ally_id' => $row['ally_id'], 'updated' => $now], ['id']);
    if (in_array('esi-characters.read_corporation_roles.v1', $c['scopes'], true)) {
        $roles = esi('GET', "/characters/$id/roles", null, $t['access_token']);
        if (is_array($roles)) db_q('UPDATE users SET roles = ? WHERE character_id = ?', [json_encode($roles['roles'] ?? []), $id]);
    }
    return db_one('SELECT * FROM users WHERE character_id = ?', [$id]);
}

/** Fresh access token for a stored user, or null if they never granted scopes or revoked them. */
function sso_access_for(array $user): ?string {
    $rt = unseal($user['refresh'] ?? null);
    if (!$rt) return null;
    $t = sso_token(['grant_type' => 'refresh_token', 'refresh_token' => $rt]);
    if (!$t || empty($t['access_token'])) {
        // only a token EVE refused (400 invalid_grant, 401) is thrown away. A timeout or an outage at EVE's end (0, 5xx)
        // used to clear every pilot's token on the next sync, so their private killmails stopped until they logged in again
        $st = (int)($GLOBALS['WL_SSO_STATUS'] ?? 0);
        if ($st !== 400 && $st !== 401) return null;
        db_q('UPDATE users SET refresh = NULL WHERE character_id = ?', [$user['character_id']]);
        wl_log("refresh token for {$user['character_id']} no longer works; cleared");
        return null;
    }
    if (!empty($t['refresh_token']) && $t['refresh_token'] !== $rt) db_q('UPDATE users SET refresh = ? WHERE character_id = ?', [seal($t['refresh_token']), $user['character_id']]);
    return $t['access_token'];
}

function user_has_scope(array $u, string $s): bool { return in_array($s, explode(' ', (string)$u['scopes']), true) && !empty($u['refresh']); }
function user_is_director(array $u): bool {
    $r = json_decode((string)($u['roles'] ?? '[]'), true) ?: [];
    return in_array('Director', $r, true);
}
