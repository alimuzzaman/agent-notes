<?php

declare(strict_types=1);

const NOTE_UPLOAD_TTL_SECONDS = 600;

function note_upload_limit(): int
{
    return min(1048576, max(0, (int) env('NOTE_MAX_BYTES', '1048576')));
}

function issue_note_upload(int $userId, int $tokenId, array $args): array
{
    $mode = $args['mode'] ?? null;
    $slug = $args['slug'] ?? null;
    $title = $args['title'] ?? null;
    if ($mode !== 'create' && $mode !== 'replace') {
        throw new DomainException('mode must be "create" or "replace".');
    }
    if ($mode === 'create' && (array_key_exists('slug', $args) || $title === null)) {
        throw new DomainException('Create requires a title and assigns a new slug.');
    }
    if (array_key_exists('title', $args) && (!is_string($title) || trim($title) === '' || strlen(trim($title)) > 255)) {
        throw new DomainException('title must contain 1 to 255 bytes.');
    }
    $noteId = null;
    if ($mode === 'replace') {
        if (!is_string($slug) || !preg_match('/^[A-Za-z0-9-]{1,43}$/D', $slug)) {
            throw new DomainException('Replace requires a note slug.');
        }
        $target = db()->prepare('SELECT id FROM notes WHERE slug = ? AND user_id = ?');
        $target->execute([$slug, $userId]);
        $noteId = $target->fetchColumn();
        if ($noteId === false) {
            throw new DomainException('Note not found.');
        }
    }
    [$format, $visibility, $error] = mcp_note_options($args);
    if ($error !== null) {
        throw new DomainException($error);
    }
    $options = mcp_note_filters(array_intersect_key($args, ['collection' => true]));
    $options += ['title' => $title, 'format' => $format?->value, 'visibility' => $visibility?->value];

    $base = rtrim((string) env('APP_URL', ''), '/');
    $url = parse_url($base);
    $scheme = $url['scheme'] ?? '';
    $host = $url['host'] ?? '';
    $loopback = $scheme === 'http' && in_array($host, ['127.0.0.1', '[::1]'], true);
    if ($host === '' || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
        || ($scheme !== 'https' && !$loopback)) {
        throw new DomainException('File uploads require an HTTPS APP_URL (HTTP is allowed on loopback).');
    }

    $token = random_token(32);
    $pdo = db();
    $pdo->exec('DELETE FROM note_uploads WHERE expires_at <= UTC_TIMESTAMP() LIMIT 100');
    $pdo->prepare('INSERT INTO note_uploads (token_hash, api_token_id, note_id, options, expires_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL ' . NOTE_UPLOAD_TTL_SECONDS . ' SECOND)')
        ->execute([hash('sha256', $token), $tokenId, $noteId, json_encode($options, JSON_THROW_ON_ERROR)]);
    $path = $mode === 'create' ? '/note-upload' : '/note-upload/' . $slug;
    return [
        'upload_url' => substr_replace($base, "upload:{$token}@", strlen($scheme) + 3, 0) . $path,
        'expires_in' => NOTE_UPLOAD_TTL_SECONDS,
        'max_bytes' => note_upload_limit(),
    ];
}

function note_upload_grant(string $hash, ?string $slug, bool $lock = false): ?array
{
    $sql = 'SELECT u.note_id, u.options, t.user_id, t.name AS token_name, n.slug
            FROM note_uploads u
            JOIN api_tokens t ON t.id = u.api_token_id AND t.revoked_at IS NULL
            LEFT JOIN notes n ON n.id = u.note_id AND n.user_id = t.user_id
            WHERE u.token_hash = ? AND u.expires_at > UTC_TIMESTAMP()';
    $stmt = db()->prepare($sql . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$hash]);
    $grant = $stmt->fetch();
    if (!$grant || ($grant['note_id'] !== null && $grant['slug'] === null) || $grant['slug'] !== $slug) {
        return null;
    }
    return $grant;
}

/** @param resource $stream */
function decode_note_upload($stream, string $encoding, int $max): string
{
    $gzip = $encoding === 'gzip';
    $inflate = $gzip ? inflate_init(ZLIB_ENCODING_GZIP) : null;
    $wire = 0;
    $content = '';
    $end = false;
    while (!feof($stream)) {
        // Bound each inflate call as well as the total decoded body.
        $chunk = fread($stream, 1024);
        if ($chunk === false || ($chunk === '' && !feof($stream))) {
            throw new DomainException('Could not read the upload.', 400);
        }
        if ($chunk === '') {
            break;
        }
        $wire += strlen($chunk);
        if ($wire > $max + ($gzip ? 65536 : 0)) {
            throw new DomainException('Upload exceeds the byte limit.', 413);
        }
        if ($gzip) {
            if ($end || ($chunk = @inflate_add($inflate, $chunk, ZLIB_SYNC_FLUSH)) === false) {
                throw new DomainException('Invalid gzip body.', 400);
            }
            $end = inflate_get_status($inflate) === ZLIB_STREAM_END;
            if ($end && inflate_get_read_len($inflate) !== $wire) {
                throw new DomainException('Invalid gzip body.', 400);
            }
        }
        if (strlen($chunk) > $max - strlen($content)) {
            throw new DomainException('Decoded upload exceeds the byte limit.', 413);
        }
        $content .= $chunk;
    }
    if ($gzip && !$end) {
        throw new DomainException('Invalid gzip body.', 400);
    }
    if (preg_match('//u', $content) !== 1) {
        throw new DomainException('Upload must be UTF-8 text.', 422);
    }
    return $content;
}

function handle_note_upload(?string $slug): never
{
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        json_response(['error' => 'Use POST to upload the file.'], 405);
    }
    $token = ($_SERVER['PHP_AUTH_USER'] ?? '') === 'upload' ? ($_SERVER['PHP_AUTH_PW'] ?? '') : '';
    if ($token === '' && preg_match('/^Basic ([A-Za-z0-9+\/=]+)$/iD', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $match)) {
        $credentials = base64_decode($match[1], true);
        if ($credentials !== false && str_starts_with($credentials, 'upload:')) {
            $token = substr($credentials, 7);
        }
    }
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $token)
        || !note_upload_grant($hash = hash('sha256', $token), $slug)) {
        json_response(['error' => 'Upload URL is invalid, expired or used.'], 404);
    }
    $encoding = strtolower(trim($_SERVER['HTTP_CONTENT_ENCODING'] ?? 'identity'));
    if (!in_array($encoding, ['identity', 'gzip'], true)) {
        json_response(['error' => 'Use an uncompressed file or gzip.'], 415);
    }
    try {
        $stream = fopen('php://input', 'rb');
        if ($stream === false) {
            throw new DomainException('Could not read the upload.', 400);
        }
        try {
            $content = decode_note_upload($stream, $encoding, note_upload_limit());
        } finally {
            fclose($stream);
        }
    } catch (DomainException $e) {
        json_response(['error' => $e->getMessage()], $e->getCode());
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $grant = note_upload_grant($hash, $slug, lock: true);
        if (!$grant) {
            $pdo->rollBack();
            json_response(['error' => 'Upload URL is invalid, expired or used.'], 404);
        }
        $options = json_decode($grant['options'], true, flags: JSON_THROW_ON_ERROR);
        $format = NoteFormat::tryFrom($options['format'] ?? '');
        $visibility = Visibility::tryFrom($options['visibility'] ?? '');
        $metadata = array_intersect_key($options, ['collection' => true]) + ['token_name' => $grant['token_name']];
        $owner = (int) $grant['user_id'];
        [$note, $error] = $slug === null
            ? create_note($owner, $options['title'], $content, null, $format, $visibility, $metadata)
            : update_note($owner, $slug, $options['title'], $content, null, $format, $visibility, $metadata);
        if ($error || !$note) {
            $pdo->rollBack();
            json_response(['error' => $error ?? 'Upload could not be stored.'], 422);
        }
        $pdo->prepare('DELETE FROM note_uploads WHERE token_hash = ?')->execute([$hash]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    json_response(note_summary($note) + ['sha256' => hash('sha256', $note['content'])], $slug === null ? 201 : 200);
}
