--TEST--
Phar version 2: a changed byte anywhere is found
--EXTENSIONS--
phar
--SKIPIF--
<?php if (!Phar::canCompress(Phar::ZSTD)) die('skip needs --with-phar-zstd'); ?>
--INI--
phar.readonly=0
--FILE--
<?php
$file = __DIR__ . '/corrupt.phar';
$phar = new Phar($file);
$phar['a.php'] = "<?php return 1;";
$phar['b.txt'] = 'text';
$phar->setStub("<?php __HALT_COMPILER();");
$phar->compressFiles(Phar::ZSTD);
unset($phar);
$good = file_get_contents($file);
$errors = [];
$read = function (string $data, string $i) use (&$errors) {
    $i .= ini_get('phar.readonly');
    /* a new name, because an archive stays open during a request */
    file_put_contents($name = __DIR__ . "/corrupt$i.phar", $data);
    try {
        $phar = new Phar($name);
        foreach (['a.php' => '<?php return 1;', 'b.txt' => 'text'] as $entry => $contents) {
            $got = @file_get_contents("phar://$name/$entry");
            if ($got === false || $got === '') {
                $errors['block'] = true;
            } elseif ($got !== $contents) {
                echo "wrong contents, byte $i\n";
            } elseif ($entry === 'b.txt' && !isset($errors[$i])) {
                return $phar->getVersion();
            }
            if ($got === false || $got === '') $errors[$i] = true;
        }
    } catch (UnexpectedValueException | PharException $e) {
        $errors[preg_replace('~".*?"~', '"x"', $e->getMessage())] = true;
    } finally {
        unlink($name);
    }
};
foreach (['0', '1'] as $readonly) { /* with 1, the index is kept and blocks are unpacked later */
ini_set('phar.readonly', $readonly);
var_dump($read($good, 99999));
for ($i = 0; $i < strlen($good); $i++) {
    $bad = $good;
    $bad[$i] = chr(ord($bad[$i]) ^ 1);
    if ($read($bad, $i)) echo "not found: byte $i\n";
}
for ($i = 1; $i < strlen($good); $i++) {
    if ($read(substr($good, 0, $i), 10000 + $i)) echo "not found: length $i\n";
}
}
$errors = array_filter(array_keys($errors), is_string(...));
sort($errors);
print_r($errors);
?>
--CLEAN--
<?php @unlink(__DIR__ . '/corrupt.phar'); ?>
--EXPECTF--
string(5) "2.0.0"
string(5) "2.0.0"
Array
(
%a
)
