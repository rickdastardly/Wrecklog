<?php
/* One-off Cloudflare setup for hosted boards, so the owner doesn't have to click through the dashboard.
   Given an API token, Wrecklog:
     1. finds the Cloudflare zone that holds the site's own address (kb.gurista.co.uk → gurista.co.uk),
     2. reads the site's DNS record to learn which tunnel it uses (<tunnel-id>.cfargotunnel.com),
     3. adds a proxied wildcard record *.gurista.co.uk pointing at that tunnel, unless one exists,
     4. adds a *.gurista.co.uk route to the tunnel, using the same service as the site's own route.
   It never replaces or deletes anything that's already there. Once it has worked, the token can be deleted. */

function cf_token(): string { return trim((string)cfg('cf_api_token', '')); }

/** Call Cloudflare's API and return its result, or throw with Cloudflare's own message. */
function cf_api(string $method, string $path, ?array $body = null) {
    $r = http_req($method, 'https://api.cloudflare.com/client/v4' . $path,
        ['Authorization: Bearer ' . cf_token(), 'Content-Type: application/json', 'Accept: application/json'],
        $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES), 25);
    $j = json_decode((string)$r['body'], true);
    if (!is_array($j) || empty($j['success'])) {
        $msg = $j['errors'][0]['message'] ?? ($r['status'] ? 'HTTP ' . $r['status'] : 'no answer');
        if ($r['status'] === 403 || $r['status'] === 401 || stripos($msg, 'auth') !== false) $msg .= ' (check the token has the three permissions listed in README.md)';
        throw new RuntimeException("Cloudflare: $msg");
    }
    return $j['result'] ?? [];
}

/** Run the setup. Returns the status stored in kv 'cfsetup'. */
function cf_setup(): array {
    $steps = [];
    try {
        if (cf_token() === '') throw new RuntimeException('No Cloudflare API token set (CF_API_TOKEN).');
        $main = site_main_host();
        if ($main === '' || !str_contains($main, '.') || filter_var($main, FILTER_VALIDATE_IP)) throw new RuntimeException("The site's address ($main) isn't a domain name, so there's nothing to set up.");

        // 1. the zone: try kb.gurista.co.uk, then gurista.co.uk, then co.uk
        $zone = null; $labels = explode('.', $main);
        for ($i = 0; $i < count($labels) - 1 && !$zone; $i++) {
            $name = implode('.', array_slice($labels, $i));
            $zs = cf_api('GET', '/zones?name=' . rawurlencode($name));
            if ($zs) $zone = $zs[0];
        }
        if (!$zone) throw new RuntimeException("The token can't see a Cloudflare zone for $main.");
        $zid = $zone['id']; $acc = $zone['account']['id'] ?? '';
        $dom = strtolower(trim((string)cfg('hosted_domain', ''), ' .')) ?: strtolower($zone['name']);
        if ($dom !== strtolower($zone['name']) && !str_ends_with($dom, '.' . strtolower($zone['name']))) throw new RuntimeException("hosted_domain ($dom) isn't inside the Cloudflare zone {$zone['name']}.");
        $steps[] = "Found the zone {$zone['name']}.";

        // 2. the tunnel, from the site's own record
        $tunnel = null;
        foreach (cf_api('GET', "/zones/$zid/dns_records?name=" . rawurlencode($main)) as $rec)
            if (preg_match('/^([0-9a-f-]{36})\.cfargotunnel\.com$/i', (string)($rec['content'] ?? ''), $m)) $tunnel = strtolower($m[1]);
        if (!$tunnel) throw new RuntimeException("$main doesn't point at a Cloudflare tunnel, so Wrecklog can't tell which tunnel to use.");
        $target = "$tunnel.cfargotunnel.com";
        $steps[] = "$main uses tunnel " . substr($tunnel, 0, 8) . '….';

        // 3. the wildcard record
        $wild = "*.$dom";
        $have = cf_api('GET', "/zones/$zid/dns_records?name=" . rawurlencode($wild));
        if ($have) {
            $h = $have[0];
            if (strtolower((string)$h['content']) !== $target)
                throw new RuntimeException("$wild already has a {$h['type']} record pointing at {$h['content']}. Wrecklog won't replace it, because something else may rely on it. Point it at $target yourself, or delete it and run the setup again.");
            if (empty($h['proxied'])) throw new RuntimeException("$wild points at the tunnel but isn't proxied (orange cloud). Turn proxying on for it in Cloudflare.");
            $steps[] = "$wild already points at the tunnel.";
        } else {
            cf_api('POST', "/zones/$zid/dns_records", ['type' => 'CNAME', 'name' => $wild, 'content' => $target, 'proxied' => true, 'ttl' => 1, 'comment' => 'Wrecklog hosted boards']);
            $steps[] = "Added the DNS record $wild → tunnel.";
        }

        // 4. the tunnel route
        if ($acc === '') throw new RuntimeException("Cloudflare didn't say which account the zone belongs to.");
        $conf = cf_api('GET', "/accounts/$acc/cfd_tunnel/$tunnel/configurations");
        $config = $conf['config'] ?? null;
        $ing = $config['ingress'] ?? [];
        if (!$ing) throw new RuntimeException('This tunnel is set up with a config file on the server, not in the Cloudflare dashboard, so Wrecklog can\'t add the route. Add "*.' . $dom . '" to the ingress list in that file.');
        $mine = null; $done = false;
        foreach ($ing as $r) {
            if (strtolower((string)($r['hostname'] ?? '')) === $main) $mine = $r;
            if (strtolower((string)($r['hostname'] ?? '')) === $wild) $done = true;
        }
        if ($done) $steps[] = "The tunnel already routes $wild.";
        else {
            if (!$mine) throw new RuntimeException("The tunnel has no route for $main, so Wrecklog doesn't know which service to send boards to.");
            $rule = ['hostname' => $wild, 'service' => $mine['service']];
            if (!empty($mine['originRequest'])) $rule['originRequest'] = $mine['originRequest'];
            // first match wins: put it after every named route and before the catch-all
            $last = end($ing);
            if (!isset($last['hostname']) || $last['hostname'] === '') array_splice($ing, count($ing) - 1, 0, [$rule]);
            else { $ing[] = $rule; $ing[] = ['service' => 'http_status:404']; }
            $config['ingress'] = $ing;
            cf_api('PUT', "/accounts/$acc/cfd_tunnel/$tunnel/configurations", ['config' => $config]);
            $steps[] = "Added the tunnel route $wild → {$mine['service']}.";
        }
        $st = ['ok' => true, 'at' => time(), 'domain' => $dom, 'steps' => $steps];
    } catch (Throwable $e) {
        $st = ['ok' => false, 'at' => time(), 'error' => $e->getMessage(), 'steps' => $steps];
        wl_log('cloudflare setup: ' . $e->getMessage());
    }
    kv_set('cfsetup', $st);
    return $st;
}

/** From the sync job: run the setup once when a token is set, retrying every 30 minutes until it works. */
function cf_setup_auto(): void {
    if (cf_token() === '') return;
    $s = kv_get('cfsetup');
    if ($s && ($s['ok'] || $s['at'] > time() - 1800)) return;
    $r = cf_setup();
    wl_log('cloudflare setup: ' . ($r['ok'] ? 'done, ' . implode(' ', $r['steps']) : 'not yet'));
}
