--TEST--
realpath() and SplFileInfo::getRealPath() on phar:// paths
--EXTENSIONS--
phar
--INI--
phar.readonly=0
--FILE--
<?php
$archive = __DIR__ . '/realpath_phar.phar';
$phar = new Phar($archive);
$phar['index.php'] = '<?php return __FILE__;';
$phar['src/a.php'] = '<?php return __FILE__;';
$phar->addEmptyDir('empty');
unset($phar);

$root = 'phar://' . $archive;
$show = fn($path) => var_dump(is_string($path) ? str_replace(str_replace('\\', '/', __DIR__), '%DIR%', $path) : $path);

$show(realpath("$root/src/a.php"));
$show(realpath("$root/src/../src//./a.php"));
$show(realpath("$root/src"));
$show(realpath("$root/src/"));
$show(realpath("$root/empty"));
$show(realpath("$root/"));
$show(realpath($root));
$show(realpath('PHAR://' . $archive . '/index.php'));
var_dump(realpath("$root/src/a.php") === include "$root/src/a.php");

echo "Missing\n";
var_dump(realpath("$root/missing.php"));
var_dump(realpath("$root/sr"));
var_dump(realpath('phar://' . __DIR__ . '/missing.phar/a.php'));

echo "SplFileInfo\n";
$show((new SplFileInfo("$root/src/../index.php"))->getRealPath());
var_dump((new SplFileInfo("$root/missing.php"))->getRealPath());
$phar = new Phar($archive);
$show($phar['src/a.php']->getRealPath());

echo "Other wrappers are not affected\n";
var_dump(realpath('nosuchwrapper://x'), realpath('data:text/plain,x'), realpath('php://memory'), realpath('phar://'), realpath('phar:'));
?>
--CLEAN--
<?php
@unlink(__DIR__ . '/realpath_phar.phar');
?>
--EXPECT--
string(41) "phar://%DIR%/realpath_phar.phar/src/a.php"
string(41) "phar://%DIR%/realpath_phar.phar/src/a.php"
string(35) "phar://%DIR%/realpath_phar.phar/src"
string(35) "phar://%DIR%/realpath_phar.phar/src"
string(37) "phar://%DIR%/realpath_phar.phar/empty"
string(31) "phar://%DIR%/realpath_phar.phar"
string(31) "phar://%DIR%/realpath_phar.phar"
string(41) "phar://%DIR%/realpath_phar.phar/index.php"
bool(true)
Missing
bool(false)
bool(false)
bool(false)
SplFileInfo
string(41) "phar://%DIR%/realpath_phar.phar/index.php"
bool(false)
string(41) "phar://%DIR%/realpath_phar.phar/src/a.php"
Other wrappers are not affected
bool(false)
bool(false)
bool(false)
bool(false)
bool(false)
