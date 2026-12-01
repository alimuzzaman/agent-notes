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
    $public = fixture_port();
    foreach (['tailnet' => $tailnet, 'public' => $public] as $scope => $port) {
        $env = [
            'DB_HOST' => '127.0.0.1', 'DB_PORT' => $dbPort, 'DB_DATABASE' => $database, 'DB_USERNAME' => 'root',
            'FEATURE_NOTES_LIBRARY' => 'true', 'FEATURE_VISIBILITY' => 'true', 'FEATURE_HTML_NOTES' => 'true',
            'FEATURE_ASSETS' => 'true', 'FEATURE_SHARE_LINKS' => 'true', 'RATE_LIMIT_PER_MIN' => '1000',
            'SHARE_LINK_RATE_PER_MIN' => '1000',
            'APP_URL' => "http://127.0.0.1:{$tailnet}", 'PUBLIC_URL' => "https://127.0.0.1:{$public}",
            'ASSET_STORAGE_PATH' => "{$root}/assets", 'FIXTURE_SCOPE' => $scope,
        ];
        $log = "{$root}/{$scope}.log";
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

    // ---- collection share fixtures -----------------------------------------------------------------
    $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
    $page = $call('create_note', ['title' => 'Research page', 'content' => '<p>page</p>', 'kind' => 'page', 'collection' => 'research', 'filename' => '02-page']);
    $intro = "See [the page](http://127.0.0.1:{$tailnet}/n/{$page['slug']}) and [part](/n/{$big['slug']}).\n";
    $first = $call('create_note', ['title' => 'Research intro', 'collection' => 'research', 'filename' => '01-intro', 'content' => $intro]);
    $asset = $call('upload_asset', ['slug' => $first['slug'], 'data' => $png]);
    $call('update_note', ['slug' => $page['slug'], 'content' => "<a href=\"http://127.0.0.1:{$tailnet}/n/{$first['slug']}\">intro</a><img src='{$asset['path']}'>"]);
    $private = $call('create_note', ['title' => 'Private collection note', 'content' => 'private', 'collection' => 'private']);
    $loose = $call('create_note', ['title' => 'No collection note', 'content' => 'loose']);
    $stranger = fixture_mcp($tailnet, $other, 'create_note', ['title' => 'Stranger research', 'content' => 'stranger', 'collection' => 'research']);

    $call('create_share_link', ['collection' => 'research', 'slug' => $first['slug']], true);
    $call('create_share_link', ['collection' => 'Research'], true);
    $call('create_share_link', ['collection' => 'nothing-here'], true);
    $link = $call('create_share_link', ['collection' => 'research', 'ttl_hours' => 2]);
    check($link['collection'] === 'research' && $link['note_count'] === 3 && $link['status'] === 'active', 'Collection link created.');
    [$status, $headers] = fixture_http($public, parse_url($link['url'], PHP_URL_PATH));
    check($status === 303 && $headers['location'] === '/n/c/research', 'The link opens on the collection index.');
    check(str_starts_with($headers['set-cookie'], 'an_cshare_research=') && str_contains($headers['set-cookie'], 'path=/n;')
        && str_contains(strtolower($headers['set-cookie']), 'httponly'), 'Cookie is HttpOnly, named for the collection, scoped to /n: ' . $headers['set-cookie']);
    $cookieValue = explode('=', explode(';', $headers['set-cookie'])[0], 2)[1];
    $cookie = ["Cookie: an_cshare_research={$cookieValue}"];

    // Index and reading
    [$status, , $body] = fixture_http($public, '/n/c/research', $cookie);
    check($status === 200 && str_contains($body, 'Research intro') && str_contains($body, 'Research page') && str_contains($body, 'Bundle part'), 'Index lists the collection.');
    check(!str_contains($body, 'Stranger research') && !str_contains($body, 'Private collection note'), 'Index lists nothing outside the collection.');
    check(strpos($body, 'Bundle part') < strpos($body, 'Research intro') && strpos($body, 'Research intro') < strpos($body, 'Research page'), 'Index follows filename order.');
    [$status, , $body] = fixture_http($public, '/n/' . $first['slug'], $cookie);
    check($status === 200 && str_contains($body, 'href="/n/' . $page['slug'] . '"'), 'Absolute app links become public-host links.');
    check(str_contains($body, 'All notes in research') && str_contains($body, 'Previous · Bundle part') && str_contains($body, 'Next · Research page'), 'Collection navigation on a note.');
    check(fixture_http($public, '/n/' . $first['slug'] . '/raw', $cookie)[2] === $intro, 'Raw stays the source.');
    [$status, $headers, $body] = fixture_http($public, '/n/' . $page['slug'], $cookie);
    check($status === 200 && isset($headers['content-security-policy']) && str_contains($body, 'href="/n/' . $first['slug'] . '"'), 'HTML page served sandboxed, links rewritten.');
    check(fixture_http($public, $asset['path'], $cookie)[2] === base64_decode($png), 'Assets of collection notes load.');
    check(fixture_http($public, '/n/' . $big['slug'], $cookie)[0] === 200, 'Appended note readable.');

    // Nothing outside the collection
    foreach (['/n/' . $private['slug'], '/n/' . $loose['slug'], '/n/' . $stranger['slug'], '/n/c/private', '/n/' . $first['slug'] . '/preview'] as $path) {
        check(fixture_http($public, $path, $cookie)[0] === 404, "Collection link must not open {$path}.");
    }
    $renamed = ["Cookie: an_cshare_private={$cookieValue}"];
    check(fixture_http($public, '/n/' . $private['slug'], $renamed)[0] === 404, 'A renamed cookie opens no other collection.');
    check(fixture_http($public, '/n/c/private', $renamed)[0] === 404, 'A renamed cookie opens no other index.');
    $strangerLink = fixture_mcp($tailnet, $other, 'create_share_link', ['collection' => 'research']);
    [, $headers] = fixture_http($public, parse_url($strangerLink['url'], PHP_URL_PATH));
    $strangerCookie = ['Cookie: ' . explode(';', $headers['set-cookie'])[0]];
    check(fixture_http($public, '/n/' . $first['slug'], $strangerCookie)[0] === 404, "Another user's same-named collection opens none of the Owner's notes.");
    [, , $body] = fixture_http($public, '/n/c/research', $strangerCookie);
    check(str_contains($body, 'Stranger research') && !str_contains($body, 'Research intro'), "Index shows only the link owner's notes.");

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

    // Listing, revocation, expiry
    $listed = $call('list_share_links', ['kind' => 'collection']);
    check($listed['count'] === 1 && $listed['links'][0]['collection'] === 'research', 'Collection links are listed.');
    check($call('list_share_links', ['collection' => 'research'])['count'] === 1, 'Collection links filter by collection.');
    check($call('list_share_links')['count'] === 0, 'The default list keeps its note-only shape.');
    [, , $body] = fixture_http($tailnet, '/n/?shared=yes', ["Cookie: an_session={$session}"]);
    check(str_contains($body, 'Research intro') && !str_contains($body, 'No collection note'), 'Library shared filter counts collection links.');
    fixture_mcp($tailnet, $other, 'revoke_share_link', ['id' => $link['id']], true);
    check(fixture_http($public, '/n/' . $first['slug'], $cookie)[0] === 200, "Another user cannot revoke the Owner's link.");
    $call('revoke_share_link', ['id' => $link['id']]);
    foreach (['/n/c/research', '/n/' . $first['slug'], '/n/' . $page['slug'], $asset['path'], '/n/' . $first['slug'] . '/raw'] as $path) {
        check(fixture_http($public, $path, $cookie)[0] === 404, "Revocation closes {$path}.");
    }
    check(fixture_http($public, parse_url($link['url'], PHP_URL_PATH))[0] === 404, 'A revoked link no longer opens.');
    $expiring = $call('create_share_link', ['collection' => 'research']);
    [, $headers] = fixture_http($public, parse_url($expiring['url'], PHP_URL_PATH));
    $expiringCookie = ['Cookie: ' . explode(';', $headers['set-cookie'])[0]];
    check(fixture_http($public, '/n/' . $first['slug'], $expiringCookie)[0] === 200, 'Second link works before expiry.');
    $pdo->prepare('UPDATE share_links SET expires_at = NOW() WHERE id = ?')->execute([$expiring['id']]);
    check(fixture_http($public, '/n/' . $first['slug'], $expiringCookie)[0] === 404, 'An expired link closes at once.');
    check(fixture_http($public, '/n/c/research', $expiringCookie)[0] === 404, 'An expired link closes its index.');

    // Note links are unchanged
    $legacy = $call('create_share_link', ['slug' => $loose['slug']]);
    [$status, $headers] = fixture_http($public, parse_url($legacy['url'], PHP_URL_PATH));
    check($status === 303 && $headers['location'] === '/n/' . $loose['slug'] && str_contains($headers['set-cookie'], 'path=/n/' . $loose['slug']), 'Note links keep their path cookie.');
    $legacyCookie = ['Cookie: ' . explode(';', $headers['set-cookie'])[0]];
    check(fixture_http($public, '/n/' . $loose['slug'], $legacyCookie)[0] === 200, 'Note link opens its note.');
    check(fixture_http($public, '/n/' . $first['slug'], $legacyCookie)[0] === 404, 'Note link opens nothing else.');
    check($call('list_share_links')['count'] === 1, 'Note link listed as before.');

    echo "collection_share: append_note chunks and retries, collection links scoped to one Owner's collection, read-only, revocable and expiring\n";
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
