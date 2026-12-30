--TEST--
glob() on phar:// paths
--EXTENSIONS--
phar
--INI--
phar.readonly=0
--FILE--
<?php
$archive = __DIR__ . '/glob_phar.phar';
$phar = new Phar($archive);
foreach (['index.php', 'config/app.php', 'config/db.php', 'config/.hidden.php', 'config/app.yaml', 'src/A/one.php', 'src/B/two.php'] as $file) {
    $phar[$file] = 'x';
}
$long = str_repeat('n', 300);
$phar["long/$long.php"] = 'x';
unset($phar);

$root = 'phar://' . $archive;
$show = fn($paths) => print(json_encode(is_array($paths) ? str_replace(["$root/", '\\'], ['', '/'], $paths) : $paths, JSON_UNESCAPED_SLASHES) . "\n");

$show(glob("$root/*"));
$show(glob("$root/config/*.php"));
$show(glob("$root/config/.*.php"));
$show(glob("$root/config/{db,app}.php", GLOB_BRACE));
$show(glob("$root/config/a[a-z]p.*"));
$show(glob("$root/src/*/*.php"));
$show(glob("$root/*", GLOB_ONLYDIR));
$show(glob("$root/*", GLOB_MARK));
$show(glob("$root/index.php"));
$show(glob("$root/none*"));
$show(glob("$root/none*", GLOB_NOCHECK));
var_dump(glob("$root/long/*") === ["$root/long/$long.php"]);

echo "Archive names are not expanded\n";
$show(glob('phar://' . __DIR__ . '/glob_pha*.phar/index.php'));
$show(glob('phar://' . __DIR__ . '/missing.phar/*'));

echo "GlobIterator and glob://\n";
$names = [];
foreach (new GlobIterator("$root/config/*.php") as $path => $file) {
    $names[] = "$path (" . $file->getSize() . ')';
}
$show($names);
var_dump(count(new GlobIterator("$root/src/*/*.php")));
$show(scandir("glob://$root/config/*.php"));

echo "Other wrappers are not affected\n";
$show(glob('nosuchwrapper://*'));
$show(glob('php://*'));
?>
--CLEAN--
<?php
@unlink(__DIR__ . '/glob_phar.phar');
?>
--EXPECT--
["config","index.php","long","src"]
["config/app.php","config/db.php"]
["config/.hidden.php"]
["config/db.php","config/app.php"]
["config/app.php","config/app.yaml"]
["src/A/one.php","src/B/two.php"]
["config","long","src"]
["config/","index.php","long/","src/"]
["index.php"]
[]
["none*"]
bool(true)
Archive names are not expanded
[]
[]
GlobIterator and glob://
["config/app.php (1)","config/db.php (1)"]
int(2)
["app.php","db.php"]
Other wrappers are not affected
[]
[]
