<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="robots" content="noindex, nofollow">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($collection) ?></title>
<style>
:root{color-scheme:light dark}body{margin:0 auto;max-width:48rem;padding:1.5rem 1rem;font:16px/1.5 system-ui,sans-serif;overflow-wrap:anywhere}
ol{padding-left:1.4rem}li{margin:.45rem 0}small{color:GrayText}
</style>
</head>
<body>
<main>
    <h1><?= e($collection) ?></h1>
    <p><small>A read-only collection shared with you. <?= count($notes) ?> <?= count($notes) === 1 ? 'note' : 'notes' ?>.</small></p>
    <?php if (!$notes): ?><p>This collection is empty.</p><?php endif; ?>
    <ol>
    <?php foreach ($notes as $n): ?>
        <li>
            <a href="/n/<?= e($n['slug']) ?>"><?= e($n['title']) ?></a>
            <small> · <?= $n['format'] === NoteFormat::Html->value ? 'page' : 'note' ?> · <?= e(fmt_bytes((int) $n['size_bytes'])) ?> · updated <?= e(fmt_dt($n['updated_at'])) ?></small>
        </li>
    <?php endforeach; ?>
    </ol>
</main>
</body>
</html>
