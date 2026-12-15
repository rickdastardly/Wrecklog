<?php
/* Where a hull's guns really sit: the turret locators in CCP's own ship data, for the 3D view on kill pages.
 *
 * A ship type has a graphic (ESI /universe/types), and the graphic names its Space Object Factory hull (ESI
 * /universe/graphics: sof_hull_name). The hull is a file in the game client, res:/dx9/model/spaceobjectfactory/hulls/
 * <name>.black, holding among much else a list "locatorTurrets": one named transform per turret mount,
 * locator_turret_<slot><letter> (locator_xl_<slot><letter> on capitals). The client's resource index (the same one the
 * launcher downloads from binaries.eveonline.com) says where that file is on resources.eveonline.com.
 *
 * Results are kept in data/sof: the hull list for each game build, and each type's hardpoints for 30 days (a type
 * with none, or a failed fetch, is asked about again after a day). */

const SOF_BIN = 'https://binaries.eveonline.com/';
const SOF_RES = 'https://resources.eveonline.com/';
const SOF_HULLS = 'res:/dx9/model/spaceobjectfactory/hulls/';

function sof_dir(): string {
    $d = WL_ROOT . '/data/sof';
    if (!is_dir($d)) @mkdir($d, 0775, true);
    return $d;
}

/** Download to a file, without holding the body in memory (the resource index is tens of MB). */
function sof_download(string $url, string $file, int $timeout = 180): bool {
    if (getenv('WRECKLOG_FIXTURES')) {
        $r = http_req('GET', $url);
        return $r['status'] === 200 && file_put_contents($file, $r['body']) !== false;
    }
    $fh = @fopen("$file.part", 'wb');
    if (!$fh) return false;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3, CURLOPT_USERAGENT => http_ua(), CURLOPT_ENCODING => '']);
    $ok = curl_exec($ch) !== false && (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
    curl_close($ch);
    fclose($fh);
    if (!$ok) { @unlink("$file.part"); return false; }
    return rename("$file.part", $file);
}

/** hull name (lower case) => its path on resources.eveonline.com, for the live game build. Checked once a day. */
function sof_hull_index(): array {
    $f = sof_dir() . '/hulls.json';
    $cur = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    if ($cur && ($cur['checked'] ?? 0) > time() - 86400) return $cur['hulls'] ?? [];
    $lock = @fopen(sof_dir() . '/hulls.lock', 'c');
    if ($lock) flock($lock, LOCK_EX);
    try {
        clearstatcache(true, $f);
        $cur = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
        if ($cur && ($cur['checked'] ?? 0) > time() - 86400) return $cur['hulls'] ?? [];
        $tq = http_json('GET', SOF_BIN . 'eveclient_TQ.json');
        $build = (string)($tq['build'] ?? '');
        if ($build === '' || !ctype_digit($build)) return $cur['hulls'] ?? [];
        if (($cur['build'] ?? '') === $build && !empty($cur['hulls'])) {
            $cur['checked'] = time();
            file_put_contents($f, json_encode($cur));
            return $cur['hulls'];
        }
        // the build's app index names the resource index file
        $app = http_req('GET', SOF_BIN . "eveonline_$build.txt", [], null, 60);
        if ($app['status'] !== 200 || !preg_match('~^app:/resfileindex\.txt,([^,\s]+)~m', $app['body'], $m)) {
            wl_log("hardpoints: no resource index for build $build");
            return $cur['hulls'] ?? [];
        }
        $tmp = sof_dir() . '/resfileindex.txt';
        if (!sof_download(SOF_BIN . $m[1], $tmp)) { wl_log('hardpoints: resource index download failed'); return $cur['hulls'] ?? []; }
        $hulls = [];
        $fh = fopen($tmp, 'rb');
        $n = strlen(SOF_HULLS);
        while (($line = fgets($fh)) !== false) {
            if (strncasecmp($line, SOF_HULLS, $n) !== 0) continue;
            $p = explode(',', trim($line));
            if (count($p) >= 2 && preg_match('~^([a-z0-9_\-]+)\.black$~i', substr($p[0], $n), $hm) && preg_match('~^[A-Za-z0-9/_\-]+$~', $p[1]))
                $hulls[strtolower($hm[1])] = $p[1];
        }
        fclose($fh);
        @unlink($tmp);
        if (!$hulls) { wl_log('hardpoints: the resource index lists no hulls'); return $cur['hulls'] ?? []; }
        file_put_contents($f, json_encode(['build' => $build, 'checked' => time(), 'hulls' => $hulls]));
        return $hulls;
    } finally {
        if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    }
}

/**
 * The turret locators in a hull's .black file: [name => [x, y, z]] in the hull's own model space (metres).
 * A .black file is CCP's binary object format: a string table, then objects that are each length-prefixed and hold
 * named properties. Property values carry no type, so reading the whole file needs every class's schema; this
 * reads only the one list it needs. It looks for the property name "locatorTurrets" and accepts it only where what
 * follows parses exactly as a list of EveSOFDataHullLocator objects (name and a 4×4 transform, nothing else).
 */
function sof_black_turrets(string $bin): ?array {
    $len = strlen($bin);
    if ($len < 16) return null;
    if (substr($bin, 0, 2) === "\x1f\x8b") { $bin = @gzdecode($bin); if ($bin === false) return null; $len = strlen($bin); }
    $u32 = fn(int $p) => $p + 4 <= $len ? unpack('V', $bin, $p)[1] : null;
    $u16 = fn(int $p) => $p + 2 <= $len ? unpack('v', $bin, $p)[1] : null;
    if ($u32(0) !== 0xB1ACF11E || $u32(4) !== 1) return null;
    // string table: u32 byte length, u16 count, C strings
    $sl = $u32(8); if ($sl === null || 12 + $sl > $len) return null;
    $cnt = $u16(12); $p = 14; $strings = [];
    for ($i = 0; $i < $cnt; $i++) { $z = strpos($bin, "\0", $p); if ($z === false || $z >= 12 + $sl) return null; $strings[] = substr($bin, $p, $z - $p); $p = $z + 1; }
    $p = 12 + $sl;
    // wide string table, skipped
    $wl = $u32($p); if ($wl === null) return null;
    $body = $p + 4 + $wl; if ($body > $len) return null;
    $ix = array_flip(array_reverse($strings, true));
    foreach (['locatorTurrets', 'EveSOFDataHullLocator', 'name', 'transform'] as $s) if (!isset($ix[$s])) return [];
    [$iL, $iT, $iN, $iX] = [$ix['locatorTurrets'], $ix['EveSOFDataHullLocator'], $ix['name'], $ix['transform']];
    $needle = pack('v', $iL);
    for ($at = strpos($bin, $needle, $body); $at !== false; $at = strpos($bin, $needle, $at + 1)) {
        $q = $at + 2; $n = $u32($q); $q += 4;
        if ($n === null || $n > 400) continue;
        $out = []; $ok = true;
        for ($i = 0; $i < $n && $ok; $i++) {
            $id = $u32($q); $bl = $u32($q + 4);
            if (!$id || $bl === null || $bl < 4 || $q + 8 + $bl > $len) { $ok = false; break; }
            $r = $q + 8; $end = $r + $bl;
            if ($u16($r) !== $iT) { $ok = false; break; }
            $r += 2; $name = null; $tr = null;
            while ($r < $end) {
                $prop = $u16($r); $r += 2;
                if ($prop === $iN) { $si = $u16($r); $r += 2; if ($si === null || $si >= count($strings)) { $ok = false; break; } $name = $strings[$si]; }
                elseif ($prop === $iX) { if ($r + 64 > $end) { $ok = false; break; } $tr = array_values(unpack('g16', $bin, $r)); $r += 64; }
                else { $ok = false; break; }
            }
            if (!$ok || $r !== $end || $name === null || $tr === null) { $ok = false; break; }
            foreach ([12, 13, 14] as $k) if (!is_finite($tr[$k])) $ok = false;
            if ($ok) $out[$name] = [round($tr[12], 3), round($tr[13], 3), round($tr[14], 3)];
            $q = $end;
        }
        if ($ok && $n > 0) return $out;
    }
    return [];
}

/**
 * A ship type's turret hardpoints, by slot: ['hull' => name, 'slots' => ['1' => [[x,y,z], ...], ...]], or
 * ['none' => why] when CCP's data has none for it (or couldn't be fetched just now).
 */
function hardpoints(int $type): array {
    $f = sof_dir() . "/hp-$type.json";
    if (is_file($f)) {
        $c = json_decode((string)file_get_contents($f), true);
        if (is_array($c) && ($c['at'] ?? 0) > time() - (isset($c['none']) ? 86400 : 30 * 86400)) { unset($c['at']); return $c; }
    }
    $save = function (array $r) use ($f) { file_put_contents($f, json_encode($r + ['at' => time()])); unset($r['at']); return $r; };
    $t = esi_quiet('GET', "/universe/types/$type");
    if ($t === false) return ['none' => 'EVE\'s servers didn\'t answer just now.'];
    $gid = (int)($t['graphic_id'] ?? 0);
    if (!$gid) return $save(['none' => 'This type has no graphic in CCP\'s data.']);
    $g = esi_quiet('GET', "/universe/graphics/$gid");
    if ($g === false) return ['none' => 'EVE\'s servers didn\'t answer just now.'];
    $hull = strtolower((string)($g['sof_hull_name'] ?? ''));
    if ($hull === '' || !preg_match('~^[a-z0-9_\-]+$~', $hull)) return $save(['none' => 'CCP\'s data names no hull for this ship.']);
    $path = sof_hull_index()[$hull] ?? null;
    if (!$path) return ['none' => 'The game\'s file list couldn\'t be read just now.'];
    $r = http_req('GET', SOF_RES . $path, [], null, 60);
    if ($r['status'] !== 200) return ['none' => 'The hull file couldn\'t be downloaded just now.'];
    $locs = sof_black_turrets($r['body']);
    if ($locs === null) return $save(['none' => 'The hull file couldn\'t be read.']);
    $slots = [];
    foreach ($locs as $name => $pos) if (preg_match('~^locator_(?:turret|xl)_(\d+)[a-z]?$~i', $name, $m)) $slots[(int)$m[1]][] = $pos;
    ksort($slots);
    if (!$slots) return $save(['none' => 'CCP\'s data has no turret mounts on this hull.']);
    // the type's radius (metres) lets the 3D view work out the model's scale
    return $save(['hull' => $hull, 'radius' => (float)($t['radius'] ?? 0), 'slots' => (object)$slots]);
}
