<?php
// php cron/downtime.php on [--at "Y-m-d H:i"] [--until "Y-m-d H:i"] [--no-import] [--reason "..."] | off | status
require __DIR__ . '/../bootstrap.php';
if (PHP_SAPI !== 'cli') exit("Run from the command line.\n");
$args = array_slice($argv, 1);
$opt = function (string $name) use ($args): ?string { $i = array_search($name, $args, true); return $i === false ? null : ($args[$i + 1] ?? ''); };
$when = function (?string $v, string $what): ?int {
    if ($v === null) return null;
    $t = strtotime($v . ' UTC');
    if ($t === false) { fwrite(STDERR, "Can't read the $what time \"$v\". Use EVE time, like \"2026-12-08 23:00\".\n"); exit(1); }
    return $t;
};
$show = function () {
    $s = dt_status();
    if (!$s['down'] && !$s['planned']) { echo "Downtime: off.\n"; return; }
    echo 'Downtime: ', $s['down'] ? 'ON since ' : 'planned for ', gmdate('Y-m-d H:i', $s['start']), ' EVE, ',
        $s['end'] ? 'until ' . gmdate('Y-m-d H:i', $s['end']) . ' EVE' : 'until the history import is complete', $s['import'] ? ', importing flat out' : '', ".\n";
    if ($h = $s['history']) printf("Import: reached %s, %s killmails, %s a second%s.\n", $h['oldest'] ?? '-', number_format($h['kills']), $h['rate'] ? number_format($h['rate']) : '-',
        $h['eta'] ? ', about ' . round($h['eta'] / 3600, 1) . ' hours to go' : '');
    if ($m = $s['merge'] ?? null) printf("Last step: putting %s pilot rows in order%s, started %s.\n", number_format((int)$m['rows']),
        isset($m['parts']) ? sprintf(', part %d of %d', min($m['part'] + 1, $m['parts']), $m['parts']) : '', gmdate('H:i', (int)$m['start']) . ' EVE');
};
switch ($args[0] ?? 'status') {
    case 'on':
        try { dt_plan((int)$when($opt('--at'), 'start'), $when($opt('--until'), 'end'), (string)($opt('--reason') ?? ''), !in_array('--no-import', $args, true)); }
        catch (RuntimeException $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
        $show();
        break;
    case 'off':
        dt_end('ended from the command line');
        echo "Downtime is off: the site is back.\n";
        break;
    case 'status':
        $show();
        break;
    default:
        fwrite(STDERR, "Use: php cron/downtime.php on | off | status (see the top of cron/downtime.php)\n");
        exit(1);
}
