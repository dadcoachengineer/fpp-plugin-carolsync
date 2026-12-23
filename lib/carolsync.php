<?php
// CarolSync FPP plugin: the saved connection, the sidecar proxy, states and health.
//
// Nothing here touches FPP globals. api.php passes in paths, request headers and an HTTP function,
// so tests/run.php can drive every branch without FPP or a network.

const CAROLSYNC_PLUGIN = 'fpp-plugin-carolsync';
/** Where to get the CarolSync server itself: the plugin does nothing without it. */
const CAROLSYNC_SETUP_URL = 'https://github.com/dadcoachengineer/carolsync#set-it-up';
const CAROLSYNC_TIMEOUT_S = 2;
const CAROLSYNC_MAX_BODY = 262144;
const CAROLSYNC_TOKEN_MIN = 16;
const CAROLSYNC_TOKEN_MAX = 512;
const CAROLSYNC_MAX_TRUSTED = 16;
const CAROLSYNC_BACKLOG_DEGRADED_S = 1.0;
const CAROLSYNC_HOST_RE = '[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*|\[[0-9a-f:.]+\]';
// Names a DNS-rebinding page cannot use: they are not delegated in public DNS.
const CAROLSYNC_PRIVATE_SUFFIXES = ['.local', '.lan', '.home', '.home.arpa', '.internal', '.localdomain', '.localhost'];

// ---- input checks ----

/** [address, null] or [null, error]. Only scheme://host[:port]: no credentials, path or query. */
function carolsync_normalize_address(string $raw): array
{
    $s = trim($raw);
    if ($s === '') {
        return [null, 'Enter the sidecar address, like http://gpu-host.local:8020'];
    }
    if (!preg_match('#^https?://#i', $s)) {
        $s = 'http://' . $s;
    }
    $u = parse_url($s);
    if ($u === false || empty($u['host'])) {
        return [null, 'That is not an address. Use http://host:port'];
    }
    if (isset($u['user']) || isset($u['pass'])) {
        return [null, 'Leave the user name and password out of the address'];
    }
    if ((isset($u['path']) && $u['path'] !== '/') || isset($u['query']) || isset($u['fragment'])) {
        return [null, 'Use only the host and port, with no path: http://host:port'];
    }
    $port = $u['port'] ?? null;
    if ($port !== null && ($port < 1 || $port > 65535)) {
        return [null, 'The port must be between 1 and 65535'];
    }
    // parse_url accepts hosts like "a\b", "<img>" or "a:1:2"; the whole address must also match this.
    if (!preg_match('#^https?://(' . CAROLSYNC_HOST_RE . ')(:[0-9]{1,5})?/?$#i', $s)) {
        return [null, 'That is not an address. Use http://host:port with letters, digits, dots and hyphens'];
    }
    return [strtolower($u['scheme']) . '://' . strtolower($u['host']) . ($port !== null ? ':' . $port : ''), null];
}

/** null if the token is acceptable, else why not. Mirrors the sidecar's 16 character minimum. */
function carolsync_token_error(string $token): ?string
{
    $len = strlen($token);
    if ($len < CAROLSYNC_TOKEN_MIN) {
        return 'The token is shorter than ' . CAROLSYNC_TOKEN_MIN . ' characters; paste the whole CAROLSYNC_TOKEN';
    }
    if ($len > CAROLSYNC_TOKEN_MAX || preg_match('/[\x00-\x20\x7f]/', $token)) {
        return 'The token has spaces or control characters; paste only the value of CAROLSYNC_TOKEN';
    }
    return null;
}

/** The host part of a Host header or a name a user typed, lowercased, without port or final dot;
 *  null if it is not a plain hostname or bracketed IPv6 address. */
function carolsync_host_name(string $raw): ?string
{
    $h = strtolower(trim($raw));
    if (preg_match('/^(\[[0-9a-f:.]+\])(:[0-9]+)?$/', $h, $m)) {
        return filter_var(trim($m[1], '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? $m[1] : null;
    }
    $h = preg_replace('/:[0-9]+$/', '', $h);
    $h = rtrim($h, '.');
    if ($h === '' || strlen($h) > 253 || !preg_match('/^(' . CAROLSYNC_HOST_RE . ')$/', $h)) {
        return null;
    }
    return $h;
}

/** True for a name a DNS-rebinding page cannot produce: an IP literal, a single-label name, or a name
 *  under a suffix that is not delegated in public DNS. Takes carolsync_host_name() output. */
function carolsync_host_is_private(string $name): bool
{
    if ($name === '') {
        return false;
    }
    if ($name[0] === '[' || filter_var($name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        return true;
    }
    if ($name === 'localhost' || strpos($name, '.') === false) {
        return true;
    }
    foreach (CAROLSYNC_PRIVATE_SUFFIXES as $suffix) {
        if (substr($name, -strlen($suffix)) === $suffix) {
            return true;
        }
    }
    return false;
}

// ---- the saved connection: one file, readable only by the user FPP's web server runs as ----
//
// It lives in media/plugindata, which FPP's file and config APIs do not serve, and not in FPP's
// plugin settings, which /api/plugin/<name>/settings/<key> lets any page rewrite.

function carolsync_conn_path(string $dataDir): string
{
    return rtrim($dataDir, '/') . '/connection.json';
}

function carolsync_empty_conn(): array
{
    return ['address' => null, 'token' => null, 'trusted_hosts' => []];
}

function carolsync_load_conn(string $dataDir): array
{
    $path = carolsync_conn_path($dataDir);
    $raw = is_file($path) ? @file_get_contents($path, false, null, 0, 65536) : false;
    $d = is_string($raw) ? json_decode($raw, true) : null;
    $c = carolsync_empty_conn();
    if (!is_array($d)) {
        return $c;
    }
    if (is_string($d['address'] ?? null) && carolsync_normalize_address($d['address'])[0] === $d['address']) {
        $c['address'] = $d['address'];
    }
    if (is_string($d['token'] ?? null) && carolsync_token_error($d['token']) === null) {
        $c['token'] = $d['token'];
    }
    foreach ((is_array($d['trusted_hosts'] ?? null) ? $d['trusted_hosts'] : []) as $h) {
        if (is_string($h) && carolsync_host_name($h) === $h && !in_array($h, $c['trusted_hosts'], true)) {
            $c['trusted_hosts'][] = $h;
        }
    }
    return $c;
}

function carolsync_save_conn(string $dataDir, array $conn): bool
{
    return carolsync_write_private($dataDir, carolsync_conn_path($dataDir), [
        'address' => $conn['address'] ?? null,
        'token' => $conn['token'] ?? null,
        'trusted_hosts' => array_values($conn['trusted_hosts'] ?? []),
    ]);
}

/** Write JSON to $path in $dataDir, readable only by this user, in one step (rename). */
function carolsync_write_private(string $dataDir, string $path, array $data): bool
{
    if (!is_dir($dataDir) && !@mkdir($dataDir, 0700, true)) {
        return false;
    }
    @chmod($dataDir, 0700);
    $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
    $body = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $old = umask(077);
    try {
        if (@file_put_contents($tmp, $body, LOCK_EX) !== strlen($body)) {
            @unlink($tmp);
            return false;
        }
        @chmod($tmp, 0600);
        return @rename($tmp, $path);
    } finally {
        umask($old);
    }
}

// ---- requests from the browser ----

/** null if the request may proceed, else [http code, message, extra fields]. FPP's /api has no auth and
 *  answers any origin, so: the Host must be a private name or one the admin trusted, a browser Origin
 *  must be FPP's own, and writes must be JSON. */
function carolsync_request_refusal(array $server, bool $write, array $trusted): ?array
{
    $hostHeader = strtolower(trim($server['HTTP_HOST'] ?? ''));
    $name = carolsync_host_name($hostHeader);
    if ($name === null) {
        return [403, 'this request has no usable Host header', []];
    }
    if (!carolsync_host_is_private($name) && !in_array($name, $trusted, true)) {
        return [403, "FPP was opened as $name, which CarolSync does not trust yet",
            ['code' => 'untrusted_host', 'host' => $name, 'approve_url' => carolsync_approve_url($server, $name)]];
    }
    $origin = $server['HTTP_ORIGIN'] ?? null;
    if ($origin !== null) {
        $o = parse_url($origin);
        $originHost = isset($o['host']) ? strtolower($o['host']) . (isset($o['port']) ? ':' . $o['port'] : '') : null;
        if ($originHost === null || $originHost !== $hostHeader) {
            return [403, 'cross-origin request refused', []];
        }
    }
    if ($write) {
        $type = strtolower(trim(explode(';', $server['CONTENT_TYPE'] ?? $server['HTTP_CONTENT_TYPE'] ?? '')[0]));
        if ($type !== 'application/json') {
            return [415, 'send Content-Type: application/json', []];
        }
    }
    return null;
}

/** True when the request came in under a private name: only those may change the trusted list, so a
 *  rebinding page under a public name can never trust itself. */
function carolsync_request_is_private(array $server): bool
{
    $name = carolsync_host_name(strtolower(trim($server['HTTP_HOST'] ?? '')));
    return $name !== null && carolsync_host_is_private($name);
}

/** The setup page at this FPP's own IP, where the admin can trust $name. null if the IP is unknown. */
function carolsync_approve_url(array $server, string $name): ?string
{
    $ip = $server['SERVER_ADDR'] ?? '';
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return null;
    }
    $host = strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip;
    $scheme = (!empty($server['HTTPS']) && $server['HTTPS'] !== 'off') ? 'https' : 'http';
    $port = (int)($server['SERVER_PORT'] ?? 0);
    $default = $scheme === 'https' ? 443 : 80;
    return $scheme . '://' . $host . ($port && $port !== $default ? ':' . $port : '') .
        '/plugin.php?plugin=' . CAROLSYNC_PLUGIN . '&page=setup.php&trust=' . rawurlencode($name);
}

/** The decoded JSON object body, or null. */
function carolsync_json_body(string $raw): ?array
{
    if (strlen($raw) > 4096) {
        return null;
    }
    $d = json_decode($raw, true);
    return is_array($d) ? $d : null;
}

// ---- the proxy ----

/** [code, body, error]: code 0 and an error when no HTTP answer came back. */
function carolsync_curl(string $method, string $url, ?string $token, ?string $body): array
{
    $ch = curl_init($url);
    $headers = ['Accept: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $received = '';
    $tooLarge = false;
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => CAROLSYNC_TIMEOUT_S,
        CURLOPT_TIMEOUT => CAROLSYNC_TIMEOUT_S,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_PROXY => '',                    // never via an http_proxy from the environment
        CURLOPT_NOPROXY => '*',
        CURLOPT_MAXFILESIZE => CAROLSYNC_MAX_BODY,
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$received, &$tooLarge) {
            if (strlen($received) + strlen($chunk) > CAROLSYNC_MAX_BODY) {
                $tooLarge = true;
                return 0;                       // aborts the transfer
            }
            $received .= $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = $ok === false ? (curl_error($ch) ?: 'no answer') : null;
    if ($tooLarge) {
        $err = 'answer too large';
    }
    return [$err === null ? $code : 0, $received, $err];
}

/** One call to the sidecar: ['code', 'json' (array or null), 'error' (string or null)]. */
function carolsync_call(callable $http, string $address, ?string $token, string $method, string $path, ?array $body = null): array
{
    $sent = $body === null ? null : ($body === [] ? '{}' : json_encode($body));       // an empty body is an object
    [$code, $raw, $err] = $http($method, $address . $path, $token, $sent);
    $json = null;
    if ($err === null && is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        $json = is_array($decoded) ? $decoded : null;
    }
    return ['code' => $code, 'json' => $json, 'error' => $err];
}

/** The message to show when the sidecar refused a sync change (carolsync_call's result). */
function carolsync_sync_error(array $res): string
{
    if ($res['code'] === 404) {
        return 'This CarolSync can\'t save from here. Update it, or save on its own web page.';
    }
    return is_string($res['json']['error'] ?? null) ? $res['json']['error'] : 'the sidecar answered HTTP ' . $res['code'];
}

/** The pages' stylesheet and script, each addressed with a hash of its content. FPP's web server lets
 *  browsers keep plugin files for a year, so a fixed address would keep running the old script after
 *  an update; a new hash is a new address. They live in assets/, not js/ or css/, because FPP adds
 *  those folders to every plugin page itself, at fixed addresses. */
function carolsync_asset_tags(string $pluginDir): string
{
    $out = '';
    foreach (['assets/carolsync.css' => '<link rel="stylesheet" href="%s">', 'assets/carolsync.js' => '<script src="%s"></script>'] as $file => $tag) {
        $hash = is_file($pluginDir . '/' . $file) ? hash_file('sha256', $pluginDir . '/' . $file) : '';
        $url = '/plugin.php?plugin=' . CAROLSYNC_PLUGIN . '&file=' . $file . '&nopage=1&v=' . substr($hash ?: 'missing', 0, 12);
        $out .= sprintf($tag, htmlspecialchars($url, ENT_QUOTES)) . "\n";
    }
    return $out;
}

/** What the pages need, in one round: /status, then /healthz and /api/sync if it answered. */
function carolsync_fetch(callable $http, ?string $address, ?string $token): array
{
    $r = ['configured' => $address !== null && $token !== null, 'address' => $address];
    if (!$r['configured']) {
        return $r;
    }
    $r['status'] = carolsync_call($http, $address, $token, 'GET', '/status');
    if ($r['status']['code'] === 200) {
        $r['healthz'] = carolsync_call($http, $address, $token, 'GET', '/healthz');
        $r['sync'] = carolsync_call($http, $address, $token, 'GET', '/api/sync');
    }
    return $r;
}

// ---- the face preview: each prop's node grid once, its pixels several times a second ----

const CAROLSYNC_MAX_GRID = 2000;
const CAROLSYNC_MAX_NODES = 50000;

/** /api/faces/layout, checked: {prop: {w, h, pts: [[node, row, col], ...]} or null}. A prop whose
 *  grid is malformed becomes null. null when the sidecar has no preview (before 0.3.1). */
function carolsync_layout(callable $http, string $address, string $token): ?array
{
    $r = carolsync_call($http, $address, $token, 'GET', '/api/faces/layout');
    if ($r['code'] !== 200 || !is_array($r['json'])) {
        return null;
    }
    $out = [];
    foreach ($r['json'] as $name => $g) {
        if (!is_string($name) || $name === '' || strlen($name) > 128) {
            continue;
        }
        $out[$name] = carolsync_clean_grid($g);
    }
    return $out;
}

function carolsync_clean_grid($g): ?array
{
    if (!is_array($g) || !is_int($g['w'] ?? null) || !is_int($g['h'] ?? null) || !is_array($g['pts'] ?? null)) {
        return null;
    }
    [$w, $h, $pts] = [$g['w'], $g['h'], $g['pts']];
    if ($w < 1 || $h < 1 || $w > CAROLSYNC_MAX_GRID || $h > CAROLSYNC_MAX_GRID || count($pts) > CAROLSYNC_MAX_NODES) {
        return null;
    }
    $clean = [];
    foreach ($pts as $p) {
        if (!is_array($p) || count($p) < 3 || !is_int($p[0]) || !is_int($p[1]) || !is_int($p[2])
            || $p[0] < 1 || $p[0] > CAROLSYNC_MAX_NODES || $p[1] < 0 || $p[1] >= $h || $p[2] < 0 || $p[2] >= $w) {
            return null;
        }
        $clean[] = [$p[0], $p[1], $p[2]];
    }
    return ['w' => $w, 'h' => $h, 'pts' => $clean];
}

/** /api/faces, checked: {"px": {prop: base64 RGB or null}, "lit": {prop: bool}}. null when the
 *  sidecar has no preview or did not answer. */
function carolsync_faces(callable $http, string $address, string $token): ?array
{
    $r = carolsync_call($http, $address, $token, 'GET', '/api/faces');
    if ($r['code'] !== 200 || !is_array($r['json']) || !is_array($r['json']['px'] ?? null)) {
        return null;
    }
    $props = is_array($r['json']['props'] ?? null) ? $r['json']['props'] : [];
    $px = $lit = [];
    foreach ($r['json']['px'] as $name => $b64) {
        if (!is_string($name) || $name === '' || strlen($name) > 128) {
            continue;
        }
        $ok = is_string($b64) && strlen($b64) <= CAROLSYNC_MAX_NODES * 4 && preg_match('#^[A-Za-z0-9+/]*={0,2}$#', $b64);
        $px[$name] = $ok ? $b64 : null;
        $lit[$name] = is_array($props[$name] ?? null) && ($props[$name]['lit'] ?? false) === true;
    }
    return ['px' => (object)$px, 'lit' => (object)$lit];
}

/**
 * This FPP's CPU cores, from /proc/cpuinfo (0 when it can't tell). The status page polls more gently,
 * and leaves the face preview off until asked, on a single-core board (Pi Zero, BeagleBone Black),
 * where every request runs FPP's whole PHP API on the only core.
 */
function carolsync_cpu_cores(?string $cpuinfo = null): int
{
    if ($cpuinfo === null) {
        $cpuinfo = is_readable('/proc/cpuinfo') ? (string) @file_get_contents('/proc/cpuinfo') : '';
    }
    return preg_match_all('/^processor\s*:/m', $cpuinfo);
}

// ---- states: checked in this order, the first that applies wins ----

function carolsync_state(array $r): array
{
    $s = fn($key, $label, $headline, $body) => compact('key', 'label', 'headline', 'body');

    if (empty($r['configured'])) {
        return $s('not_set_up', 'Not set up', 'Connect CarolSync.',
            'CarolSync runs on another computer on your network. Set it up there, then connect it on the setup page.')
            + ['link' => ['href' => CAROLSYNC_SETUP_URL, 'text' => 'How to set up CarolSync']];
    }
    $st = $r['status'] ?? ['code' => 0, 'json' => null, 'error' => 'not checked'];
    if ($st['code'] === 0) {
        return $s('unreachable', 'Unreachable', 'FPP cannot reach the sidecar.',
            'No answer from the saved address (' . $st['error'] . '). From here FPP cannot tell whether the faces are singing.');
    }
    if ($st['code'] === 401) {
        return $s('token_rejected', 'Token rejected', 'The sidecar said no.',
            'CarolSync no longer accepts this FPP: it was set up again, this FPP was removed under Connected apps, or its access code changed.');
    }
    if ($st['code'] !== 200 || !is_array($st['json']) || !isset($st['json']['version'])) {
        $why = isset($st['json']['error']) && is_string($st['json']['error']) ? $st['json']['error'] : 'HTTP ' . $st['code'];
        return $s('unreachable', 'Unreachable', 'Something answered, but not CarolSync.',
            'The saved address replied: ' . $why . '.');
    }
    $snap = $st['json'];
    $failing = carolsync_failing($r);
    if ($failing) {
        return $s('degraded', 'Degraded', 'Something in the pipeline is stalled.',
            'Failing: ' . implode(', ', $failing) . '. Mouths may be wrong or still until it recovers.');
    }
    $backlog = $snap['analysis']['backlog_s'] ?? null;
    if (is_numeric($backlog) && $backlog > CAROLSYNC_BACKLOG_DEGRADED_S) {
        return $s('degraded', 'Degraded', 'Audio is behind.',
            sprintf('Vocal analysis is %.1f s behind the stream. Mouths may lag until it catches up.', $backlog));
    }
    if (carolsync_gate_closed($snap)) {
        return $s('idle', 'Idle', 'Waiting for a playlist.',
            'The gate is closed: no playlist in gate.playlists' . carolsync_playlists_suffix($snap) .
            ' is playing, so the overlays are off.');
    }
    $other = carolsync_ah_other_stream($r['after_hours'] ?? null, $snap, (string)($r['address'] ?? ''),
        $r['resolve'] ?? 'gethostbyname');
    if ($other !== null) {
        return $s('degraded', 'Degraded', 'The audience hears another stream.',
            "After Hours is playing $other, not CarolSync's stream, so the mouths do not match the sound. Health has the fix.");
    }
    return $s('live', 'Live', 'Singing now.', 'Gate open, audio on time, FPP writes landing.');
}

function carolsync_gate_closed(array $snap): bool
{
    $g = $snap['gate'] ?? null;
    return is_array($g) && !empty($g['enabled']) && empty($g['open']);
}

function carolsync_playlists_suffix(array $snap): string
{
    $names = array_values(array_filter(is_array($snap['gate']['playlists'] ?? null) ? $snap['gate']['playlists'] : [], 'is_string'));
    return $names ? ' (' . implode(', ', $names) . ')' : '';
}

/** Health checks that failed. Between shows a quiet stream and no FPP writes are expected. */
function carolsync_failing(array $r): array
{
    $snap = $r['status']['json'] ?? [];
    $hz = $r['healthz']['json'] ?? null;
    $out = [];
    if (is_array($hz) && is_array($hz['checks'] ?? null)) {
        foreach ($hz['checks'] as $name => $c) {
            if (is_array($c) && array_key_exists('ok', $c) && !$c['ok']) {
                $out[] = (string)$name;
            }
        }
    }
    if (is_array($snap) && carolsync_gate_closed($snap)) {
        $out = array_values(array_diff($out, ['audio', 'fpp']));
    }
    if (isset($r['healthz']) && $r['healthz']['code'] === 0) {
        $out[] = 'health check (no answer)';
    }
    return $out;
}

/** The Health list: each problem with its level and the fix. Empty when nothing needs attention. */
function carolsync_health(array $r): array
{
    $st = carolsync_state($r);
    $h = [];
    $add = function ($level, $message, $fix, $link = null) use (&$h) {
        $h[] = compact('level', 'message', 'fix') + ($link ? ['link' => $link] : []);
    };
    switch ($st['key']) {
        case 'not_set_up':
            $add('warning', 'CarolSync is not connected.', 'Set CarolSync up on another computer, then use Connect to CarolSync on the setup page.',
                ['href' => CAROLSYNC_SETUP_URL, 'text' => 'How to set up CarolSync']);
            return $h;
        case 'unreachable':
            $add('error', $st['body'], 'Check that the sidecar is running and that server.host is 0.0.0.0, not 127.0.0.1.');
            return $h;
        case 'token_rejected':
            $add('error', $st['body'], 'Connect again: Connect to CarolSync on the setup page, then Allow in CarolSync.');
            return $h;
    }
    $snap = $r['status']['json'];
    $fixes = [
        'audio' => 'The Icecast stream or the delay stage stopped. See the sidecar log.',
        'analyzer' => 'Vocal analysis stopped. Restart the sidecar and check its log.',
        'fpp' => 'The sidecar cannot write to FPP. Check fpp.host and that the overlay models exist.',
    ];
    foreach (carolsync_failing($r) as $check) {
        $add('error', "Health check failing: $check.", $fixes[$check] ?? 'See the sidecar log.');
    }
    $backlog = $snap['analysis']['backlog_s'] ?? null;
    if (is_numeric($backlog) && $backlog > CAROLSYNC_BACKLOG_DEGRADED_S) {
        $add('warning', sprintf('Vocal analysis is %.1f s behind.', $backlog),
            'A busy GPU or a heavy separation mode. A lighter mode or a free GPU fixes it.');
    }
    $voices = $snap['voices'] ?? null;
    if (!is_array($voices)) {
        $add('info', 'This sidecar does not report voices.', 'Update the sidecar to 0.3.1 or later to see who sings what.');
    } elseif (count($voices) > 1 && !array_diff(array_values($voices), ['all'])) {
        $add('info', 'Every prop sings every part.',
            'To split parts, tag props voice: low or voice: high in config.yaml (both kinds are needed).');
    }
    $sync = $r['sync']['json'] ?? null;
    if (($r['sync']['code'] ?? 0) === 200 && is_array($sync)) {
        if (($sync['source'] ?? '') === 'web') {
            $add('info', 'The sync offset is not saved: a restart goes back to config.yaml.',
                ($sync['can_save'] ?? false) === true ? 'Press Save in the Sync section to keep it.'
                    : 'Set sync.face_offset_ms in config.yaml to keep it.');
        }
        if (array_key_exists('budget_ok', $sync) && $sync['budget_ok'] === false) {
            $add('warning', 'The sync offset leaves the separator too little time.', 'Raise sync.delay_ms or lower the offset.');
        }
    }
    foreach (carolsync_after_hours_health($r['after_hours'] ?? null, $snap, (string)($r['address'] ?? ''),
                 $r['resolve'] ?? 'gethostbyname') as [$level, $message, $fix]) {
        $add($level, $message, $fix);
    }
    return $h;
}

// ---- After Hours Music: the FPP plugin that plays CarolSync's stream. Read here, never changed. ----

const CAROLSYNC_AH_PLUGIN = 'fpp-after-hours';

/** After Hours' saved settings and the address it plays now, from its files: installed (bool),
 * config (array or null), playing (URL, '' when stopped). */
function carolsync_after_hours_read(string $mediaDir, string $pluginDir): array
{
    $data = rtrim($mediaDir, '/') . '/plugindata/' . CAROLSYNC_AH_PLUGIN;
    $raw = @file_get_contents($data . '-config.json', false, null, 0, CAROLSYNC_MAX_BODY);
    $config = is_string($raw) ? json_decode($raw, true) : null;
    $playing = @file_get_contents($data . '-musicHost', false, null, 0, 4096);
    return [
        'installed' => is_dir(rtrim($pluginDir, '/') . '/' . CAROLSYNC_AH_PLUGIN),
        'config' => is_array($config) ? $config : null,
        'playing' => is_string($playing) ? trim($playing) : '',
    ];
}

/** CarolSync's stream as FPP should play it, [host, port, mount], from the sidecar's status: its
 * stream host, or else the host CarolSync was connected at. Null from a sidecar before 0.4.0. */
function carolsync_stream_target(array $snap, string $address): ?array
{
    $s = $snap['stream'] ?? null;
    if (!is_array($s) || !is_int($s['port'] ?? null) || !is_string($s['mount'] ?? null)
        || substr($s['mount'], 0, 1) !== '/') {
        return null;
    }
    $host = is_string($s['host'] ?? null) && $s['host'] !== '' ? $s['host'] : parse_url($address, PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
        return null;
    }
    return [strtolower(trim($host, '[]')), $s['port'], $s['mount']];
}

function carolsync_stream_url(array $t): string
{
    $host = strpos($t[0], ':') !== false ? '[' . $t[0] . ']' : $t[0];
    return 'http://' . $host . ':' . $t[1] . $t[2];
}

/** Whether url is CarolSync's stream: same port and path, and the same host by name or by address.
 * When a name does not resolve there is no telling, so it counts as a match (no false warning). */
function carolsync_is_stream(string $url, array $t, callable $resolve): bool
{
    $p = parse_url(trim($url));
    if (!is_array($p)) {
        return false;
    }
    $scheme = strtolower($p['scheme'] ?? '');
    $port = $p['port'] ?? ($scheme === 'http' ? 80 : ($scheme === 'https' ? 443 : null));
    if ($port !== $t[1] || ($p['path'] ?? '') !== $t[2]) {
        return false;
    }
    $host = strtolower(trim($p['host'] ?? '', '[]'));
    if ($host === $t[0]) {
        return true;
    }
    $a = $resolve($host);
    $b = $resolve($t[0]);
    if (!is_string($a) || !is_string($b) || $a === $host || $b === $t[0]) {
        return true;
    }
    return $a === $b;
}

function carolsync_ah_active($v): bool
{
    return $v === true || $v === 1 || $v === '1' || $v === 'true';
}

/** After Hours problems, each [level, message, fix]. After Hours plays the reachable active stream
 * with the lowest priority number, at random among equals, and records the URL it plays. */
function carolsync_after_hours_health(?array $ah, array $snap, string $address, callable $resolve): array
{
    if ($ah === null) {
        return [];
    }
    $t = carolsync_stream_target($snap, $address);
    if (empty($ah['installed'])) {
        return [['warning', 'After Hours Music is not installed, so FPP has nothing to play CarolSync\'s stream.',
            'Install After Hours Music from the Plugin Manager and add the stream '
            . ($t ? carolsync_stream_url($t) : 'that CarolSync\'s setup wizard shows') . '.']];
    }
    if ($t === null) {
        return [];
    }
    $want = carolsync_stream_url($t);
    $cfg = is_array($ah['config'] ?? null) ? $ah['config'] : [];
    if (($cfg['activeSource'] ?? 'internet') !== 'internet') {
        return [['warning', 'After Hours is set to play its own music files, not a stream.',
            "In After Hours, switch to internet streams and add $want."]];
    }
    $mine = null;
    $off = false;
    $others = [];
    foreach (is_array($cfg['streams'] ?? null) ? $cfg['streams'] : [] as $name => $s) {
        if (!is_array($s) || !is_string($s['url'] ?? null)) {
            continue;
        }
        $active = carolsync_ah_active($s['active'] ?? false);
        $prio = is_numeric($s['priority'] ?? null) ? (int)$s['priority'] : PHP_INT_MAX;
        if (carolsync_is_stream($s['url'], $t, $resolve)) {
            $off = $off || !$active;
            $mine = $active ? min($mine ?? $prio, $prio) : $mine;
        } elseif ($active) {
            $others[] = [(string)$name, $prio];
        }
    }
    $out = [];
    $before = $tied = [];
    if ($mine === null) {
        $out[] = $off
            ? ['warning', 'CarolSync\'s stream is turned off in After Hours.', "In After Hours, turn on $want."]
            : ['warning', 'After Hours has no stream for CarolSync.', "In After Hours, add $want and turn it on."];
    } else {
        $before = array_column(array_filter($others, fn($o) => $o[1] < $mine), 0);
        $tied = array_column(array_filter($others, fn($o) => $o[1] === $mine), 0);
        if ($before) {
            $out[] = ['warning', 'After Hours plays ' . carolsync_quote_list($before) . ' before CarolSync\'s stream.',
                'In After Hours, move CarolSync\'s stream to the top, or turn the others off.'];
        }
        if ($tied) {
            $out[] = ['warning', 'After Hours picks at random between CarolSync\'s stream and ' . carolsync_quote_list($tied) . '.',
                'In After Hours, move CarolSync\'s stream to the top, or turn the others off.'];
        }
    }
    $g = $snap['gate'] ?? null;
    if (is_array($g) && !empty($g['enabled']) && !empty($g['open'])) {
        $now = (string)($ah['playing'] ?? '');
        if ($now === '') {
            $out[] = ['warning', 'CarolSync\'s playlist is playing, but After Hours is not.',
                'Add a Command entry to the playlist: FPP After Hours Plugin - Start.'];
        } elseif (!carolsync_is_stream($now, $t, $resolve)) {
            $what = carolsync_ah_other_stream($ah, $snap, $address, $resolve) ?? 'another stream';
            $out[] = ['error', "After Hours is playing $what, not CarolSync's stream: the mouths will not match the sound.",
                $mine !== null && !$before && !$tied
                    ? 'CarolSync\'s stream did not answer when After Hours started, so it played the next one. Restart the playlist.'
                    : 'Fix the After Hours order above, then restart the playlist.'];
        }
    }
    return $out;
}

/** While CarolSync's playlist plays and After Hours plays another address: that stream's name in
 * quotes, or "another stream". Null otherwise, and for a sidecar that does not report its stream. */
function carolsync_ah_other_stream(?array $ah, array $snap, string $address, callable $resolve): ?string
{
    $g = $snap['gate'] ?? null;
    if ($ah === null || empty($ah['installed']) || !is_array($g) || empty($g['enabled']) || empty($g['open'])) {
        return null;
    }
    $t = carolsync_stream_target($snap, $address);
    $now = (string)($ah['playing'] ?? '');
    if ($t === null || $now === '' || carolsync_is_stream($now, $t, $resolve)) {
        return null;
    }
    $streams = $ah['config']['streams'] ?? null;
    foreach (is_array($streams) ? $streams : [] as $name => $st) {
        if (is_array($st) && is_string($st['url'] ?? null) && trim($st['url']) === $now) {
            return carolsync_quote_list([(string)$name]);
        }
    }
    return 'another stream';
}

function carolsync_quote_list(array $names): string
{
    return implode(', ', array_map(fn($n) => '"' . $n . '"', $names));
}

// ---- what the browser sees ----

/** The fields the pages show, and nothing else (never the token or the raw reply). */
function carolsync_view(array $r): array
{
    $view = ['state' => carolsync_state($r), 'health' => carolsync_health($r)];
    $snap = $r['status']['json'] ?? null;
    if (($r['status']['code'] ?? 0) !== 200 || !is_array($snap) || !isset($snap['version'])) {
        return $view;
    }
    $num = fn($v) => is_int($v) || is_float($v) ? $v : null;
    $str = fn($v) => is_string($v) ? $v : null;
    $voices = is_array($snap['voices'] ?? null) ? $snap['voices'] : [];
    $singers = $str($snap['director']['singers'] ?? null);
    $props = [];
    foreach ((is_array($snap['props'] ?? null) ? $snap['props'] : []) as $name => $p) {
        $name = (string)$name;
        $voice = in_array($voices[$name] ?? null, ['low', 'high', 'any', 'all'], true) ? $voices[$name] : null;
        $lit = is_array($p) && !empty($p['lit']);
        $singing = null;
        if ($voice !== null && $singers !== null) {
            $singing = $lit && ($singers === 'all' || $voice === 'all' || $voice === $singers);
        }
        $props[] = [
            'name' => $name,
            'voice' => $voice,
            'singing' => $singing,
            'shape' => is_array($p) ? $str($p['shape'] ?? null) : null,
            'openness' => is_array($p) ? $num($p['openness'] ?? null) : null,
            'lit' => $lit,
        ];
    }
    $view['sidecar'] = [
        'version' => $str($snap['version'] ?? null),
        'mode' => $str($snap['mode'] ?? null),
        'uptime_s' => $num($snap['uptime_s'] ?? null),
        'now_playing' => $str($snap['now_playing']['title'] ?? null),
        'singers' => $singers,
        'hit_pct' => $num($snap['faces']['window']['hit_pct'] ?? null),
        'write_ms_p95' => $num($snap['fpp']['write_ms_p95'] ?? null),
        'fpp_errors' => $num($snap['fpp']['errors'] ?? null),
        'backlog_s' => $num($snap['analysis']['backlog_s'] ?? null),
        'relocks' => $num($snap['relocks'] ?? null),
        'gate_open' => isset($snap['gate']['open']) ? (bool)$snap['gate']['open'] : null,
        'gate_playlists' => array_values(array_filter(is_array($snap['gate']['playlists'] ?? null) ? $snap['gate']['playlists'] : [], 'is_string')),
    ];
    $view['props'] = $props;
    $sync = $r['sync']['json'] ?? null;
    if (($r['sync']['code'] ?? 0) === 200 && is_array($sync)) {
        $view['sync'] = [
            'face_offset_ms' => $num($sync['face_offset_ms'] ?? null),
            'config_face_offset_ms' => $num($sync['config_face_offset_ms'] ?? null),
            'source' => $str($sync['source'] ?? null),
            'min_ms' => $num($sync['min_ms'] ?? null),
            'max_ms' => $num($sync['max_ms'] ?? null),
            'can_save' => ($sync['can_save'] ?? false) === true,
        ];
    }
    return $view;
}

/** Plain text for a bug report. The address is kept (the user pastes it themselves); the token never appears. */
function carolsync_debug_report(array $r, array $versions, ?string $address, ?string $token): string
{
    $view = carolsync_view($r);
    $lines = ['CarolSync FPP plugin debug information'];
    foreach ($versions as $k => $v) {
        $lines[] = sprintf('%-14s %s', $k, $v);
    }
    $lines[] = sprintf('%-14s %s', 'address', $address ?? '(none)');
    $lines[] = sprintf('%-14s %s', 'token saved', empty($r['configured']) ? 'no' : 'yes');
    $lines[] = sprintf('%-14s %s (%s)', 'state', $view['state']['label'], $view['state']['body']);
    foreach (['status', 'healthz', 'sync'] as $k) {
        if (isset($r[$k])) {
            $lines[] = sprintf('%-14s HTTP %d%s', $k, $r[$k]['code'], $r[$k]['error'] ? ' ' . $r[$k]['error'] : '');
        }
    }
    foreach ($view['sidecar'] ?? [] as $k => $v) {
        if (is_array($v)) {
            $v = implode(', ', $v);
        }
        $lines[] = sprintf('%-14s %s', $k, $v === null || $v === '' ? '-' : (is_bool($v) ? ($v ? 'yes' : 'no') : $v));
    }
    foreach ($view['props'] ?? [] as $p) {
        $lines[] = sprintf('%-14s voice %s', $p['name'], $p['voice'] ?? '-');
    }
    foreach ($view['health'] as $h) {
        $lines[] = sprintf('%-14s %s', $h['level'], $h['message']);
    }
    $text = implode("\n", $lines) . "\n";
    return $token === null || $token === '' ? $text : str_replace($token, '********', $text);
}


// ---- finding CarolSync and connecting by approval ----
//
// Find: ask every address on this FPP's own private /24 networks for /healthz on the sidecar's
// port; CarolSync answers {"app": "carolsync", "name", "version"} (with "setup": true before setup).
// Connect: POST /api/pair/request; both screens show the same code; after Allow in CarolSync's web
// page, POST /api/pair/poll hands this FPP its own key once. The key is saved like a typed token.

const CAROLSYNC_PORT = 8020;
const CAROLSYNC_PAIR_TTL_S = 300;

/** Private IPv4 addresses of this FPP, from net_get_interfaces()-style data. */
function carolsync_local_ipv4(array $interfaces): array
{
    $out = [];
    foreach ($interfaces as $name => $iface) {
        if ($name === 'lo' || !is_array($iface['unicast'] ?? null)) {
            continue;
        }
        foreach ($iface['unicast'] as $u) {
            $ip = is_array($u) ? ($u['address'] ?? null) : null;
            if (!is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                continue;
            }
            $private = !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
            if ($private && strpos($ip, '127.') !== 0 && strpos($ip, '169.254.') !== 0 && !in_array($ip, $out, true)) {
                $out[] = $ip;
            }
        }
    }
    return $out;
}

/** Every address on the /24 networks of $ips (this FPP's own addresses included: CarolSync may run here). */
function carolsync_scan_targets(array $ips, int $max = 1024): array
{
    $out = [];
    foreach ($ips as $ip) {
        $p = explode('.', $ip);
        for ($i = 1; $i <= 254 && count($out) < $max; $i++) {
            $a = "$p[0].$p[1].$p[2].$i";
            if (!in_array($a, $out, true)) {
                $out[] = $a;
            }
        }
    }
    return $out;
}

/** A /healthz answer from CarolSync, as ['name', 'version', 'setup'], or null for anything else. */
function carolsync_parse_hello(int $code, string $raw): ?array
{
    if ($code !== 200 && $code !== 503) {
        return null;
    }
    $d = json_decode($raw, true);
    if (!is_array($d) || ($d['app'] ?? null) !== 'carolsync') {
        return null;
    }
    $clean = function ($v, int $max) {
        return is_string($v) ? substr(preg_replace('/[^\w .:()@+-]/u', '', $v) ?? '', 0, $max) : '';
    };
    return ['name' => $clean($d['name'] ?? '', 64), 'version' => $clean($d['version'] ?? '', 32),
            'setup' => ($d['setup'] ?? false) === true];
}

/** GET /healthz on many hosts at once: [address => [code, body]] for those that answered. */
function carolsync_probe_many(array $hosts, int $port, float $timeout = 0.6): array
{
    $mh = curl_multi_init();
    $handles = [];
    foreach ($hosts as $h) {
        $address = "http://$h:$port";
        $ch = curl_init("$address/healthz");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => (int)($timeout * 1000),
            CURLOPT_TIMEOUT_MS => (int)($timeout * 2000),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_MAXFILESIZE => 4096,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[$address] = $ch;
    }
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh, 0.2);
        }
    } while ($running && $status === CURLM_OK);
    $out = [];
    foreach ($handles as $address => $ch) {
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($code > 0) {
            $out[$address] = [$code, (string)curl_multi_getcontent($ch)];
        }
        curl_multi_remove_handle($mh, $ch);
    }
    curl_multi_close($mh);
    return $out;
}

/** CarolSync servers among probe answers: [['address', 'name', 'version', 'setup'], ...], sorted. */
function carolsync_found(array $answers): array
{
    $out = [];
    foreach ($answers as $address => [$code, $raw]) {
        $hello = carolsync_parse_hello((int)$code, (string)$raw);
        if ($hello !== null) {
            $out[] = ['address' => $address] + $hello;
        }
    }
    usort($out, fn($a, $b) => strnatcmp($a['address'], $b['address']));
    return $out;
}

function carolsync_pair_path(string $dataDir): string
{
    return rtrim($dataDir, '/') . '/pairing.json';
}

/** The pairing request in progress, or null (none, or expired). */
function carolsync_load_pair(string $dataDir, int $now): ?array
{
    $path = carolsync_pair_path($dataDir);
    $raw = is_file($path) ? @file_get_contents($path, false, null, 0, 4096) : false;
    $d = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($d) || !is_string($d['address'] ?? null) || !is_string($d['id'] ?? null)
        || !is_string($d['poll'] ?? null) || !is_string($d['code'] ?? null) || !is_int($d['at'] ?? null)
        || $now - $d['at'] > CAROLSYNC_PAIR_TTL_S) {
        return null;
    }
    return $d;
}

function carolsync_clear_pair(string $dataDir): void
{
    @unlink(carolsync_pair_path($dataDir));
}

/** Ask CarolSync at $address to connect: [pending, null] or [null, error]. */
function carolsync_pair_start(callable $http, string $address, string $fppName, int $now): array
{
    $name = 'FPP ' . (carolsync_host_name(strtolower($fppName)) ?? 'player');
    $r = carolsync_call($http, $address, null, 'POST', '/api/pair/request', ['name' => $name]);
    if ($r['code'] === 0) {
        return [null, 'CarolSync did not answer at ' . $address . ' (' . $r['error'] . ')'];
    }
    $j = $r['json'] ?? [];
    if ($r['code'] === 404) {
        return [null, 'That CarolSync is too old to connect this way; update it, or use its access code below'];
    }
    if ($r['code'] !== 200) {
        return [null, is_string($j['error'] ?? null) ? $j['error'] : 'CarolSync answered HTTP ' . $r['code']];
    }
    if (!is_string($j['id'] ?? null) || !is_string($j['poll'] ?? null) || !preg_match('/^[0-9]{4}$/', $j['code'] ?? '')) {
        return [null, 'CarolSync gave an answer this plugin does not understand'];
    }
    return [['address' => $address, 'id' => $j['id'], 'poll' => $j['poll'], 'code' => $j['code'], 'at' => $now], null];
}

/** Ask whether the request was allowed: ['status' => waiting|allowed|denied|expired|error, 'token'?, 'error'?]. */
function carolsync_pair_poll(callable $http, array $pending): array
{
    $r = carolsync_call($http, $pending['address'], null, 'POST', '/api/pair/poll', ['id' => $pending['id'], 'poll' => $pending['poll']]);
    if ($r['code'] !== 200 || !is_array($r['json'])) {
        return ['status' => 'error', 'error' => $r['code'] === 0 ? 'CarolSync did not answer (' . $r['error'] . ')'
            : 'CarolSync answered HTTP ' . $r['code']];
    }
    $status = $r['json']['status'] ?? null;
    if ($status === 'allowed') {
        $token = $r['json']['token'] ?? null;
        if (!is_string($token) || carolsync_token_error($token) !== null) {
            return ['status' => 'error', 'error' => 'CarolSync sent a key this plugin cannot use'];
        }
        return ['status' => 'allowed', 'token' => $token];
    }
    return ['status' => in_array($status, ['waiting', 'denied', 'expired'], true) ? $status : 'error',
            'error' => in_array($status, ['waiting', 'denied', 'expired'], true) ? null : 'unexpected answer'];
}

