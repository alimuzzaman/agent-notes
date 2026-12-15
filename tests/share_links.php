<?php

// Share-link rules that don't need a database: token strength, what gets stored, TTL bounds, and the
// cookie that replaces the token after the first visit. Run: php tests/share_links.php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$failed = 0;
$fail = function (string $why) use (&$failed): void {
    $failed++;
    echo "FAIL: $why\n";
};

[$token, $hash] = new_share_token();
strlen(base64_decode(strtr($token, '-_', '+/'), true) ?: '') >= 16 || $fail('token carries under 128 bits');
preg_match('/^[A-Za-z0-9_-]+$/', $token) || $fail('token is not URL-safe');
$hash === hash('sha256', $token) || $fail('stored hash is not sha256(token)');
str_contains($hash, $token) && $fail('hash contains the token');
[$token2] = new_share_token();
$token !== $token2 || $fail('two tokens are equal');

// TTL: default 7 days, max 30, both configurable; out-of-range is an error, not a silent clamp.
share_ttl_hours(null) === [168, null] || $fail('default TTL is not 168 hours');
share_ttl_hours(720) === [720, null] || $fail('30 days refused');
share_ttl_hours(721)[1] !== null || $fail('over 30 days accepted');
share_ttl_hours(0)[1] !== null || $fail('zero TTL accepted');
$_ENV['SHARE_LINK_TTL_DEFAULT_HOURS'] = '24';
$_ENV['SHARE_LINK_TTL_MAX_HOURS'] = '48';
share_ttl_hours(null) === [24, null] || $fail('SHARE_LINK_TTL_DEFAULT_HOURS ignored');
share_ttl_hours(49)[1] !== null || $fail('SHARE_LINK_TTL_MAX_HOURS ignored');
// The dashboard always offers the default lifetime, or its "No expiry" option would be preselected.
share_ttl_choices() === [24 => '1 day'] || $fail('choices over the maximum offered');
$_ENV['SHARE_LINK_TTL_MAX_HOURS'] = '12';
share_ttl_choices() === [12 => '12 hours'] || $fail('a maximum under a day leaves no lifetime to choose');
unset($_ENV['SHARE_LINK_TTL_DEFAULT_HOURS'], $_ENV['SHARE_LINK_TTL_MAX_HOURS']);
share_ttl_choices() === [24 => '1 day', 168 => '7 days', 720 => '30 days'] || $fail('default choices changed');

// The cookie: one note's path, unreadable to scripts, short-lived, never longer than the link.
$_ENV['PUBLIC_URL'] = 'https://share.example.test';
$now = time();
$o = share_cookie_options('AbCd1234', $now + 7 * 86400);
$o['path'] === '/n/AbCd1234' || $fail('cookie path is not the note path');
$o['httponly'] === true || $fail('cookie readable by scripts');
$o['secure'] === true || $fail('cookie not Secure on an https public host');
isset($o['domain']) && $fail('cookie has a Domain attribute (must be host-only)');
$o['expires'] <= $now + 12 * 3600 + 5 || $fail('cookie outlives SHARE_COOKIE_TTL_HOURS (12h default)');
share_cookie_options('AbCd1234', $now + 600)['expires'] <= $now + 600 || $fail('cookie outlives its link');

// Collection links: href/src attributes pointing at app note URLs move to the public host; scripts, other
// attributes and text stay as written.
$_ENV['APP_URL'] = 'https://notes.example.test';
$_ENV['PUBLIC_URL'] = 'https://share.example.test';
$rewrites = [
    '<a href="https://notes.example.test/n/Ab1">x</a>' => '<a href="https://share.example.test/n/Ab1">x</a>',
    "<img src='https://notes.example.test/n/Ab1/assets/f.png'>" => "<img src='https://share.example.test/n/Ab1/assets/f.png'>",
    '<a class="s" HREF = " https://notes.example.test/n/Ab1">' => '<a class="s" HREF = "https://share.example.test/n/Ab1">',
    "<a\nhref=https://notes.example.test/n/Ab1>" => "<a\nhref=https://share.example.test/n/Ab1>",
    '<a href="https://notes.example.test/dashboard">https://notes.example.test/n/Ab1</a>' => '<a href="https://notes.example.test/dashboard">https://notes.example.test/n/Ab1</a>',
    '<a data-href="https://notes.example.test/n/Ab1" srcset="https://notes.example.test/n/Ab1">' => '<a data-href="https://notes.example.test/n/Ab1" srcset="https://notes.example.test/n/Ab1">',
    '<script>const u = " href=https://notes.example.test/n/Ab1"; el.src="https://notes.example.test/n/Ab1";</script><a href="https://notes.example.test/n/C">'
        => '<script>const u = " href=https://notes.example.test/n/Ab1"; el.src="https://notes.example.test/n/Ab1";</script><a href="https://share.example.test/n/C">',
    '<a onclick="let link = \' href=https://notes.example.test/n/Ab1\'" href="https://notes.example.test/n/C">'
        => '<a onclick="let link = \' href=https://notes.example.test/n/Ab1\'" href="https://share.example.test/n/C">',
    '<!-- <a href="https://notes.example.test/n/Ab1"> --> text href=https://notes.example.test/n/Ab1'
        => '<!-- <a href="https://notes.example.test/n/Ab1"> --> text href=https://notes.example.test/n/Ab1',
    '<script src="https://notes.example.test/n/Ab1">let tag = \'<a href="https://notes.example.test/n/C">\';</script>'
        => '<script src="https://share.example.test/n/Ab1">let tag = \'<a href="https://notes.example.test/n/C">\';</script>',
    '<textarea><a href="https://notes.example.test/n/Ab1"></textarea><a href="https://notes.example.test/n/C">'
        => '<textarea><a href="https://notes.example.test/n/Ab1"></textarea><a href="https://share.example.test/n/C">',
];
foreach ($rewrites as $in => $want) {
    ($got = share_public_links($in)) === $want || $fail("collection links: rewrote " . json_encode($in) . ' to ' . json_encode($got));
}
// The key names the cookie and the index: owner-qualified, opaque, stable.
$key = collection_share_key(1, 'research');
preg_match('/^[0-9a-f]{32}$/D', $key) || $fail('collection key is not 32 hex characters');
$key === collection_share_key(1, 'research') || $fail('collection key is not stable');
$key !== collection_share_key(2, 'research') || $fail('two owners share a collection key');
str_contains($key, 'research') && $fail('collection key carries the name');
collection_share_cookie($key) === 'an_cshare_' . $key || $fail('collection cookie name changed');
unset($_ENV['APP_URL'], $_ENV['PUBLIC_URL']);

echo $failed === 0 ? "share_links: 256-bit tokens, hash-only storage, bounded TTL, path-scoped cookie\n" : "share_links: $failed failing\n";
exit($failed === 0 ? 0 : 1);
