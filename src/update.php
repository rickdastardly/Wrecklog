<?php
/* Updates from GitHub.
   The site compares the installed commit with the newest commit on your repo's branch and tells admins
   what changed. "Update now" only leaves a request: the background jobs (cron/feed.php) download the
   branch as a tarball and copy it over the install, so the web server never writes code.
   Never touched: src/config.php, .env, data/, .git/. */

const UPD_KEEP = ['src/config.php', '.env', 'data/', '.git/'];

function upd_repo(): ?string {
    $r = trim((string)cfg('update_repo', ''));
    return preg_match('~^[\w.-]+/[\w.-]+$~', $r) ? $r : null;
}
function upd_branch(): string { $b = trim((string)cfg('update_branch', 'main')); return preg_match('~^[\w./-]+$~', $b) ? $b : 'main'; }
function upd_gh(string $path, bool $raw = false) {
    // the tarball endpoint answers "Accept: application/octet-stream" with 415: ask as for any API call, and it redirects to the download
    $h = ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28'];
    if ($t = trim((string)cfg('update_token', ''))) $h[] = 'Authorization: Bearer ' . $t;
    $r = http_req('GET', 'https://api.github.com' . $path, $h, null, $raw ? 120 : 20);
    if ($raw) {
        if ($r['status'] === 200) return $r['body'];
        wl_log("update: GitHub answered {$r['status']} for $path");
        return null;
    }
    if ($r['status'] !== 200) {
        $j = json_decode($r['body'], true);
        throw new RuntimeException('GitHub said ' . ($r['status'] ?: 'nothing') . ': ' . ($j['message'] ?? 'no answer'));
    }
    return json_decode($r['body'], true);
}

/** What is installed: commit and when. A zip install has no commit until its first update. */
function upd_installed(?string $root = null): array {
    $root ??= WL_ROOT;
    $f = "$root/data/installed.json";
    $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    return is_array($j) ? $j : ['sha' => null, 'at' => null, 'version' => WL_VERSION];
}

/** Ask GitHub what's new. Cached for 6 hours unless $force. */
function upd_check(bool $force = false, ?string $root = null): array {
    $s = kv_get('update', []);
    $repo = upd_repo();
    if (!$repo) return ['configured' => false] + upd_status_extra();
    if (!$force && ($s['checked'] ?? 0) > time() - 6 * 3600 && ($s['repo'] ?? '') === $repo) return ['available' => upd_available($s, $root)] + $s + upd_status_extra();
    $br = upd_branch();
    $s = ['configured' => true, 'repo' => $repo, 'branch' => $br, 'checked' => time(), 'error' => null] + array_intersect_key($s, array_flip(['requested', 'running', 'last']));
    try {
        $head = upd_gh("/repos/$repo/commits/" . rawurlencode($br));
        $s['head'] = ['sha' => $head['sha'], 'date' => strtotime($head['commit']['committer']['date'] ?? 'now'), 'msg' => strtok((string)($head['commit']['message'] ?? ''), "\n")];
        $inst = upd_installed($root);
        // installed by hand (the PowerShell or zip steps don't write data/installed.json): if the files here are the
        // newest commit's, that is what's installed, and nothing is offered
        if ($inst['sha'] !== $head['sha']) {
            try { upd_tree_fetch($repo, (string)$head['sha']); } catch (Throwable $e) { wl_log('update: could not list the newest files (' . $e->getMessage() . ')'); }
            if (upd_adopt($root, (string)$head['sha'], $repo)) $inst = upd_installed($root);
        }
        $s['ahead'] = null; $s['commits'] = []; $s['rebuild'] = false; $s['setup'] = false; $s['noCompare'] = false;
        if ($inst['sha'] && $inst['sha'] !== $head['sha']) {
            // the list of changes is only for show: if GitHub can't compare (the installed commit is gone, as after the
            // branch's history was rewritten: "No common ancestor"), the update is still offered and installs the whole
            // newest copy as usual, just without the list
            try { $cmp = upd_gh("/repos/$repo/compare/{$inst['sha']}...{$head['sha']}"); if (!is_array($cmp)) $cmp = []; }
            catch (Throwable $e) { $cmp = []; $s['noCompare'] = true; wl_log('update: could not list the changes (' . $e->getMessage() . '); offering the full update'); }
            $s['ahead'] = (int)($cmp['ahead_by'] ?? 0);
            foreach (array_reverse($cmp['commits'] ?? []) as $c) $s['commits'][] = ['sha' => substr($c['sha'], 0, 7), 'msg' => strtok((string)$c['commit']['message'], "\n"),
                'date' => strtotime($c['commit']['committer']['date'] ?? 'now'), 'by' => $c['commit']['author']['name'] ?? ''];
            $s['commits'] = array_slice($s['commits'], 0, 50);
            foreach ($cmp['files'] ?? [] as $f) {
                if (preg_match('~(^|/)docker/|(^|/)docker-compose\.yml$~', $f['filename'])) $s['rebuild'] = true;
                if (preg_match('~(^|/)windows/setup\.ps1$~', $f['filename'])) $s['setup'] = true;
            }
        }
    } catch (Throwable $e) {
        $s['error'] = $e->getMessage();
    }
    // the asking took a moment, and an update may have been requested, started or finished meanwhile (the sync job checks
    // while the feed job installs): keep what is in the database now for those, not the copy read before asking
    $now = kv_get('update', []);
    foreach (['requested', 'running', 'last'] as $k) { if (array_key_exists($k, $now)) $s[$k] = $now[$k]; else unset($s[$k]); }
    $s['available'] = upd_available($s, $root);
    kv_set('update', $s);
    return $s + upd_status_extra();
}

/**
 * Is there something to install? Worked out from what is installed right now (data/installed.json), never from a
 * saved answer: a saved "yes" outlived the update that answered it, and the banner stayed up on an up-to-date site.
 * Only when the newest commit on GitHub is not the one installed (or nothing is recorded yet, as after a zip install).
 * Files an update left because they were in use are not a new version: the jobs install them again by themselves
 * (keep_updates()), and the Updates page lists them with a button to try at once, but the banner stays down.
 */
function upd_available(array $s, ?string $root = null): bool {
    $head = (string)($s['head']['sha'] ?? '');
    if ($head === '') return false;
    $inst = upd_installed($root);
    if ((!$inst['sha'] || $inst['sha'] !== $head) && upd_adopt_soon($root, $head)) $inst = upd_installed($root);
    return !$inst['sha'] || $inst['sha'] !== $head;
}
/** An update is asked for or installing: long background jobs (warm, front) stay out of its way, see upd_apply. */
function upd_busy(): bool {
    $s = kv_get('update', []);
    return !empty($s['requested']) || (!empty($s['running']) && (int)$s['running'] > time() - 600);
}
/** git's id for a file's content: the "sha" GitHub's file lists (trees) give each file. null if it can't be read. */
function upd_blob_sha(string $file): ?string {
    $c = @file_get_contents($file);
    return $c === false ? null : sha1('blob ' . strlen($c) . "\0" . $c);
}
/** The newest commit's files and their ids, from GitHub (one request), kept in kv for upd_adopt. */
function upd_tree_fetch(string $repo, string $sha): void {
    if ((((array)kv_get('upd_tree', []))['sha'] ?? '') === $sha) return;
    $t = upd_gh("/repos/$repo/git/trees/$sha?recursive=1");
    if (!is_array($t) || !empty($t['truncated'])) return;
    $all = [];
    foreach ($t['tree'] ?? [] as $e) if (($e['type'] ?? '') === 'blob' && isset($e['path'], $e['sha'])) $all[(string)$e['path']] = (string)$e['sha'];
    // the site may sit in a folder of the repo (as upd_apply allows): the folder holding src/bootstrap.php and public/index.php
    $pre = null;
    foreach (array_keys($all) as $f) if (preg_match('~^(.*?)src/bootstrap\.php$~', $f, $m) && isset($all[$m[1] . 'public/index.php'])) { $pre = $m[1]; break; }
    if ($pre === null) return;
    $files = [];
    foreach ($all as $f => $id) if (str_starts_with($f, $pre)) $files[substr($f, strlen($pre))] = $id;
    kv_set('upd_tree', ['sha' => $sha, 'files' => $files]);
}
/**
 * Are the files here exactly the newest commit's? Then record it as installed (data/installed.json, and the file list
 * the next update uses to remove files that go). After updating with the PowerShell steps or a zip, installed.json
 * still named the commit before, and the update banner stayed up on a site that was up to date.
 */
function upd_adopt(?string $root = null, ?string $sha = null, ?string $repo = null): bool {
    $root ??= WL_ROOT;
    $t = kv_get('upd_tree');
    $sha ??= (string)($t['sha'] ?? '');
    if ($sha === '' || !is_array($t) || ($t['sha'] ?? '') !== $sha || empty($t['files'])) return false;
    $inst = upd_installed($root);
    if ($inst['sha'] === $sha) return true;
    $n = 0;
    foreach ($t['files'] as $rel => $id) {
        if (upd_protected((string)$rel)) continue;
        if (upd_blob_sha("$root/$rel") !== $id) return false;
        $n++;
    }
    if (!$n) return false;
    if (!is_dir("$root/data")) @mkdir("$root/data", 0775, true);
    if (@file_put_contents("$root/data/installed.json", json_encode(['sha' => $sha, 'at' => time(), 'from' => $inst['sha'], 'repo' => $repo ?? upd_repo(), 'by' => 'files'])) === false) return false;
    @file_put_contents("$root/data/manifest.json", json_encode(array_values(array_filter(array_map('strval', array_keys($t['files'])), fn($f) => !upd_protected($f)))));
    wl_log('update: the files here are ' . substr($sha, 0, 7) . " ($n files, installed by hand): recorded as installed");
    return true;
}
/** upd_adopt from a page (the banner): at most once a minute, timed by a file so pages don't write the database. */
function upd_adopt_soon(?string $root, string $sha): bool {
    $root ??= WL_ROOT;
    $t = kv_get('upd_tree');
    if (!is_array($t) || ($t['sha'] ?? '') !== $sha) return false;
    $f = "$root/data/run/upd-adopt";
    if (@filemtime($f) > time() - 60) return false;
    if (!is_dir(dirname($f))) @mkdir(dirname($f), 0775, true);
    @touch($f);
    return upd_adopt($root, $sha);
}
function upd_status_extra(): array {
    $i = upd_installed();
    return ['installed' => $i, 'docker' => (bool)getenv('WRECKLOG_DOCKER'), 'version' => WL_VERSION, 'setupAuto' => kv_get('setup_auto')];
}

/** Admin asked for an update: the jobs runner picks it up within a minute. */
function upd_request(): void {
    $s = kv_get('update', []);
    if (empty($s['head']['sha'])) throw new RuntimeException('Check for updates first.');
    $s['requested'] = time(); $s['last'] = null;
    kv_set('update', $s);
    kv_set('update_prog', ['step' => 'queued', 'frac' => 0, 'pct' => 0, 'detail' => 'Waiting for the background job to start it', 'at' => time()]);
}

/** Download the branch head and copy it over the install. Called from cron/feed.php (or cron/update.php). */
/*
 * How far an update has got, for the progress bar in Site admin. Steps and their share of the bar:
 * check 0-5, download 5-40, unpack 40-50, copy 50-80, install 80-97, finish 97-100. Saved at most four times a second.
 */
const UPD_STEPS = ['check' => [0, 5], 'download' => [5, 40], 'unpack' => [40, 50], 'copy' => [50, 80], 'install' => [80, 97], 'finish' => [97, 100]];
function upd_prog(string $step, float $frac = 0, string $detail = '', bool $force = false): void {
    static $last = 0.0, $lastStep = '';
    $now = microtime(true);
    if (!$force && $step === $lastStep && $now - $last < 0.25 && $frac < 1) return;
    $last = $now; $lastStep = $step;
    [$a, $b] = UPD_STEPS[$step] ?? [0, 100];
    $frac = max(0, min(1, $frac));
    $pct = round($a + ($b - $a) * $frac, 1);
    kv_set('update_prog', ['step' => $step, 'frac' => round($frac, 3), 'pct' => $pct, 'detail' => $detail, 'at' => time()]);
    // run by hand (php cron/update.php --apply): the same progress, as one line that redraws itself
    if (!empty($GLOBALS['WL_UPD_ECHO'])) { $w = 30; $f = (int)round($pct / 100 * $w); fwrite(STDOUT, sprintf("\r[%s%s] %3d%%  %-60s", str_repeat('#', $f), str_repeat('-', $w - $f), $pct, substr($detail, 0, 60)) . ($step === 'finish' && $frac >= 1 ? "\n" : '')); }
}
/** Can this server's IIS read a web.config? Rewrite rules need the URL Rewrite module. Elsewhere (Apache) it isn't used. */
function upd_webconfig_ok(string $xml, ?bool $haveRewrite = null): bool {
    if (!str_contains($xml, '<rewrite>')) return true;
    $haveRewrite ??= PHP_OS_FAMILY !== 'Windows' || is_file((getenv('windir') ?: 'C:\\Windows') . '\\system32\\inetsrv\\rewrite.dll');
    return $haveRewrite;
}
function upd_apply(?string $root = null, ?string $sha = null): array {
    $root ??= WL_ROOT;
    $repo = upd_repo();
    if (!$repo) throw new RuntimeException('update_repo is not set.');
    $s = kv_get('update', []);
    $sha ??= $s['head']['sha'] ?? null;
    if (!$sha || !preg_match('/^[0-9a-f]{40}$/', $sha)) throw new RuntimeException('No commit to update to; check for updates first.');
    $s['running'] = time(); kv_set('update', $s);
    // if PHP itself stops part way (out of memory, a crash in the archive reader), say so instead of leaving the
    // progress bar on the same step until the 10-minute retry
    $GLOBALS['WL_UPD_LIVE'] = true;
    register_shutdown_function(function () {
        if (empty($GLOBALS['WL_UPD_LIVE'])) return;
        $e = error_get_last();
        $s = kv_get('update', []);
        $s['running'] = null; $s['requested'] = null;
        $s['last'] = ['ok' => false, 'at' => time(), 'error' => 'The update stopped part way' . ($e ? ': ' . $e['message'] : '') . '. Nothing was changed yet if it stopped before "Installing files". Press Update now to try again.'];
        kv_set('update', $s);
        wl_log('update stopped: ' . ($e['message'] ?? 'no error given'));
    });
    $work = "$root/data/update";
    hist_rmdir($work);
    @mkdir($work, 0775, true);
    try {
        $expect = max(262144, (int)kv_get('update_size', 2500000));   // GitHub doesn't always say how big: use the last download's size
        upd_prog('download', 0, 'Downloading from GitHub', true);
        $GLOBALS['WL_HTTP_PROGRESS'] = fn(int $got, int $total) => upd_prog('download', $got / max(1, $total ?: $expect) * ($total ? 1 : 0.97), sprintf('Downloading from GitHub: %.1f MB', $got / 1048576));
        try { $tgz = upd_gh("/repos/$repo/tarball/$sha", true); } finally { unset($GLOBALS['WL_HTTP_PROGRESS']); }
        if (!$tgz || strlen($tgz) < 100) throw new RuntimeException('Could not download the update from GitHub.');
        // a name per commit: PHP's archive reader remembers archives by path within one run
        kv_set('update_size', strlen($tgz));
        upd_prog('unpack', 0, sprintf('Unpacking %.1f MB', strlen($tgz) / 1048576), true);
        if (file_put_contents("$work/$sha.tar.gz", $tgz) !== strlen($tgz)) throw new RuntimeException('Could not save the download in data/update (disk full, or no permission?).');
        $tu = microtime(true);
        (new PharData("$work/$sha.tar.gz"))->extractTo("$work/x", null, true);
        if (microtime(true) - $tu > 20) wl_log(sprintf('update: unpacking took %.0f s (antivirus scanning?)', microtime(true) - $tu));
        upd_prog('unpack', 1, 'Unpacked', true);
        // the repo may hold the site at its top, or inside one folder
        $src = null;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$work/x", FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f)
            if ($f->isFile() && str_ends_with(str_replace('\\', '/', $f->getPathname()), '/src/bootstrap.php') && is_file(dirname($f->getPath()) . '/public/index.php')) { $src = dirname($f->getPath()); break; }
        if (!$src) throw new RuntimeException('That commit does not contain Wrecklog (no src/bootstrap.php and public/index.php).');
        $files = []; $keepOld = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $f) {
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($src) + 1));
            if (upd_protected($rel)) continue;
            // IIS refuses a whole site whose web.config has rewrite rules it can't read (the URL Rewrite module isn't
            // installed): keep the old file then, and say what to install
            // (it stays in the list of the update's files, so the old one isn't deleted as left over either)
            $files[] = $rel;
            if ($rel === 'public/web.config' && !upd_webconfig_ok((string)file_get_contents("$src/$rel"))) {
                $keepOld[] = $rel;
                wl_log('update: kept the old public/web.config: the new one needs IIS URL Rewrite (https://www.iis.net/downloads/microsoft/url-rewrite). Install it, then update again.');
            }
        }
        // copy new and changed files: first every one next to its place (name.upd), then swap them in. A file can be
        // busy for a moment on Windows (a page being served, a job starting), so a swap that fails is tried again
        // for a while before giving up; nothing has been swapped yet if a copy fails
        $todo = []; $nf = count($files);
        foreach ($files as $fi => $rel) {
            upd_prog('copy', $fi / max(1, $nf), "Comparing and copying files: $fi of $nf");
            $to = "$root/$rel";
            if (in_array($rel, $keepOld, true) || (is_file($to) && md5_file($to) === md5_file("$src/$rel"))) continue;
            @mkdir(dirname($to), 0775, true);
            if (!copy("$src/$rel", "$to.upd")) { foreach ($todo as $t) @unlink("$root/$t.upd"); throw new RuntimeException("Could not write $rel (permissions?)."); }
            $todo[] = $rel;
        }
        // the job scripts' own code (src/jobs) first and the small cron/ files last: they rarely change
        usort($todo, fn($a, $b) => (int)str_starts_with($a, 'cron/') <=> (int)str_starts_with($b, 'cron/'));
        $changed = 0; $stuck = []; $nt = count($todo);
        upd_prog('install', 0, "Installing $nt changed file" . ($nt === 1 ? '' : 's'), true);
        foreach ($todo as $ti => $rel) {
            upd_prog('install', $ti / max(1, $nt), "Installing files: $ti of $nt" . ($nt ? " ($rel)" : ''));
            $to = "$root/$rel"; $until = microtime(true) + (PHP_SAPI === 'cli' ? 45 : 3);
            while (!@rename("$to.upd", $to)) {
                if (microtime(true) > $until) { $stuck[] = $rel; @unlink("$to.upd"); break; }
                usleep(500000);
            }
            if (!in_array($rel, $stuck, true)) $changed++;
        }
        if ($stuck) wl_log('update: still in use, left as they were: ' . implode(', ', $stuck));
        upd_prog('finish', 0, 'Finishing', true);
        // delete files the previous update installed that this one no longer has
        $removed = 0;
        $old = is_file("$root/data/manifest.json") ? (json_decode((string)file_get_contents("$root/data/manifest.json"), true) ?: []) : [];
        foreach (array_diff($old, $files) as $rel) if (!upd_protected($rel) && is_file("$root/$rel")) { @unlink("$root/$rel"); $removed++; }
        file_put_contents("$root/data/manifest.json", json_encode(array_values($files)));
        $prev = upd_installed($root);
        file_put_contents("$root/data/installed.json", json_encode(['sha' => $sha, 'at' => time(), 'from' => $prev['sha'], 'repo' => $repo]));
        $s = kv_get('update', []);
        $s['running'] = null; $s['requested'] = null;
        $s['last'] = ['ok' => true, 'at' => time(), 'sha' => $sha, 'changed' => $changed, 'removed' => $removed, 'rebuild' => !empty($s['rebuild']), 'setup' => !empty($s['setup'])]
            + ($stuck ? ['stuck' => $stuck] : []);
        $s['available'] = (bool)$stuck; $s['ahead'] = 0; $s['commits'] = [];
        kv_set('update', $s);
        upd_prog('finish', 1, "Installed: $changed file" . ($changed === 1 ? '' : 's') . ' changed', true);
        wl_log("update: installed " . substr($sha, 0, 7) . " ($changed files changed, $removed removed)");
        return $s['last'];
    } catch (Throwable $e) {
        $s = kv_get('update', []);
        $s['running'] = null; $s['requested'] = null;
        $s['last'] = ['ok' => false, 'at' => time(), 'error' => $e->getMessage()];
        kv_set('update', $s);
        wl_log('update failed: ' . $e->getMessage());
        return $s['last'];
    } finally {
        $GLOBALS['WL_UPD_LIVE'] = false;
        hist_rmdir($work);
    }
}
function upd_protected(string $rel): bool {
    foreach (UPD_KEEP as $k) if ($rel === $k || (str_ends_with($k, '/') && str_starts_with($rel, $k))) return true;
    return false;
}

/** Run a pending request (from the jobs runner). */
function upd_run_pending(?string $root = null): void {
    $s = kv_get('update', []);
    if (empty($s['requested'])) return;
    if (!empty($s['running']) && $s['running'] > time() - 600) return;
    // ask GitHub again first, so a check made a while ago can't install an older commit than the newest
    upd_prog('check', 0.3, 'Checking GitHub for the newest version', true);
    $c = upd_check(true, $root);
    upd_prog('check', 1, 'Checked', true);
    upd_apply($root, empty($c['error']) ? ($c['head']['sha'] ?? null) : null);
}
