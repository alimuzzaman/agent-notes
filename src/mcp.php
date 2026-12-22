<?php

declare(strict_types=1);

const MCP_PROTOCOL_VERSION = '2025-06-18';

function mcp_tools(): array
{
    $tools = [
        [
            'name' => 'create_note',
            'description' => 'Publish a markdown note and get back a shareable URL. Notes render as GitHub-flavored markdown for humans, with raw view, .md download, and print-to-PDF. URLs are unlisted (cryptographically random), so sharing stays deliberate.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'title' => ['type' => 'string', 'description' => 'Note title, shown as the page heading'],
                    'content' => ['type' => 'string', 'description' => 'Note body as GitHub-flavored markdown (max 1 MB)'],
                    'filename' => ['type' => 'string', 'description' => 'Optional download filename, e.g. "incident-report" downloads as incident-report.md. Slugified; defaults to the title. Does NOT affect the URL.'],
                ],
                'required' => ['title', 'content'],
            ],
        ],
        [
            'name' => 'update_note',
            'description' => 'Update the title and/or content of one of your notes. The slug and URL stay the same.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'slug' => ['type' => 'string', 'description' => 'The note slug (from create_note or list_notes)'],
                    'title' => ['type' => 'string', 'description' => 'New title (optional)'],
                    'content' => ['type' => 'string', 'description' => 'New markdown content, replaces the old content entirely (optional)'],
                    'filename' => ['type' => 'string', 'description' => 'New download filename, slugified (optional)'],
                ],
                'required' => ['slug'],
            ],
        ],
        [
            'name' => 'get_note',
            'description' => 'Retrieve one of your notes, including its full markdown content.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'slug' => ['type' => 'string', 'description' => 'The note slug'],
                ],
                'required' => ['slug'],
            ],
        ],
        [
            'name' => 'list_notes',
            'description' => 'List your notes, most recently updated first.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer', 'description' => 'Max notes to return (default 50, max 200)'],
                    'offset' => ['type' => 'integer', 'description' => 'Number of notes to skip, for pagination (default 0)'],
                ],
            ],
        ],
        [
            'name' => 'delete_note',
            'description' => 'Permanently delete one of your notes. The URL stops working immediately.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'slug' => ['type' => 'string', 'description' => 'The note slug'],
                ],
                'required' => ['slug'],
            ],
        ],
    ];
    return mcp_feature_tools($tools);
}

/** What each optional feature adds to the MCP surface. With every flag off this returns $tools unchanged. */
function mcp_feature_tools(array $tools): array
{
    $byName = array_column($tools, null, 'name');
    $slug = ['type' => 'string', 'description' => 'The note slug'];
    if (feature(Feature::HtmlNotes)) {
        $format = ['type' => 'string', 'enum' => ['markdown', 'html'], 'description' => '"markdown" (default) or "html". An html note is one complete HTML document served as its own page, scripts allowed, inside a browser sandbox (no cookies or storage; forms do not submit). Put images inline as data: URIs or upload them with upload_asset.'];
        $byName['create_note']['inputSchema']['properties']['format'] = $format;
        $byName['update_note']['inputSchema']['properties']['format'] = ['description' => 'Change the format (optional). ' . $format['description']] + $format;
    }
    if (feature(Feature::Visibility)) {
        $vis = ['type' => 'string', 'enum' => ['tailnet', 'public'],
            'description' => 'Who can open the URL. "tailnet" (default): only people on the private network. "public": anyone on the internet, at the public host. Choose "public" only when the note contains no secrets, credentials, tokens, private or internal hostnames and IPs, customer data or other personal data. When unsure, keep "tailnet" and use a share link instead.'];
        $byName['create_note']['inputSchema']['properties']['visibility'] = $vis;
        $byName['update_note']['inputSchema']['properties']['visibility'] = ['description' => 'Change who can open the note (optional; omitted leaves it as it is). ' . $vis['description']] + $vis;
    }
    if (feature(Feature::Assets)) {
        $max = asset_max_bytes();
        $byName['upload_asset'] = [
            'name' => 'upload_asset',
            'description' => "Attach an image to one of your notes and get back a path to embed: ![alt](path) in markdown, <img src=\"path\"> in an html note. PNG, JPEG, GIF or WebP up to {$max} bytes; the type is read from the bytes. SVG is refused (inline <svg> in an html note instead). The same image uploaded twice returns the same path. Assets are deleted with their note.",
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'slug' => $slug,
                    'data' => ['type' => 'string', 'description' => 'The image as base64, or as a data:image/...;base64, URI'],
                    'mime_type' => ['type' => 'string', 'description' => 'Optional: image/png, image/jpeg, image/gif or image/webp. Must match the bytes.'],
                ],
                'required' => ['slug', 'data'],
            ],
        ];
        $byName['delete_asset'] = [
            'name' => 'delete_asset',
            'description' => 'Delete one image from one of your notes. Pages that embed it show a broken image.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['slug' => $slug, 'name' => ['type' => 'string', 'description' => 'The asset name from upload_asset or get_note']],
                'required' => ['slug', 'name'],
            ],
        ];
    }
    if (feature(Feature::ShareLinks)) {
        [$default] = share_ttl_hours(null);
        $maxHours = env_int('SHARE_LINK_TTL_MAX_HOURS', 720);
        $byName['create_share_link'] = [
            'name' => 'create_share_link',
            'description' => "Make a read-only link to one of your tailnet notes, for someone with no network access or account. The link opens that note and its images on the public host and nothing else. The URL is returned only once; treat it like a password. Revoke it with revoke_share_link.",
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'slug' => $slug,
                    'ttl_hours' => ['type' => 'integer', 'description' => "Hours until the link expires (default {$default}, max {$maxHours})"],
                    'never_expires' => ['type' => 'boolean', 'description' => 'true makes a note link that works until you revoke it or delete the note. Use it only when a person asked for a permanent link. Not with ttl_hours; notes only.'],
                ],
                'required' => ['slug'],
            ],
        ];
        $byName['list_share_links'] = [
            'name' => 'list_share_links',
            'description' => 'List share links on your notes (newest first) with status, expiry and use count. Link URLs are not shown again.',
            'inputSchema' => ['type' => 'object', 'properties' => ['slug' => ['type' => 'string', 'description' => 'Only this note (optional)']]],
        ];
        $byName['revoke_share_link'] = [
            'name' => 'revoke_share_link',
            'description' => 'Revoke a share link at once. Anyone holding it gets "not found" from then on.',
            'inputSchema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer', 'description' => 'The link id from create_share_link or list_share_links']], 'required' => ['id']],
        ];
    }
    if (feature(Feature::NotesLibrary)) {
        $kind = ['type' => 'string', 'enum' => ['note', 'page']];
        $collection = ['type' => ['string', 'null'], 'pattern' => '^[a-z0-9][a-z0-9-]{0,119}$'];
        foreach (['create_note', 'update_note', 'get_note', 'list_notes', 'delete_note'] as $tool) {
            $byName[$tool]['inputSchema']['properties'] += ['kind' => $kind, 'collection' => $collection];
        }
        $byName['create_note']['description'] = 'Publish a Markdown note or an HTML page.';
        $byName['update_note']['description'] = 'Update a note or page without changing its slug.';
        foreach (['create_note', 'update_note'] as $tool) {
            $byName[$tool]['inputSchema']['properties']['content']['description'] = 'Markdown text or a complete HTML document, up to the note size limit.';
        }
        $byName['create_note']['inputSchema']['properties']['kind']['description'] = 'Defaults to note when neither kind nor format is supplied.';
        $byName['update_note']['inputSchema']['properties']['collection']['description'] = 'Omit to keep the collection. Pass null to clear it.';
        $byName['get_note']['description'] = 'Get a note or page with its content.';
        $maxNote = (int) env('NOTE_MAX_BYTES', '1048576');
        $byName['create_upload_url'] = [
            'name' => 'create_upload_url',
            'description' => 'Create a one-use URL for uploading a local Markdown or HTML file directly with curl --data-binary. Prefer this for files over 32 KB. The URL is a password that expires in 10 minutes.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'mode' => ['type' => 'string', 'enum' => ['create', 'replace']],
                    'slug' => ['type' => 'string', 'description' => 'Required for replace. Omit for create.'],
                    'title' => ['type' => 'string', 'description' => 'Required for create. Omit in replace to keep the title.'],
                    'format' => $byName['create_note']['inputSchema']['properties']['format'],
                    'visibility' => $byName['create_note']['inputSchema']['properties']['visibility'],
                    'collection' => $byName['update_note']['inputSchema']['properties']['collection'],
                ],
                'required' => ['mode'],
            ],
        ];
        $byName['append_note'] = [
            'name' => 'append_note',
            'description' => 'Add text to the end of one of your notes or pages, up to ' . NOTE_APPEND_MAX_BYTES . " bytes per call; the whole note stays within {$maxNote} bytes. For a body too large for one call, create_note with the first chunk, then append_note each next chunk in order. Pass expected_length (size_bytes from the previous result) so a retried chunk is not added twice.",
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'slug' => $slug,
                    'content' => ['type' => 'string', 'description' => 'The chunk to append, as-is (no separator is added). Up to ' . NOTE_APPEND_MAX_BYTES . ' bytes.'],
                    'expected_length' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Optional: the size_bytes the note must have before this chunk. When it differs, nothing is appended, unless this exact chunk already ends the note at that length (a retry), which is reported as applied.'],
                ],
                'required' => ['slug', 'content'],
            ],
        ];
        $byName['list_notes']['inputSchema']['properties']['query'] = ['type' => 'string'];
        if (isset($byName['upload_asset'])) {
            $byName['upload_asset']['description'] .= ' For a mockup, pass name, path and base64 data to stage a file.';
            $byName['upload_asset']['inputSchema']['required'] = ['data'];
            $byName['upload_asset']['inputSchema']['properties'] += [
                'name' => ['type' => 'string'], 'path' => ['type' => 'string'], 'draft' => ['type' => 'string'],
            ];
        }
        if (isset($byName['create_share_link'])) {
            $byName['create_share_link']['description'] .= ' Pass name instead of slug to share one mockup version. The default is the current version.'
                . ' Pass collection instead of slug to share every note and page in one of your collections, read-only: the link opens an index of the collection, each note in it and their images. Notes added to the collection later are included; notes moved out or deleted drop out at once.';
            $byName['create_share_link']['inputSchema']['required'] = [];
            $byName['create_share_link']['inputSchema']['properties'] += [
                'name' => ['type' => 'string'], 'version' => ['type' => 'integer', 'minimum' => 1],
                'collection' => ['type' => 'string', 'pattern' => $collection['pattern'], 'description' => 'One of your collections, instead of slug or name.'],
            ];
            $byName['list_share_links']['description'] .= ' Pass kind "mockup" or "collection" (or name or collection) to list those links instead of note links.';
            $byName['list_share_links']['inputSchema']['properties'] += [
                'name' => ['type' => 'string'], 'kind' => ['type' => 'string', 'enum' => ['mockup', 'collection']],
                'collection' => ['type' => 'string', 'pattern' => $collection['pattern']],
            ];
        }
        return [...array_values($byName), ...mcp_mockup_tools()];
    }
    return array_values($byName);
}

function mcp_error(mixed $id, int $code, string $message, int $httpStatus = 200): never
{
    json_response(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]], $httpStatus);
}

function mcp_result(mixed $id, array $result): never
{
    json_response(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
}

function mcp_tool_result(mixed $id, array $data, bool $isError = false): never
{
    // Every tool result (MCP and WebMCP) leads with the shutdown notice while it's on: the result is
    // the one thing a client always puts in front of the model, unlike initialize's instructions.
    if ($notice = shutdown_notice_for_agents()) {
        $data = ['notice' => $notice] + $data;
    }
    $result = [
        'content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]],
    ];
    if ($isError) {
        $result['isError'] = true;
    }
    mcp_result($id, $result);
}

function note_summary(array $note, bool $withContent = false): array
{
    $out = [
        'slug' => $note['slug'],
        'title' => $note['title'],
        'filename' => $note['filename'] . '.' . note_format($note)->extension(),
        'url' => note_url($note['slug'], $note['visibility'] ?? null),
        'size_bytes' => (int) $note['size_bytes'],
        'created_at' => $note['created_at'],
        'updated_at' => $note['updated_at'],
    ];
    if (feature(Feature::HtmlNotes)) {
        $out['format'] = note_format($note)->value;
    }
    if (feature(Feature::Visibility)) {
        $out['visibility'] = note_visibility($note)->value;
    }
    if ($withContent) {
        $out['content'] = $note['content'];
    }
    if (feature(Feature::NotesLibrary)) {
        $out += ['kind' => $note['kind'], 'collection' => $note['collection'], 'token_name' => $note['token_name']];
    }
    return $out;
}

function mcp_handle(): never
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        json_response(['error' => 'Method not allowed. MCP requests must be POSTed as JSON-RPC 2.0.'], 405);
    }

    $bearer = null;
    if (preg_match('/^Bearer\s+(\S+)$/i', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $m)) {
        $bearer = $m[1];
    }
    $user = user_from_bearer_token($bearer);
    if (!$user) {
        header('WWW-Authenticate: Bearer realm="Agent Notes MCP", error="invalid_token"');
        mcp_error(null, -32001, 'Unauthorized: provide a valid API token in the Authorization: Bearer header. Get one at ' . app_url('/login'), 401);
    }

    if (rate_limited('mcp:' . $user['token_id'], (int) env('RATE_LIMIT_PER_MIN', '60'))) {
        header('Retry-After: 60');
        mcp_error(null, -32029, 'Rate limit exceeded (' . env('RATE_LIMIT_PER_MIN', '60') . ' requests/minute). Retry in a minute.', 429);
    }

    $request = json_decode(file_get_contents('php://input'), true);
    if (!is_array($request)) {
        mcp_error(null, -32700, 'Parse error: request body must be a JSON-RPC 2.0 object', 400);
    }

    $method = $request['method'] ?? '';
    $id = $request['id'] ?? null;
    $params = $request['params'] ?? [];

    if (!is_string($method)) {
        mcp_error($id, -32600, 'Invalid request method.');
    }
    if (str_starts_with($method, 'notifications/')) {
        http_response_code(202);
        exit;
    }

    switch ($method) {
        case 'initialize':
            mcp_result($id, [
                'protocolVersion' => MCP_PROTOCOL_VERSION,
                'capabilities' => ['tools' => (object) []],
                'serverInfo' => ['name' => mcp_server_name(), 'title' => feature(Feature::NotesLibrary) ? 'Notes' : env('APP_NAME', 'Agent Notes'), 'version' => '1.0.0'],
                'instructions' => (($notice = shutdown_notice_for_agents()) ? $notice . "\n\n" : '') . (feature(Feature::NotesLibrary) ? 'Publish Markdown notes, HTML pages and versioned mockups. For local files over 32 KB, use create_upload_url and send the file with curl --data-binary. Compare the returned sha256 with the local file. Use share links to grant access outside the Tailnet.' : 'Agent Notes publishes markdown notes to clean, unlisted, shareable URLs. Use create_note to publish and get a URL you can hand to humans; update_note, get_note, list_notes, and delete_note manage the lifecycle. Notes are private-by-obscurity: anyone with the URL can read, nothing is listed or indexed.'),
            ]);

        case 'ping':
            mcp_result($id, []);

        case 'tools/list':
            mcp_result($id, ['tools' => mcp_tools()]);

        case 'tools/call':
            if (!is_string($params['name'] ?? '') || !is_array($params['arguments'] ?? [])) {
                mcp_error($id, -32602, 'Invalid tool name or arguments.');
            }
            mcp_tool_call($id, $params['name'] ?? '', $params['arguments'] ?? [], (int) $user['id'], (int) $user['token_id'], $user['token_name']);

        default:
            mcp_error($id, -32601, "Method not found: {$method}");
    }
}

function mcp_server_name(): string
{
    return feature(Feature::NotesLibrary) ? 'notes' : 'agent-notes';
}

function mcp_tool_call(mixed $id, string $tool, array $args, int $userId, ?int $tokenId = null, ?string $tokenName = null): never
{
    $filters = $metadata = [];
    if (feature(Feature::NotesLibrary) && in_array($tool, ['create_note', 'update_note', 'get_note', 'list_notes', 'delete_note'], true)) {
        try {
            $filters = mcp_note_filters($args);
            if (in_array($tool, ['create_note', 'update_note'], true)) {
                $metadata = array_intersect_key($filters, ['collection' => true]) + ['token_name' => $tokenName];
                if (isset($filters['kind'])) {
                    $format = NoteKind::from($filters['kind'])->format()->value;
                    if (isset($args['format']) && $args['format'] !== $format) {
                        throw new DomainException('kind and format must agree.');
                    }
                    $args['format'] = $format;
                }
            }
        } catch (DomainException $e) {
            mcp_tool_result($id, ['error' => $e->getMessage()], true);
        }
    }
    switch ($tool) {
        case 'create_note':
            if (!isset($args['title'], $args['content']) || !is_string($args['title']) || !is_string($args['content'])) {
                mcp_tool_result($id, ['error' => 'title and content are required strings'], true);
            }
            [$format, $visibility, $error] = mcp_note_options($args);
            if ($error) {
                mcp_tool_result($id, ['error' => $error], true);
            }
            [$note, $error] = create_note($userId, $args['title'], $args['content'], isset($args['filename']) && is_string($args['filename']) ? $args['filename'] : null, $format, $visibility, $metadata);
            if ($error) {
                mcp_tool_result($id, ['error' => $error], true);
            }
            mcp_tool_result($id, [
                'message' => 'Note published. Share the URL with anyone — it renders as a clean web page.',
                ...note_summary($note),
            ]);

        case 'update_note':
            if (empty($args['slug']) || !is_string($args['slug'])) {
                mcp_tool_result($id, ['error' => 'slug is required'], true);
            }
            [$format, $visibility, $error] = mcp_note_options($args);
            if ($error) {
                mcp_tool_result($id, ['error' => $error], true);
            }
            [$note, $error] = update_note(
                $userId,
                $args['slug'],
                isset($args['title']) && is_string($args['title']) ? $args['title'] : null,
                isset($args['content']) && is_string($args['content']) ? $args['content'] : null,
                isset($args['filename']) && is_string($args['filename']) ? $args['filename'] : null,
                $format,
                $visibility,
                $metadata
            );
            if ($error) {
                mcp_tool_result($id, ['error' => $error], true);
            }
            mcp_tool_result($id, ['message' => 'Note updated. The URL is unchanged.', ...note_summary($note)]);

        case 'get_note':
            if (empty($args['slug']) || !is_string($args['slug'])) {
                mcp_tool_result($id, ['error' => 'slug is required'], true);
            }
            $note = get_note($args['slug'], $userId, $filters);
            if (!$note) {
                mcp_tool_result($id, ['error' => "note '{$args['slug']}' not found"], true);
            }
            $out = note_summary($note, withContent: true);
            if (feature(Feature::Assets)) {
                $out['assets'] = array_map(fn($a) => asset_summary($note, $a), list_assets($note));
            }
            mcp_tool_result($id, $out);

        case 'list_notes':
            $limit = max(1, min(200, (int) ($args['limit'] ?? 50)));
            $offset = max(0, (int) ($args['offset'] ?? 0));
            if (feature(Feature::NotesLibrary)) {
                if (!is_string($args['query'] ?? '')) {
                    mcp_tool_result($id, ['error' => 'query must be a string'], true);
                }
                $notes = library_notes($userId, $filters + ['query' => $args['query'] ?? ''], $limit, $offset);
            } else {
                $notes = list_notes($userId, $limit, $offset);
            }
            mcp_tool_result($id, [
                'count' => count($notes),
                'notes' => array_map(fn($n) => note_summary($n), $notes),
            ]);

        case 'delete_note':
            if (empty($args['slug']) || !is_string($args['slug'])) {
                mcp_tool_result($id, ['error' => 'slug is required'], true);
            }
            if (!delete_note($userId, $args['slug'], $filters)) {
                mcp_tool_result($id, ['error' => "note '{$args['slug']}' not found"], true);
            }
            mcp_tool_result($id, ['message' => "Note '{$args['slug']}' deleted. Its URL no longer works."]);

        default:
            if (feature(Feature::NotesLibrary) && $tool === 'create_upload_url' && $tokenId !== null) {
                header('Cache-Control: no-store');
                try {
                    mcp_tool_result($id, issue_note_upload($userId, $tokenId, $args));
                } catch (DomainException $e) {
                    mcp_tool_result($id, ['error' => $e->getMessage()], true);
                }
            }
            if (feature(Feature::NotesLibrary) && $tool === 'append_note') {
                mcp_append_note($id, $args, $userId, $tokenName);
            }
            if (feature(Feature::NotesLibrary)
                && (in_array($tool, array_column(mcp_mockup_tools(), 'name'), true)
                    || ($tool === 'upload_asset' && feature(Feature::Assets) && array_key_exists('name', $args)))) {
                try {
                    if (array_key_exists('slug', $args)) {
                        throw new DomainException('Pass name or slug.');
                    }
                    mcp_tool_result($id, mcp_mockup_call($tool, $args, $userId, $tokenId, $tokenName));
                } catch (DomainException $e) {
                    mcp_tool_result($id, ['error' => $e->getMessage()], true);
                }
            }
            mcp_feature_tool_call($id, $tool, $args, $userId);
    }
}

function mcp_append_note(mixed $id, array $args, int $userId, ?string $tokenName): never
{
    if (empty($args['slug']) || !is_string($args['slug']) || !is_string($args['content'] ?? null)) {
        mcp_tool_result($id, ['error' => 'slug and content are required strings'], true);
    }
    $expected = $args['expected_length'] ?? null;
    if ($expected !== null && (!is_int($expected) || $expected < 0)) {
        mcp_tool_result($id, ['error' => 'expected_length must be a non-negative integer'], true);
    }
    [$note, $error, $already] = append_note($userId, $args['slug'], $args['content'], $expected, $tokenName);
    if ($error) {
        mcp_tool_result($id, ['error' => $error], true);
    }
    mcp_tool_result($id, [
        'message' => $already ? 'This chunk was already appended; nothing changed.' : 'Chunk appended. The URL is unchanged.',
        'appended' => !$already,
        ...note_summary($note),
    ]);
}

function mcp_note_filters(array $args): array
{
    $filters = array_intersect_key($args, ['kind' => true, 'collection' => true]);
    if (array_key_exists('kind', $filters)
        && (!is_string($filters['kind']) || NoteKind::tryFrom($filters['kind']) === null)) {
        throw new DomainException('kind must be "note" or "page".');
    }
    $collection = $filters['collection'] ?? null;
    if ($collection !== null && (!is_string($collection) || !valid_library_name($collection))) {
        throw new DomainException('collection must be a lowercase name with letters, digits or hyphens, or null.');
    }
    return $filters;
}

/** @return array{0: ?NoteFormat, 1: ?Visibility, 2: ?string} format and visibility args, when their features are on */
function mcp_note_options(array $args): array
{
    $format = $visibility = null;
    if (feature(Feature::HtmlNotes) && isset($args['format'])) {
        $format = is_string($args['format']) ? NoteFormat::tryFrom($args['format']) : null;
        if (!$format) {
            return [null, null, 'format must be "markdown" or "html"'];
        }
    }
    if (feature(Feature::Visibility) && isset($args['visibility'])) {
        $visibility = is_string($args['visibility']) ? Visibility::tryFrom($args['visibility']) : null;
        if (!$visibility) {
            return [null, null, 'visibility must be "tailnet" or "public"'];
        }
    }
    return [$format, $visibility, null];
}

/** Tools that exist only while their feature flag is on; anything else is an unknown tool, as before. */
function mcp_feature_tool_call(mixed $id, string $tool, array $args, int $userId): never
{
    $slug = isset($args['slug']) && is_string($args['slug']) ? $args['slug'] : '';
    if (feature(Feature::Assets) && ($tool === 'upload_asset' || $tool === 'delete_asset')) {
        $note = $slug !== '' ? get_note($slug, $userId) : null;
        if (!$note) {
            mcp_tool_result($id, ['error' => $slug === '' ? 'slug is required' : "note '{$slug}' not found"], true);
        }
        if ($tool === 'delete_asset') {
            if (!delete_asset($note, is_string($args['name'] ?? null) ? $args['name'] : '')) {
                mcp_tool_result($id, ['error' => 'no such asset on this note'], true);
            }
            mcp_tool_result($id, ['message' => 'Asset deleted.']);
        }
        if (!is_string($args['data'] ?? null)) {
            mcp_tool_result($id, ['error' => 'data is required: the image as base64'], true);
        }
        [$asset, $error] = store_asset($note, $args['data'], is_string($args['mime_type'] ?? null) ? $args['mime_type'] : null);
        if ($error) {
            mcp_tool_result($id, ['error' => $error], true);
        }
        mcp_tool_result($id, ['message' => 'Asset stored. Embed it by its path; it works on every host that serves the note.', 'mime_type' => $asset['mime']] + asset_summary($note, $asset));
    }
    if (feature(Feature::ShareLinks)) {
        switch ($tool) {
            case 'create_share_link':
                $ttl = $args['ttl_hours'] ?? null;
                if ($ttl !== null && !is_int($ttl)) {
                    mcp_tool_result($id, ['error' => 'ttl_hours must be an integer'], true);
                }
                $never = $args['never_expires'] ?? false;
                if (!is_bool($never)) {
                    mcp_tool_result($id, ['error' => 'never_expires must be true or false'], true);
                }
                if ($never && $slug === '') {
                    mcp_tool_result($id, ['error' => 'never_expires works only with slug'], true);
                }
                if (feature(Feature::NotesLibrary) && array_key_exists('collection', $args)) {
                    if (array_key_exists('slug', $args) || array_key_exists('name', $args)) {
                        mcp_tool_result($id, ['error' => 'Pass one of slug, name or collection.'], true);
                    }
                    if (!is_string($args['collection']) || !valid_library_name($args['collection'])) {
                        mcp_tool_result($id, ['error' => 'collection must be a lowercase name with letters, digits or hyphens.'], true);
                    }
                    [$link, $error] = create_collection_share_link($userId, $args['collection'], $ttl);
                } elseif (feature(Feature::NotesLibrary) && array_key_exists('name', $args)) {
                    try {
                        if (array_key_exists('slug', $args)) {
                            throw new DomainException('Pass name or slug.');
                        }
                        [$link, $error] = create_mockup_share_link($userId, mcp_mockup_name($args), mcp_mockup_version($args), $ttl);
                    } catch (DomainException $e) {
                        mcp_tool_result($id, ['error' => $e->getMessage()], true);
                    }
                } else {
                    if ($slug === '') {
                        mcp_tool_result($id, ['error' => 'slug is required'], true);
                    }
                    [$link, $error] = create_share_link($userId, $slug, $ttl, 'mcp', $never);
                }
                if ($error) {
                    mcp_tool_result($id, ['error' => $error], true);
                }
                mcp_tool_result($id, ['message' => 'Share link created. This is the only time its URL is shown; send it only to the person it is for.'
                    . ($never ? ' It never expires: it works until you revoke it or delete the note.' : '')] + $link);
            case 'list_share_links':
                if (feature(Feature::NotesLibrary) && (array_key_exists('collection', $args) || ($args['kind'] ?? null) === 'collection')) {
                    $collection = $args['collection'] ?? null;
                    if (array_key_exists('slug', $args) || array_key_exists('name', $args)
                        || ($collection !== null && (!is_string($collection) || !valid_library_name($collection)))) {
                        mcp_tool_result($id, ['error' => 'Pass collection alone, as a lowercase name.'], true);
                    }
                    $links = share_links_for($userId, $collection, collections: true);
                    mcp_tool_result($id, ['count' => count($links), 'links' => $links]);
                }
                if (feature(Feature::NotesLibrary) && (array_key_exists('name', $args) || ($args['kind'] ?? null) === 'mockup')) {
                    try {
                        if (array_key_exists('slug', $args)) {
                            throw new DomainException('Pass name or slug.');
                        }
                        $name = array_key_exists('name', $args) ? mcp_mockup_name($args) : null;
                    } catch (DomainException $e) {
                        mcp_tool_result($id, ['error' => $e->getMessage()], true);
                    }
                    $links = share_links_for($userId, $name, mockups: true);
                } else {
                    $links = share_links_for($userId, $slug !== '' ? $slug : null);
                }
                mcp_tool_result($id, ['count' => count($links), 'links' => $links]);
            case 'revoke_share_link':
                if (!is_int($args['id'] ?? null) || !revoke_share_link($userId, $args['id'])) {
                    mcp_tool_result($id, ['error' => 'no active share link with that id on your notes'], true);
                }
                mcp_tool_result($id, ['message' => 'Share link revoked. It stops working immediately.']);
        }
    }
    mcp_error($id, -32602, "Unknown tool: {$tool}");
}
