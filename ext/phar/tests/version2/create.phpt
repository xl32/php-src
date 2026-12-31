--TEST--
Phar version 2: create, read and change an archive
--EXTENSIONS--
phar
--SKIPIF--
<?php if (!Phar::canCompress(Phar::ZSTD)) die('skip needs --with-phar-zstd'); ?>
--INI--
phar.readonly=0
phar.require_hash=1
--FILE--
<?php
$file = __DIR__ . '/create.phar';
$files = ['empty.txt' => '', 'image.bin' => random_bytes(300000), 'index.php' => "<?php return __FILE__;\n"];
for ($i = 0; $i < 300; $i++) {
    $files["src/a$i/File.php"] = "<?php\nreturn '" . str_repeat("$i ", 500) . "';\n";
}

/* reads everything in a new process, which only has the file */
function check(string $file, array $files): void {
    file_put_contents("$file.json", json_encode(array_map(md5(...), $files)));
    $code = <<<'PHP'
    [, $file] = $argv;
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("phar://$file", FilesystemIterator::SKIP_DOTS)) as $path => $info) {
        $found[strtr(substr($path, strlen("phar://$file/")), '\\', '/')] = md5_file($path);
    }
    $expected = json_decode(file_get_contents("$file.json"), true);
    ksort($found); ksort($expected);
    $phar = new Phar($file);
    echo $phar->getVersion(), ' ', $phar->getSignature()['hash_type'], ' ', count($found), ' files ', $found === $expected ? 'ok' : 'DIFFERENT', "\n";
    foreach (['src/a7/File.php', 'image.bin', 'empty.txt'] as $name) {
        if (isset($phar[$name]) && $phar[$name]->getCRC32() !== crc32(file_get_contents("phar://$file/$name"))) echo "crc of $name\n";
    }
    PHP;
    passthru(getenv('TEST_PHP_EXECUTABLE_ESCAPED') . ' -n -r ' . escapeshellarg($code) . ' ' . escapeshellarg($file));
}

$phar = new Phar($file, 0, 'create.phar');
$phar->startBuffering();
foreach ($files as $name => $contents) {
    $phar[$name] = $contents;
}
$phar->addEmptyDir('empty');
$phar->setMetadata(['name' => 'test']);
$phar['index.php']->setMetadata([1, 2]);
$phar->stopBuffering();
$size = filesize($file);
$phar->compressFiles(Phar::ZSTD);
var_dump(filesize($file) < $size / 2, $phar['index.php']->isCompressed(Phar::ZSTD), is_dir("phar://$file/empty"));
var_dump((include "phar://$file/index.php") === "phar://$file/index.php");
check($file, $files);

echo "-- change\n";
$phar['new.php'] = $files['new.php'] = '<?php return 1;';
$phar['src/a5/File.php'] = $files['src/a5/File.php'] = '<?php return 2;';
unset($phar['src/a6/File.php'], $files['src/a6/File.php']);
$phar['src/a7/File.php']->chmod(0600);
check($file, $files);
unset($phar);

echo "-- copy, write into a file\n";
copy($file, $file2 = __DIR__ . '/create2.phar');
$phar = new Phar($file2);
printf("%o\n", $phar['src/a7/File.php']->getPerms() & 0777);
var_dump($phar->getMetadata(), $phar['index.php']->getMetadata());
$phar->copy('src/a8/File.php', 'copy.php');
$files['copy.php'] = $files['src/a8/File.php'];
$fp = fopen("phar://$file2/src/a9/File.php", 'r+');
fseek($fp, 0, SEEK_END);
fwrite($fp, '// end');
fclose($fp);
$files['src/a9/File.php'] .= '// end';
check($file2, $files);
try {
    $phar['index.php']->decompress();
} catch (BadMethodCallException $e) {
    echo $e->getMessage(), "\n";
}

echo "-- back to version 1\n";
$phar->decompressFiles();
echo $phar->getVersion(), "\n";
check($file2, $files);
$phar->compressFiles(Phar::ZSTD);
check($file2, $files);
$zip = $phar->convertToData(Phar::ZIP);
var_dump($zip['src/a9/File.php']->getContent() === $files['src/a9/File.php'], $zip['index.php']->isCompressed());
?>
--CLEAN--
<?php
array_map(unlink(...), glob(__DIR__ . '/create*.{phar,json,zip}', GLOB_BRACE));
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
2.0.0 SHA-256 303 files ok
-- change
2.0.0 SHA-256 303 files ok
-- copy, write into a file
600
array(1) {
  ["name"]=>
  string(4) "test"
}
array(2) {
  [0]=>
  int(1)
  [1]=>
  int(2)
}
2.0.0 SHA-256 304 files ok
Cannot change the compression of a single file, all files are compressed together with zstd
-- back to version 1
1.1.1
1.1.1 SHA-256 304 files ok
2.0.0 SHA-256 304 files ok
bool(true)
bool(false)
