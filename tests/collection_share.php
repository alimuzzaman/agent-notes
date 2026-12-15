<?php

// append_note and collection share links, end to end against both listeners. Security control: a collection
// link must open only its Owner's notes in that one collection, read-only, and stop at revocation or expiry.
// Run against a disposable local database: NOTES_LIBRARY_TEST_MYSQL_PORT=33679 php tests/collection_share.php

declare(strict_types=1);

$dbPort = getenv('NOTES_LIBRARY_TEST_MYSQL_PORT');
if (!$dbPort || !ctype_digit($dbPort) || (int) $dbPort === 3306) {
    echo "collection_share: skipped (set NOTES_LIBRARY_TEST_MYSQL_PORT to a disposable local MySQL port)\n";
    exit;
}

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function fixture_port(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    return (int) substr(strrchr($address, ':'), 1);
}

function fixture_http(int $port, string $path, array $headers = [], array|string|null $request = null): array
{
    $curl = curl_init("http://127.0.0.1:{$port}{$path}");
    $responseHeaders = [];
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$responseHeaders): int {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $responseHeaders[strtolower($name)] = trim($value);
            }
            return strlen($line);
        },
    ]);
    if ($request !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, is_array($request) ? json_encode($request, JSON_THROW_ON_ERROR) : $request);
    }
    $body = curl_exec($curl);
    check($body !== false, "Request failed for {$path}.");
    return [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $responseHeaders, $body];
}

function fixture_mcp(int $port, string $token, string $tool, array $args = [], bool $error = false): array
{
    [$status, , $body] = fixture_http($port, '/mcp', ["Authorization: Bearer {$token}", 'Content-Type: application/json'],
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]);
    check($status === 200, "{$tool} returned HTTP {$status}: " . substr($body, 0, 250));
    $out = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result'] ?? [];
    check(($out['isError'] ?? false) === $error && isset($out['content'][0]['text']), "{$tool}: " . substr($body, 0, 250));
    return json_decode($out['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
}

/** Send MCP calls to independent fixture servers and return their results in request order. */
function fixture_parallel(array $ports, string $token, array $calls): array
{
    $multi = curl_multi_init();
    $handles = [];
    foreach ($calls as $index => [$tool, $args]) {
        $port = $ports[$index % count($ports)];
        $curl = curl_init("http://127.0.0.1:{$port}/mcp");
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ["Authorization: Bearer {$token}", 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]])]);
        curl_multi_add_handle($multi, $curl);
        $handles[] = $curl;
    }
    do {
        check(curl_multi_exec($multi, $running) === CURLM_OK, 'Could not run parallel requests.');
        if ($running > 0) {
            curl_multi_select($multi);
        }
    } while ($running > 0);
    return array_map(function ($curl) {
        $out = json_decode(curl_multi_getcontent($curl), true)['result'] ?? [];
        check(isset($out['content'][0]['text']), 'Parallel call failed: ' . substr((string) curl_multi_getcontent($curl), 0, 250));
        return [$out['isError'] ?? false, json_decode($out['content'][0]['text'], true)];
    }, $handles);
}

$repo = dirname(__DIR__);
$database = 'an_fixture_' . bin2hex(random_bytes(6));
$root = sys_get_temp_dir() . '/' . $database;
$pdo = new PDO("mysql:host=127.0.0.1;port={$dbPort};charset=utf8mb4", 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("SET time_zone = '+00:00'");
$pdo->exec("CREATE DATABASE {$database}");
mkdir($root, 0700);
$servers = [];
try {
    foreach (['public', 'src', 'views'] as $dir) {
        exec('cp -R ' . escapeshellarg("{$repo}/{$dir}") . ' ' . escapeshellarg("{$root}/{$dir}"), $_, $status);
        check($status === 0, "Could not copy {$dir}.");
    }
    symlink("{$repo}/vendor", "{$root}/vendor");
    file_put_contents("{$root}/serve.php", '<?php $_SERVER["AGENT_NOTES_SCOPE"] = getenv("FIXTURE_SCOPE");'
        . ' require __DIR__ . "/public/index.php";');
    $pdo->exec("USE {$database}");
    $pdo->exec(file_get_contents("{$repo}/schema.sql"));
    $pdo->exec("INSERT INTO users (email, email_verified_at) VALUES ('other@example.test', NOW())");
    $token = 'fixture-owner-' . bin2hex(random_bytes(12));
    $other = 'fixture-other-' . bin2hex(random_bytes(12));
    foreach ([[$token, 1, 'publisher'], [$other, 2, 'other user']] as [$value, $owner, $label]) {
        $pdo->prepare('INSERT INTO api_tokens (user_id, name, token_hash, prefix) VALUES (?, ?, ?, ?)')
            ->execute([$owner, $label, hash('sha256', $value), 'fixture']);
    }
    $session = bin2hex(random_bytes(16));
    $pdo->prepare('INSERT INTO sessions (user_id, token_hash, expires_at) VALUES (1, ?, NOW() + INTERVAL 1 HOUR)')
        ->execute([hash('sha256', $session)]);

    $tailnet = fixture_port();
    $peer = fixture_port();
    $public = fixture_port();
    foreach ([$tailnet => 'tailnet', $peer => 'tailnet', $public => 'public'] as $port => $scope) {
        $env = [
            'DB_HOST' => '127.0.0.1', 'DB_PORT' => $dbPort, 'DB_DATABASE' => $database, 'DB_USERNAME' => 'root',
            'FEATURE_NOTES_LIBRARY' => 'true', 'FEATURE_VISIBILITY' => 'true', 'FEATURE_HTML_NOTES' => 'true',
            'FEATURE_ASSETS' => 'true', 'FEATURE_SHARE_LINKS' => 'true', 'RATE_LIMIT_PER_MIN' => '1000',
            'SHARE_LINK_RATE_PER_MIN' => '1000',
            'APP_URL' => "http://127.0.0.1:{$tailnet}", 'PUBLIC_URL' => "https://127.0.0.1:{$public}",
            'ASSET_STORAGE_PATH' => "{$root}/assets", 'FIXTURE_SCOPE' => $scope,
        ];
        $log = "{$root}/{$scope}-{$port}.log";
        $cmd = [PHP_BINARY, '-d', 'variables_order=EGPCS', '-d', 'display_errors=0', '-S', "127.0.0.1:{$port}", "{$root}/serve.php"];
        $servers[] = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $root, $env);
        for ($try = 0; $try < 50 && !($socket = @fsockopen('127.0.0.1', $port)); $try++) {
            usleep(100000);
        }
        check(is_resource($socket), "Could not start the {$scope} fixture.");
        fclose($socket);
    }
    $call = fn(string $tool, array $args = [], bool $error = false) => fixture_mcp($tailnet, $token, $tool, $args, $error);

    // ---- append_note -----------------------------------------------------------------------------
    [, , $body] = fixture_http($tailnet, '/mcp', ["Authorization: Bearer {$token}"], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    $tools = array_column(json_decode($body, true)['result']['tools'], null, 'name');
    check(($tools['append_note']['inputSchema']['required'] ?? null) === ['slug', 'content'], 'append_note is listed with slug and content.');
    check(isset($tools['create_share_link']['inputSchema']['properties']['collection']), 'create_share_link takes collection.');

    $chunks = [str_repeat('a', 65536), str_repeat('é', 32768), str_repeat("line\n", 13107), "## tail\n"];
    $big = $call('create_note', ['title' => 'Bundle part', 'content' => $chunks[0], 'collection' => 'research', 'filename' => '00-big']);
    $r = $call('append_note', ['slug' => $big['slug'], 'content' => $chunks[1], 'expected_length' => $big['size_bytes']]);
    check($r['appended'] === true && $r['size_bytes'] === 131072, 'append with expected_length applies.');
    $retry = $call('append_note', ['slug' => $big['slug'], 'content' => $chunks[1], 'expected_length' => $big['size_bytes']]);
    check($retry['appended'] === false && $retry['size_bytes'] === 131072, 'A retried chunk is not appended twice.');
    $err = $call('append_note', ['slug' => $big['slug'], 'content' => 'x', 'expected_length' => 5], true);
    check(str_contains($err['error'], 'not expected_length'), 'A stale expected_length appends nothing.');
    $call('append_note', ['slug' => $big['slug'], 'content' => $chunks[2]]);
    $call('append_note', ['slug' => $big['slug'], 'content' => $chunks[3]]);
    $call('append_note', ['slug' => $big['slug'], 'content' => str_repeat('b', 65537)], true);
    $call('append_note', ['slug' => $big['slug'], 'content' => ''], true);
    $call('append_note', ['slug' => $big['slug'], 'content' => 'x', 'expected_length' => '5'], true);
    fixture_mcp($tailnet, $other, 'append_note', ['slug' => $big['slug'], 'content' => 'intruder'], true);
    $got = $call('get_note', ['slug' => $big['slug']]);
    check($got['content'] === implode('', $chunks) && $got['size_bytes'] === strlen(implode('', $chunks)), 'Chunks join in order, byte for byte.');
    $near = $call('create_note', ['title' => 'Near the limit', 'content' => str_repeat('z', 1048576 - 10)]);
    $err = $call('append_note', ['slug' => $near['slug'], 'content' => str_repeat('y', 11)], true);
    check(str_contains($err['error'], 'maximum is 1048576'), 'The total stays within NOTE_MAX_BYTES.');
    check($call('append_note', ['slug' => $near['slug'], 'content' => str_repeat('y', 10)])['size_bytes'] === 1048576, 'An append up to the limit fits.');
    $call('delete_note', ['slug' => $near['slug']]);

    // Concurrent appends: one winner per expected_length, and every reported size belongs to its body.
    $race = $call('create_note', ['title' => 'Race', 'content' => 'x']);
    $results = fixture_parallel([$tailnet, $peer], $token, array_map(fn($i) => ['append_note',
        ['slug' => $race['slug'], 'content' => str_pad("c{$i}", 1000, '.'), 'expected_length' => 1]], range(1, 8)));
    check(count(array_filter($results, fn($r) => !$r[0] && $r[1]['appended'])) === 1, 'Exactly one racing chunk lands at one expected_length.');
    $results = fixture_parallel([$tailnet, $peer], $token, array_map(fn($i) => ['append_note',
        ['slug' => $race['slug'], 'content' => str_pad("k{$i}", 500, '.')]], range(1, 8)));
    $sizes = array_map(fn($r) => $r[1]['size_bytes'] ?? null, $results);
    sort($sizes);
    check($sizes === range(1501, 5001, 500), 'Each concurrent append reports the size its own chunk made: ' . json_encode($sizes));
    $got = $call('get_note', ['slug' => $race['slug']]);
    check($got['size_bytes'] === 5001 && strlen($got['content']) === 5001, 'size_bytes matches the body after concurrent appends.');

    // A shell upload sends file bytes directly to the tailnet listener.
    check(isset($tools['create_upload_url']), 'File upload is listed.');
    $mint = fn(array $args = []) => $call('create_upload_url', $args + (
        ($args['mode'] ?? 'create') === 'create' ? ['mode' => 'create', 'title' => 'File upload'] : []
    ));
    $upload = function (array $grant, string $content, array $headers = [], ?string $path = null, ?int $port = null) use ($tailnet): array {
        $url = parse_url($grant['upload_url']);
        return fixture_http($port ?? $tailnet, $path ?? $url['path'],
            ['Authorization: Basic ' . base64_encode($url['user'] . ':' . $url['pass']), ...$headers], $content);
    };
    $gzip = ['Content-Encoding: gzip'];
    $grant = $mint(['title' => 'Large page', 'format' => 'html', 'collection' => 'upload-fixtures']);
    $html = '<!doctype html><title>Fixture</title><pre>' . str_repeat("日本語\n", 30715) . '</pre>';
    $file = "{$root}/upload.html";
    file_put_contents($file, $html);
    $process = proc_open(['curl', '--silent', '--show-error', '--fail-with-body', '--data-binary', '@' . $file, '--config', '-'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    check(is_resource($process), 'curl starts.');
    fwrite($pipes[0], 'url = "' . $grant['upload_url'] . '"' . "\n");
    fclose($pipes[0]);
    $receipt = json_decode(stream_get_contents($pipes[1]), true);
    fclose($pipes[1]);
    check(proc_close($process) === 0 && $receipt['sha256'] === hash_file('sha256', $file)
        && $receipt['size_bytes'] === filesize($file), 'curl stores a 300 KB file with the same SHA-256.');
    check($receipt['visibility'] === 'tailnet' && $receipt['collection'] === 'upload-fixtures'
        && $receipt['format'] === 'html', 'Create applies metadata and defaults to Tailnet.');
    check($call('get_note', ['slug' => $receipt['slug']])['content'] === $html, 'HTML bytes round-trip.');
    check($upload($grant, 'replay')[0] === 404, 'A used URL cannot be replayed.');

    $replace = $mint(['mode' => 'replace', 'slug' => $receipt['slug']]);
    check($upload($replace, 'other note', path: '/note-upload/' . $big['slug'])[0] === 404, 'A URL cannot replace a different note.');
    check($upload($replace, 'other listener', port: $public)[0] === 404, 'Uploads are closed on the public listener.');
    check($upload($replace, gzencode(str_repeat('x', 1048577)), $gzip)[0] === 413, 'Decoded size is capped.');
    check($upload($replace, "not a gzip", $gzip)[0] === 400, 'Invalid gzip fails.');
    check($upload($replace, substr(gzencode('truncated'), 0, -3), $gzip)[0] === 400, 'Truncated gzip fails.');
    check($upload($replace, gzencode('body') . 'garbage', $gzip)[0] === 400, 'Trailing bytes fail.');
    $body = str_repeat("replacement\r\n", 23000);
    [$status, $headers, $json] = $upload($replace, gzencode($body), $gzip);
    $stored = json_decode($json, true);
    check($status === 200 && $headers['cache-control'] === 'no-store' && $stored['slug'] === $receipt['slug']
        && $stored['size_bytes'] === strlen($body) && $stored['sha256'] === hash('sha256', $body)
        && $stored['collection'] === 'upload-fixtures' && $stored['title'] === 'Large page', 'Gzip replaces the exact note byte for byte.');
    fixture_mcp($tailnet, $other, 'create_upload_url', ['mode' => 'replace', 'slug' => $receipt['slug']], true);
    $expired = $mint();
    $pdo->prepare('UPDATE note_uploads SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE token_hash = ?')
        ->execute([hash('sha256', parse_url($expired['upload_url'], PHP_URL_PASS))]);
    check($upload($expired, 'expired')[0] === 404, 'An expired URL is rejected.');

    $revokedToken = bin2hex(random_bytes(16));
    $revokedHash = hash('sha256', $revokedToken);
    $pdo->prepare("INSERT INTO api_tokens (user_id, name, token_hash, prefix) VALUES (1, 'revocable', ?, 'fixture')")
        ->execute([$revokedHash]);
    $revocable = fixture_mcp($tailnet, $revokedToken, 'create_upload_url', ['mode' => 'create', 'title' => 'Revocable']);
    $pdo->prepare('UPDATE api_tokens SET revoked_at = UTC_TIMESTAMP() WHERE token_hash = ?')->execute([$revokedHash]);
    check($upload($revocable, 'revoked')[0] === 404, 'Revoking the API token cancels its pending uploads.');

    // ---- collection share fixtures -----------------------------------------------------------------
    $key = fn(int $owner, string $collection): string => substr(hash('sha256', "collection-share\0{$owner}\0{$collection}"), 0, 32);
    $app = "http://127.0.0.1:{$tailnet}/n/";
    $pub = "https://127.0.0.1:{$public}/n/";
    $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
    $page = $call('create_note', ['title' => 'Research page', 'content' => '<p>page</p>', 'kind' => 'page', 'collection' => 'research', 'filename' => '02-page']);
    $intro = "See [the page]({$app}{$page['slug']}) and [part](/n/{$big['slug']}).\n";
    $first = $call('create_note', ['title' => 'Research intro', 'collection' => 'research', 'filename' => '01-intro', 'content' => $intro]);
    $asset = $call('upload_asset', ['slug' => $first['slug'], 'data' => $png]);
    // An HTML contents page: a sidebar linking the sub notes in several attribute spellings, and a script string.
    $sidebar = "<nav><a href = '{$app}{$first['slug']}'>Intro</a> <a HREF={$app}{$big['slug']}>Part</a></nav>";
    $call('update_note', ['slug' => $page['slug'], 'content' => $sidebar]);
    $pageTail = "<script>const api = \"{$app}{$first['slug']}\";</script><img src='{$asset['path']}'>";
    $call('append_note', ['slug' => $page['slug'], 'content' => $pageTail, 'expected_length' => strlen($sidebar)]);
    $public1 = $call('create_note', ['title' => 'Public research', 'content' => "[intro]({$app}{$first['slug']})", 'visibility' => 'public',
        'collection' => 'research', 'filename' => '04-public']);
    $private = $call('create_note', ['title' => 'Private collection note', 'content' => 'private', 'collection' => 'private']);
    $loose = $call('create_note', ['title' => 'No collection note', 'content' => 'loose']);
    $stranger = fixture_mcp($tailnet, $other, 'create_note', ['title' => 'Stranger research', 'content' => 'stranger', 'collection' => 'research']);

    $call('create_share_link', ['collection' => 'research', 'slug' => $first['slug']], true);
    $call('create_share_link', ['collection' => 'Research'], true);
    $call('create_share_link', ['collection' => 'nothing-here'], true);
    $link = $call('create_share_link', ['collection' => 'research', 'ttl_hours' => 2]);
    check($link['collection'] === 'research' && $link['note_count'] === 4 && $link['status'] === 'active', 'Collection link created.');
    $ownerKey = $key(1, 'research');
    $index = "/n/c/{$ownerKey}";
    [$status, $headers] = fixture_http($public, parse_url($link['url'], PHP_URL_PATH));
    check($status === 303 && $headers['location'] === $index, 'The link opens on the owner-qualified index: ' . ($headers['location'] ?? ''));
    check(str_starts_with($headers['set-cookie'], "an_cshare_{$ownerKey}=") && str_contains($headers['set-cookie'], 'path=/n;')
        && str_contains(strtolower($headers['set-cookie']), 'httponly'), 'Cookie is HttpOnly, named by the key, scoped to /n: ' . $headers['set-cookie']);
    $cookieValue = explode('=', explode(';', $headers['set-cookie'])[0], 2)[1];
    $cookie = ["Cookie: an_cshare_{$ownerKey}={$cookieValue}"];

    // Index and reading
    [$status, , $body] = fixture_http($public, $index, $cookie);
    check($status === 200 && str_contains($body, 'Research intro') && str_contains($body, 'Research page') && str_contains($body, 'Bundle part')
        && str_contains($body, 'Public research'), 'Index lists the collection.');
    check(!str_contains($body, 'Stranger research') && !str_contains($body, 'Private collection note'), 'Index lists nothing outside the collection.');
    check(strpos($body, 'Bundle part') < strpos($body, 'Research intro') && strpos($body, 'Research intro') < strpos($body, 'Research page'), 'Index follows filename order.');
    check(fixture_http($public, '/n/c/research', $cookie)[0] === 404, 'The collection name alone is no index URL.');
    [$status, , $body] = fixture_http($public, '/n/' . $first['slug'], $cookie);
    check($status === 200 && str_contains($body, 'href="' . $pub . $page['slug'] . '"'), 'Absolute app links point at the public host.');
    check(str_contains($body, 'href="' . $index . '"') && str_contains($body, 'All notes in research') && str_contains($body, 'Previous · Bundle part')
        && str_contains($body, 'Next · Research page'), 'Collection navigation on a note.');
    check(fixture_http($public, '/n/' . $first['slug'] . '/raw', $cookie)[2] === $intro, 'Raw stays the source.');
    [$status, $headers, $body] = fixture_http($public, '/n/' . $page['slug'], $cookie);
    check($status === 200 && isset($headers['content-security-policy']), 'HTML page served sandboxed.');
    check(str_contains($body, "href = '{$pub}{$first['slug']}'") && str_contains($body, "HREF={$pub}{$big['slug']}"), 'Sidebar links in every spelling point at the public host: ' . $body);
    check(str_contains($body, "const api = \"{$app}{$first['slug']}\""), 'Script strings are left alone.');
    check(fixture_http($public, '/n/' . $page['slug'] . '/raw', $cookie)[2] === $sidebar . $pageTail, 'HTML appends preserve the source.');
    check(fixture_http($public, $asset['path'], $cookie)[2] === base64_decode($png), 'Assets of collection notes load.');
    check(fixture_http($public, '/n/' . $big['slug'], $cookie)[0] === 200, 'Appended note readable.');
    [$status, $headers, $body] = fixture_http($public, '/n/' . $public1['slug'], $cookie);
    check($status === 200 && str_contains($body, 'All notes in research') && str_contains($body, 'href="' . $pub . $first['slug'] . '"'), 'A public note in the collection opens in collection mode.');
    [$status, $headers, $body] = fixture_http($public, '/n/' . $public1['slug']);
    check($status === 200 && !str_contains($body, 'All notes in research') && str_contains($body, 'href="' . $app . $first['slug'] . '"')
        && ($headers['vary'] ?? '') === 'Cookie'
        && ($headers['cache-control'] ?? '') !== 'private, no-store', 'Without the cookie a public note is served as before.');
    foreach ([$index, '/n/' . $first['slug'], '/n/' . $first['slug'] . '/raw', '/n/' . $first['slug'] . '/download', '/n/' . $first['slug'] . '/pdf',
              '/n/' . $page['slug'], '/n/' . $page['slug'] . '/raw', '/n/' . $page['slug'] . '/download', $asset['path'], '/n/' . $public1['slug']] as $path) {
        [$status, $headers] = fixture_http($public, $path, $cookie);
        check($status === 200 && ($headers['cache-control'] ?? '') === 'private, no-store', "{$path} under a collection link must be private, no-store: " . ($headers['cache-control'] ?? 'none'));
    }

    // Nothing outside the collection
    foreach (['/n/' . $private['slug'], '/n/' . $loose['slug'], '/n/' . $stranger['slug'], '/n/c/' . $key(1, 'private'), '/n/' . $first['slug'] . '/preview'] as $path) {
        check(fixture_http($public, $path, $cookie)[0] === 404, "Collection link must not open {$path}.");
    }
    $renamed = ["Cookie: an_cshare_{$key(1, 'private')}={$cookieValue}"];
    check(fixture_http($public, '/n/' . $private['slug'], $renamed)[0] === 404, 'A renamed cookie opens no other collection.');
    check(fixture_http($public, '/n/c/' . $key(1, 'private'), $renamed)[0] === 404, 'A renamed cookie opens no other index.');
    check(fixture_http($public, '/n/' . $stranger['slug'], ["Cookie: an_cshare_{$key(2, 'research')}={$cookieValue}"])[0] === 404, "A renamed cookie opens no other owner's collection.");
    $strangerLink = fixture_mcp($tailnet, $other, 'create_share_link', ['collection' => 'research']);
    [, $headers] = fixture_http($public, parse_url($strangerLink['url'], PHP_URL_PATH));
    check($headers['location'] === '/n/c/' . $key(2, 'research'), "Another owner's same-named collection gets its own index URL.");
    $strangerPair = explode(';', $headers['set-cookie'])[0];
    check(str_starts_with($strangerPair, 'an_cshare_' . $key(2, 'research') . '='), "Another owner's same-named collection gets its own cookie.");
    $strangerCookie = ["Cookie: {$strangerPair}"];
    check(fixture_http($public, '/n/' . $first['slug'], $strangerCookie)[0] === 404, "Another user's same-named collection opens none of the Owner's notes.");
    $both = ["Cookie: an_cshare_{$ownerKey}={$cookieValue}; {$strangerPair}"];
    [, , $body] = fixture_http($public, $index, $both);
    check(str_contains($body, 'Research intro') && !str_contains($body, 'Stranger research'), 'Two same-named shares in one browser: the owner index.');
    [, , $body] = fixture_http($public, '/n/c/' . $key(2, 'research'), $both);
    check(str_contains($body, 'Stranger research') && !str_contains($body, 'Research intro'), 'Two same-named shares in one browser: the other index.');
    check(fixture_http($public, '/n/' . $first['slug'], $both)[0] === 200 && fixture_http($public, '/n/' . $stranger['slug'], $both)[0] === 200, 'Both same-named shares open their own notes side by side.');

    // No write path, on either host
    foreach ([['/n/' . $first['slug'] . '/edit', '{"content":"x","title":"x"}'], ['/mcp', '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'],
              ['/webmcp', '{"name":"delete_note","arguments":{}}'], ['/notes/delete', 'slug=' . $first['slug']], ['/share/revoke', 'id=' . $link['id']]] as [$path, $data]) {
        check(fixture_http($public, $path, $cookie, $data)[0] === 404, "Public host refuses POST {$path}.");
        check(in_array(fixture_http($tailnet, $path, $cookie, $data)[0], [302, 401, 404, 419], true), "The share cookie grants nothing on the full app at {$path}.");
    }
    foreach (['/dashboard', '/n/' . $first['slug'] . '/edit', '/n'] as $path) {
        check(fixture_http($public, $path, $cookie)[0] === 404, "Public host has no {$path}.");
    }
    check($call('get_note', ['slug' => $first['slug']])['title'] === 'Research intro', 'Note unchanged after write attempts.');

    // Membership is live
    $later = $call('create_note', ['title' => 'Added later', 'content' => 'later', 'collection' => 'research', 'filename' => '03-later']);
    check(fixture_http($public, '/n/' . $later['slug'], $cookie)[0] === 200, 'Notes added later are included.');
    $call('update_note', ['slug' => $later['slug'], 'collection' => 'private']);
    check(fixture_http($public, '/n/' . $later['slug'], $cookie)[0] === 404, 'A note moved out drops out at once.');

    // Listing, revocation, expiry, guess budget
    $listed = $call('list_share_links', ['kind' => 'collection']);
    check($listed['count'] === 1 && $listed['links'][0]['collection'] === 'research', 'Collection links are listed.');
    check($call('list_share_links', ['collection' => 'research'])['count'] === 1, 'Collection links filter by collection.');
    check($call('list_share_links')['count'] === 0, 'The default list keeps its note-only shape.');
    [, , $body] = fixture_http($tailnet, '/n/?shared=yes', ["Cookie: an_session={$session}"]);
    check(str_contains($body, 'Research intro') && !str_contains($body, 'No collection note'), 'Library shared filter counts collection links.');
    fixture_mcp($tailnet, $other, 'revoke_share_link', ['id' => $link['id']], true);
    check(fixture_http($public, '/n/' . $first['slug'], $cookie)[0] === 200, "Another user cannot revoke the Owner's link.");
    $call('revoke_share_link', ['id' => $link['id']]);
    $budget = fn(): int => (int) $pdo->query("SELECT COALESCE(SUM(count), 0) FROM rate_limits WHERE bucket_key LIKE 'share-ip:%'")->fetchColumn();
    $spent = $budget();
    foreach ([$index, '/n/' . $first['slug'], '/n/' . $page['slug'], $asset['path'], '/n/' . $first['slug'] . '/raw'] as $path) {
        check(fixture_http($public, $path, $cookie)[0] === 404, "Revocation closes {$path}.");
    }
    check(fixture_http($public, parse_url($link['url'], PHP_URL_PATH))[0] === 404, 'A revoked link no longer opens.');
    check($budget() === $spent, 'A revoked token costs no guesses: ' . ($budget() - $spent));
    $expiring = $call('create_share_link', ['collection' => 'research']);
    [, $headers] = fixture_http($public, parse_url($expiring['url'], PHP_URL_PATH));
    $expiringCookie = ['Cookie: ' . explode(';', $headers['set-cookie'])[0]];
    check(fixture_http($public, '/n/' . $first['slug'], $expiringCookie)[0] === 200, 'Second link works before expiry.');
    $pdo->prepare('UPDATE share_links SET expires_at = NOW() WHERE id = ?')->execute([$expiring['id']]);
    $spent = $budget();
    check(fixture_http($public, '/n/' . $first['slug'], $expiringCookie)[0] === 404, 'An expired link closes at once.');
    check(fixture_http($public, $index, $expiringCookie)[0] === 404, 'An expired link closes its index.');
    check(fixture_http($public, parse_url($expiring['url'], PHP_URL_PATH))[0] === 404, 'An expired link no longer opens.');
    check($budget() === $spent, 'An expired token costs no guesses.');
    $unknown = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    check(fixture_http($public, '/s/' . $unknown)[0] === 404 && $budget() === $spent + 1, 'An unknown token costs one guess.');
    check(fixture_http($public, '/n/' . $first['slug'], ["Cookie: an_cshare_{$ownerKey}={$unknown}"])[0] === 404 && $budget() === $spent + 2, 'An unknown cookie costs one guess.');

    // Note links are unchanged
    $legacy = $call('create_share_link', ['slug' => $loose['slug']]);
    [$status, $headers] = fixture_http($public, parse_url($legacy['url'], PHP_URL_PATH));
    check($status === 303 && $headers['location'] === '/n/' . $loose['slug'] && str_contains($headers['set-cookie'], 'path=/n/' . $loose['slug']), 'Note links keep their path cookie.');
    $legacyCookie = ['Cookie: ' . explode(';', $headers['set-cookie'])[0]];
    check(fixture_http($public, '/n/' . $loose['slug'], $legacyCookie)[0] === 200, 'Note link opens its note.');
    check(fixture_http($public, '/n/' . $first['slug'], $legacyCookie)[0] === 404, 'Note link opens nothing else.');
    check($call('list_share_links')['count'] === 1, 'Note link listed as before.');

    // Links that never expire: asked for by name, one note only, and still revocable at once.
    $expires = fn(int $id): string => $pdo->query("SELECT expires_at FROM share_links WHERE id = {$id}")->fetchColumn();
    check($legacy['never_expires'] === false && $legacy['expires_at'] === $expires($legacy['id'])
        && abs(strtotime($legacy['expires_at'] . ' UTC') - time() - 168 * 3600) < 60, 'A link made without an expiry still lasts 7 days.');
    check($call('create_share_link', ['slug' => $loose['slug'], 'never_expires' => false])['never_expires'] === false, 'never_expires false is an ordinary link.');
    foreach ([['slug' => $loose['slug'], 'never_expires' => 'true'], ['slug' => $loose['slug'], 'never_expires' => 1],
              ['slug' => $loose['slug'], 'never_expires' => true, 'ttl_hours' => 24], ['slug' => $public1['slug'], 'never_expires' => true],
              ['collection' => 'research', 'never_expires' => true], ['never_expires' => true]] as $args) {
        $call('create_share_link', $args, true);
    }
    // Refused before the mockup is looked up, so this one need not exist.
    check($call('create_share_link', ['name' => 'some-mockup', 'never_expires' => true], true)['error'] === 'never_expires works only with slug', 'Mockup links cannot be permanent.');
    fixture_mcp($tailnet, $other, 'create_share_link', ['slug' => $loose['slug'], 'never_expires' => true], true);
    check((int) $pdo->query("SELECT COUNT(*) FROM share_links WHERE expires_at > NOW() + INTERVAL 1 YEAR")->fetchColumn() === 0, 'Nothing so far made a permanent link.');
    $never = $call('create_share_link', ['slug' => $loose['slug'], 'never_expires' => true]);
    check($never['never_expires'] === true && $never['expires_at'] === null && $never['status'] === 'active', 'A permanent link is active with no expiry date.');
    [$status, $headers] = fixture_http($public, parse_url($never['url'], PHP_URL_PATH));
    check($status === 303 && preg_match('/expires=([^;]+)/i', $headers['set-cookie'], $m) && abs(strtotime($m[1]) - time() - 12 * 3600) < 60,
        'Its cookie lasts the usual 12 hours: ' . ($headers['set-cookie'] ?? ''));
    $neverCookie = ['Cookie: ' . explode(';', $headers['set-cookie'])[0]];
    check(fixture_http($public, '/n/' . $loose['slug'], $neverCookie)[0] === 200, 'A permanent link opens its note.');
    check(fixture_http($public, '/n/' . $first['slug'], $neverCookie)[0] === 404, 'A permanent link opens nothing else.');
    check(fixture_http($public, parse_url($never['url'], PHP_URL_PATH))[0] === 303, 'Opening it again renews the cookie.');
    $listed = array_column($call('list_share_links', ['slug' => $loose['slug']])['links'], null, 'id')[$never['id']];
    check($listed['status'] === 'active' && $listed['never_expires'] === true && $listed['expires_at'] === null && $listed['use_count'] === 2, 'A permanent link is listed as active.');
    $signedIn = ["Cookie: an_session={$session}"];
    [, , $body] = fixture_http($tailnet, '/dashboard', $signedIn);
    check(substr_count($body, 'Never expires') === 1 && !str_contains($body, '9999') , 'The dashboard shows it.');
    check(preg_match('~<select name="ttl_hours".*?</select>~s', $body, $select) === 1 && preg_match_all('~<option value="(\w+)"( selected)?>~', $select[0], $options) === 4
        && $options[1] === ['24', '168', '720', 'never'] && $options[2] === ['', ' selected', '', ''], 'The dashboard offers no expiry last and keeps 7 days selected.');
    $csrf = hash_hmac('sha256', 'csrf', $session);
    $form = function (string $ttl) use ($tailnet, $signedIn, $csrf, $loose, $pdo): array {
        $body = fixture_http($tailnet, '/share/create', $signedIn, http_build_query(['_csrf' => $csrf, 'slug' => $loose['slug'], 'ttl_hours' => $ttl]))[2];
        return [$pdo->query('SELECT expires_at FROM share_links ORDER BY id DESC LIMIT 1')->fetchColumn(), str_contains($body, '<time ')];
    };
    check($form('never') === ['9999-12-31 23:59:59', false], 'The dashboard makes a permanent link and shows no date.');
    foreach (['24' => 24, '' => 168, 'Never' => 168] as $ttl => $hours) {
        [$at, $dated] = $form((string) $ttl);
        check($dated && abs(strtotime("{$at} UTC") - time() - $hours * 3600) < 60, "Dashboard choice '{$ttl}' expires in {$hours} hours.");
    }
    $call('revoke_share_link', ['id' => $never['id']]);
    check(fixture_http($public, '/n/' . $loose['slug'], $neverCookie)[0] === 404
        && fixture_http($public, parse_url($never['url'], PHP_URL_PATH))[0] === 404, 'Revoking a permanent link closes it at once.');

    // PDF cache: a rendering is stored only while the row still holds the title and body it came from.
    require "{$root}/src/bootstrap.php"; // the fixture copy has no .env
    $_ENV = [
        'DB_HOST' => '127.0.0.1', 'DB_PORT' => $dbPort, 'DB_DATABASE' => $database, 'DB_USERNAME' => 'root', 'DB_PASSWORD' => '',
        'FEATURE_NOTES_LIBRARY' => 'true', 'FEATURE_VISIBILITY' => 'true', 'FEATURE_HTML_NOTES' => 'true',
    ] + $_ENV;
    $call('create_note', ['title' => 'Added after revocation', 'content' => 'private', 'collection' => 'research', 'filename' => '01-a']);
    $firstRow = get_note($first['slug']);
    check(collection_share_notes((int) $link['id']) === null, 'An in-flight index cannot read membership after revocation.');
    check(collection_neighbors($firstRow, (int) $link['id']) === [], 'An in-flight note cannot read neighboring titles after revocation.');
    check(collection_share_notes((int) $expiring['id']) === null, 'An in-flight index cannot read membership after expiry.');
    check(collection_neighbors($firstRow, (int) $expiring['id']) === [], 'An in-flight note cannot read neighboring titles after expiry.');
    check(collection_neighbors($firstRow) !== [], 'The signed-in collection navigation still works.');
    $cached = function (string $slug) use ($pdo): ?string {
        $stmt = $pdo->prepare('SELECT pdf_cache FROM notes WHERE slug = ?');
        $stmt->execute([$slug]);
        return $stmt->fetchColumn() ?: null;
    };
    $stale = get_note($loose['slug']);
    $call('append_note', ['slug' => $loose['slug'], 'content' => ' more']);
    pdf_cache_store($stale, 'STALE BODY');
    check($cached($loose['slug']) === null, 'A rendering of an older body is not cached.');
    $stale = get_note($loose['slug']);
    $call('update_note', ['slug' => $loose['slug'], 'title' => 'no collection note']);
    pdf_cache_store($stale, 'STALE TITLE');
    check($cached($loose['slug']) === null, 'A rendering of an older title (case only) is not cached.');
    pdf_cache_store(get_note($loose['slug']), 'FRESH');
    check($cached($loose['slug']) === 'FRESH', 'A rendering of the current row is cached.');

    $minute = intdiv(time(), 60) * 60;
    $stmt = $pdo->prepare("INSERT INTO rate_limits (bucket_key, window_start, count) VALUES ('share-ip:127.0.0.1', ?, 1001)
                          ON DUPLICATE KEY UPDATE count = 1001");
    foreach ([$minute, $minute + 60] as $window) {
        $stmt->execute([date('Y-m-d H:i:s', $window)]);
    }
    check(fixture_http($public, '/s/' . $unknown)[0] === 429, 'Unknown tokens are rate-limited.');
    $spent = $budget();
    foreach ([$link, $expiring] as $inactive) {
        check(fixture_http($public, parse_url($inactive['url'], PHP_URL_PATH))[0] === 404, 'An inactive link returns 404 even after the guess budget is spent.');
    }
    check($budget() === $spent, 'Inactive links still cost no guesses.');

    echo "collection_share: direct uploads, append_note chunks and retries, collection links scoped to one Owner's collection, read-only, revocable and expiring\n";
} finally {
    foreach ($servers as $server) {
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
        }
    }
    $pdo->exec("DROP DATABASE {$database}");
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
}
