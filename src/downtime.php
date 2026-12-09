<?php
/*
 * Downtime: the site owner takes the killboard offline for a while, usually to import the full killmail history
 * flat out. Visitors get a small status page (and the API a 503) that reads two little files and never the database;
 * the owner, logged in, still sees the whole site. Downtime can be planned ahead (pages show a notice until it starts)
 * and ends at a set time, or by itself when the history import is complete.
 *
 * Stored in data/downtime.json (not the database, so the gate costs nothing):
 *   start, end (null: when the import is complete), reason, import (run the import flat out meanwhile),
 *   site and icon (for the page), set (when it was saved).
 * The history job writes its progress to data/stats/history.json for the page.
 */

function dt_file(): string { return WL_ROOT . '/data/downtime.json'; }

/** The planned or running downtime, or null. */
function dt_get(bool $fresh = false): ?array {
    static $d = false;
    if ($d !== false && !$fresh) return $d;
    $f = dt_file();
    clearstatcache(true, $f);
    $j = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    $d = is_array($j) && isset($j['start']) ? $j : null;
    if ($d && $d['end'] !== null && (int)$d['end'] <= time()) $d = null;   // over
    return $d;
}
function dt_set(?array $d): void {
    $f = dt_file();
    if ($d === null) { @unlink($f); dt_get(true); return; }
    $tmp = "$f." . getmypid() . '.tmp';
    if (@file_put_contents($tmp, json_encode($d, JSON_UNESCAPED_SLASHES)) !== false) @rename($tmp, $f) || @unlink($tmp);
    dt_get(true);
}
function dt_active(): bool { $d = dt_get(); return $d !== null && (int)$d['start'] <= time(); }
/** Downtime is on and the history import should run flat out. */
function dt_import(): bool { $d = dt_get(); return $d !== null && (int)$d['start'] <= time() && !empty($d['import']); }

/** Plan or start downtime. $start 0 means now; $end null means "until the history import is complete". */
function dt_plan(int $start, ?int $end, string $reason, bool $import): array {
    $now = time();
    $start = $start > 0 ? $start : $now;
    if ($end !== null && $end <= max($start, $now)) throw new RuntimeException('The end has to be after the start.');
    if ($start > $now + 30 * 86400) throw new RuntimeException('Plan downtime at most 30 days ahead.');
    if ($end === null && !$import) throw new RuntimeException('Without the import running, downtime needs an end time.');
    if ($end === null && !hist_state()['enabled']) throw new RuntimeException('The history import is off (history_import in src/config.php), so it can\'t end the downtime. Set an end time.');
    $icon = function_exists('main_icon') ? (main_icon()['url'] ?? null) : null;
    $d = ['start' => $start, 'end' => $end, 'reason' => mb_substr(trim($reason), 0, 400), 'import' => $import, 'site' => site_name(), 'icon' => $icon, 'set' => $now];
    dt_set($d);
    srv_note(sprintf('Downtime %s: %s, %s%s', $start <= $now ? 'started' : 'planned', $start <= $now ? 'from now' : 'from ' . gmdate('Y-m-d H:i', $start) . ' EVE',
        $end === null ? 'until the history import is complete' : 'until ' . gmdate('Y-m-d H:i', $end) . ' EVE', $import ? ', importing flat out' : ''));
    return $d;
}
function dt_end(string $why): void {
    if (!is_file(dt_file())) return;
    dt_set(null);
    srv_note("Downtime ended: $why");
}

/** What the status page and Site admin show. */
function dt_status(): array {
    $d = dt_get();
    $h = json_decode((string)@file_get_contents(WL_ROOT . '/data/stats/history.json'), true);
    return [
        'down' => dt_active(), 'planned' => $d !== null && (int)$d['start'] > time(),
        'start' => $d ? (int)$d['start'] : null, 'end' => $d['end'] ?? null, 'reason' => $d['reason'] ?? '', 'import' => !empty($d['import']),
        'now' => time(), 'history' => is_array($h) ? $h : null,
        'merge' => json_decode((string)@file_get_contents(WL_ROOT . '/data/stats/merge.json'), true) ?: null,
    ];
}

/** The site owner, logged in as itself: from the session file alone. */
function dt_owner(): bool {
    $o = (int)cfg('owner_id', 0);
    if (!$o || PHP_SAPI === 'cli' || !isset($_COOKIE['wl_sess'])) return false;
    session_boot();
    return (int)($_SESSION['login_char'] ?? 0) === $o && (int)($_SESSION['cid'] ?? 0) === $o;
}

/**
 * At the top of index.php, api.php and the other pages: while downtime is on, everyone but the owner gets the
 * status page (or, from the API, its status as JSON) with 503 and Retry-After, and nothing else runs.
 */
function dt_gate(string $what): void {
    if ($what === 'page' && isset($_GET['downtime-preview']) && dt_owner()) {   // Site admin › Downtime › Preview
        $d = dt_get() ?? ['site' => site_name(), 'icon' => function_exists('main_icon') ? (main_icon()['url'] ?? null) : null, 'reason' => '', 'import' => true, 'start' => time(), 'end' => null];
        $st = ['down' => true, 'preview' => true] + dt_status(); $st['import'] = !empty($d['import']);
        $nonce = base64_encode(random_bytes(16));
        header("Content-Security-Policy: default-src 'self'; script-src 'nonce-$nonce'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' data: https:; connect-src 'self'; base-uri 'none'");
        echo dt_page($d, $st, $nonce);
        exit;
    }
    if (!dt_active() || dt_owner()) return;
    http_response_code(503);
    header('Retry-After: 300');
    header('Cache-Control: no-store');
    if ($what === 'api') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'The killboard is down for maintenance.', 'downtime' => dt_status()], JSON_UNESCAPED_SLASHES);
        exit;
    }
    if ($what !== 'page') { header('Content-Type: text/plain; charset=utf-8'); echo "Down for maintenance.\n"; exit; }
    header('Content-Type: text/html; charset=utf-8');
    $nonce = base64_encode(random_bytes(16));
    header("Content-Security-Policy: default-src 'self'; script-src 'nonce-$nonce'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' data: https:; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'self'");
    header('X-Content-Type-Options: nosniff');
    echo dt_page(dt_get(), dt_status(), $nonce);
    exit;
}

/** The status page. Everything it says comes from dt_status(), refreshed every 20 seconds. */
function dt_page(array $d, array $st, string $nonce): string {
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
    $site = $e($d['site'] ?? 'Wrecklog');
    $reason = trim((string)($d['reason'] ?? '')) ?: (!empty($d['import'])
        ? 'We\'re importing every killmail since 2007 in one go. The killboard is offline until it\'s done, so the import can run flat out instead of sharing the server with visitors.'
        : 'We\'re working on the server.');
    $icon = !empty($d['icon']) ? '<img src="' . $e($d['icon']) . '" width="36" height="36" alt="">' : '<svg width="30" height="30" viewBox="0 0 32 32" aria-hidden="true"><path d="M5 5h13l-2.5 4 3.5 2 1.5-3.5L27 10v17H5z" fill="none" stroke="#c8d0d7" stroke-width="2.4" stroke-linejoin="round"/></svg>';
    $json = json_encode($st, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $from = $e(gmdate('Y', strtotime((string)($st['history']['from'] ?? '2007-12-05'))));
    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Down for maintenance · $site</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Barlow:wght@400;500;600&amp;family=Saira+Semi+Condensed:wght@500;600;700&amp;display=swap">
<meta name="theme-color" content="#05070a">
<style>
:root{color-scheme:dark;--bg:#05070a;--ln:#232c35;--ln2:#36434f;--ink:#c8d0d7;--dim:#8a96a1;--hi:#eef3f6;--ac:#5fb4d6;--ac2:#a6dcf0;--kill:#62ad6a}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;color:var(--ink);font:1.0625rem/1.6 Barlow,system-ui,sans-serif;display:flex;flex-direction:column;
 background:radial-gradient(1100px 520px at 78% -8%,#123247 0,transparent 70%),radial-gradient(800px 480px at -12% 38%,#2b1626 0,transparent 70%),var(--bg);background-attachment:fixed}
main{width:100%;max-width:880px;margin:0 auto;padding:clamp(28px,8vh,96px) 22px 40px;flex:1}
.brand{display:flex;align-items:center;gap:10px;color:var(--hi);font:700 1.25rem/1 "Saira Semi Condensed",sans-serif;letter-spacing:.03em;margin-bottom:clamp(28px,7vh,72px)}
.brand img{border-radius:4px}
h1{font:600 clamp(2rem,5.4vw,3.4rem)/1.04 "Saira Semi Condensed",sans-serif;color:var(--hi);margin:0 0 16px;max-width:18ch;text-wrap:balance}
.lead{margin:0 0 40px;max-width:62ch;color:var(--ink)}
.when{color:var(--ac2)}
/* the one picture: a ruler of EVE's years, filled from today back to the day the import has reached */
.ruler{position:relative;margin:0 0 14px;padding-top:44px}
.track{position:relative;height:14px;background:#0c1217;border:1px solid var(--ln)}
.fill{position:absolute;inset:0 0 0 auto;width:0;background:linear-gradient(90deg,#2b6f8c,var(--ac));transition:width .8s ease}
.front{position:absolute;top:-40px;bottom:-6px;width:0;transition:left .8s ease}
.front i{position:absolute;left:-1px;top:28px;bottom:0;width:2px;background:var(--ac2);box-shadow:0 0 12px var(--ac)}
.front b{position:absolute;top:0;left:0;transform:translateX(-50%);white-space:nowrap;font:600 1.05rem/1.2 "Saira Semi Condensed",sans-serif;color:var(--hi)}
.front.edge-l b{transform:none}.front.edge-r b{transform:translateX(-100%)}
.ticks{position:relative;height:1.2em;margin-top:8px;font:500 .8125rem/1 "Saira Semi Condensed",sans-serif;color:var(--dim);font-variant-numeric:tabular-nums}
.ticks span{position:absolute;top:0;transform:translateX(-50%)}
.ticks span.wide{display:none}
@media(min-width:700px){.ticks span.wide{display:inline}}
.nums{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:22px 28px;margin:34px 0 34px;padding:0;list-style:none}
.nums b{display:block;font:600 clamp(1.6rem,3.6vw,2.2rem)/1.1 "Saira Semi Condensed",sans-serif;color:var(--hi);font-variant-numeric:tabular-nums}
.nums span{color:var(--dim);font-size:.95rem}
.note{color:var(--dim);max-width:62ch;margin:0 0 10px;font-size:.98rem}
.note.live::before{content:"";display:inline-block;width:8px;height:8px;border-radius:50%;background:var(--kill);margin-right:9px;vertical-align:1px}
footer{max-width:880px;width:100%;margin:0 auto;padding:18px 22px 28px;color:var(--dim);font-size:.9rem;display:flex;gap:8px 22px;flex-wrap:wrap;border-top:1px solid var(--ln)}
a{color:var(--ac2)}
a:focus-visible{outline:2px solid var(--ac);outline-offset:3px}
@media (prefers-reduced-motion:reduce){.fill,.front{transition:none}}
</style>
</head>
<body>
<main>
 <div class="brand">$icon<span>$site</span></div>
 <h1 id="h">The killboard is down for maintenance</h1>
 <p class="lead"><span id="why">{$e($reason)}</span> <span class="when" id="when"></span></p>
 <div id="imp" hidden>
  <div class="ruler" role="img" id="rul" aria-label="">
   <div class="track"><div class="fill" id="fill"></div><div class="front" id="front"><i></i><b id="reach"></b></div></div>
   <div class="ticks" id="ticks" aria-hidden="true"></div>
  </div>
  <ul class="nums">
   <li><b id="nk">–</b><span>killmails imported</span></li>
   <li><b id="nr">–</b><span>a second, right now</span></li>
   <li><b id="ne">–</b><span id="nel">to go at this pace</span></li>
  </ul>
 </div>
 <p class="note live">New kills are still being collected while we're down. They'll all be there when we're back.</p>
 <p class="note" id="upd">This page keeps itself up to date and opens the killboard as soon as it's back.</p>
</main>
<footer><span>EVE time <b id="clk"></b></span><a href="login.php?next=%2F">Site admin? Log in</a></footer>
<script nonce="$nonce">
(function(){
var S=$json,FROM=+"$from"||2007;
var nf=new Intl.NumberFormat('en-GB');
function eve(t){var d=new Date(t*1000);return d.toISOString().slice(11,16)}
function day(s){var d=new Date(s+'T00:00:00Z');return d.toLocaleDateString('en-GB',{day:'numeric',month:'long',year:'numeric',timeZone:'UTC'})}
function span(s){var m=s/60,h=m/60,d=h/24;return d>=2?Math.round(d)+' days':h>=1.5?Math.round(h)+' hours':Math.max(1,Math.round(m))+' minutes'}
function big(n){return n>=1e9?(n/1e9).toFixed(2)+' billion':n>=1e6?(n/1e6).toFixed(1)+' million':nf.format(n)}
var ticks=document.getElementById('ticks'),T0=Date.UTC(FROM,0,1)/1000,T1=Date.now()/1000;
// a label at each year's real place on the ruler: every 2 years on a wide screen, every 4 on a phone
for(var y=FROM+1,i=0;Date.UTC(y,0,1)/1000<T1-86400*60;y+=2,i++){var s=document.createElement('span');s.textContent=y;s.style.left=((Date.UTC(y,0,1)/1000-T0)/(T1-T0)*100)+'%';if(i%2)s.className='wide';ticks.appendChild(s)}
function draw(st){
 if(S.preview){st.down=true;st.preview=true;st.import=S.import}
 S=st;
 if(!st.down){location.reload();return}
 var w=document.getElementById('when');
 w.textContent=st.end?'We expect to be back at '+eve(st.end)+' EVE time.':st.import?'We\'ll be back as soon as the import is done.':'';
 var h=st.history,imp=document.getElementById('imp');
 if(!st.import||!h){imp.hidden=true;return}
 imp.hidden=false;
 var t0=T0,t1=Date.now()/1000,reach=h.oldest?Date.parse(h.oldest+'T00:00:00Z')/1000:t1;
 var x=Math.max(0,Math.min(1,(reach-t0)/(t1-t0)));
 document.getElementById('fill').style.width=((1-x)*100)+'%';
 var f=document.getElementById('front');f.style.left=(x*100)+'%';f.className='front'+(x<.12?' edge-l':x>.88?' edge-r':'');
 var txt=h.complete?'All the way back':h.oldest?'Reached '+day(h.oldest):'Starting';
 document.getElementById('reach').textContent=txt;
 document.getElementById('rul').setAttribute('aria-label','Import progress: '+txt+', from today back towards '+FROM);
 document.getElementById('nk').textContent=big(h.kills||0);
 document.getElementById('nr').textContent=h.rate&&!h.complete?nf.format(Math.round(h.rate)):'–';
 var left=h.eta;document.getElementById('ne').textContent=h.complete?'Done':left?'About '+span(left):'–';
 document.getElementById('nel').textContent=h.complete?'finishing up':'to go at this pace';
 var m=st.merge;if(m&&m.rows){var pt=m.parts?(', part '+Math.min(m.part+1,m.parts)+' of '+m.parts):'';document.getElementById('reach').textContent='Last step: putting '+big(m.rows)+' pilot rows in order'+pt+', '+span(Math.max(60,Date.now()/1000-m.start))+' so far';document.getElementById('ne').textContent='Nearly';document.getElementById('nel').textContent=m.parts&&m.part>0?('about '+span((Date.now()/1000-m.start)/m.part*(m.parts-m.part))+' to go'):'the last step can take an hour or two'}
}
draw(S);
setInterval(function(){document.getElementById('clk').textContent=eve(Date.now()/1000)},1000);
document.getElementById('clk').textContent=eve(Date.now()/1000);
setInterval(function(){fetch('api.php?a=downtime',{cache:'no-store'}).then(function(r){return r.json()}).then(function(j){draw(j.downtime||j)}).catch(function(){})},20000);
})();
</script>
</body>
</html>
HTML;
}

/** The history job's progress, for the status page (data/stats/history.json): no database needed to read it. */
function dt_progress(array $s): void {
    static $exp = null, $at = 0;
    if ($exp === null || time() - $at > 120) {
        $at = time(); $exp = 0;
        foreach ((kv_get('hist_totals')['d'] ?? []) as $dd => $n) if ($dd >= str_replace('-', '', $s['from'])) $exp += (int)$n;
    }
    $total = max(1, (int)((strtotime(gmdate('Y-m-d', time() - 86400)) - strtotime($s['from'])) / 86400) + 1);
    $complete = $s['cursor'] !== null && $s['cursor'] < $s['from'];
    $eta = null;
    if (!$complete && !empty($s['rate'])) {
        if ($exp > $s['kills']) $eta = (int)(($exp - $s['kills']) / $s['rate']);
        elseif ($s['days'] > 0) $eta = (int)(($total - $s['days']) * ($s['kills'] / $s['days']) / $s['rate']);
    }
    $out = ['from' => $s['from'], 'oldest' => $s['oldest'], 'day' => $s['day'], 'days' => $s['days'], 'totalDays' => $total, 'kills' => $s['kills'], 'expected' => $exp,
        'rate' => $s['rate'], 'eta' => $eta, 'complete' => $complete, 'paused' => !empty($s['paused']), 'at' => time()];
    $f = WL_ROOT . '/data/stats/history.json';
    if (!is_dir(dirname($f))) @mkdir(dirname($f), 0775, true);
    @file_put_contents("$f.tmp", json_encode($out)) !== false && @rename("$f.tmp", $f);
}
