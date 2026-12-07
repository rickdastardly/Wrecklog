<?php
/* HTTP client. Set WRECKLOG_FIXTURES=/path to answer requests from files instead (used by tests/run.php). */

function http_ua(): string {
    return 'Wrecklog/' . WL_VERSION . ' (' . cfg('site_url') . '; ' . cfg('contact') . ')';
}

/** @return array{status:int, body:string, headers:array<string,string>} */
function http_req(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 20): array {
    if ($fx = getenv('WRECKLOG_FIXTURES')) return http_fixture($fx, $method, $url, $body, $headers);
    $ch = curl_init($url);
    $hdrs = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => http_ua(),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$hdrs) {
            $p = strpos($h, ':');
            if ($p) $hdrs[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1));
            return strlen($h);
        },
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    // a long download (an update from GitHub) can report how far it has got
    if (!empty($GLOBALS['WL_HTTP_PROGRESS']) && is_callable($GLOBALS['WL_HTTP_PROGRESS'])) {
        $cb = $GLOBALS['WL_HTTP_PROGRESS'];
        curl_setopt_array($ch, [CURLOPT_NOPROGRESS => false, CURLOPT_XFERINFOFUNCTION => function ($c, $dlTotal, $dl) use ($cb) { $cb((int)$dl, (int)$dlTotal); return 0; }]);
    }
    $out = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($out === false) return ['status' => 0, 'body' => $err, 'headers' => []];
    return ['status' => $status, 'body' => (string)$out, 'headers' => $hdrs];
}

function http_json(string $method, string $url, array $headers = [], $payload = null, int $timeout = 20) {
    $body = null;
    if ($payload !== null) { $body = json_encode($payload); $headers[] = 'Content-Type: application/json'; }
    $headers[] = 'Accept: application/json';
    $r = http_req($method, $url, $headers, $body, $timeout);
    if ($r['status'] < 200 || $r['status'] >= 300) {
        wl_log("HTTP {$r['status']} $method $url " . substr($r['body'], 0, 200));
        return null;
    }
    $j = json_decode($r['body'], true);
    return $j;
}

function http_fixture(string $dir, string $method, string $url, ?string $body, array $headers = []): array {
    static $handler = null;
    if ($handler === null) $handler = is_file("$dir/handler.php") ? require "$dir/handler.php" : false;
    if ($handler) {
        $out = $handler($method, $url, $body, $headers);
        if (is_array($out) && isset($out['__status'])) return ['status' => (int)$out['__status'], 'body' => '', 'headers' => []];
        if ($out !== null) return ['status' => 200, 'body' => is_string($out) ? $out : json_encode($out), 'headers' => []];
    }
    $key = $method . ' ' . $url;
    if ($body !== null && $method === 'POST') $key .= ' ' . $body;
    $file = rtrim($dir, '/') . '/' . sha1($key) . '.json';
    if (!is_file($file)) {
        @file_put_contents(rtrim($dir, '/') . '/_misses.log', $key . "\n", FILE_APPEND);
        return ['status' => 404, 'body' => '{"error":"no fixture"}', 'headers' => []];
    }
    return ['status' => 200, 'body' => file_get_contents($file), 'headers' => []];
}
