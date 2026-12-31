--TEST--
Phar version 2: every path gives the same answers as in version 1, whether it is the first or a later one
--EXTENSIONS--
phar
--SKIPIF--
<?php if (!Phar::canCompress(Phar::ZSTD)) die('skip needs --with-phar-zstd'); ?>
--FILE--
<?php
$old = __DIR__ . '/lookup1.phar';
$new = __DIR__ . '/lookup2.phar';
file_put_contents("$old.php", <<<'PHP'
<?php
[, $old, $new] = $argv;
$phar = new Phar($old);
foreach (['a.php', 'a/b.php', 'a/b/c.txt', 'a-b/x', 'a/é.php', 'zz', 'vendor/a/b/c/d.php', 'vendor/a.php'] as $name) {
    $phar[$name] = "<?php return '$name';";
}
$phar->addEmptyDir('empty');
$phar->addEmptyDir('a/empty/deep');
$phar['zz']->setMetadata(['x' => 1]);
unset($phar);
copy($old, $new);
(new Phar($new))->compressFiles(Phar::ZSTD);
PHP);
file_put_contents("$new.php", <<<'PHP'
<?php
[, $old, $new, $order] = $argv;
$paths = ['', '/', '.', '..', 'a', 'a/', 'a.php', 'a.php/', 'a.php/x', 'a/b', 'a/b.php', 'a/b/', 'a/b/c.txt', 'a/./b.php', 'a/b/../b.php', '//a//b.php', 'a-b', 'a-b/x', 'a-', 'A.php',
    'a/é.php', 'zz', 'zzz', 'z', 'empty', 'empty/', 'empty/x', 'a/empty', 'a/empty/deep', 'vendor', 'vendor/a', 'vendor/a/b/c', 'vendor/a/b/c/d.php', 'vendor/a/b/c/d', '.phar', '.phar/stub.php', "a\0"];
if ($order === 'reverse') $paths = array_reverse($paths);
$count = 0;
foreach ($paths as $path) {
    $r = [];
    foreach ([$old, $new] as $i => $file) {
        foreach (['file_exists', 'is_file', 'is_dir', 'filesize', 'fileperms', 'filetype', 'file_get_contents', $order === 'scandir' ? 'scandir' : 'is_link'] as $function) {
            try {
                $r[$i][$function] = @$function("phar://$file/$path");
            } catch (ValueError $e) {
                $r[$i][$function] = 'ValueError';
            }
        }
    }
    if ($r[0] !== $r[1]) {
        echo json_encode([$order, $path, $r]), "\n";
    }
    $count += $r[1]['file_exists'] === true;
}
$list = fn($file) => array_map(fn($f) => [substr($f, strlen("phar://$file")), $f->getMetadata(), $f->getCRC32()], array_values(array_filter(iterator_to_array(new RecursiveIteratorIterator(new Phar($file))), fn($f) => $f->isFile())));
echo $order, ': ', $count, ' exist, ', count(new Phar($new)), ' entries, list ', $list($old) == $list($new) ? 'ok' : 'different', "\n";
PHP);
$php = getenv('TEST_PHP_EXECUTABLE_ESCAPED') . ' -n ';
$args = ' ' . escapeshellarg($old) . ' ' . escapeshellarg($new) . ' ';
passthru("$php -d phar.readonly=0 " . escapeshellarg("$old.php") . $args);
foreach (['forward', 'reverse', 'scandir'] as $order) {
    foreach ([0, 1] as $readonly) {
        passthru("$php -d phar.readonly=$readonly " . escapeshellarg("$new.php") . $args . $order);
    }
}
?>
--CLEAN--
<?php array_map(unlink(...), glob(__DIR__ . '/lookup[12].phar*')); ?>
--EXPECT--
forward: 27 exist, 10 entries, list ok
forward: 27 exist, 10 entries, list ok
reverse: 27 exist, 10 entries, list ok
reverse: 27 exist, 10 entries, list ok
scandir: 27 exist, 10 entries, list ok
scandir: 27 exist, 10 entries, list ok
