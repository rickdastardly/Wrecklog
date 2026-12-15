<?php
/* How a site looks: a theme (19 built in, or your own colours) and an optional background.
   The main site's look is set in Site admin; each hosted board's in its own admin panel.
   Everything is checked here: colours must keep text readable, and only known scenes, ships or checked uploads
   can be backgrounds. */

const BG_SCENES = ['deep-space' => 'Deep space', 'amarr-dawn' => 'Amarr dawn', 'crimson-rift' => 'Crimson rift',
    'jove-veil' => 'Jove veil', 'emerald-drift' => 'Emerald drift', 'grey-void' => 'Grey void', 'caldari-frost' => 'Caldari frost', 'minmatar-rust' => 'Minmatar rust'];
/** The animated EVE-Skillsheet scenes (assets/scene.js): CCP's official screenshot for each faction theme, plus Photon's,
    drifting, with a fight drawn over it. Named after their theme; locked like their theme. The picture doubles as the tile. */
const ANIM_ART = [
    'amarr' => 'https://images.ctfassets.net/1gqwxa4vbed9/4LmNwfsCoxiHDvb7W0grAr/b1d58bd4d581199e12cf66e6086337b5/Amarr_screenshot.png',
    'caldari' => 'https://images.ctfassets.net/1gqwxa4vbed9/7aPmSbbrTTcEhzcO5vCjmV/ecf4f89669ed05f1a1744fb7a0ec515f/Caldari_screenshot.png',
    'gallente' => 'https://images.ctfassets.net/1gqwxa4vbed9/6CuLAtqZujP9vXcYKfMB4W/f01ee84a0e912bd1d2216539cc192262/Gallente_screenshot.png',
    'minmatar' => 'https://images.ctfassets.net/1gqwxa4vbed9/5ovcLxWOGvnOWrj5a03L2D/80f3e512ddafebafe04722461fcea849/Minmatar_screenshot.png',
    'guristas' => 'https://images.ctfassets.net/7lhcm73ukv5p/3yN8YdusVXg0BHMmPWrmeb/d210073a58b63a9cd7e289f89edfd4ba/guristas_battlecruiser_01.png',
    'angel' => 'https://images.ctfassets.net/7lhcm73ukv5p/2GruLHtu4hkrWRjpI0IuxD/68f3f98051f661bb18ad9761d39fb251/angel_battlecruiser_01.png',
    'bloodraiders' => 'https://images.ctfassets.net/1gqwxa4vbed9/6TssSek17Gt0iCOzIbmxss/51cb51f845d0faf63156d8e5c350d0a0/Blood_Raiders_screenshot.png',
    'sansha' => 'https://images.ctfassets.net/1gqwxa4vbed9/5PFZ3v5rb3HYA0RcZjLJAD/2729b49176eab8864583adab3bf8557c/sansha_screenshot.png',
    'serpentis' => 'https://images.ctfassets.net/1gqwxa4vbed9/5XW1CGKwKWTZj6rhi5NjCO/040f39d49714fa6a282cddeaffab7d39/Serpentis_screenshot.png',
    'jove' => 'https://images.ctfassets.net/1gqwxa4vbed9/6sMmnThOOVFPnaRGGoUymm/3d6ab06611558fc221171968e2dc45f7/Jove_Screenshot.png',
    'drifters' => 'https://images.ctfassets.net/7lhcm73ukv5p/3fBJkHhbRML0Iw5C3gu9na/131fbe61d2ab2146a0b5cb63e91ffd21/Screenshot_NoCopy_1920x1080.jpg',
    'mordus' => 'https://content.eveonline.com/www/newssystem/media/66191/1/battleship.jpg',
    'triglavian' => 'https://images.ctfassets.net/7lhcm73ukv5p/7tihxujk7hbdvzXj9CksWl/b3297a2f554e1e5dbf20b629bb81fcc6/Screenshot_4K_-_3840_x_2160_2.jpg',
    'edencom' => 'https://images.ctfassets.net/7lhcm73ukv5p/3xW5oTqArXa3QqyAZPgLyR/579fcba77e948088ae010d1d00ba0d56/Screenshot_4K_-_3840_x_2160__1_.jpg',
    'ore' => 'https://images.ctfassets.net/7lhcm73ukv5p/5jEemzGwlrGV53LUeZHpiI/1bc0bf24de4410750d54885037426915/2025.11.13.11.49.png',
    'sisters' => 'https://images.ctfassets.net/7lhcm73ukv5p/4P6wmKL4QcE1hxX1Bxxh5U/dcba133ed7baf05940d2f9ea4bb51e85/Pioneer__3_.png',
    'concord' => 'https://images.ctfassets.net/7lhcm73ukv5p/lgcy-img-11f5667e042f4bca/c5ad445a453100c2c105321aab4721af/CONCORD_PACIFIER.jpg',
    'photon' => 'https://images.ctfassets.net/1gqwxa4vbed9/HSFn7BtofAgfOSP9ADi2T/0aa603fce4c875dd04788168c58311c0/corporations.jpg',
];
/** A tile for a scene: CCP's image service makes a small copy; other hosts give the plain file. */
function anim_thumb(string $k): string { $u = ANIM_ART[$k] ?? ANIM_ART['photon']; return str_contains($u, 'ctfassets.net') ? $u . '?fm=webp&q=70&w=320' : $u; }
/** Which scene a look shows: its own pick, or its theme's ('theme'), with Photon's for themes that have none. '' = none. */
function anim_resolve(string $pick, string $theme): string {
    if ($pick === '') return '';
    $k = $pick === 'theme' ? $theme : $pick;
    return isset(ANIM_ART[$k]) ? $k : 'photon';
}
/** The scenes an editor offers, in theme order. */
function anim_list(): array {
    $o = [];
    foreach (array_keys(ANIM_ART) as $k) $o[] = ['k' => $k, 'name' => THEMES[$k] ?? ucfirst($k), 'thumb' => anim_thumb($k)];
    return $o;
}
/** A scene setting as sent: true/false from before 1.59, 'theme', a scene's key, or '' (off). Null when unknown. */
function anim_pick($v): ?string {
    if ($v === true || $v === null) return 'theme';
    if ($v === false) return '';
    $v = (string)$v;
    return $v === '' || $v === 'theme' || isset(ANIM_ART[$v]) ? $v : null;
}

/** The colour of each scene's light, used to tint a ship so it looks lit by the nebula behind it. */
const BG_TINT = ['deep-space' => '#5aa8ff', 'amarr-dawn' => '#ffb85a', 'crimson-rift' => '#ff6a4a', 'jove-veil' => '#a98cff',
    'emerald-drift' => '#5fe0b0', 'grey-void' => '#b8c4d4', 'caldari-frost' => '#7fdcff', 'minmatar-rust' => '#ff9a5a'];
/** Ships for backdrops, over a scene: one on the right, and optionally a second on the left, turned to face it. */
const BG_SHIP_GROUPS = [
    'Titans' => [11567 => 'Avatar', 671 => 'Erebus', 3764 => 'Leviathan', 23773 => 'Ragnarok', 42126 => 'Vanquisher', 42241 => 'Molok', 45649 => 'Komodo'],
    'Supercarriers' => [23919 => 'Aeon', 23913 => 'Nyx', 23917 => 'Wyvern', 22852 => 'Hel', 3514 => 'Revenant', 42125 => 'Vendetta'],
    'Pirate battleships' => [17738 => 'Machariel', 17736 => 'Nightmare', 17740 => 'Vindicator', 17920 => 'Bhaalgorn', 17918 => 'Rattlesnake',
        33820 => 'Barghest', 33472 => 'Nestor', 47271 => 'Leshak', 44996 => 'Marshal'],
];
const BG_SHIPS = BG_SHIP_GROUPS['Titans'] + BG_SHIP_GROUPS['Supercarriers'] + BG_SHIP_GROUPS['Pirate battleships'];
/** Bumped when cut-outs are drawn differently (2: seen along the hull, bow toward the page's middle), so they're redrawn. */
const SHIP_BAKE = 2;
/** Bumped when the built-in scenes are redrawn, so browsers and Cloudflare fetch the new pictures. */
const BG_REV = '3';
const BG_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
const BG_MAX = 6291456;   // 6 MB
/** The colours text is drawn in on every theme; a custom theme has to keep these readable. */
const LOOK_TEXT = '#c8d0d7', LOOK_DIM = '#7e8a95';

/** A look with every default filled in. */
function look_norm($raw): array {
    $r = is_array($raw) ? $raw : [];
    $hex = fn($v, $d) => preg_match('/^#[0-9a-f]{6}$/', strtolower((string)$v)) ? strtolower((string)$v) : $d;
    $c = $r['custom'] ?? [];
    $b = $r['bg'] ?? [];
    $kind = in_array($b['kind'] ?? '', ['scene', 'ship', 'upload'], true) ? $b['kind'] : 'none';
    $bg = ['kind' => $kind, 'id' => (string)($b['id'] ?? ''), 'scene' => isset(BG_SCENES[$b['scene'] ?? '']) ? $b['scene'] : 'deep-space',
        'file' => preg_match('/^[\w-]+\.(jpg|png|webp)$/', (string)($b['file'] ?? '')) ? $b['file'] : '', 'dim' => max(30, min(92, (int)($b['dim'] ?? 55))),
        'id2' => isset(BG_SHIPS[(int)($b['id2'] ?? 0)]) ? (string)(int)$b['id2'] : ''];
    if ($kind === 'scene' && !isset(BG_SCENES[$bg['id']])) $bg['kind'] = 'none';
    if ($kind === 'ship' && !isset(BG_SHIPS[(int)$bg['id']])) $bg['kind'] = 'none';
    if ($bg['id2'] === $bg['id']) $bg['id2'] = '';
    if ($kind === 'upload' && $bg['file'] === '') $bg['kind'] = 'none';
    $theme = ($r['theme'] ?? '') === 'custom' || isset(THEMES[$r['theme'] ?? '']) ? $r['theme'] : 'wrecklog';
    return [
        'theme' => $theme,
        // the animated EVE-Skillsheet backdrop (assets/scene.js): 'theme' (the theme's own, the default), one picked
        // by name, or '' when the admin turned it off
        'scene' => anim_pick($r['scene'] ?? 'theme') ?? 'theme',
        'accent' => $hex($r['accent'] ?? '', ''),
        'custom' => ['bg' => $hex($c['bg'] ?? '', '#07090c'), 'pa' => $hex($c['pa'] ?? '', '#10161c'), 'ln' => $hex($c['ln'] ?? '', '#26303a'), 'ac' => $hex($c['ac'] ?? '', '#5fb4d6')],
        'bg' => $bg,
    ];
}

function lum(string $hex): float {
    $c = array_map(fn($i) => hexdec(substr($hex, $i, 2)) / 255, [1, 3, 5]);
    $c = array_map(fn($v) => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
}
function contrast(string $a, string $b): float { [$x, $y] = [lum($a), lum($b)]; return (max($x, $y) + 0.05) / (min($x, $y) + 0.05); }

/** Would text stay readable on these colours? Returns a message, or null when it's fine. Uses the WCAG contrast ratios. */
function look_custom_problem(array $c): ?string {
    if (contrast(LOOK_TEXT, $c['pa']) < 7) return 'The panel colour is too light: text on it would be hard to read. Pick a darker one.';
    if (contrast(LOOK_DIM, $c['pa']) < 3.6) return 'The panel colour is too light for the smaller grey text. Pick a darker one.';
    if (contrast(LOOK_TEXT, $c['bg']) < 8) return 'The background colour is too light. Pick a darker one.';
    if (contrast($c['ac'], $c['pa']) < 3) return 'The accent colour is too close to the panel colour to stand out. Pick a brighter accent.';
    return null;
}

/**
 * Apply changes from an admin to a look. Returns [new look, list of what changed]. Throws on anything not allowed.
 * $in may hold: theme, accent, custom {bg, pa, ln, ac}, bg {kind, id, scene, dim}. Uploads go through look_bg_upload.
 */
function look_apply(array $cur, array $in): array {
    $new = $cur; $ch = [];
    $hex = function ($v, $what) { $v = strtolower(trim((string)$v)); if (!preg_match('/^#[0-9a-f]{6}$/', $v)) throw new RuntimeException("The $what colour must look like #5fb4d6."); return $v; };
    if (array_key_exists('theme', $in)) {
        $t = (string)$in['theme'];
        if ($t !== 'custom' && !isset(THEMES[$t])) throw new RuntimeException('Unknown theme.');
        if ($t !== $cur['theme']) { $new['theme'] = $t; $ch[] = 'theme to ' . ($t === 'custom' ? 'their own colours' : THEMES[$t]); }
    }
    if (array_key_exists('scene', $in)) {
        $s = anim_pick($in['scene']);
        if ($s === null) throw new RuntimeException('Unknown animated scene.');
        $was = anim_pick($cur['scene'] ?? 'theme') ?? 'theme';
        if ($s !== $was) { $new['scene'] = $s;
            $ch[] = $s === '' ? 'turned the animated backdrop off' : ($s === 'theme' ? ($was === '' ? 'turned the animated backdrop on' : "animated backdrop to the theme's own") : 'animated backdrop to ' . (THEMES[$s] ?? $s)); }
    }
    if (array_key_exists('accent', $in)) {
        $a = trim((string)$in['accent']) === '' ? '' : $hex($in['accent'], 'accent');
        if ($a !== $cur['accent']) { $new['accent'] = $a; $ch[] = $a === '' ? "theme's own accent colour" : "accent colour $a"; }
    }
    if (isset($in['custom']) && is_array($in['custom'])) {
        $c = $cur['custom'];
        foreach (['bg' => 'background', 'pa' => 'panel', 'ln' => 'border', 'ac' => 'accent'] as $k => $what) if (isset($in['custom'][$k])) $c[$k] = $hex($in['custom'][$k], $what);
        if ($p = look_custom_problem($c)) throw new RuntimeException($p);
        if ($c !== $cur['custom']) { $new['custom'] = $c; $ch[] = 'their own theme colours'; }
    }
    if (isset($in['bg']) && is_array($in['bg'])) {
        $b = $in['bg']; $nb = $cur['bg'];
        $kind = (string)($b['kind'] ?? $nb['kind']);
        if (!in_array($kind, ['none', 'scene', 'ship', 'upload'], true)) throw new RuntimeException('Unknown background.');
        if ($kind === 'scene') { if (!isset(BG_SCENES[$b['id'] ?? ''])) throw new RuntimeException('Unknown scene.'); $nb['id'] = $b['id']; }
        if ($kind === 'ship') {
            if (!isset(BG_SHIPS[(int)($b['id'] ?? 0)])) throw new RuntimeException('Pick one of the listed ships.');
            $nb['id'] = (string)(int)$b['id'];
            if (array_key_exists('id2', $b)) {
                $two = (int)$b['id2'];
                if ($two && !isset(BG_SHIPS[$two])) throw new RuntimeException('Pick one of the listed ships.');
                $nb['id2'] = $two && $two !== (int)$nb['id'] ? (string)$two : '';
            }
            if (isset($b['scene'])) { if (!isset(BG_SCENES[$b['scene']])) throw new RuntimeException('Unknown scene.'); $nb['scene'] = $b['scene']; }
        }
        if ($kind === 'upload' && $nb['file'] === '') throw new RuntimeException('Upload a picture first.');
        $nb['kind'] = $kind;
        if (isset($b['dim'])) $nb['dim'] = max(30, min(92, (int)$b['dim']));
        if ($nb !== $cur['bg']) {
            $new['bg'] = $nb;
            $ch[] = match ($kind) { 'none' => 'removed the background', 'scene' => 'background to ' . BG_SCENES[$nb['id']], 'ship' => 'background to the ' . BG_SHIPS[(int)$nb['id']] . ($nb['id2'] !== '' ? ' and ' . BG_SHIPS[(int)$nb['id2']] : ''), default => 'background to their own picture' }
                . ($nb['dim'] !== $cur['bg']['dim'] && $kind !== 'none' ? " ({$nb['dim']}% darkened)" : '');
        }
    }
    return [$new, $ch];
}

/** Save an uploaded background (JPEG, PNG or WebP, 1280×720 to 6000 px, up to 6 MB). Returns the stored file name. */
function look_bg_upload(string $prefix, string $data): string {
    if (!preg_match('~^data:(image/(?:jpeg|png|webp));base64,([A-Za-z0-9+/=]+)$~', $data, $m)) throw new RuntimeException('Upload a JPEG, PNG or WebP picture.');
    $bin = base64_decode($m[2], true);
    if ($bin === false || strlen($bin) < 1024) throw new RuntimeException("That picture couldn't be read.");
    if (strlen($bin) > BG_MAX) throw new RuntimeException('Backgrounds must be 6 MB or smaller. Save it as a JPEG to make it smaller.');
    $info = @getimagesizefromstring($bin);
    if (!$info || !isset(BG_TYPES[$info['mime']])) throw new RuntimeException("That file isn't a JPEG, PNG or WebP picture.");
    if ($info[0] < 1280 || $info[1] < 720) throw new RuntimeException("Backgrounds need to be at least 1280 × 720 pixels, so they don't look blurry. That one is {$info[0]} × {$info[1]}.");
    if ($info[0] > 6000 || $info[1] > 6000) throw new RuntimeException('Backgrounds can be at most 6000 pixels on each side.');
    $dir = WL_ROOT . '/data/backgrounds';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $file = $prefix . '-' . bin2hex(random_bytes(6)) . '.' . BG_TYPES[$info['mime']];
    file_put_contents("$dir/$file.tmp", $bin);
    rename("$dir/$file.tmp", "$dir/$file");
    return $file;
}
function look_bg_remove(string $file): void { if ($file !== '') @unlink(WL_ROOT . '/data/backgrounds/' . basename($file)); }

/** Where a look's pictures come from. Everything is served from the main address, so every board shares one cached copy. */
function look_bg_urls(array $look): array {
    $base = rtrim((string)cfg('site_url', ''), '/') . '/';
    $b = $look['bg'];
    return match ($b['kind']) {
        'scene' => ['scene' => $base . 'assets/bg/' . $b['id'] . '.jpg?r=' . BG_REV],
        'ship' => ['scene' => $base . 'assets/bg/' . $b['scene'] . '.jpg?r=' . BG_REV, 'tint' => BG_TINT[$b['scene']] ?? '#8fb8d8']
            + (($cut = ship_cut((int)$b['id'])) ? ['ship' => $base . 'bg.php?f=' . $cut['file'] . '&v=' . $cut['v'], 'cut' => true]
                : ['ship' => 'https://images.evetech.net/types/' . (int)$b['id'] . '/render?size=1024'])
            + (($b['id2'] ?? '') !== '' ? (($cut = ship_cut((int)$b['id2'])) ? ['ship2' => $base . 'bg.php?f=' . $cut['file'] . '&v=' . $cut['v'], 'cut2' => true]
                : ['ship2' => 'https://images.evetech.net/types/' . (int)$b['id2'] . '/render?size=1024']) : []),
        'upload' => ['scene' => $base . 'bg.php?f=' . rawurlencode($b['file'])],
        default => [],
    };
}

/** What the page shell puts on <body>: data-theme, an inline style of checked colours and picture addresses, and a class. */
function look_body(array $look): array {
    $st = [];
    if ($look['theme'] === 'custom') {
        $c = $look['custom'];
        $st[] = "--bg:{$c['bg']};--pa:{$c['pa']};--ln:{$c['ln']};--ac:{$c['ac']};--pb:color-mix(in srgb,{$c['pa']} 90%,#fff);--ln2:color-mix(in srgb,{$c['ln']} 72%,#fff);"
            . "--in:color-mix(in srgb,{$c['bg']} 55%,{$c['pa']});--hv:color-mix(in srgb,{$c['pa']} 84%,{$c['ac']});--ac2:color-mix(in srgb,{$c['ac']} 55%,#fff);"
            . "--g1:color-mix(in srgb,{$c['ac']} 22%,{$c['bg']});--g2:color-mix(in srgb,{$c['pa']} 60%,{$c['bg']})";
    } elseif ($look['accent'] !== '') {
        $st[] = "--ac:{$look['accent']};--ac2:color-mix(in srgb,{$look['accent']} 55%,#fff)";
    }
    $u = look_bg_urls($look);
    $cls = '';
    if ($u) {
        $cls = 'has-bg' . (isset($u['ship']) ? ' bg-ship' . (!empty($u['cut']) ? ' bg-cut' : '') : '') . (isset($u['ship2']) ? ' bg-ship2' . (!empty($u['cut2']) ? ' bg-cut2' : '') : '');
        $st[] = "--bgimg:url('" . str_replace(["'", '\\', '"'], '', $u['scene']) . "')" . (isset($u['ship']) ? ";--bgship:url('" . $u['ship'] . "');--bgtint:{$u['tint']}" : '') . (isset($u['ship2']) ? ";--bgship2:url('" . $u['ship2'] . "')" : '') . ";--bgdim:{$look['bg']['dim']}%;--bgd:" . ($look['bg']['dim'] / 100);
    }
    // the theme's animated EVE-Skillsheet backdrop (assets/scene.js, loaded by app.js), unless the admin turned it off.
    // It covers any background picture; a visitor who turns it off in Display settings sees that picture instead.
    // 'scene' names a scene picked by name; with the theme's own it stays empty, so a visitor's own theme brings its own.
    $pick = anim_pick($look['scene'] ?? 'theme') ?? 'theme';
    if ($pick !== '') $cls = trim('thscene ' . $cls);
    return ['theme' => $look['theme'] === 'custom' ? 'custom' : $look['theme'], 'style' => implode(';', $st), 'class' => $cls,
        'scene' => $pick !== '' && $pick !== 'theme' ? $pick : ''];
}

/* ---------- the main site's look, set in Site admin ---------- */
function main_look(): array {
    $l = kv_get('main_look');
    if (!$l) { $l = ['theme' => (string)kv_get('main_theme', 'wrecklog')]; }   // from before 1.16
    return look_norm($l);
}
function main_theme(): string { return main_look()['theme']; }
function main_look_save(array $in): array {
    $cur = main_look();
    [$new, $ch] = look_apply($cur, $in);
    if ($ch) kv_set('main_look', $new);
    return ['changed' => $ch, 'look' => $new];
}
function main_bg_upload(string $data): array {
    $cur = main_look();
    $file = look_bg_upload('main', $data);
    if ($cur['bg']['kind'] === 'upload' || $cur['bg']['file'] !== '') look_bg_remove($cur['bg']['file']);
    $cur['bg'] = ['kind' => 'upload', 'id' => '', 'scene' => $cur['bg']['scene'], 'file' => $file, 'dim' => $cur['bg']['dim']];
    kv_set('main_look', $cur);
    return $cur;
}
/* ---------- the main site's icon: next to its name, in browser tabs and on phones' home screens ---------- */
/** The uploaded icon, or null for Wrecklog's own. */
function main_icon(): ?array {
    $i = kv_get('main_icon');
    return is_array($i) && !empty($i['file']) && is_file(WL_ROOT . '/data/logos/' . basename($i['file'])) ? $i : null;
}
/**
 * A default icon that comes with the code: public/assets/icons/site-icon.png (or .webp), if whoever keeps the
 * repository has added one. It's used whenever nothing has been uploaded in Site admin.
 */
function icon_repo_default(): ?array {
    foreach (['png' => 'image/png', 'webp' => 'image/webp'] as $ext => $mime) {
        $f = WL_ROOT . "/public/assets/icons/site-icon.$ext";
        if (!is_file($f) || !($info = @getimagesize($f))) continue;
        $v = substr(md5_file($f), 0, 8);
        // a big picture is shrunk once and served small (it only ever shows at up to 192 px)
        if ($small = icon_small_copy($f, $v)) return ['url' => rtrim((string)cfg('site_url', ''), '/') . "/logo.php?main=repo&v=$v", 'w' => $small['w'], 'h' => $small['h'], 'mime' => 'image/png', 'from' => 'repo', 'file' => $small['file']];
        return ['url' => rtrim((string)cfg('site_url', ''), '/') . "/assets/icons/site-icon.$ext?v=$v", 'w' => (int)$info[0], 'h' => (int)$info[1], 'mime' => $mime, 'from' => 'repo'];
    }
    return null;
}
/**
 * A copy of an icon at most 192 px on its longest side, kept in data/logos, when the original is bigger and PHP's GD
 * extension is there to resize it. Null means: use the original.
 */
function icon_small_copy(string $src, string $v, int $max = 192): ?array {
    $info = @getimagesize($src);
    if (!$info || max($info[0], $info[1]) <= $max || !function_exists('imagecreatetruecolor')) return null;
    $dir = WL_ROOT . '/data/logos';
    $out = "$dir/repo-$v-$max.png";
    $scale = $max / max($info[0], $info[1]);
    $w = max(1, (int)round($info[0] * $scale)); $h = max(1, (int)round($info[1] * $scale));
    if (!is_file($out)) {
        $im = match ($info[2]) { IMAGETYPE_PNG => @imagecreatefrompng($src), IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false, default => false };
        if (!$im) return null;
        $dst = imagecreatetruecolor($w, $h);
        imagealphablending($dst, false); imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $im, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        foreach (glob("$dir/repo-*-$max.png") ?: [] as $old) @unlink($old);   // the previous version's copy
        if (!@imagepng($dst, "$out.tmp", 9) || !@rename("$out.tmp", $out)) return null;
    }
    return ['file' => basename($out), 'w' => $w, 'h' => $h];
}
/** The icon in use: the one uploaded in Site admin, else the repository's default, else null for Wrecklog's own. */
function main_icon_info(): ?array {
    if ($i = main_icon()) return ['url' => rtrim((string)cfg('site_url', ''), '/') . '/logo.php?main=1&v=' . substr(md5($i['file']), 0, 8), 'w' => $i['w'], 'h' => $i['h'], 'mime' => $i['mime'] ?? 'image/png', 'from' => 'upload'];
    return icon_repo_default();
}
/** Small icons are scaled up pixel by pixel rather than smoothed, so they stay sharp. */
function main_icon_small(): bool { $i = main_icon_info(); return $i && max($i['w'], $i['h']) < 64; }
function main_icon_url(): ?string { return main_icon_info()['url'] ?? null; }
/** Upload a new icon (a data: URL), or null to go back to Wrecklog's own. */
function main_icon_set(?string $data): ?string {
    $dir = WL_ROOT . '/data/logos';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $old = kv_get('main_icon');
    $new = null;
    if ($data !== null) {
        $img = logo_check($data, 'icon', 12);   // small is fine: game-style icons are often under 32 px, and are drawn crisp
        $file = 'main-' . bin2hex(random_bytes(6)) . '.' . $img['ext'];
        file_put_contents("$dir/$file.tmp", $img['bin']);
        rename("$dir/$file.tmp", "$dir/$file");
        $new = ['file' => $file, 'w' => $img['w'], 'h' => $img['h'], 'mime' => $img['mime']];
    }
    kv_set('main_icon', $new);
    if (is_array($old) && !empty($old['file'])) @unlink("$dir/" . basename($old['file']));
    return main_icon_url();
}

/** The choices an editor offers. */
function look_options(?array $u = null): array {
    return ['themes' => THEMES, 'free' => THEMES_FREE, 'unlocked' => user_supporter($u), 'fonts' => THEME_FONTS, 'how' => support_how(), 'anim' => anim_list(), 'scenes' => BG_SCENES, 'tints' => BG_TINT,
        'ships' => array_merge(...array_map(fn($g, $list) => array_map(fn($id, $n) => ['id' => $id, 'name' => $n, 'group' => $g, 'cut' => ($c = ship_cut($id)) ? $c['file'] . '&v=' . $c['v'] : null],
            array_keys($list), $list), array_keys(BG_SHIP_GROUPS), BG_SHIP_GROUPS))];
}

/* ---------- ship cut-outs: a backdrop ship without CCP's render background ---------- */
/** The stored cut-out for one of the backdrop ships, if the site admin's browser has made one. */
function ship_cut(int $id): ?array {
    $f = 'ship-' . $id . '-' . SHIP_BAKE . '.webp';
    $p = WL_ROOT . '/data/backgrounds/' . $f;
    return isset(BG_SHIPS[$id]) && is_file($p) ? ['file' => $f, 'v' => (string)filemtime($p)] : null;
}
/**
 * Store a cut-out drawn in the site admin's browser from the ship's 3D model: a square PNG with a transparent
 * background, checked here and kept as WebP. Only the listed backdrop ships, only from Site admin.
 */
function ship_cut_save(int $id, string $data): void {
    if (!isset(BG_SHIPS[$id])) throw new RuntimeException('Not one of the backdrop ships.');
    if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')) throw new RuntimeException('PHP needs the gd extension (with WebP) to keep ship cut-outs.');
    if (!preg_match('~^data:image/png;base64,([A-Za-z0-9+/=]+)$~', $data, $m)) throw new RuntimeException('Expected a PNG picture.');
    $bin = base64_decode($m[1], true);
    if ($bin === false || strlen($bin) > 12 * 1048576) throw new RuntimeException('That picture is too big.');
    $info = @getimagesizefromstring($bin);
    if (!$info || $info['mime'] !== 'image/png' || $info[0] !== $info[1] || $info[0] < 512 || $info[0] > 2048) throw new RuntimeException('Expected a square PNG between 512 and 2048 pixels.');
    if (ord($bin[25]) !== 6) throw new RuntimeException('The picture has no transparent background.');   // PNG colour type 6: RGBA
    $im = @imagecreatefromstring($bin);
    if (!$im) throw new RuntimeException("That picture couldn't be read.");
    // a cut-out is mostly empty space: the corners must be clear, or this isn't one
    $n = $info[0] - 1; $clear = 0;
    foreach ([[0, 0], [$n, 0], [0, $n], [$n, $n], [intdiv($n, 2), 0], [0, intdiv($n, 2)]] as [$x, $y]) if ((imagecolorat($im, $x, $y) >> 24 & 0x7F) >= 120) $clear++;
    if ($clear < 5) { imagedestroy($im); throw new RuntimeException("That doesn't look like a ship on a clear background."); }
    imagesavealpha($im, true);
    $dir = WL_ROOT . '/data/backgrounds';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $f = "$dir/ship-$id-" . SHIP_BAKE . '.webp';
    if (!imagewebp($im, "$f.tmp", 86)) { imagedestroy($im); throw new RuntimeException("The cut-out couldn't be saved."); }
    imagedestroy($im);
    rename("$f.tmp", $f);
    foreach (array_merge(glob("$dir/ship-$id.webp") ?: [], glob("$dir/ship-$id-*.webp") ?: []) as $old) if ($old !== $f) @unlink($old);   // drawn the old way
}
