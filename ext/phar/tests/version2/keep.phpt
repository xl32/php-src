--TEST--
Phar version 2: the index stays in memory between requests until the file changes
--EXTENSIONS--
phar
--SKIPIF--
<?php
if (!Phar::canCompress(Phar::ZSTD)) die('skip needs --with-phar-zstd');
include __DIR__ . '/../../../../sapi/cli/tests/skipif.inc';
?>
--INI--
phar.readonly=0
--FILE--
<?php
include __DIR__ . '/../../../../sapi/cli/tests/php_cli_server.inc';
$file = __DIR__ . '/keep.phar';
function make(string $contents): void {
    global $file;
    $tmp = __DIR__ . '/keep' . strlen($contents) . '.tmp.phar';
    $phar = new Phar($tmp, 0, 'keep.phar');
    for ($i = 0; $i < 100; $i++) $phar->startBuffering() ?? $phar["dir/$i.php"] = "<?php return '$contents$i';";
    $phar->setMetadata(['made' => $contents]);
    $phar['dir/1.php']->setMetadata($contents);
    $phar->stopBuffering();
    $phar->compressFiles(Phar::ZSTD);
    unset($phar);
    copy($tmp, "$file.new");
    Phar::unlinkArchive($tmp);
    rename("$file.new", $file);
}
make('one');
php_cli_server_start('$file = ' . var_export($file, true) . ';' . <<<'PHP'
$q = $_GET['do'] ?? '';
if ($q === 'mount') {
    /* changes a copy, which the next request does not see */
    file_exists("phar://$file/dir"); /* opens the archive */
    Phar::mount("phar://$file/dir/mounted.php", __FILE__);
    echo file_exists("phar://$file/dir/mounted.php") ? 'mounted ' : 'not mounted ';
}
echo include "phar://$file/dir/1.php", ' ', include "phar://$file/dir/2.php", ' ', count(scandir("phar://$file/dir")), ' ';
$phar = new Phar($file);
$second = new Phar($file);
echo $phar->getMetadata()['made'], ' ', $phar['dir/1.php']->getMetadata(), ' ', $phar->getAlias(), ' ', $phar['dir/3.php']->getCRC32() === crc32($phar['dir/3.php']->getContent()) ? 'ok' : 'crc', ' ';
echo file_get_contents('phar://keep.phar/dir/99.php'), "\n";
if ($q === 'unlink') {
    try { Phar::unlinkArchive($file); } catch (PharException $e) { echo strstr($e->getMessage(), 'has open'), "\n"; }
    unset($phar, $second);
    var_dump(Phar::unlinkArchive($file), file_exists($file), @file_get_contents("phar://$file/dir/1.php"));
}
PHP, 'index.php', ['-d', 'phar.readonly=1', '-d', 'opcache.enable=0']);
$get = fn($do = '') => print(file_get_contents('http://' . PHP_CLI_SERVER_ADDRESS . "/?do=$do"));
for ($i = 0; $i < 3; $i++) $get();
make('second');
for ($i = 0; $i < 3; $i++) $get();
$get('mount');
$get();
$get('unlink');
make('third');
$get();
?>
--CLEAN--
<?php array_map(unlink(...), glob(__DIR__ . '/keep*.{phar,tmp,new}', GLOB_BRACE)); ?>
--EXPECT--
one1 one2 100 one one keep.phar ok <?php return 'one99';
one1 one2 100 one one keep.phar ok <?php return 'one99';
one1 one2 100 one one keep.phar ok <?php return 'one99';
second1 second2 100 second second keep.phar ok <?php return 'second99';
second1 second2 100 second second keep.phar ok <?php return 'second99';
second1 second2 100 second second keep.phar ok <?php return 'second99';
mounted second1 second2 101 second second keep.phar ok <?php return 'second99';
second1 second2 100 second second keep.phar ok <?php return 'second99';
second1 second2 100 second second keep.phar ok <?php return 'second99';
has open file handles or objects.  fclose() all file handles, and unset() all objects prior to calling unlinkArchive()
bool(true)
bool(false)
bool(false)
third1 third2 100 third third keep.phar ok <?php return 'third99';
