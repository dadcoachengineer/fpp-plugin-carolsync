<?php
// FPP loads this file and calls getEndpointsfppplugincarolsync(); routes land under
// /api/plugin/fpp-plugin-carolsync/. The browser only ever talks to these routes. They call the
// sidecar with the saved token, which stays on this FPP and is never sent back to a browser.

require_once __DIR__ . '/lib/carolsync.php';

const CS_PLUGIN_VERSION = '0.1.0';

function getEndpointsfppplugincarolsync()
{
    $eps = [];
    foreach ([
        ['GET', 'status', 'cs_api_status'],
        ['PUT', 'sync', 'cs_api_sync'],
        ['POST', 'sync-save', 'cs_api_sync_save'],
        ['GET', 'setup', 'cs_api_setup'],
        ['POST', 'test', 'cs_api_test'],
        ['POST', 'save', 'cs_api_save'],
        ['POST', 'forget', 'cs_api_forget'],
        ['POST', 'trust', 'cs_api_trust'],
        ['POST', 'untrust', 'cs_api_untrust'],
        ['GET', 'debug', 'cs_api_debug'],
        ['GET', 'faces', 'cs_api_faces'],
        ['GET', 'layout', 'cs_api_layout'],
        ['POST', 'find', 'cs_api_find'],
        ['POST', 'pair', 'cs_api_pair'],
        ['POST', 'pair-poll', 'cs_api_pair_poll'],
        ['POST', 'pair-cancel', 'cs_api_pair_cancel'],
    ] as [$method, $endpoint, $callback]) {
        $eps[] = ['method' => $method, 'endpoint' => $endpoint, 'callback' => $callback];
    }
    return $eps;
}

function cs_data_dir(): string
{
    global $settings;
    return rtrim($settings['mediaDirectory'], '/') . '/plugindata/' . CS_PLUGIN;
}

function cs_reply(array $data, int $code = 200)
{
    http_response_code($code);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    return json($data);
}

/** The saved connection, or a reply refusing the request. */
function cs_guard(bool $write): array
{
    $conn = cs_load_conn(cs_data_dir());
    $refused = cs_request_refusal($_SERVER, $write, $conn['trusted_hosts']);
    if ($refused) {
        return [null, cs_reply(['error' => $refused[1]] + $refused[2], $refused[0])];
    }
    return [$conn, null];
}

function cs_body(): ?array
{
    return cs_json_body(file_get_contents('php://input', false, null, 0, 4097) ?: '');
}

/** cs_fetch, plus After Hours' settings read from FPP's media and plugin folders. */
function cs_fetch_all(?string $address, ?string $token): array
{
    global $settings;
    $r = cs_fetch('cs_curl', $address, $token);
    $r['after_hours'] = cs_after_hours_read($settings['mediaDirectory'], $settings['pluginDirectory']);
    return $r;
}

function cs_status_reply(array $conn)
{
    return cs_reply(cs_view(cs_fetch_all($conn['address'], $conn['token'])));
}

function cs_api_status()
{
    [$conn, $refused] = cs_guard(false);
    return $refused ?? cs_status_reply($conn);
}

function cs_api_setup()
{
    [$conn, $refused] = cs_guard(false);
    if ($refused) {
        return $refused;
    }
    $name = cs_host_name(strtolower($_SERVER['HTTP_HOST'] ?? '')) ?? '';
    return cs_reply([
        'address' => $conn['address'],
        'token_saved' => $conn['token'] !== null,
        'trusted_hosts' => $conn['trusted_hosts'],
        'host' => $name,
        'host_private' => cs_host_is_private($name),
        'plugin_version' => CS_PLUGIN_VERSION,
    ]);
}

function cs_api_sync()
{
    [$conn, $refused] = cs_guard(true);
    if ($refused) {
        return $refused;
    }
    $ms = cs_body()['face_offset_ms'] ?? null;
    if (!is_int($ms) && !(is_float($ms) && is_finite($ms))) {
        return cs_reply(['error' => 'expected {"face_offset_ms": <milliseconds>}'], 400);
    }
    return cs_sync_write($conn, 'PUT', '/api/sync', ['face_offset_ms' => $ms]);
}

/** The Sync section's Save: CarolSync writes its running offset into its config.yaml. */
function cs_api_sync_save()
{
    [$conn, $refused] = cs_guard(true);
    if ($refused) {
        return $refused;
    }
    return cs_sync_write($conn, 'POST', '/api/sync/save', []);
}

/** Send a sync change to the sidecar; the status view on success, its error otherwise. */
function cs_sync_write(array $conn, string $method, string $path, $body)
{
    if ($conn['address'] === null || $conn['token'] === null) {
        return cs_reply(['error' => 'not connected; finish Content Setup > CarolSync first'], 409);
    }
    $res = cs_call('cs_curl', $conn['address'], $conn['token'], $method, $path, $body);
    if ($res['code'] === 0) {
        return cs_reply(['error' => 'the sidecar did not answer: ' . $res['error']], 502);
    }
    if ($res['code'] !== 200) {
        return cs_reply(['error' => cs_sync_error($res)], $res['code'] === 401 ? 502 : 400);
    }
    return cs_status_reply($conn);
}

/** [address, token, null] from a test or save body, or [null, null, error]. The saved token is used
 *  only for the saved address: a new address always needs the token typed again. */
function cs_candidate(array $conn): array
{
    $body = cs_body();
    if ($body === null || !is_string($body['address'] ?? null)) {
        return [null, null, 'expected {"address": "...", "token": "..."}'];
    }
    [$address, $err] = cs_normalize_address($body['address']);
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
    $err = cs_token_error($token);
    return $err === null ? [$address, $token, null] : [null, null, $err];
}

function cs_api_test()
{
    [$conn, $refused] = cs_guard(true);
    if ($refused) {
        return $refused;
    }
    [$address, $token, $err] = cs_candidate($conn);
    if ($err !== null) {
        return cs_reply(['error' => $err], 400);
    }
    return cs_reply(cs_view(cs_fetch_all($address, $token)));
}

function cs_api_save()
{
    [$conn, $refused] = cs_guard(true);
    if ($refused) {
        return $refused;
    }
    [$address, $token, $err] = cs_candidate($conn);
    if ($err !== null) {
        return cs_reply(['error' => $err], 400);
    }
    $conn['address'] = $address;
    $conn['token'] = $token;
    if (!cs_save_conn(cs_data_dir(), $conn)) {
        return cs_reply(['error' => 'could not save the connection on this FPP'], 500);
    }
    return cs_status_reply($conn);
}

function cs_api_forget()
{
    [$conn, $refused] = cs_guard(true);
    if ($refused) {
        return $refused;
    }
    $conn['token'] = null;
    if (!cs_save_conn(cs_data_dir(), $conn)) {
        return cs_reply(['error' => 'could not save the connection on this FPP'], 500);
    }
    return cs_status_reply($conn);
}

function cs_api_trust()
{
    [$conn, $refused] = cs_guard(true);
    if ($refused) {
        return $refused;
    }
    if (!cs_request_is_private($_SERVER)) {
        return cs_reply(['error' => 'trust a name from FPP opened by its IP address or a .local name'], 403);
    }
    $name = cs_host_name((string)(cs_body()['host'] ?? ''));
    if ($name === null) {
        return cs_reply(['error' => 'that is not a host name'], 400);
    }
    if (!cs_host_is_private($name) && !in_array($name, $conn['trusted_hosts'], true)) {
        if (count($conn['trusted_hosts']) >= CS_MAX_TRUSTED) {
            return cs_reply(['error' => 'too many trusted names; remove one first'], 400);
        }
        $conn['trusted_hosts'][] = $name;
        if (!cs_save_conn(cs_data_dir(), $conn)) {
            return cs_reply(['error' => 'could not save the connection on this FPP'], 500);
        }
    }
    return cs_api_setup();
}

function cs_api_untrust()
{
    [$conn, $refused] = cs_guard(true);
    if ($refused) {
        return $refused;
    }
    $name = cs_host_name((string)(cs_body()['host'] ?? ''));
    $conn['trusted_hosts'] = array_values(array_filter($conn['trusted_hosts'], fn($h) => $h !== $name));
    if (!cs_save_conn(cs_data_dir(), $conn)) {
        return cs_reply(['error' => 'could not save the connection on this FPP'], 500);
    }
    return cs_api_setup();
}

function cs_api_debug()
{
    [$conn, $refused] = cs_guard(false);
    if ($refused) {
        return $refused;
    }
    $r = cs_fetch_all($conn['address'], $conn['token']);
    // JSON, not text: no browser will ever render sidecar-supplied strings in it as HTML.
    return cs_reply(['text' => cs_debug_report($r, ['plugin' => CS_PLUGIN_VERSION, 'php' => PHP_VERSION],
        $conn['address'], $conn['token'])]);
}

/** The face preview's pixels, polled several times a second while the status page is visible. */
function cs_api_faces()
{
    [$conn, $refused] = cs_guard(false);
    if ($refused) {
        return $refused;
    }
    if ($conn['address'] === null || $conn['token'] === null) {
        return cs_reply(['error' => 'CarolSync is not set up'], 409);
    }
    $faces = cs_faces('cs_curl', $conn['address'], $conn['token']);
    return $faces === null ? cs_reply(['error' => 'no preview from CarolSync'], 502) : cs_reply($faces);
}

/** Each prop's node grid, read once per page. supported is false for a sidecar without previews. */
function cs_api_layout()
{
    [$conn, $refused] = cs_guard(false);
    if ($refused) {
        return $refused;
    }
    if ($conn['address'] === null || $conn['token'] === null) {
        return cs_reply(['error' => 'CarolSync is not set up'], 409);
    }
    $layout = cs_layout('cs_curl', $conn['address'], $conn['token']);
    return cs_reply(['supported' => $layout !== null, 'props' => (object)($layout ?? [])]);
}

/** Look for CarolSync on this FPP's networks (a POST: it sends a few hundred small requests). */
function cs_api_find()
{
    [$conn, $refused] = cs_guard(true);
    if ($refused) {
        return $refused;
    }
    $ips = cs_local_ipv4(function_exists('net_get_interfaces') ? (net_get_interfaces() ?: []) : []);
    $targets = cs_scan_targets($ips);
    if ($conn['address'] !== null) {
        $saved = parse_url($conn['address']);
        if (($saved['port'] ?? CS_PORT) !== CS_PORT || !in_array($saved['host'], $targets, true)) {
            $found = cs_found(cs_probe_many([$saved['host']], (int)($saved['port'] ?? CS_PORT)));
        }
    }
    $found = array_merge($found ?? [], cs_found(cs_probe_many($targets, CS_PORT)));
    return cs_reply(['found' => $found, 'networks' => $ips,
        'connected' => $conn['token'] !== null ? $conn['address'] : null]);
}

function cs_fpp_name(): string
{
    global $settings;
    return (string)($settings['HostName'] ?? gethostname() ?: 'player');
}

/** Ask CarolSync at {"address"} to connect this FPP; answers the code both screens show. */
function cs_api_pair()
{
    [$conn, $refused] = cs_guard(true);
    if ($refused) {
        return $refused;
    }
    [$address, $err] = cs_normalize_address((string)(cs_body()['address'] ?? ''));
    if ($err !== null) {
        return cs_reply(['error' => $err], 400);
    }
    [$pending, $err] = cs_pair_start('cs_curl', $address, cs_fpp_name(), time());
    if ($err !== null) {
        return cs_reply(['error' => $err], 502);
    }
    if (!cs_write_private(cs_data_dir(), cs_pair_path(cs_data_dir()), $pending)) {
        return cs_reply(['error' => 'could not save the request on this FPP'], 500);
    }
    return cs_reply(['address' => $address, 'code' => $pending['code'], 'expires_s' => CS_PAIR_TTL_S]);
}

/** Has CarolSync allowed it yet? On Allow, the key is saved as this FPP's connection. */
function cs_api_pair_poll()
{
    [$conn, $refused] = cs_guard(true);
    if ($refused) {
        return $refused;
    }
    $pending = cs_load_pair(cs_data_dir(), time());
    if ($pending === null) {
        return cs_reply(['status' => 'expired']);
    }
    $r = cs_pair_poll('cs_curl', $pending);
    if ($r['status'] === 'allowed') {
        $conn['address'] = $pending['address'];
        $conn['token'] = $r['token'];
        cs_clear_pair(cs_data_dir());
        if (!cs_save_conn(cs_data_dir(), $conn)) {
            return cs_reply(['error' => 'could not save the connection on this FPP'], 500);
        }
        return cs_reply(['status' => 'allowed', 'address' => $pending['address']]);
    }
    if ($r['status'] === 'denied' || $r['status'] === 'expired') {
        cs_clear_pair(cs_data_dir());
    }
    return cs_reply(['status' => $r['status'], 'code' => $pending['code'], 'error' => $r['error'] ?? null]);
}

function cs_api_pair_cancel()
{
    [, $refused] = cs_guard(true);
    if ($refused) {
        return $refused;
    }
    cs_clear_pair(cs_data_dir());
    return cs_reply(['ok' => true]);
}

