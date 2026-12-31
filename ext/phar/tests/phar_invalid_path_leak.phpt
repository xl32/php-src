--TEST--
Phar: the error message for an invalid path is freed
--EXTENSIONS--
phar
--INI--
phar.readonly=0
--FILE--
<?php
$file = __DIR__ . '/phar_invalid_path_leak.phar';
$phar = new Phar($file);
$phar['a'] = 'a';

try {
    $phar["x\x01"];
} catch (BadMethodCallException $e) {
    echo json_encode($e->getMessage()), "\n";
}
foreach (["x\x01", '.phar/stub.php'] as $path) {
    try {
        new PharFileInfo("phar://$file/$path");
    } catch (RuntimeException $e) {
        echo json_encode(strstr($e->getMessage(), 'phar error')), "\n";
    }
}
?>
--CLEAN--
<?php @unlink(__DIR__ . '/phar_invalid_path_leak.phar'); ?>
--EXPECT--
"Entry x\u0001 does not exist, phar error: invalid path \"x\u0001\" contains illegal character"
"phar error: invalid path \"\/x\u0001\" contains illegal character"
"phar error: cannot directly access magic \".phar\" directory or files within it"
