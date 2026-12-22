<?php

// The parts of the notes export that need no database: entry names cannot collide or leave the archive,
// and no title can break out of its metadata. Also pins the shutdown notice off unless asked for, and
// out of the Docker setup. tests/notes_library.php covers who gets which notes.
// Run: php tests/notes_export.php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$failed = 0;
$fail = function (string $why) use (&$failed): void {
    $failed++;
    echo "FAIL: $why\n";
};
foreach (['FEATURE_HTML_NOTES', 'FEATURE_VISIBILITY', 'PUBLIC_URL', 'SHUTDOWN_NOTICE', 'SHUTDOWN_DATE'] as $k) {
    unset($_ENV[$k]);
}
$note = ['slug' => 'AbCd1234', 'title' => 'T', 'filename' => 'report', 'content' => '<p>x</p>', 'size_bytes' => 8,
    'views' => 3, 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-02 11:00:00', 'format' => 'html'];

$used = [];
export_entry_name($note, $used) === 'report.md' || $fail('flags off: an html row must export as markdown');
$_ENV['FEATURE_HTML_NOTES'] = 'true';
export_entry_name($note, $used) === 'report.html' || $fail('html note does not get .html');
export_entry_name($note, $used) === 'report-AbCd1234.html' || $fail('a taken name does not get the slug');
export_entry_name($note, $used) === 'report-AbCd1234-2.html' || $fail('a name taken twice does not get a number');
$name = export_entry_name(['filename' => '../../etc/passwd', 'slug' => '../x'] + $note, $used);
str_contains($name, '/') || str_contains($name, '..') ? $fail("entry name can leave the archive: $name") : null;

$html = export_note_html(['title' => '--> <script>alert(1)</script>', 'visibility' => 'public', 'collection' => null] + $note);
str_starts_with($html, "<p>x</p>\n<!--\n") || $fail('html note is not exported document first');
substr_count($html, '-->') === 1 && !str_contains($html, '<script>') || $fail('a title can end the metadata comment');
str_contains($html, "visibility: \"public\"\n") && !str_contains($html, 'collection') || $fail('optional metadata is wrong');

$md = export_note_markdown(['title' => "a\n---\n\"b\"", 'format' => 'markdown'] + $note);
substr_count($md, "\n---\n") === 1 && str_ends_with($md, "---\n\n<p>x</p>") || $fail('a title can end the front matter');

shutdown_notice() === null && shutdown_notice_for_agents() === null && shutdown_banner() === '' || $fail('shutdown notice is on by default');
foreach (['compose.yml', 'docker/entrypoint.sh', 'sandbox.hosting.yml'] as $file) {
    $path = __DIR__ . '/../' . $file;
    is_file($path) && str_contains(file_get_contents($path), 'SHUTDOWN') && $fail("$file passes the shutdown notice through");
}

echo $failed === 0 ? "notes_export: safe names, contained metadata, shutdown notice off\n" : "notes_export: $failed failing\n";
exit($failed === 0 ? 0 : 1);
