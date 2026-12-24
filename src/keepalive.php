<?php
/*
 * Keeping the data coming in without anyone at the server.
 *
 * The background jobs are started by the Task Scheduler (Windows), cron (Linux) or docker/jobs.sh (Docker). When one
 * of them stops being started (a task that's disabled, hung or lost its trigger, a crontab line that's gone), the
 * others notice and start it themselves: the feed job (every minute) looks after the sync and the history import, and
 * the history job (every minute) looks after the feed. Each job still takes its own lock, so nothing runs twice.
 *
 * Site admin › Server › Jobs has a Run now button for a job that's late. The request is a file (data/run/run-<name>),
 * carried out by the next job to start, like Stop, so the job runs as the same account as the scheduled ones.
 *
 * On Windows, an update that changes windows\setup.ps1 runs it again by itself (as SYSTEM, through a one-off scheduled
 * task, with no questions asked), and an update that left files in use installs them again a couple of minutes later.
 */

/** The jobs that can be started from here: the script and its arguments, and how late a run may be before it's started. */
const KEEP_JOBS = [
    'feed' => ['script' => 'src/jobs/feed.php', 'args' => ['55'], 'kv' => 'cron_feed_at', 'late' => 180],
    'sync' => ['script' => 'src/jobs/sync.php', 'args' => [], 'kv' => 'cron_sync_at', 'late' => 20 * 60],
    'history' => ['script' => 'src/jobs/history.php', 'args' => ['55'], 'kv' => 'cron_history_at', 'late' => 180],
];

/** Start a job in its own process now. false if it's running already, or PHP can't start a process here. */
function keep_start(string $name, string $why): bool {
    $j = KEEP_JOBS[$name] ?? null;
    if (!$j || job_locked($name) || !function_exists('proc_open')) return false;
    $php = php_cli();
    if ($php === null) return false;
    $ok = job_spawn(array_merge([$php, WL_ROOT . '/' . $j['script']], $j['args']), WL_ROOT . '/data/logs/jobs-errors.log');
    srv_note(ucfirst($name) . " job $why: " . ($ok ? 'started it' : 'could not start it'));
    return $ok;
}

/** Is this job due, and not running? (The history import only while it's turned on.) */
function keep_late(string $name, ?int $now = null): bool {
    $j = KEEP_JOBS[$name];
    $now ??= time();
    if ($name === 'history' && !hist_state()['enabled']) return false;
    return (int)kv_get($j['kv'], 0) < $now - $j['late'] && !job_locked($name);
}

/** Run now (Site admin): leave the request for the next job, or start it straight away when no job is running to see it. */
function keep_request(string $name): string {
    if (!isset(KEEP_JOBS[$name])) throw new RuntimeException('Unknown job.');
    if (job_locked($name)) return 'running';
    @file_put_contents(job_dir() . "/run-$name", (string)time());
    // nothing has run for a few minutes: nobody would see the request, so start it from here
    $last = max((int)kv_get('cron_feed_at', 0), (int)kv_get('cron_history_at', 0));
    if ($last < time() - 180 && keep_start($name, 'asked for in Site admin')) { @unlink(job_dir() . "/run-$name"); return 'started'; }
    return 'queued';
}

/**
 * From the feed and history jobs, every minute: carry out Run now requests, start any job that's late, and finish
 * updates on Windows. $self is the calling job (never started from here: it's running).
 */
function keep_alive(string $self): void {
    if (PHP_SAPI !== 'cli') return;
    foreach (glob(job_dir() . '/run-*') ?: [] as $f) {
        $name = substr(basename($f), 4);
        @unlink($f);
        if ($name !== $self && isset(KEEP_JOBS[$name])) keep_start($name, 'asked for in Site admin');
    }
    if (!cfg('keep_alive', true)) return;
    // the feed looks after the sync and the history import; the history job looks after the feed
    foreach ($self === 'history' ? ['feed'] : ['sync', 'history'] as $name) {
        if (!keep_late($name)) continue;
        // at most once every 10 minutes each, so a job that fails as it starts isn't started over and over
        $k = "keep_at:$name";
        if ((int)kv_get($k, 0) > time() - 600) continue;
        kv_set($k, time());
        $ago = (int)kv_get(KEEP_JOBS[$name]['kv'], 0);
        keep_start($name, $ago ? 'had not run for ' . max(1, intdiv(time() - $ago, 60)) . ' min' : 'had never run');
    }
    try { keep_tasks(); } catch (Throwable $e) { wl_log('checking the scheduled tasks: ' . $e->getMessage()); }
    try { keep_updates(); } catch (Throwable $e) { wl_log('finishing the update: ' . $e->getMessage()); }
}

/** The Task Scheduler tasks windows\setup.ps1 makes for the jobs. */
const KEEP_TASKS = ['Wrecklog feed', 'Wrecklog history', 'Wrecklog sync'];
/**
 * Windows: a job task that's turned off (Disabled in Task Scheduler) is turned back on. With all three off nothing
 * started the jobs any more, so none was there to start the others, and the site stopped taking in kills for days.
 * Checked every 10 minutes; a task is only turned on when it was seen off at two checks in a row, so one turned off
 * for a moment (the backup steps in WINDOWS-SERVER.md) isn't turned on under someone's hands by a run still going.
 * Run as SYSTEM (the scheduled jobs) this works; started from a page it may not be allowed, and the log says so.
 */
function keep_tasks(?callable $run = null): array {
    if ($run === null && (PHP_OS_FAMILY !== 'Windows' || !cfg('keep_tasks', true))) return [];
    $run ??= 'keep_cmd';
    if ((int)kv_get('keep_tasks_at', 0) > time() - 600) return [];
    kv_set('keep_tasks_at', time());
    $seen = (array)kv_get('keep_tasks_off', []); $now = []; $done = [];
    foreach (KEEP_TASKS as $name) {
        [$rc, $o] = $run(['schtasks', '/Query', '/TN', $name, '/XML']);
        // the task's XML has <Enabled>false</Enabled> under <Settings> when it's off (the same in every language)
        if ($rc !== 0 || !preg_match('~<Settings>.*?<Enabled>\s*false\s*</Enabled>~is', str_replace("\0", '', implode("\n", $o)))) continue;   // (it may come as UTF-16)
        if (empty($seen[$name])) { $now[$name] = time(); continue; }
        [$rc, $o] = $run(['schtasks', '/Change', '/TN', $name, '/ENABLE']);
        $done[$name] = $rc === 0;
        srv_note($rc === 0 ? "Task Scheduler: \"$name\" was turned off; turned it back on"
            : "Task Scheduler: \"$name\" is turned off and could not be turned back on from here (" . trim(implode(' ', $o)) . '). In an Administrator PowerShell: Get-ScheduledTask "Wrecklog*" | Enable-ScheduledTask');
        if ($rc !== 0) $now[$name] = (int)$seen[$name];
    }
    kv_set('keep_tasks_off', $now);
    return $done;
}

/** The command that runs windows\setup.ps1 with no questions, as a one-off scheduled task. */
function keep_setup_cmd(): array {
    $ps = (getenv('SystemRoot') ?: 'C:\\Windows') . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
    $root = str_replace('/', '\\', WL_ROOT);
    $tr = "\"$ps\" -NoProfile -ExecutionPolicy Bypass -File \"$root\\windows\\setup.ps1\" -Unattended -Php \"" . dirname(PHP_BINARY) . '"';
    return ['schtasks', '/Create', '/F', '/TN', 'Wrecklog setup', '/RU', 'SYSTEM', '/RL', 'HIGHEST', '/SC', 'ONCE', '/ST', '00:00', '/TR', $tr];
}

/**
 * After an update: on Windows, run windows\setup.ps1 again if the update changed it (once per update), then install
 * again any files that were in use (up to 6 tries, 2 minutes later at first and then further apart).
 */
function keep_updates(): void {
    $s = kv_get('update', []);
    $last = $s['last'] ?? null;
    if (!$last || empty($last['ok']) || !empty($s['requested']) || !empty($s['running'])) return;
    $sha = (string)($last['sha'] ?? '');
    if (!empty($last['setup']) && PHP_OS_FAMILY === 'Windows' && cfg('auto_setup', true) && (kv_get('setup_auto')['sha'] ?? null) !== $sha) {
        [$rc, $o] = keep_cmd(keep_setup_cmd());
        if ($rc === 0) { [$rc, $o2] = keep_cmd(['schtasks', '/Run', '/TN', 'Wrecklog setup']); $o = array_merge($o, $o2); }
        kv_set('setup_auto', ['sha' => $sha, 'at' => time(), 'ok' => $rc === 0, 'error' => $rc === 0 ? null : trim(implode(' ', $o))]);
        srv_note($rc === 0 ? 'Update: windows\\setup.ps1 changed, running it again (its output goes to data\\logs\\setup.log)'
            : 'Update: windows\\setup.ps1 changed, but it could not be started: ' . trim(implode(' ', $o)));
        return;   // the files in use, if any, on the next run
    }
    // a file in use is usually a job that is running (on Windows a running script can't be replaced): the warm job
    // runs for up to 4 minutes and is started again every minute, so one try two minutes later often met it again,
    // and the file stayed old for good. Up to 6 tries, each twice as long after the last (2 minutes to an hour)
    $rt = kv_get('upd_retry');
    $n = is_array($rt) && ($rt['sha'] ?? '') === $sha ? (int)$rt['n'] : 0;
    if (!empty($last['stuck']) && $n < 6 && (int)$last['at'] < time() - 120 * (2 ** $n) && !empty($s['head']['sha'])) {
        kv_set('upd_retry', ['sha' => $sha, 'n' => $n + 1]);
        upd_request();
        srv_note('Update: ' . count($last['stuck']) . ' file(s) were in use (' . implode(', ', $last['stuck']) . '), installing them again (try ' . ($n + 1) . ' of 6)');
    }
}

/** Run a command (no shell: PHP quotes each argument for Windows itself) and wait for it: [exit code, output lines]. */
function keep_cmd(array $cmd): array {
    if (!function_exists('proc_open')) return [1, ['PHP cannot start programs here (proc_open is turned off)']];
    $p = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) return [1, ['could not start ' . $cmd[0]]];
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($p), array_values(array_filter(array_map('trim', preg_split('/\R/', (string)$out))))];
}
