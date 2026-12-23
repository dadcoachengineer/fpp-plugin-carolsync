<?php
// Tests for lib/carolsync.php. No FPP, no network: the sidecar is a fake HTTP function.
// Run: php tests/run.php   (exit 1 on any failure)

require_once __DIR__ . '/../lib/carolsync.php';

$failures = 0;
$count = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures, $count;
    $count++;
    if (!$ok) {
        $failures++;
        fwrite(STDERR, "FAIL $name" . ($detail !== '' ? ": $detail" : '') . "\n");
    }
}

function same(string $name, $want, $got): void
{
    check($name, $want === $got, 'want ' . var_export($want, true) . ', got ' . var_export($got, true));
}

const FAKE_TOKEN = 'fake-token-for-tests-0123456789';
const ADDR = 'http://sidecar.test:8020';

function snap(array $over = []): array
{
    return array_replace_recursive([
        'version' => '0.3.1', 'uptime_s' => 12.5, 'mode' => 'demucs',
        'audio' => ['last_in_age_s' => 0.1, 'last_out_age_s' => 0.1],
        'analysis' => ['alive' => true, 'backlog_s' => 0.2, 'compute_s' => 0.05],
        'faces' => ['updates' => 1000, 'window' => ['hit' => 99, 'miss' => 1, 'hit_pct' => 99.0]],
        'fpp' => ['host' => 'fpp.test', 'errors' => 0, 'write_ms_p50' => 3.0, 'write_ms_p95' => 4.0],
        'gate' => ['open' => true, 'enabled' => true, 'playlists' => ['CarolSync']],
        'relocks' => 0,
        'now_playing' => ['title' => 'Example Song'],
        'director' => ['mode' => 'singing', 'singers' => 'low'],
        'props' => ['CS_Prop1' => ['shape' => 'AI', 'openness' => 0.8, 'eyes_closed' => false,
            'outline_k' => 1.0, 'lit' => true], 'CS_Prop2' => null,
            'CS_Prop3' => ['shape' => 'E', 'openness' => 0.4, 'eyes_closed' => false, 'outline_k' => 1.0, 'lit' => true]],
        'voices' => ['CS_Prop1' => 'low', 'CS_Prop2' => 'high', 'CS_Prop3' => 'any'],
    ], $over);
}

function healthz(array $failing = []): array
{
    $checks = ['audio' => ['ok' => true], 'analyzer' => ['ok' => true], 'fpp' => ['ok' => true]];
    foreach ($failing as $f) {
        $checks[$f]['ok'] = false;
    }
    return ['ok' => !$failing, 'checks' => $checks];
}

/** A fake sidecar: routes map "METHOD /path" to [code, body array|string] or ['error' => ...]. */
function fake(array $routes, ?array &$calls = null): callable
{
    $calls = [];
    return function ($method, $url, $token, $body) use ($routes, &$calls) {
        $calls[] = compact('method', 'url', 'token', 'body');
        $r = $routes[$method . ' ' . parse_url($url, PHP_URL_PATH)] ?? [404, ['detail' => 'Not Found']];
        if (isset($r['error'])) {
            return [0, '', $r['error']];
        }
        return [$r[0], is_string($r[1]) ? $r[1] : json_encode($r[1]), null];
    };
}

function sync_body(array $over = []): array
{
    return array_merge(['face_offset_ms' => 2000, 'config_face_offset_ms' => 2000, 'source' => 'config',
        'delay_ms' => 2500, 'separator_latency_ms' => 400, 'budget_ok' => true, 'min_ms' => 0, 'max_ms' => 10000], $over);
}

function routes(array $snapOver = [], ?array $health = null, ?array $sync = null): array
{
    return [
        'GET /status' => [200, snap($snapOver)],
        'GET /healthz' => [$health && !$health['ok'] ? 503 : 200, $health ?? healthz()],
        'GET /api/sync' => [200, $sync ?? sync_body()],
    ];
}

function run_view(array $routes): array
{
    return carolsync_view(carolsync_fetch(fake($routes), ADDR, FAKE_TOKEN));
}

// ---- address ----
same('address plain', ['http://gpu.local:8020', null], carolsync_normalize_address(' http://GPU.local:8020 '));
same('address adds scheme', ['http://10.0.0.5:8020', null], carolsync_normalize_address('10.0.0.5:8020'));
same('address https kept', ['https://cs.example:443', null], carolsync_normalize_address('https://cs.example:443/'));
same('address ipv6', ['http://[::1]:8020', null], carolsync_normalize_address('http://[::1]:8020'));
same('address keeps hyphens', ['http://gpu-host.local:8020', null], carolsync_normalize_address('gpu-host.local:8020'));
foreach (['', '   ', 'http://user:pw@gpu.local:8020', 'http://gpu.local:8020/ui', 'http://gpu.local:8020?x=1',
             'http://gpu.local:8020#a', 'http://gpu.local:0', 'http://gpu.local:70000', 'http://',
             'http://host\\path', 'http://<img>', 'http://a"b:80', 'http://a%40b', "http://a\tb", 'http://host:80:90',
             'http://[::1', 'http://-bad.local', 'http://a..b', 'ftp://gpu.local', 'file:///etc/passwd'] as $bad) {
    check('address refused: ' . addcslashes($bad, "\t"), carolsync_normalize_address($bad)[0] === null);
}
check('address never keeps another scheme', strpos((string)carolsync_normalize_address('ftp://gpu.local')[0], 'ftp') === false);

// ---- token ----
same('token ok', null, carolsync_token_error(FAKE_TOKEN));
check('token short', is_string(carolsync_token_error('short')));
check('token with space', is_string(carolsync_token_error('fake token with spaces 123')));
check('token with newline', is_string(carolsync_token_error(FAKE_TOKEN . "\n")));
check('token too long', is_string(carolsync_token_error(str_repeat('a', CAROLSYNC_TOKEN_MAX + 1))));

// ---- host names ----
same('host name strips port and case', 'fpp.example.com', carolsync_host_name('FPP.Example.com:8080'));
same('host name ipv6', '[fe80::1]', carolsync_host_name('[FE80::1]:80'));
same('host name final dot', 'fpp.local', carolsync_host_name('fpp.local.'));
foreach (['', 'a_b.local', '[zz::1]', 'a b', '<x>', 'fpp.local/x'] as $bad) {
    same("host name refused: $bad", null, carolsync_host_name($bad));
}
foreach (['192.0.2.50', '10.0.0.5', '[::1]', '[fe80::1]', 'fpp', 'localhost', 'fpp.local', 'show.lan', 'fpp.home',
             'fpp.home.arpa', 'fpp.internal', 'fpp.localdomain', 'local'] as $h) {
    check("private: $h", carolsync_host_is_private($h));
}
foreach (['', 'evil.example', 'fpp.local.evil.com', 'fpp.example.com', '1.2.3.4.evil.com', 'fpp.home.evil.net'] as $h) {
    check("not private: $h", !carolsync_host_is_private($h));
}

// ---- the saved connection ----
$dir = sys_get_temp_dir() . '/cs-plugin-test-' . bin2hex(random_bytes(4)) . '/plugindata/' . CAROLSYNC_PLUGIN;
same('empty before saving', carolsync_empty_conn(), carolsync_load_conn($dir));
$conn = ['address' => ADDR, 'token' => FAKE_TOKEN, 'trusted_hosts' => ['fpp.example.com']];
check('save', carolsync_save_conn($dir, $conn));
same('load', $conn, carolsync_load_conn($dir));
same('file 0600', '600', substr(sprintf('%o', fileperms(carolsync_conn_path($dir))), -3));
same('dir 0700', '700', substr(sprintf('%o', fileperms($dir)), -3));
same('no temp file left', [], glob(carolsync_conn_path($dir) . '.*.tmp'));
file_put_contents(carolsync_conn_path($dir), json_encode(['address' => 'http://evil/x', 'token' => 'short',
    'trusted_hosts' => ['ok.example', 'bad host', 7, 'ok.example']]));
same('load drops invalid fields', ['address' => null, 'token' => null, 'trusted_hosts' => ['ok.example']], carolsync_load_conn($dir));
file_put_contents(carolsync_conn_path($dir), 'not json');
same('load survives garbage', carolsync_empty_conn(), carolsync_load_conn($dir));
@unlink(carolsync_conn_path($dir));
@rmdir($dir);

// ---- request guard (FPP's /api has no auth and answers any origin) ----
$json = ['CONTENT_TYPE' => 'application/json'];
$at = fn(string $host, array $more = []) => array_merge(['HTTP_HOST' => $host, 'SERVER_ADDR' => '192.0.2.50', 'SERVER_PORT' => '80'], $more);
same('write json ok', null, carolsync_request_refusal($at('fpp.local', $json), true, []));
same('write json with charset ok', null, carolsync_request_refusal($at('fpp.local', ['CONTENT_TYPE' => 'Application/JSON; charset=utf-8']), true, []));
same('write same origin ok', null, carolsync_request_refusal($at('fpp.local:8080', $json + ['HTTP_ORIGIN' => 'http://fpp.local:8080']), true, []));
same('write form refused', 415, carolsync_request_refusal($at('fpp.local', ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']), true, [])[0]);
same('write text/plain refused', 415, carolsync_request_refusal($at('fpp.local', ['CONTENT_TYPE' => 'text/plain; x=application/json']), true, [])[0]);
same('write no type refused', 415, carolsync_request_refusal($at('fpp.local'), true, [])[0]);
same('read needs no type', null, carolsync_request_refusal($at('fpp.local'), false, []));
same('cross origin write refused', 403, carolsync_request_refusal($at('fpp.local', $json + ['HTTP_ORIGIN' => 'http://evil.example']), true, [])[0]);
same('cross origin read refused', 403, carolsync_request_refusal($at('fpp.local', ['HTTP_ORIGIN' => 'http://evil.example']), false, [])[0]);
same('other port refused', 403, carolsync_request_refusal($at('fpp.local', $json + ['HTTP_ORIGIN' => 'http://fpp.local:8080']), true, [])[0]);
same('null origin refused', 403, carolsync_request_refusal($at('fpp.local', $json + ['HTTP_ORIGIN' => 'null']), true, [])[0]);
same('no host refused', 403, carolsync_request_refusal($json, true, [])[0]);
// DNS rebinding: the attacker's page is same-origin with its own public name, so the Host decides.
$r = carolsync_request_refusal($at('rebind.attacker.com', $json + ['HTTP_ORIGIN' => 'http://rebind.attacker.com']), true, []);
same('rebinding refused', [403, 'untrusted_host'], [$r[0], $r[2]['code']]);
same('refusal names the host', 'rebind.attacker.com', $r[2]['host']);
same('refusal links to setup at the IP', 'http://192.0.2.50/plugin.php?plugin=fpp-plugin-carolsync&page=setup.php&trust=rebind.attacker.com',
    $r[2]['approve_url']);
same('a trusted public name is allowed', null, carolsync_request_refusal($at('fpp.example.com', $json + ['HTTP_ORIGIN' => 'http://fpp.example.com']), true, ['fpp.example.com']));
same('trusted name with port allowed', null, carolsync_request_refusal($at('fpp.example.com:8080'), false, ['fpp.example.com']));
same('trust is exact, not a suffix', 403, carolsync_request_refusal($at('evil.fpp.example.com'), false, ['fpp.example.com'])[0]);
same('approve url keeps a non-default port', 'http://192.0.2.50:8080/plugin.php?plugin=fpp-plugin-carolsync&page=setup.php&trust=x.example',
    carolsync_approve_url(['SERVER_ADDR' => '192.0.2.50', 'SERVER_PORT' => '8080'], 'x.example'));
same('approve url brackets ipv6', 'https://[2001:db8::5]/plugin.php?plugin=fpp-plugin-carolsync&page=setup.php&trust=x.example',
    carolsync_approve_url(['SERVER_ADDR' => '2001:db8::5', 'SERVER_PORT' => '443', 'HTTPS' => 'on'], 'x.example'));
same('approve url needs a real IP', null, carolsync_approve_url(['SERVER_ADDR' => 'evil'], 'x.example'));
check('only private requests may trust', carolsync_request_is_private($at('192.0.2.50')) && carolsync_request_is_private($at('fpp.local'))
    && !carolsync_request_is_private($at('fpp.example.com')));
same('json body', ['a' => 1], carolsync_json_body('{"a":1}'));
same('json body not an object', null, carolsync_json_body('"x"'));
same('json body too large', null, carolsync_json_body('{"a":"' . str_repeat('x', 5000) . '"}'));

// ---- fetch ----
carolsync_fetch(fake(routes(), $calls), null, FAKE_TOKEN);
same('no address: no calls', 0, count($calls));
carolsync_fetch(fake(routes(), $calls), ADDR, null);
same('no token: no calls', 0, count($calls));
carolsync_fetch(fake(routes(), $calls), ADDR, FAKE_TOKEN);
same('three calls when /status answers', ['/status', '/healthz', '/api/sync'], array_map(fn($c) => parse_url($c['url'], PHP_URL_PATH), $calls));
check('every call carries the token to the saved address',
    count(array_filter($calls, fn($c) => $c['token'] === FAKE_TOKEN && strpos($c['url'], ADDR . '/') === 0)) === 3);
carolsync_fetch(fake(['GET /status' => ['error' => 'Connection refused']], $calls), ADDR, FAKE_TOKEN);
same('unreachable: one call only', 1, count($calls));

// ---- states, in order ----
$state = fn(array $routes, $addr = ADDR) => carolsync_state(carolsync_fetch(fake($routes), $addr, FAKE_TOKEN))['key'];
same('not set up', 'not_set_up', $state(routes(), null));
same('unreachable', 'unreachable', $state(['GET /status' => ['error' => 'timed out']]));
same('token rejected', 'token_rejected', $state(['GET /status' => [401, ['error' => 'authentication required']]]));
same('not carolsync', 'unreachable', $state(['GET /status' => [200, '<html>router login</html>']]));
same('other http error', 'unreachable', $state(['GET /status' => [403, ['error' => 'this server only answers to localhost']]]));
same('degraded by health', 'degraded', $state(routes([], healthz(['audio']))));
same('degraded by backlog', 'degraded', $state(routes(['analysis' => ['backlog_s' => 2.5]])));
same('idle', 'idle', $state(routes(['gate' => ['open' => false]])));
same('idle with a quiet stream between shows', 'idle', $state(routes(['gate' => ['open' => false]], healthz(['audio', 'fpp']))));
same('dead analyzer is degraded between shows', 'degraded', $state(routes(['gate' => ['open' => false]], healthz(['analyzer']))));
same('unanswered healthz is degraded', 'degraded', $state(array_replace(routes(), ['GET /healthz' => ['error' => 'timed out']])));
same('live', 'live', $state(routes()));
same('gate disabled is live', 'live', $state(routes(['gate' => ['open' => false, 'enabled' => false]])));
$st = carolsync_state(carolsync_fetch(fake(routes(['gate' => ['open' => false]])), ADDR, FAKE_TOKEN));
check('idle names the playlists', strpos($st['body'], '(CarolSync)') !== false);
$st = carolsync_state(carolsync_fetch(fake(routes([], healthz(['analyzer', 'fpp']))), ADDR, FAKE_TOKEN));
check('degraded names failing checks', strpos($st['body'], 'analyzer, fpp') !== false);

// ---- health list ----
$levels = fn(array $view) => array_map(fn($h) => $h['level'] . ':' . $h['message'], $view['health']);
same('healthy: nothing needs attention', [], run_view(routes())['health']);
same('not set up health', ['warning'], array_column(carolsync_view(carolsync_fetch(fake([]), null, null))['health'], 'level'));
same('unreachable health', ['error'], array_column(run_view(['GET /status' => ['error' => 'refused']])['health'], 'level'));
$h = run_view(routes([], healthz(['fpp'])))['health'];
check('failing check has its fix', $h[0]['level'] === 'error' && strpos($h[0]['fix'], 'fpp.host') !== false);
$h = run_view(routes(['voices' => null]))['health'];
check('old sidecar: says to update', count($h) === 1 && strpos($h[0]['fix'], '0.3.1') !== false);
$h = run_view(routes(['voices' => ['CS_Prop1' => 'all', 'CS_Prop2' => 'all', 'CS_Prop3' => 'all']]))['health'];
check('no split: says how to tag', count($h) === 1 && strpos($h[0]['fix'], 'voice: low') !== false);
$h = run_view(routes([], null, sync_body(['source' => 'web', 'face_offset_ms' => 2010])))['health'];
check('offset set here: says to copy it', count($h) === 1 && strpos($h[0]['fix'], 'sync.face_offset_ms') !== false);
$h = run_view(routes([], null, sync_body(['source' => 'web', 'face_offset_ms' => 2010, 'can_save' => true])))['health'];
check('offset set here, sidecar can save: says to press Save', count($h) === 1 && strpos($h[0]['fix'], 'Press Save') !== false);
$h = run_view(routes([], null, sync_body(['budget_ok' => false])))['health'];
same('offset over budget: a warning', ['warning'], array_column($h, 'level'));

// ---- the view sent to the browser ----
$view = run_view(routes());
$byName = array_column($view['props'], null, 'name');
same('low prop sings while low leads', ['voice' => 'low', 'singing' => true], array_intersect_key($byName['CS_Prop1'], ['voice' => 1, 'singing' => 1]));
same('unplanned prop is dark and not singing', ['voice' => 'high', 'singing' => false, 'lit' => false],
    array_intersect_key($byName['CS_Prop2'], ['voice' => 1, 'singing' => 1, 'lit' => 1]));
same('untagged prop waits while low leads', false, $byName['CS_Prop3']['singing']);
$byName = array_column(run_view(routes(['director' => ['singers' => 'all']]))['props'], null, 'name');
same('untagged prop sings when all do', true, $byName['CS_Prop3']['singing']);
$byName = array_column(run_view(routes(['voices' => ['CS_Prop1' => 'all', 'CS_Prop2' => 'all', 'CS_Prop3' => 'all']]))['props'], null, 'name');
same('no split: everyone lit sings', true, $byName['CS_Prop3']['singing']);
$byName = array_column(run_view(routes(['voices' => null]))['props'], null, 'name');
same('old sidecar: voice and singing unknown', [null, null], [$byName['CS_Prop1']['voice'], $byName['CS_Prop1']['singing']]);
$byName = array_column(run_view(routes(['voices' => ['CS_Prop1' => '<b>']]))['props'], null, 'name');
same('unknown voice values dropped', null, $byName['CS_Prop1']['voice']);
same('view sync offset', 2000, $view['sync']['face_offset_ms']);
same('view: an older sidecar cannot save', false, $view['sync']['can_save']);
same('view: can_save passed on', true, run_view(routes([], null, sync_body(['can_save' => true])))['sync']['can_save']);
same('view: can_save must be true, not truthy', false, run_view(routes([], null, sync_body(['can_save' => 'yes'])))['sync']['can_save']);
same('view singers', 'low', $view['sidecar']['singers']);
$json = json_encode($view);
check('view never holds the token', strpos($json, FAKE_TOKEN) === false);
check('view drops fields it does not show', strpos($json, 'fpp.test') === false && strpos($json, 'outline_k') === false);
same('view on error: state and health only', ['state', 'health'], array_keys(run_view(['GET /status' => [401, []]])));
$byName = array_column(run_view(array_replace(routes(), ['GET /status' => [200, snap(['props' => ['X' => ['shape' => ['<b>'], 'openness' => '1']]])]]))['props'], null, 'name');
same('view drops wrong types', ['name' => 'X', 'voice' => null, 'singing' => null, 'shape' => null, 'openness' => null, 'lit' => false], $byName['X']);

// ---- debug report ----
$text = carolsync_debug_report(carolsync_fetch(fake(routes()), ADDR, FAKE_TOKEN), ['plugin' => '0.1.0'], ADDR, FAKE_TOKEN);
check('debug has the state and voices', strpos($text, 'Live') !== false && strpos($text, 'voice low') !== false);
check('debug never holds the token', strpos($text, FAKE_TOKEN) === false);
$text = carolsync_debug_report(carolsync_fetch(fake(['GET /status' => ['error' => 'refused for ' . FAKE_TOKEN]]), ADDR, FAKE_TOKEN), [], ADDR, FAKE_TOKEN);
check('debug masks a token echoed in an error', strpos($text, FAKE_TOKEN) === false && strpos($text, '********') !== false);

// ---- the proxy writes what it is given ----
$res = carolsync_call(fake(['PUT /api/sync' => [200, ['face_offset_ms' => 2010]]], $calls), ADDR, FAKE_TOKEN, 'PUT', '/api/sync', ['face_offset_ms' => 2010]);
same('put body', '{"face_offset_ms":2010}', $calls[0]['body']);
same('put answer', 2010, $res['json']['face_offset_ms']);
$calls = [];
carolsync_call(fake(['POST /api/sync/save' => [200, sync_body()]], $calls), ADDR, FAKE_TOKEN, 'POST', '/api/sync/save', []);
same('save sends an empty object', '{}', $calls[0]['body']);
same('save goes to the sidecar', '/api/sync/save', parse_url($calls[0]['url'], PHP_URL_PATH));
check('save refused by an older sidecar: says to update', strpos(carolsync_sync_error(['code' => 404, 'json' => null]), 'Update it') !== false);
same('save refused: the sidecar\'s own reason', 'not saved: read-only',
    carolsync_sync_error(['code' => 400, 'json' => ['error' => 'not saved: read-only']]));
same('save refused without a reason', 'the sidecar answered HTTP 422', carolsync_sync_error(['code' => 422, 'json' => null]));

// ---- face preview ----
$grid = ['w' => 3, 'h' => 2, 'pts' => [[1, 0, 0], [2, 0, 1], [3, 1, 2]]];
$lay = carolsync_layout(fake(['GET /api/faces/layout' => [200, [
    'CS_Prop1' => $grid,
    'CS_Prop2' => null,
    'CS_Off' => ['w' => 2, 'h' => 2, 'pts' => [[1, 0, 5]]],             // column outside the grid
    'CS_Neg' => ['w' => 2, 'h' => 2, 'pts' => [[0, 0, 0]]],             // node numbers start at 1
    'CS_Str' => ['w' => '2', 'h' => 2, 'pts' => []],                    // a string is not a size
    'CS_Big' => ['w' => CAROLSYNC_MAX_GRID + 1, 'h' => 1, 'pts' => []],
]]]), ADDR, FAKE_TOKEN);
same('layout keeps a good grid', $grid, $lay['CS_Prop1']);
foreach (['CS_Prop2', 'CS_Off', 'CS_Neg', 'CS_Str', 'CS_Big'] as $bad) {
    check("layout drops a bad grid: $bad", array_key_exists($bad, $lay) && $lay[$bad] === null);
}
check('layout from an old sidecar is null', carolsync_layout(fake(['GET /api/faces/layout' => [404, ['detail' => 'Not Found']]]), ADDR, FAKE_TOKEN) === null);
check('layout with no answer is null', carolsync_layout(fake(['GET /api/faces/layout' => ['error' => 'timeout']]), ADDR, FAKE_TOKEN) === null);

$faces = carolsync_faces(fake(['GET /api/faces' => [200, [
    'props' => ['CS_Prop1' => ['shape' => 'O', 'lit' => true], 'CS_Prop2' => null, 'CS_Prop3' => ['lit' => 'yes']],
    'px' => ['CS_Prop1' => 'AAECAwQF', 'CS_Prop2' => null, 'CS_Prop3' => '<script>', 'CS_Prop4' => 7],
]]]), ADDR, FAKE_TOKEN);
same('faces pixels pass through as base64', 'AAECAwQF', $faces['px']->CS_Prop1);
check('faces: missing, unsafe and wrong-type pixels become null',
    $faces['px']->CS_Prop2 === null && $faces['px']->CS_Prop3 === null && $faces['px']->CS_Prop4 === null);
check('faces: lit only when the sidecar says true',
    $faces['lit']->CS_Prop1 === true && $faces['lit']->CS_Prop2 === false && $faces['lit']->CS_Prop3 === false);
check('faces drops the plan and director', array_keys($faces) === ['px', 'lit']);
check('faces with no px is null', carolsync_faces(fake(['GET /api/faces' => [200, ['props' => []]]]), ADDR, FAKE_TOKEN) === null);
check('faces from an old sidecar is null', carolsync_faces(fake(['GET /api/faces' => [404, []]]), ADDR, FAKE_TOKEN) === null);
same('faces with no props encodes as objects', '{"px":{},"lit":{}}',
    json_encode(carolsync_faces(fake(['GET /api/faces' => [200, ['px' => []]]]), ADDR, FAKE_TOKEN)));

// ---- finding CarolSync and connecting by approval ----

$ifaces = [
    'lo' => ['unicast' => [['address' => '127.0.0.1']]],
    'eth0' => ['unicast' => [['address' => '172.16.5.40'], ['address' => 'fe80::1'], ['address' => '172.16.5.40']]],
    'docs' => ['unicast' => [['address' => '192.0.2.40']]],                // a documentation range is not a LAN
    'wlan0' => ['unicast' => [['address' => '169.254.3.4'], ['address' => '8.8.8.8']]],
    'eth1' => ['unicast' => [['address' => '10.9.8.7']]],
    'bad' => ['unicast' => 'x'],
];
same('local addresses: private IPv4 only, once each', ['172.16.5.40', '10.9.8.7'], carolsync_local_ipv4($ifaces));
$targets = carolsync_scan_targets(['192.0.2.40', '10.9.8.7']);
check('scan targets: both /24 networks, .1 to .254', count($targets) === 508 && $targets[0] === '192.0.2.1'
    && in_array('192.0.2.40', $targets, true) && end($targets) === '10.9.8.254');
same('scan targets are capped', 300, count(carolsync_scan_targets(['192.0.2.40', '10.9.8.7'], 300)));

same('hello from CarolSync', ['name' => 'show-pc', 'version' => '0.4.0', 'setup' => false],
    carolsync_parse_hello(200, json_encode(['ok' => true, 'app' => 'carolsync', 'name' => 'show-pc', 'version' => '0.4.0'])));
same('hello while unhealthy still counts', true,
    carolsync_parse_hello(503, json_encode(['app' => 'carolsync', 'name' => 'x', 'version' => '1']))['setup'] === false);
same('hello in setup mode', true, carolsync_parse_hello(503, json_encode(['app' => 'carolsync', 'setup' => true]))['setup']);
check('hello from anything else is null', carolsync_parse_hello(200, json_encode(['ok' => true])) === null
    && carolsync_parse_hello(200, 'not json') === null && carolsync_parse_hello(404, json_encode(['app' => 'carolsync'])) === null);
same('hello names are cleaned', 'scriptxscript', carolsync_parse_hello(200, json_encode(['app' => 'carolsync',
    'name' => '<script>x</script>']))['name']);
same('found: only CarolSync, sorted naturally', ['http://192.0.2.9:8020', 'http://192.0.2.10:8020'],
    array_column(carolsync_found([
        'http://192.0.2.10:8020' => [200, json_encode(['app' => 'carolsync'])],
        'http://192.0.2.11:8020' => [200, json_encode(['ok' => true])],
        'http://192.0.2.9:8020' => [503, json_encode(['app' => 'carolsync', 'setup' => true])],
    ]), 'address'));

$calls = [];
[$pending, $err] = carolsync_pair_start(fake(['POST /api/pair/request' => [200, ['id' => 'abc', 'poll' => 'secret',
    'code' => '0421', 'expires_s' => 300]]], $calls), ADDR, 'FPP-Show', 1000);
same('pair start: the pending request', ['address' => ADDR, 'id' => 'abc', 'poll' => 'secret', 'code' => '0421',
    'at' => 1000], $pending);
check('pair start: names this FPP and sends no token', $err === null && $calls[0]['token'] === null
    && json_decode($calls[0]['body'], true) === ['name' => 'FPP fpp-show']);
same('pair start: CarolSync refuses', 'Too many connection requests; wait a minute.',
    carolsync_pair_start(fake(['POST /api/pair/request' => [429, ['error' => 'Too many connection requests; wait a minute.']]]),
        ADDR, 'fpp', 1)[1]);
check('pair start: an old CarolSync says so', strpos(carolsync_pair_start(fake([]), ADDR, 'fpp', 1)[1], 'too old') !== false);
check('pair start: unreachable', strpos(carolsync_pair_start(fake(['POST /api/pair/request' => ['error' => 'timeout']]),
    ADDR, 'fpp', 1)[1], 'did not answer') !== false);
check('pair start: a bad code is refused', carolsync_pair_start(fake(['POST /api/pair/request' => [200, ['id' => 'a',
    'poll' => 'b', 'code' => '<b>']]]), ADDR, 'fpp', 1)[0] === null);

$p = ['address' => ADDR, 'id' => 'abc', 'poll' => 'secret', 'code' => '0421', 'at' => 1000];
same('poll: waiting', 'waiting', carolsync_pair_poll(fake(['POST /api/pair/poll' => [200, ['status' => 'waiting']]]), $p)['status']);
same('poll: allowed hands over the key', ['status' => 'allowed', 'token' => FAKE_TOKEN],
    carolsync_pair_poll(fake(['POST /api/pair/poll' => [200, ['status' => 'allowed', 'token' => FAKE_TOKEN]]]), $p));
same('poll: a short key is refused', 'error',
    carolsync_pair_poll(fake(['POST /api/pair/poll' => [200, ['status' => 'allowed', 'token' => 'short']]]), $p)['status']);
same('poll: denied', 'denied', carolsync_pair_poll(fake(['POST /api/pair/poll' => [200, ['status' => 'denied']]]), $p)['status']);
same('poll: nonsense', 'error', carolsync_pair_poll(fake(['POST /api/pair/poll' => [200, ['status' => 'maybe']]]), $p)['status']);
same('poll: unreachable', 'error', carolsync_pair_poll(fake(['POST /api/pair/poll' => ['error' => 'x']]), $p)['status']);

$dir = sys_get_temp_dir() . '/cs-pair-' . bin2hex(random_bytes(4));
check('pending request saved privately', carolsync_write_private($dir, carolsync_pair_path($dir), $p)
    && (fileperms(carolsync_pair_path($dir)) & 0777) === 0600);
same('pending request loads', $p, carolsync_load_pair($dir, 1000 + CAROLSYNC_PAIR_TTL_S));
check('pending request expires', carolsync_load_pair($dir, 1001 + CAROLSYNC_PAIR_TTL_S) === null);
carolsync_clear_pair($dir);
check('pending request cleared', carolsync_load_pair($dir, 1000) === null);
file_put_contents(carolsync_pair_path($dir), '{"address": 1}');
check('a corrupt pending file is ignored', carolsync_load_pair($dir, 1000) === null);
carolsync_clear_pair($dir);
@rmdir($dir);

// ---- pluginInfo.json: FPP treats an open maxFPPVersion as open only within minFPPVersion's major,
// so each supported major needs its own entry, or the Plugin Manager says "Not updated for FPP N".
$info = json_decode(file_get_contents(__DIR__ . '/../pluginInfo.json'), true);
$open = [];
foreach ($info['versions'] as $v) {
    if (in_array($v['maxFPPVersion'] ?? '', ['0', '0.0', ''], true)) {
        $open[] = (int) explode('.', $v['minFPPVersion'])[0];
    }
}
check('FPP 10 has an open-ended plugin entry', in_array(10, $open, true));
$png = @getimagesize(__DIR__ . '/../icon.png');
check('icon.png is a 128 or 256 pixel square PNG', $png !== false && $png[2] === IMAGETYPE_PNG
    && $png[0] === $png[1] && in_array($png[0], [128, 256], true));

// ---- the fix for a rejected or missing key points to Connect, not to pasting a token (#5) ----
$fixOf = fn(array $routes, $addr = ADDR) => carolsync_health(carolsync_fetch(fake($routes), $addr, FAKE_TOKEN))[0]['fix'];
$rejected = $fixOf(['GET /status' => [401, ['error' => 'authentication required']]]);
check('token rejected: the fix says Connect', strpos($rejected, 'Connect to CarolSync') !== false
    && stripos($rejected, 'CAROLSYNC_TOKEN') === false);
check('not set up: the fix says Connect', strpos($fixOf(routes(), null), 'Connect to CarolSync') !== false);
$setup = file_get_contents(__DIR__ . '/../setup.php');
check('troubleshooting: Token rejected points to Connect, not to pasting CAROLSYNC_TOKEN',
    preg_match('#<td>Token rejected</td><td>[^\n]*Connect to CarolSync#', $setup) === 1
    && strpos($setup, 'Paste the new value') === false);

// ---- After Hours: warn when it will not play CarolSync's stream (#9) ----
$stream = ['stream' => ['host' => null, 'port' => 8010, 'mount' => '/carolsync.mp3']];
$want = 'http://sidecar.test:8010/carolsync.mp3';
$noDns = fn($h) => $h;                                  // gethostbyname's answer for a name it cannot resolve
$ah = fn(array $streams, string $playing = '', array $cfg = []) =>
    ['installed' => true, 'config' => $cfg + ['activeSource' => 'internet', 'streams' => $streams], 'playing' => $playing];
$ahHealth = function (?array $ahState, array $snapOver = [], ?callable $resolve = null) use ($stream, $noDns) {
    $r = carolsync_fetch(fake(routes(array_replace_recursive($stream, $snapOver))), ADDR, FAKE_TOKEN);
    $r['after_hours'] = $ahState;
    $r['resolve'] = $resolve ?? $noDns;
    return array_values(array_filter(carolsync_health($r), fn($h) => strpos($h['message'] . $h['fix'], 'After Hours') !== false));
};
$mine = ['url' => $want, 'active' => 'true', 'priority' => 1, 'volume' => 100, 'uid' => 1];
$station = ['url' => 'http://radio.example/live.mp3', 'active' => 'true', 'priority' => 2, 'volume' => 100, 'uid' => 2];

same('after hours: set up right, nothing to say', [], $ahHealth($ah(['CarolSync' => $mine, 'Station' => $station], $want)));
same('after hours: not read (older FPP page), nothing to say', [], $ahHealth(null));
$h = $ahHealth(['installed' => false, 'config' => null, 'playing' => '']);
check('after hours: not installed', count($h) === 1 && strpos($h[0]['message'], 'not installed') !== false
    && strpos($h[0]['fix'], $want) !== false);
$closed = ['gate' => ['open' => false]];
$h = $ahHealth($ah([]), $closed);
check('after hours: no stream for CarolSync', count($h) === 1 && strpos($h[0]['fix'], "add $want") !== false);
$h = $ahHealth($ah(['CarolSync' => ['active' => 'false'] + $mine]), $closed);
check('after hours: CarolSync stream turned off', count($h) === 1 && strpos($h[0]['message'], 'turned off') !== false);
$h = $ahHealth($ah(['CarolSync' => ['active' => 1] + $mine]));
same('after hours: active as integer 1 counts as on', 0, count(array_filter($h, fn($x) => strpos($x['message'], 'no stream') !== false || strpos($x['message'], 'turned off') !== false)));
$h = $ahHealth($ah(['CarolSync' => ['priority' => 3] + $mine, 'Station' => $station], 'http://radio.example/live.mp3'));
check('after hours: the station outranks CarolSync', strpos($h[0]['message'], 'plays "Station" before') !== false);
check('after hours: playing the station while the gate is open', ($h[1]['level'] ?? '') === 'error'
    && strpos($h[1]['message'], 'playing "Station"') !== false);
$h = $ahHealth($ah(['CarolSync' => $mine, 'Station' => ['priority' => 1] + $station]));
check('after hours: tie is random', strpos($h[0]['message'] ?? '', 'at random') !== false);
$h = $ahHealth($ah(['CarolSync' => $mine, 'Station' => ['active' => 'false', 'priority' => 0] + $station]));
check('after hours: a turned-off stream does not outrank', !array_filter($h, fn($x) => strpos($x['message'], 'before') !== false));
$h = $ahHealth($ah(['CarolSync' => $mine]));
check('after hours: playlist plays, After Hours does not', count($h) === 1
    && strpos($h[0]['fix'], 'FPP After Hours Plugin - Start') !== false);
same('after hours: gate closed, not playing is fine', [], $ahHealth($ah(['CarolSync' => $mine]), ['gate' => ['open' => false]]));
$h = $ahHealth($ah(['CarolSync' => $mine, 'Station' => $station], 'http://radio.example/live.mp3'));
check('after hours: fell back to the next stream', count($h) === 1 && strpos($h[0]['fix'], 'did not answer') !== false);
$h = $ahHealth($ah(['CarolSync' => $mine], '', ['activeSource' => 'local']));
check('after hours: local music files', count($h) === 1 && strpos($h[0]['message'], 'music files') !== false);
same('after hours: an older sidecar without stream info gets no stream checks', [],
    $ahHealth($ah([]), ['stream' => null]));
check('after hours: not installed still warns for an older sidecar', count($ahHealth(['installed' => false,
    'config' => null, 'playing' => ''], ['stream' => null])) === 1);

// the badge: Degraded only while the audience hears another stream (#11)
$ahState = function (?array $ahS, array $snapOver = []) use ($stream, $noDns) {
    $r = carolsync_fetch(fake(routes(array_replace_recursive($stream, $snapOver))), ADDR, FAKE_TOKEN);
    $r['after_hours'] = $ahS;
    $r['resolve'] = $noDns;
    return carolsync_state($r);
};
$st = $ahState($ah(['CarolSync' => $mine, 'Station' => $station], 'http://radio.example/live.mp3'));
check('badge: playing the station is Degraded', $st['key'] === 'degraded'
    && strpos($st['headline'], 'another stream') !== false && strpos($st['body'], '"Station"') !== false);
same('badge: an unnamed address', 'degraded', $ahState($ah([], 'http://elsewhere.example/x.mp3'))['key']);
check('badge: unnamed address says another stream', strpos($ahState($ah([], 'http://elsewhere.example/x.mp3'))['body'], 'playing another stream') !== false);
same('badge: playing CarolSync is Live', 'live', $ahState($ah(['CarolSync' => $mine], $want))['key']);
same('badge: order warnings alone stay Live', 'live',
    $ahState($ah(['CarolSync' => ['priority' => 3] + $mine, 'Station' => $station], $want))['key']);
same('badge: After Hours stopped stays Live (Health says so)', 'live', $ahState($ah(['CarolSync' => $mine]))['key']);
same('badge: not installed stays Live', 'live', $ahState(['installed' => false, 'config' => null, 'playing' => ''])['key']);
same('badge: gate closed is Idle, whatever After Hours plays', 'idle',
    $ahState($ah([], 'http://radio.example/live.mp3'), ['gate' => ['open' => false]])['key']);
same('badge: older sidecar without stream info stays Live', 'live',
    $ahState($ah([], 'http://radio.example/live.mp3'), ['stream' => null])['key']);
same('badge: After Hours not read stays Live', 'live', $ahState(null)['key']);

// matching: port and path must agree; the host by name, by address, or unknown
$t = carolsync_stream_target(snap($stream), ADDR);
same('stream target from the connected address', ['sidecar.test', 8010, '/carolsync.mp3'], $t);
same('stream target from a remote Icecast host', ['ice.example', 8000, '/x.mp3'],
    carolsync_stream_target(snap(['stream' => ['host' => 'ice.example', 'port' => 8000, 'mount' => '/x.mp3']]), ADDR));
same('stream target missing', null, carolsync_stream_target(snap(), ADDR));
$dns = fn($h) => ['sidecar.test' => '192.0.2.10', '192.0.2.10' => '192.0.2.10', 'other.test' => '192.0.2.20'][$h] ?? $h;
check('match: same name, any case', carolsync_is_stream('http://SIDECAR.test:8010/carolsync.mp3', $t, $dns));
check('match: the address for the name', carolsync_is_stream('http://192.0.2.10:8010/carolsync.mp3', $t, $dns));
check('no match: another host', !carolsync_is_stream('http://other.test:8010/carolsync.mp3', $t, $dns));
check('match: a name that does not resolve is not flagged', carolsync_is_stream('http://nowhere.test:8010/carolsync.mp3', $t, $dns));
check('no match: another port', !carolsync_is_stream('http://sidecar.test:8000/carolsync.mp3', $t, $dns));
check('no match: another path', !carolsync_is_stream('http://sidecar.test:8010/interstitial.mp3', $t, $dns));
check('no match: default port 80', !carolsync_is_stream('http://sidecar.test/carolsync.mp3', $t, $dns));
check('no match: garbage', !carolsync_is_stream('not a url', $t, $dns));

// reading After Hours' files
$media = sys_get_temp_dir() . '/cs-ah-' . bin2hex(random_bytes(4));
$plugins = "$media/plugins";
mkdir("$media/plugindata", 0700, true);
same('read: nothing installed', ['installed' => false, 'config' => null, 'playing' => ''], carolsync_after_hours_read($media, $plugins));
mkdir("$plugins/fpp-after-hours", 0700, true);
file_put_contents("$media/plugindata/fpp-after-hours-config.json", json_encode(['streams' => ['CarolSync' => $mine]]));
file_put_contents("$media/plugindata/fpp-after-hours-musicHost", "$want\n");
same('read: installed, config and what plays', ['installed' => true, 'config' => ['streams' => ['CarolSync' => $mine]],
    'playing' => $want], carolsync_after_hours_read($media, $plugins));
file_put_contents("$media/plugindata/fpp-after-hours-config.json", '{not json');
same('read: a broken config is null', null, carolsync_after_hours_read($media, $plugins)['config']);
array_map('unlink', glob("$media/plugindata/*"));
rmdir("$media/plugindata");
rmdir("$plugins/fpp-after-hours");
rmdir($plugins);
rmdir($media);

// ---- page assets: addressed by content, so an update is fetched again ----
$dir = sys_get_temp_dir() . '/cs-assets-' . getmypid();
mkdir($dir . '/assets', 0700, true);
file_put_contents($dir . '/assets/carolsync.css', 'a{}');
file_put_contents($dir . '/assets/carolsync.js', 'one();');
$tags = carolsync_asset_tags($dir);
check('assets: a stylesheet and a script', substr_count($tags, '<link rel="stylesheet"') === 1 && substr_count($tags, '<script src=') === 1);
check('assets: from assets/, not the folders FPP adds itself', strpos($tags, 'file=assets/carolsync.js') !== false && strpos($tags, 'file=js/') === false);
check('assets: the address is escaped', strpos($tags, '&amp;nopage=1') !== false && strpos($tags, '&nopage') === false);
same('assets: the script is addressed by its content', 1, substr_count($tags, '&amp;v=' . substr(hash('sha256', 'one();'), 0, 12)));
file_put_contents($dir . '/assets/carolsync.js', 'two();');
$again = carolsync_asset_tags($dir);
check('assets: a changed script gets a new address', $again !== $tags && strpos($again, substr(hash('sha256', 'two();'), 0, 12)) !== false);
check('assets: an unchanged stylesheet keeps its address', strpos($again, substr(hash('sha256', 'a{}'), 0, 12)) !== false);
unlink($dir . '/assets/carolsync.css');
unlink($dir . '/assets/carolsync.js');
rmdir($dir . '/assets');
rmdir($dir);

// ---- Plugin Manager review (#17, fpp-data#333) ----
// Every global name is the plugin's own, so it can't clash with another plugin's in FPP's API.
$src = file_get_contents(__DIR__ . '/../api.php') . file_get_contents(__DIR__ . '/../lib/carolsync.php');
preg_match_all('/^function\s+(\w+)/m', $src, $fns);
preg_match_all('/^const\s+(\w+)|define\(\s*[\'"](\w+)/m', $src, $consts);
$badFns = array_values(array_filter($fns[1], fn($f) => strpos($f, 'carolsync_') !== 0 && $f !== 'getEndpointsfppplugincarolsync'));
same('names: every global function starts with carolsync_', [], $badFns);
$badConsts = array_values(array_filter(array_filter(array_merge($consts[1], $consts[2])), fn($c) => strpos($c, 'CAROLSYNC_') !== 0));
same('names: every constant starts with CAROLSYNC_', [], $badConsts);
check('names: the endpoint callbacks exist', (function () {
    require_once __DIR__ . '/../api.php';
    foreach (getEndpointsfppplugincarolsync() as $ep) {
        if (!function_exists($ep['callback'])) {
            return false;
        }
    }
    return true;
})());

$info = json_decode(file_get_contents(__DIR__ . '/../pluginInfo.json'), true);
same('pluginInfo: After Hours Music is a dependency', ['fpp-after-hours'], $info['dependencies']['plugins'] ?? null);
check('pluginInfo: the description says After Hours plays the sound', stripos($info['description'], 'After Hours Music plays the sound') !== false);
$pv = $info['privacy'];
check('privacy: the summary no longer says only', stripos($pv['summary'], 'only') === false && strlen($pv['summary']) <= 200);
check('privacy: Find is declared', (bool) array_filter($pv['sends'], fn($s) => stripos($s['why'], 'Find') !== false));
check("privacy: Connect sends this FPP's name", (bool) array_filter($pv['sends'], fn($s) => stripos($s['what'], "FPP's name") !== false));
check('privacy: anyone who can open FPP can change and save the sync', stripos($pv['other'], 'Anyone who can open') !== false
    && stripos($pv['other'], 'save') !== false);
foreach ($pv['sends'] as $s) {
    check('privacy: sends text within the caps', strlen($s['what']) <= 100 && strlen($s['why']) <= 100);
}

same('cpu cores: counted from /proc/cpuinfo', 4, carolsync_cpu_cores(str_repeat("processor\t: 0\nBogoMIPS\t: 108\n\n", 4)));
same('cpu cores: 0 when it cannot tell', 0, carolsync_cpu_cores(''));

$st = carolsync_state(['configured' => false]);
same('not set up: links to the setup instructions', CAROLSYNC_SETUP_URL, $st['link']['href'] ?? null);
$h = carolsync_health(['configured' => false]);
same('not set up: the health row links there too', CAROLSYNC_SETUP_URL, $h[0]['link']['href'] ?? null);
check('setup page: says where CarolSync runs and links to its setup, before Find',
    ($a = strpos($setup = file_get_contents(__DIR__ . '/../setup.php'), 'CAROLSYNC_SETUP_URL')) !== false
    && $a < strpos($setup, 'id="cs-find"'));
check('setup URL: the server README section', CAROLSYNC_SETUP_URL === 'https://github.com/dadcoachengineer/carolsync#set-it-up');

$css = file_get_contents(__DIR__ . '/../assets/carolsync.css');
check('css: no fixed colours outside a var() fallback',
    preg_match('/:\s*(#[0-9a-fA-F]{3,8}|white|black)\b[^)]*;/', preg_replace('/var\([^;]*\)/', '', $css)) === 0);
check('css: the sync buttons shrink to fit a phone', preg_match('/\.cs-sync \.btn \{[^}]*min-width: 0/', $css) === 1);

echo "$count checks, $failures failed\n";
exit($failures ? 1 : 0);
