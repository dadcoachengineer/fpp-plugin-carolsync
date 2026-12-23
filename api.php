<?php
// FPP loads this file and calls getEndpointsfppplugincarolsync(); routes land under
// /api/plugin/fpp-plugin-carolsync/. The browser only ever talks to these routes. They call the
// sidecar with the saved token, which stays on this FPP and is never sent back to a browser.

require_once __DIR__ . '/lib/carolsync.php';

const CAROLSYNC_PLUGIN_VERSION = '0.2.0';

function getEndpointsfppplugincarolsync()
{
    $eps = [];
    foreach ([
        ['GET', 'status', 'carolsync_api_status'],
        ['PUT', 'sync', 'carolsync_api_sync'],
        ['POST', 'sync-save', 'carolsync_api_sync_save'],
        ['GET', 'setup', 'carolsync_api_setup'],
        ['POST', 'test', 'carolsync_api_test'],
        ['POST', 'save', 'carolsync_api_save'],
        ['POST', 'forget', 'carolsync_api_forget'],
        ['POST', 'trust', 'carolsync_api_trust'],
        ['POST', 'untrust', 'carolsync_api_untrust'],
        ['GET', 'debug', 'carolsync_api_debug'],
        ['GET', 'faces', 'carolsync_api_faces'],
        ['GET', 'layout', 'carolsync_api_layout'],
        ['POST', 'find', 'carolsync_api_find'],
        ['POST', 'pair', 'carolsync_api_pair'],
        ['POST', 'pair-poll', 'carolsync_api_pair_poll'],
        ['POST', 'pair-cancel', 'carolsync_api_pair_cancel'],
    ] as [$method, $endpoint, $callback]) {
        $eps[] = ['method' => $method, 'endpoint' => $endpoint, 'callback' => $callback];
    }
    return $eps;
}

function carolsync_data_dir(): string
{
    global $settings;
    return rtrim($settings['mediaDirectory'], '/') . '/plugindata/' . CAROLSYNC_PLUGIN;
}

function carolsync_reply(array $data, int $code = 200)
{
    http_response_code($code);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    return json($data);
}

/** The saved connection, or a reply refusing the request. */
function carolsync_guard(bool $write): array
{
    $conn = carolsync_load_conn(carolsync_data_dir());
    $refused = carolsync_request_refusal($_SERVER, $write, $conn['trusted_hosts']);
    if ($refused) {
        return [null, carolsync_reply(['error' => $refused[1]] + $refused[2], $refused[0])];
    }
    return [$conn, null];
}

function carolsync_body(): ?array
{
    return carolsync_json_body(file_get_contents('php://input', false, null, 0, 4097) ?: '');
}

/** carolsync_fetch, plus After Hours' settings read from FPP's media and plugin folders. */
function carolsync_fetch_all(?string $address, ?string $token): array
{
    global $settings;
    $r = carolsync_fetch('carolsync_curl', $address, $token);
    $r['after_hours'] = carolsync_after_hours_read($settings['mediaDirectory'], $settings['pluginDirectory']);
    return $r;
}

function carolsync_status_reply(array $conn)
{
    return carolsync_reply(carolsync_view(carolsync_fetch_all($conn['address'], $conn['token'])));
}

function carolsync_api_status()
{
    [$conn, $refused] = carolsync_guard(false);
    return $refused ?? carolsync_status_reply($conn);
}

function carolsync_api_setup()
{
    [$conn, $refused] = carolsync_guard(false);
    if ($refused) {
        return $refused;
    }
    $name = carolsync_host_name(strtolower($_SERVER['HTTP_HOST'] ?? '')) ?? '';
    return carolsync_reply([
        'address' => $conn['address'],
        'token_saved' => $conn['token'] !== null,
        'trusted_hosts' => $conn['trusted_hosts'],
        'host' => $name,
        'host_private' => carolsync_host_is_private($name),
        'plugin_version' => CAROLSYNC_PLUGIN_VERSION,
    ]);
}

function carolsync_api_sync()
{
    [$conn, $refused] = carolsync_guard(true);
    if ($refused) {
        return $refused;
    }
    $ms = carolsync_body()['face_offset_ms'] ?? null;
    if (!is_int($ms) && !(is_float($ms) && is_finite($ms))) {
        return carolsync_reply(['error' => 'expected {"face_offset_ms": <milliseconds>}'], 400);
    }
    return carolsync_sync_write($conn, 'PUT', '/api/sync', ['face_offset_ms' => $ms]);
}

/** The Sync section's Save: CarolSync writes its running offset into its config.yaml. */
function carolsync_api_sync_save()
{
    [$conn, $refused] = carolsync_guard(true);
    if ($refused) {
        return $refused;
    }
    return carolsync_sync_write($conn, 'POST', '/api/sync/save', []);
}

/** Send a sync change to the sidecar; the status view on success, its error otherwise. */
function carolsync_sync_write(array $conn, string $method, string $path, $body)
{
    if ($conn['address'] === null || $conn['token'] === null) {
        return carolsync_reply(['error' => 'not connected; finish Content Setup > CarolSync first'], 409);
    }
    $res = carolsync_call('carolsync_curl', $conn['address'], $conn['token'], $method, $path, $body);
    if ($res['code'] === 0) {
        return carolsync_reply(['error' => 'the sidecar did not answer: ' . $res['error']], 502);
    }
    if ($res['code'] !== 200) {
        return carolsync_reply(['error' => carolsync_sync_error($res)], $res['code'] === 401 ? 502 : 400);
    }
    return carolsync_status_reply($conn);
}

/** [address, token, null] from a test or save body, or [null, null, error]. The saved token is used
 *  only for the saved address: a new address always needs the token typed again. */
function carolsync_candidate(array $conn): array
{
    $body = carolsync_body();
    if ($body === null || !is_string($body['address'] ?? null)) {
        return [null, null, 'expected {"address": "...", "token": "..."}'];
    }
    [$address, $err] = carolsync_normalize_address($body['address']);
    if ($err !== null) {
        return [null, null, $err];
    }
    $token = $body['token'] ?? '';
    if (!is_string($token)) {
        return [null, null, 'the token must be text'];
    }
    if ($token === '') {
        if ($conn['token'] === null || $address !== $conn['address']) {
            return [null, null, 'Paste the access token: a new address always needs it'];
        }
        return [$address, $conn['token'], null];
    }
    $err = carolsync_token_error($token);
    return $err === null ? [$address, $token, null] : [null, null, $err];
}

function carolsync_api_test()
{
    [$conn, $refused] = carolsync_guard(true);
    if ($refused) {
        return $refused;
    }
    [$address, $token, $err] = carolsync_candidate($conn);
    if ($err !== null) {
        return carolsync_reply(['error' => $err], 400);
    }
    return carolsync_reply(carolsync_view(carolsync_fetch_all($address, $token)));
}

function carolsync_api_save()
{
    [$conn, $refused] = carolsync_guard(true);
    if ($refused) {
        return $refused;
    }
    [$address, $token, $err] = carolsync_candidate($conn);
    if ($err !== null) {
        return carolsync_reply(['error' => $err], 400);
    }
    $conn['address'] = $address;
    $conn['token'] = $token;
    if (!carolsync_save_conn(carolsync_data_dir(), $conn)) {
        return carolsync_reply(['error' => 'could not save the connection on this FPP'], 500);
    }
    return carolsync_status_reply($conn);
}

function carolsync_api_forget()
{
    [$conn, $refused] = carolsync_guard(true);
    if ($refused) {
        return $refused;
    }
    $conn['token'] = null;
    if (!carolsync_save_conn(carolsync_data_dir(), $conn)) {
        return carolsync_reply(['error' => 'could not save the connection on this FPP'], 500);
    }
    return carolsync_status_reply($conn);
}

function carolsync_api_trust()
{
    [$conn, $refused] = carolsync_guard(true);
    if ($refused) {
        return $refused;
    }
    if (!carolsync_request_is_private($_SERVER)) {
        return carolsync_reply(['error' => 'trust a name from FPP opened by its IP address or a .local name'], 403);
    }
    $name = carolsync_host_name((string)(carolsync_body()['host'] ?? ''));
    if ($name === null) {
        return carolsync_reply(['error' => 'that is not a host name'], 400);
    }
    if (!carolsync_host_is_private($name) && !in_array($name, $conn['trusted_hosts'], true)) {
        if (count($conn['trusted_hosts']) >= CAROLSYNC_MAX_TRUSTED) {
            return carolsync_reply(['error' => 'too many trusted names; remove one first'], 400);
        }
        $conn['trusted_hosts'][] = $name;
        if (!carolsync_save_conn(carolsync_data_dir(), $conn)) {
            return carolsync_reply(['error' => 'could not save the connection on this FPP'], 500);
        }
    }
    return carolsync_api_setup();
}

function carolsync_api_untrust()
{
    [$conn, $refused] = carolsync_guard(true);
    if ($refused) {
        return $refused;
    }
    $name = carolsync_host_name((string)(carolsync_body()['host'] ?? ''));
    $conn['trusted_hosts'] = array_values(array_filter($conn['trusted_hosts'], fn($h) => $h !== $name));
    if (!carolsync_save_conn(carolsync_data_dir(), $conn)) {
        return carolsync_reply(['error' => 'could not save the connection on this FPP'], 500);
    }
    return carolsync_api_setup();
}

function carolsync_api_debug()
{
    [$conn, $refused] = carolsync_guard(false);
    if ($refused) {
        return $refused;
    }
    $r = carolsync_fetch_all($conn['address'], $conn['token']);
    // JSON, not text: no browser will ever render sidecar-supplied strings in it as HTML.
    return carolsync_reply(['text' => carolsync_debug_report($r, ['plugin' => CAROLSYNC_PLUGIN_VERSION, 'php' => PHP_VERSION],
        $conn['address'], $conn['token'])]);
}

/** The face preview's pixels, polled several times a second while the status page is visible. */
function carolsync_api_faces()
{
    [$conn, $refused] = carolsync_guard(false);
    if ($refused) {
        return $refused;
    }
    if ($conn['address'] === null || $conn['token'] === null) {
        return carolsync_reply(['error' => 'CarolSync is not set up'], 409);
    }
    $faces = carolsync_faces('carolsync_curl', $conn['address'], $conn['token']);
    return $faces === null ? carolsync_reply(['error' => 'no preview from CarolSync'], 502) : carolsync_reply($faces);
}

/** Each prop's node grid, read once per page. supported is false for a sidecar without previews. */
function carolsync_api_layout()
{
    [$conn, $refused] = carolsync_guard(false);
    if ($refused) {
        return $refused;
    }
    if ($conn['address'] === null || $conn['token'] === null) {
        return carolsync_reply(['error' => 'CarolSync is not set up'], 409);
    }
    $layout = carolsync_layout('carolsync_curl', $conn['address'], $conn['token']);
    return carolsync_reply(['supported' => $layout !== null, 'props' => (object)($layout ?? [])]);
}

/** Look for CarolSync on this FPP's networks (a POST: it sends a few hundred small requests). */
function carolsync_api_find()
{
    [$conn, $refused] = carolsync_guard(true);
    if ($refused) {
        return $refused;
    }
    $ips = carolsync_local_ipv4(function_exists('net_get_interfaces') ? (net_get_interfaces() ?: []) : []);
    $targets = carolsync_scan_targets($ips);
    if ($conn['address'] !== null) {
        $saved = parse_url($conn['address']);
        if (($saved['port'] ?? CAROLSYNC_PORT) !== CAROLSYNC_PORT || !in_array($saved['host'], $targets, true)) {
            $found = carolsync_found(carolsync_probe_many([$saved['host']], (int)($saved['port'] ?? CAROLSYNC_PORT)));
        }
    }
    $found = array_merge($found ?? [], carolsync_found(carolsync_probe_many($targets, CAROLSYNC_PORT)));
    return carolsync_reply(['found' => $found, 'networks' => $ips,
        'connected' => $conn['token'] !== null ? $conn['address'] : null]);
}

function carolsync_fpp_name(): string
{
    global $settings;
    return (string)($settings['HostName'] ?? gethostname() ?: 'player');
}

/** Ask CarolSync at {"address"} to connect this FPP; answers the code both screens show. */
function carolsync_api_pair()
{
    [$conn, $refused] = carolsync_guard(true);
    if ($refused) {
        return $refused;
    }
    [$address, $err] = carolsync_normalize_address((string)(carolsync_body()['address'] ?? ''));
    if ($err !== null) {
        return carolsync_reply(['error' => $err], 400);
    }
    [$pending, $err] = carolsync_pair_start('carolsync_curl', $address, carolsync_fpp_name(), time());
    if ($err !== null) {
        return carolsync_reply(['error' => $err], 502);
    }
    if (!carolsync_write_private(carolsync_data_dir(), carolsync_pair_path(carolsync_data_dir()), $pending)) {
        return carolsync_reply(['error' => 'could not save the request on this FPP'], 500);
    }
    return carolsync_reply(['address' => $address, 'code' => $pending['code'], 'expires_s' => CAROLSYNC_PAIR_TTL_S]);
}

/** Has CarolSync allowed it yet? On Allow, the key is saved as this FPP's connection. */
function carolsync_api_pair_poll()
{
    [$conn, $refused] = carolsync_guard(true);
    if ($refused) {
        return $refused;
    }
    $pending = carolsync_load_pair(carolsync_data_dir(), time());
    if ($pending === null) {
        return carolsync_reply(['status' => 'expired']);
    }
    $r = carolsync_pair_poll('carolsync_curl', $pending);
    if ($r['status'] === 'allowed') {
        $conn['address'] = $pending['address'];
        $conn['token'] = $r['token'];
        carolsync_clear_pair(carolsync_data_dir());
        if (!carolsync_save_conn(carolsync_data_dir(), $conn)) {
            return carolsync_reply(['error' => 'could not save the connection on this FPP'], 500);
        }
        return carolsync_reply(['status' => 'allowed', 'address' => $pending['address']]);
    }
    if ($r['status'] === 'denied' || $r['status'] === 'expired') {
        carolsync_clear_pair(carolsync_data_dir());
    }
    return carolsync_reply(['status' => $r['status'], 'code' => $pending['code'], 'error' => $r['error'] ?? null]);
}

function carolsync_api_pair_cancel()
{
    [, $refused] = carolsync_guard(true);
    if ($refused) {
        return $refused;
    }
    carolsync_clear_pair(carolsync_data_dir());
    return carolsync_reply(['ok' => true]);
}

