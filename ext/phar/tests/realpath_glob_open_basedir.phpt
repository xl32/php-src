--TEST--
realpath() and glob() on phar:// paths respect open_basedir
--EXTENSIONS--
phar
--INI--
phar.readonly=0
--FILE--
<?php
$dir = __DIR__ . '/realpath_glob_open_basedir';
mkdir("$dir/allowed", recursive: true);
foreach (["$dir/allowed/a.phar", "$dir/b.phar"] as $archive) {
    $phar = new Phar($archive);
    $phar['x.php'] = 'x';
    unset($phar);
}
copy("$dir/b.phar", "$dir/c.phar");
ini_set('open_basedir', "$dir/allowed");

var_dump(realpath("phar://$dir/allowed/a.phar/x.php") !== false, count(glob("phar://$dir/allowed/a.phar/*")));
var_dump(realpath("phar://$dir/c.phar/x.php"));
var_dump(glob("phar://$dir/c.phar/*"));
var_dump(glob("phar://$dir/c.phar/x.php"));
?>
--CLEAN--
<?php
$dir = __DIR__ . '/realpath_glob_open_basedir';
@unlink("$dir/allowed/a.phar");
@unlink("$dir/b.phar");
@unlink("$dir/c.phar");
@rmdir("$dir/allowed");
@rmdir($dir);
?>
--EXPECTF--
bool(true)
int(1)

Warning: realpath(): open_basedir restriction in effect. File(%sc.phar) is not within the allowed path(s): (%s) in %s on line %d

Warning: realpath(): open_basedir restriction in effect. File(%sc.phar/x.php) is not within the allowed path(s): (%s) in %s on line %d
bool(false)

Warning: glob(): open_basedir restriction in effect. File(%sc.phar) is not within the allowed path(s): (%s) in %s on line %d
array(0) {
}

Warning: glob(): open_basedir restriction in effect. File(%sc.phar) is not within the allowed path(s): (%s) in %s on line %d

Warning: glob(): open_basedir restriction in effect. File(%sc.phar/x.php) is not within the allowed path(s): (%s) in %s on line %d
array(0) {
}
