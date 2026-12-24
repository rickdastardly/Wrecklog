<?php
/* Fake ESI, zKillboard, EVE SSO and Discord for tests/run.php. Data comes from data.json (real mails from the prototype). */
return function (string $method, string $url, ?string $body, array $headers = []) {
    static $D = null, $I = null;
    $dir = __DIR__;
    if ($D === null) {
        $D = json_decode(file_get_contents("$dir/data.json"), true);
        // the mails were recorded in Oct–Nov 2026; checks that look back 30 or 60 days lost them as time went on. Move them
        // forward by whole weeks (weekdays and hours stay the same) so the newest is always less than a week old.
        $newest = max(array_map(fn($k) => strtotime($k['km']['killmail_time']), $D['kms']));
        $shift = intdiv(max(0, time() - $newest), 7 * 86400) * 7 * 86400;
        if ($shift) foreach ($D['kms'] as &$k) $k['km']['killmail_time'] = gmdate('Y-m-d\\TH:i:s\\Z', strtotime($k['km']['killmail_time']) + $shift);
        unset($k);
        $I = ['name' => [], 'byName' => [], 'km' => []];
        foreach ($D['names'] as $n) { $I['name'][$n['id']] = $n; $I['byName'][strtolower($n['name'])] = $n; }
        foreach ($D['kms'] as $k) $I['km'][$k['km']['killmail_id']] = $k;
        foreach ($D['systems'] as $s) $I['sys'][$s['id']] = $s;
    }
    $p = parse_url($url); $path = $p['path'] ?? ''; parse_str($p['query'] ?? '', $q);
    $host = $p['host'] ?? '';
    $rick = 825291091;
    $involves = function ($k, $col, $id) { if (($k['km']['victim'][$col] ?? 0) == $id) return true; foreach ($k['km']['attackers'] as $a) if (($a[$col] ?? 0) == $id) return true; return false; };

    // CCP's client files, for the hull hardpoints: one build, its app index, a resource index listing two hulls, and a
    // small hull file with three turret locators (and a property list before them, as real files have)
    // DOTLAN's alliance page (the table at its top, as the real one has it): one alliance it knows, the rest 404
    if ($host === 'evemaps.dotlan.net') {
        if ($path !== '/alliance/99003214') return ['__status' => 404];
        return "<html><body><h2>Alliance</h2><table class=\"tablelist\">\n<tr class=\"tlr0\">\n  <td><b>Ticker</b></td>\n  <td>TEST</td>\n</tr>\n"
            . "<tr class=\"tlr0\">\n      <td><b>Members</b></td>\n      <td>1914</td>\n    </tr>\n    <tr class=\"tlr1\">\n      <td><b>Corporations</b></td>\n      <td>27</td>\n    </tr>\n</table></body></html>";
    }
    if ($host === 'binaries.eveonline.com') {
        if ($path === '/eveclient_TQ.json') return ['build' => '3123456', 'protected' => false];
        if ($path === '/eveonline_3123456.txt') return "app:/bin64/exefile.exe,aa/aa11_exefile,0,1,1\napp:/resfileindex.txt,c7/c7d3_resfileindex,0,1,1\n";
        if ($path === '/c7/c7d3_resfileindex') return "res:/dx9/model/ship/x.gr2,11/11aa_x,0,1,1\nres:/dx9/model/spaceobjectfactory/hulls/mf4_t1.black,4f/4fe2_mf4_t1,0,1,1\nres:/dx9/model/spaceobjectfactory/hulls/cf1_t1.black,0b/0b17_cf1_t1,0,1,1\n";
        return null;
    }
    if ($host === 'resources.eveonline.com') {
        if ($path !== '/4f/4fe2_mf4_t1') return null;
        $str = ['EveSOFDataHull', 'name', 'mf4_t1', 'isSkinned', 'locatorTurrets', 'EveSOFDataHullLocator', 'transform', 'locator_turret_1a', 'locator_turret_2a', 'locator_turret_2b'];
        $s = pack('v', count($str)) . implode('', array_map(fn($x) => $x . "\0", $str));
        $w = pack('v', 0);
        $ix = array_flip($str);
        $loc = function ($id, $name, $x, $y, $z) use ($ix) {
            $b = pack('v', $ix['EveSOFDataHullLocator']) . pack('v', $ix['name']) . pack('v', $ix[$name]) . pack('v', $ix['transform']) . pack('g16', 1, 0, 0, 0, 0, 1, 0, 0, 0, 0, 1, 0, $x, $y, $z, 1);
            return pack('V', $id) . pack('V', strlen($b)) . $b;
        };
        $hull = pack('v', $ix['EveSOFDataHull']) . pack('v', $ix['name']) . pack('v', $ix['mf4_t1']) . pack('v', $ix['isSkinned']) . "\x01"
            . pack('v', $ix['locatorTurrets']) . pack('V', 3) . $loc(2, 'locator_turret_1a', 1.5, 4.25, 10) . $loc(3, 'locator_turret_2a', -1.5, 4.25, 8) . $loc(4, 'locator_turret_2b', -2, 4, 8);
        return pack('V', 0xB1ACF11E) . pack('V', 1) . pack('V', strlen($s)) . $s . pack('V', strlen($w)) . $w . pack('V', 1) . pack('V', strlen($hull)) . $hull;
    }
    if ($host === 'esi.evetech.net') {
        if (preg_match('~^/killmails/(\d+)/([0-9a-f]+)/?$~', $path, $m)) { $k = $I['km'][$m[1]] ?? null; return $k && $k['zkb']['hash'] === $m[2] ? $k['km'] : null; }
        if ($path === '/universe/names' && $method === 'POST') { $out = []; foreach (json_decode($body, true) as $id) { if (isset($I['name'][$id])) $out[] = $I['name'][$id]; elseif ($id == 1000167) $out[] = ['id' => $id, 'name' => 'State War Academy', 'category' => 'corporation']; elseif ($id == 500010) $out[] = ['id' => 500010, 'name' => 'Guristas Pirates', 'category' => 'faction']; elseif ($id == 40000001) $out[] = ['id' => $id, 'name' => 'Stargate (X3-PBC)', 'category' => 'station']; } return $out; }
        if ($path === '/universe/ids' && $method === 'POST') {
            $out = [];
            foreach (json_decode($body, true) as $n) {
                $r = $I['byName'][strtolower($n)] ?? null;
                if ($r) { $out[['character' => 'characters', 'corporation' => 'corporations', 'alliance' => 'alliances'][$r['category']] ?? 'characters'][] = ['id' => $r['id'], 'name' => $r['name']]; continue; }
                foreach ($D['types'] as $tid => $t) if (strtolower($t['name']) === strtolower($n)) { $out['inventory_types'][] = ['id' => (int)$tid, 'name' => $t['name']]; break; }
            }
            return $out;
        }
        if (preg_match('~^/universe/types/(\d+)$~', $path, $m)) { $t = $D['types'][$m[1]] ?? null; if (!$t) return null; $da = []; foreach ($t['attrs'] as $k => $v) if ($k !== 'cargo') $da[] = ['attribute_id' => (int)$k, 'value' => $v];
            // meta group, as ESI gives it (attribute 1692): worked out from the name for the test data
            $mg = preg_match('/ II$/', $t['name']) ? 2 : (preg_match('/^(Federation Navy|Republic Fleet|Caldari Navy|Imperial Navy|Domination|Shadow Serpentis|True Sansha|Dread Guristas|Dark Blood|Khanid Navy|Ammatar Navy|Thukker|Syndicate|ORE|Sisters|Mordu)/', $t['name']) ? 4 : (preg_match('/^(Gist|Pith|Core|Corpum|Centum|Centii|Coreli|Corelum|Corpii|Corpus|Gistii|Gistum|Pithi|Pithum)/', $t['name']) ? 6 : 0));
            if ($mg) $da[] = ['attribute_id' => 1692, 'value' => $mg]; return ['type_id' => (int)$m[1], 'name' => $t['name'], 'group_id' => $t['group_id'], 'dogma_attributes' => $da, 'capacity' => $t['attrs']['cargo'] ?? 0, 'radius' => 41.0, 'graphic_id' => (int)$m[1] === 585 ? 46 : ((int)$m[1] === 638 ? 2140 : 0)]; }
        if (preg_match('~^/universe/graphics/(\d+)$~', $path, $m)) return ['46' => ['graphic_id' => 46, 'sof_hull_name' => 'mf4_t1', 'sof_race_name' => 'minmatar'], '2140' => ['graphic_id' => 2140, 'sof_hull_name' => 'gone_t1']][$m[1]] ?? null;
        if (preg_match('~^/universe/groups/(\d+)$~', $path, $m)) return isset($D['groups'][$m[1]]) ? $D['groups'][$m[1]] + ['group_id' => (int)$m[1], 'types' => array_map('intval', array_keys(array_filter($D['types'], fn($t) => $t['group_id'] == $m[1])))] : null;
        if (preg_match('~^/universe/categories/(\d+)$~', $path, $m)) return ['category_id' => (int)$m[1], 'groups' => array_map('intval', array_keys(array_filter($D['groups'], fn($g) => $g['category_id'] == $m[1])))];
        if ($path === '/wars') return [9002, 9001];
        if ($path === '/wars/9001') return ['id' => 9001, 'aggressor' => ['corporation_id' => 98665672, 'isk_destroyed' => 2.5e9, 'ships_killed' => 12], 'defender' => ['alliance_id' => 99100000, 'isk_destroyed' => 4e8, 'ships_killed' => 3],
            'allies' => [['corporation_id' => 98100003]], 'declared' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 20 * 86400), 'started' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 19 * 86400), 'mutual' => false, 'open_for_allies' => true];
        if ($path === '/wars/9002') return ['id' => 9002, 'aggressor' => ['alliance_id' => 99003214, 'isk_destroyed' => 0, 'ships_killed' => 0], 'defender' => ['corporation_id' => 98100004, 'isk_destroyed' => 0, 'ships_killed' => 0],
            'allies' => [], 'declared' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 90 * 86400), 'started' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 89 * 86400), 'finished' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 60 * 86400), 'mutual' => true, 'open_for_allies' => false];
        if ($path === '/wars/9001/killmails') return array_map(fn($k) => ['killmail_id' => $k['km']['killmail_id'], 'killmail_hash' => $k['zkb']['hash']], array_slice($D['kms'], 0, 6));
        if ($path === '/universe/systems') return array_map('intval', array_keys($I['sys']));
        if (preg_match('~^/universe/systems/(\d+)$~', $path, $m)) { $s = $I['sys'][$m[1]] ?? null; return $s ? ['name' => $s['name'], 'security_status' => $s['security_status'], 'constellation_id' => 20000000 + $s['region_id']] : null; }
        if (preg_match('~^/universe/constellations/(\d+)$~', $path, $m)) return ['region_id' => (int)$m[1] - 20000000, 'name' => 'C'];
        if (preg_match('~^/universe/regions/(\d+)$~', $path, $m)) return isset($D['regions'][$m[1]]) ? ['name' => $D['regions'][$m[1]]] : null;
        // Jita's daily history: 41 days for one item (a speculator's spike 5 days ago), nothing for the rest
        if ($path === '/markets/10000002/history/') { if ((int)($q['type_id'] ?? 0) !== 2913) return []; $o = []; for ($i = 40; $i >= 0; $i--) $o[] = ['date' => gmdate('Y-m-d', time() - $i * 86400), 'average' => 1000000 + $i * 10000 + ($i === 5 ? 9e6 : 0), 'highest' => 0, 'lowest' => 0, 'order_count' => 1, 'volume' => 1]; return $o; }
        if ($path === '/markets/prices') { $o = []; foreach ($D['prices'] as $id => $pr) $o[] = ['type_id' => (int)$id, 'average_price' => $pr, 'adjusted_price' => $pr]; $o[] = ['type_id' => 29990, 'average_price' => 225.4e6]; return $o; }
        if (preg_match('~^/characters/(\d+)$~', $path, $m)) return isset($D['chars'][$m[1]]) ? $D['chars'][$m[1]] + ['birthday' => '2012-03-14T18:22:00Z', 'security_status' => -3.41] : null;
        if (preg_match('~^/characters/(\d+)/corporationhistory$~', $path, $m)) return [['corporation_id' => 1000167, 'record_id' => 1, 'start_date' => '2012-03-14T18:22:00Z'], ['corporation_id' => 98100003, 'record_id' => 2, 'start_date' => '2016-07-01T10:00:00Z'], ['corporation_id' => 98665672, 'record_id' => 3, 'start_date' => '2021-11-20T19:05:00Z']];
        if (preg_match('~^/corporations/(\d+)/alliancehistory$~', $path, $m)) return [['alliance_id' => 99003214, 'record_id' => 7, 'start_date' => '2022-01-02T00:00:00Z'], ['record_id' => 6, 'start_date' => '2020-05-05T00:00:00Z']];
        if (preg_match('~^/alliances/(\d+)/corporations$~', $path, $m)) return [98665672, 98100003, 98100004];
        if (preg_match('~^/corporations/(\d+)$~', $path, $m)) return isset($D['corps'][$m[1]]) ? array_filter($D['corps'][$m[1]], fn($v) => $v !== null) : null;
        if (preg_match('~^/alliances/(\d+)$~', $path, $m)) return $D['allys'][$m[1]] ?? null;
        // saving a fit: tests read $GLOBALS['FIT_FAKE'] and can make EVE refuse with $GLOBALS['FIT_STATUS']
        if (preg_match('~^/characters/(\d+)/fittings/?$~', $path, $fm) && $method === 'POST') { if (!empty($GLOBALS['FIT_STATUS'])) return ['__status' => $GLOBALS['FIT_STATUS']]; $GLOBALS['FIT_FAKE'][] = ['char' => (int)$fm[1], 'fit' => json_decode($body, true), 'headers' => $headers]; return ['fitting_id' => 4242]; }
        if ($path === '/characters/affiliation') return array_map(fn($id) => isset($D['chars'][$id]['corporation_id']) ? array_filter(['character_id' => $id, 'corporation_id' => $D['chars'][$id]['corporation_id'], 'alliance_id' => $D['chars'][$id]['alliance_id'] ?? null]) : ['character_id' => $id, 'corporation_id' => 98665672, 'alliance_id' => 99003214], json_decode($body, true));
        if (preg_match('~^/characters/(\d+)/roles$~', $path)) return ['roles' => ['Director']];
        if (preg_match('~^/characters/(\d+)/wallet/journal$~', $path)) return $GLOBALS['WALLET_FAKE'] ?? [];
        if (preg_match('~^/characters/(\d+)/killmails/recent$~', $path, $m)) return array_map(fn($k) => ['killmail_id' => $k['km']['killmail_id'], 'killmail_hash' => $k['zkb']['hash']], array_slice($D['kms'], 0, 5));
        if (preg_match('~^/corporations/(\d+)/killmails/recent$~', $path, $m)) return array_map(fn($k) => ['killmail_id' => $k['km']['killmail_id'], 'killmail_hash' => $k['zkb']['hash']], array_values(array_filter($D['kms'], fn($k) => $involves($k, 'corporation_id', $m[1]))));
        return null;
    }
    if ($host === 'zkillboard.com') {
        if (preg_match('~^/autocomplete/([^/]+)/$~', $path, $m)) {
            $q = strtolower(rawurldecode($m[1])); $out = [];
            foreach ($D['names'] as $n) if (str_contains(strtolower($n['name']), $q) && count($out) < 10) $out[] = ['id' => $n['id'], 'name' => $n['name'], 'type' => $n['category']];
            return $out;
        }
        if (preg_match('~^/api/(character|corporation|alliance)ID/(\d+)/page/(\d+)/$~', $path, $m)) {
            if ($m[3] > 1) return [];
            $col = $m[1] . '_id';
            $rows = []; foreach ($D['kms'] as $i => $k) if ($involves($k, $col, $m[2])) $rows[] = $i % 2 ? ['killmail_id' => $k['km']['killmail_id'], 'zkb' => $k['zkb']] : $k['km'] + ['zkb' => $k['zkb']];
            return $rows;
        }
        if ($path === "/api/stats/characterID/$rick/") { $z = $D['zstats']; $z['activity'] = ['max' => 9]; for ($d = 0; $d < 7; $d++) for ($h = 0; $h < 24; $h++) $z['activity'][$d][$h] = ($h >= 18 && $h <= 22) ? 5 + $d : ($h % 5 === 0 ? 1 : 0); return $z; }
        if (preg_match('~^/api/killID/(\d+)/$~', $path, $m)) { $k = $I['km'][$m[1]] ?? null; return $k ? [['killmail_id' => (int)$m[1], 'zkb' => $k['zkb']]] : []; }
        return null;
    }
    if ($host === 'redisq.zkillboard.com') return ['package' => null];
    if ($host === 'api.github.com') {
        $gh = "$dir/_gh";
        if (preg_match('~^/repos/[\w.-]+/[\w.-]+/commits/main$~', $path)) { $h = trim((string)@file_get_contents("$gh/head")); return $h ? ['sha' => $h, 'commit' => ['message' => "Release $h\n\nbody", 'committer' => ['date' => '2026-12-05T20:00:00Z']]] : null; }
        if (preg_match('~/compare/e{40}\.\.\.~', $path)) return ['__status' => 404];   // an installed commit the branch no longer has (history rewritten)
        if (preg_match('~/compare/([0-9a-f]{40})\.\.\.([0-9a-f]{40})$~', $path, $m)) return ['ahead_by' => 2, 'commits' => [
            ['sha' => $m[2], 'commit' => ['message' => 'Second change', 'committer' => ['date' => '2026-12-05T20:00:00Z'], 'author' => ['name' => 'Sam']]],
            ['sha' => str_repeat('c', 40), 'commit' => ['message' => "First change\nmore", 'committer' => ['date' => '2026-12-05T19:00:00Z'], 'author' => ['name' => 'Sam']]]],
            'files' => [['filename' => 'src/views.php'], ['filename' => 'docker/Dockerfile']]];
        if (preg_match('~/git/trees/([0-9a-f]{40})$~', $path, $m)) return is_file("$gh/{$m[1]}.tree.json") ? json_decode(file_get_contents("$gh/{$m[1]}.tree.json"), true) : ['__status' => 404];
        // like GitHub: the tarball endpoint refuses an octet-stream Accept header
        if (preg_match('~/tarball/~', $path) && preg_grep('~^Accept:\s*application/octet-stream~i', $headers)) return ['__status' => 415];
        if (preg_match('~/tarball/([0-9a-f]{40})$~', $path, $m)) return is_file("$gh/{$m[1]}.tar.gz") ? file_get_contents("$gh/{$m[1]}.tar.gz") : null;
        return null;
    }
    if ($host === 'data.everef.net') { $f = $dir . '/_everef' . substr($path, strlen('/killmails')); return is_file($f) ? file_get_contents($f) : null; }
    if ($host === 'login.eveonline.com') {
        $key = openssl_pkey_get_private(file_get_contents("$dir/test-key.pem"));
        if ($path === '/oauth/jwks') { $d = openssl_pkey_get_details($key)['rsa']; $u = fn($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '='); return ['keys' => [['kty' => 'RSA', 'kid' => 'JWT-Signature-Key', 'alg' => 'RS256', 'use' => 'sig', 'n' => $u($d['n']), 'e' => $u($d['e'])]]]; }
        if ($path === '/v2/oauth/token') {
            parse_str($body, $f);
            if (str_starts_with((string)($f['refresh_token'] ?? ''), 'down-')) return ['__status' => 503];      // EVE's login is down
            if (str_starts_with((string)($f['refresh_token'] ?? ''), 'revoked-')) return ['__status' => 400];   // the pilot took the permission back
            $who = in_array($f['code'] ?? '', ['other', 'sold'], true) ? [90000005, 'Other Pilot'] : [$rick, 'Rick Dastardly'];
            $u = fn($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $claims = ['scp' => ($f['code'] ?? '') === 'narrow' ? ['esi-characters.read_corporation_roles.v1'] : array_merge(['esi-killmails.read_killmails.v1', 'esi-killmails.read_corporation_killmails.v1', 'esi-characters.read_corporation_roles.v1'], ($f['code'] ?? '') === 'fits' ? ['esi-fittings.write_fittings.v1'] : []), 'jti' => 'x', 'kid' => 'JWT-Signature-Key', 'sub' => "CHARACTER:EVE:{$who[0]}", 'azp' => 'testclient', 'tenant' => 'tranquility', 'tier' => 'live', 'region' => 'world', 'aud' => ['testclient', 'EVE Online'], 'name' => $who[1], 'owner' => ($f['code'] ?? '') === 'sold' ? 'buyer-account' : 'ownerhash' . $who[0], 'exp' => time() + 1200, 'iat' => time(), 'iss' => 'https://login.eveonline.com'];
            $h = $u(json_encode(['alg' => 'RS256', 'kid' => 'JWT-Signature-Key', 'typ' => 'JWT'])); $c = $u(json_encode($claims));
            openssl_sign("$h.$c", $sig, $key, OPENSSL_ALGO_SHA256);
            return ['access_token' => "$h.$c." . $u($sig), 'expires_in' => 1199, 'token_type' => 'Bearer', 'refresh_token' => (($f['code'] ?? '') === 'narrow' ? 'narrow-' : 'refresh-') . $who[0]];
        }
        return null;
    }
    if ($host === 'raw.githubusercontent.com' && preg_match('~/models/(\d+)_lite\.glb$~', $path, $m)) return file_get_contents(__DIR__ . '/model.glb');   // a bare glTF header: enough for model.php's check, and it works on any machine
    if ($host === 'api.cloudflare.com') {
        // a small fake of Cloudflare's API; tests read and change $GLOBALS['CF_FAKE']
        $T = '6ff42ae2-765d-4adf-8112-31c55c1551ef';
        if (!isset($GLOBALS['CF_FAKE'])) $GLOBALS['CF_FAKE'] = is_file("$dir/_cf.json") ? json_decode(file_get_contents("$dir/_cf.json"), true) : ['zone' => ['id' => 'z1', 'name' => 'gurista.co.uk', 'account' => ['id' => 'acc1']], 'tunnel' => $T,
            'records' => [['type' => 'CNAME', 'name' => 'kb.gurista.co.uk', 'content' => "$T.cfargotunnel.com", 'proxied' => true]],
            'config' => ['ingress' => [['hostname' => 'kb.gurista.co.uk', 'service' => 'http://web:80'], ['service' => 'http_status:404']]]];
        $S = &$GLOBALS['CF_FAKE'];
        $ok = fn($r) => ['success' => true, 'errors' => [], 'result' => $r];
        $path = substr($path, strlen('/client/v4'));
        if ($path === '/zones') return $ok(array_values(array_filter([$S['zone']], fn($z) => $z['name'] === ($q['name'] ?? ''))));
        if ($path === '/zones/' . $S['zone']['id'] . '/dns_records') {
            if ($method === 'GET') return $ok(array_values(array_filter($S['records'], fn($r) => $r['name'] === ($q['name'] ?? ''))));
            if ($method === 'POST') { $r = json_decode($body, true) + ['id' => 'r' . count($S['records'])]; $S['records'][] = $r; return $ok($r); }
        }
        if ($path === '/accounts/' . $S['zone']['account']['id'] . '/cfd_tunnel/' . $S['tunnel'] . '/configurations') {
            if ($method === 'GET') return $ok(['config' => $S['config']]);
            if ($method === 'PUT') { $S['config'] = json_decode($body, true)['config']; $S['puts'] = ($S['puts'] ?? 0) + 1; return $ok(['config' => $S['config']]); }
        }
        return ['success' => false, 'errors' => [['message' => 'Not found']]];
    }
    // a fake push service: tests read $GLOBALS['PUSH_FAKE'] (what was sent) and set $GLOBALS['PUSH_STATUS'] (how it answers)
    if ($host === 'fcm.googleapis.com') { $GLOBALS['PUSH_FAKE'][] = ['url' => $url, 'headers' => $headers, 'body' => $body]; return ['__status' => $GLOBALS['PUSH_STATUS'] ?? 201]; }
    if ($host === 'discord.com') { file_put_contents("$dir/_discord.log", $body . "\n", FILE_APPEND); return ['ok' => true]; }
    return null;
};
