--TEST--
realpath() on phar:// paths resolves symlinks to the archive and inside tar archives
--EXTENSIONS--
phar
--SKIPIF--
<?php if (PHP_OS_FAMILY === 'Windows') die('skip symlinks needed'); ?>
--FILE--
<?php
$dir = __DIR__ . '/realpath_symlink';
mkdir($dir);
$header = function (string $name, string $data, string $type, string $link = ''): string {
    $h = str_pad($name, 100, "\0") . "0000644\0" . "0000000\0" . "0000000\0" . sprintf("%011o\0", strlen($data)) . "00000000000\0"
        . '        ' . $type . str_pad($link, 100, "\0") . "ustar\0" . '00' . str_repeat("\0", 247);
    $h = substr_replace($h, sprintf("%06o\0 ", array_sum(unpack('C*', $h))), 148, 8);
    return $h . ($data === '' ? '' : str_pad($data, 512, "\0"));
};
file_put_contents("$dir/real.tar", $header('dir/target.txt', 'hello', '0') . $header('link.txt', '', '2', 'dir/target.txt')
    . $header('broken.txt', '', '2', 'missing.txt') . str_repeat("\0", 1024));
symlink("$dir/real.tar", "$dir/link.tar");

$show = fn($path) => var_dump(is_string($path) ? str_replace("phar://$dir/", '', $path) : $path);
$show(realpath("phar://$dir/link.tar/dir/target.txt"));
$show(realpath("phar://$dir/link.tar/link.txt"));
var_dump(file_get_contents(realpath("phar://$dir/link.tar/link.txt")));
$show(realpath("phar://$dir/link.tar/broken.txt"));
?>
--CLEAN--
<?php
$dir = __DIR__ . '/realpath_symlink';
@unlink("$dir/link.tar");
@unlink("$dir/real.tar");
@rmdir($dir);
?>
--EXPECT--
string(23) "real.tar/dir/target.txt"
string(23) "real.tar/dir/target.txt"
string(5) "hello"
bool(false)
