--TEST--
Phar version 2: an index with a valid signature is still checked
--EXTENSIONS--
phar
--SKIPIF--
<?php if (!Phar::canCompress(Phar::ZSTD)) die('skip needs --with-phar-zstd'); ?>
--FILE--
<?php
/* a zstd frame that is not compressed */
function frame(string $s): string {
    return "\x28\xb5\x2f\xfd\xa0" . pack('V', strlen($s)) . substr(pack('V', strlen($s) << 3 | 1), 0, 3) . $s;
}
function str(string $s): string {
    return pack('V', strlen($s)) . $s;
}
/* files: name => [block, size, position in the metadata] */
function archive(array $files, array $change = []): string {
    $names = $change['names'] ?? implode('', array_map(fn($n) => "$n\0", array_keys($files)));
    $metadata = $change['metadata'] ?? str(serialize('m'));
    $block = frame('<?php return 1;<?php return 2;');
    $index = str('') . str('') . pack('VVV', 1, strlen($block), 30) . hash('sha256', $block, true)
        . pack('VVV', $change['files'] ?? count($files), $change['names_size'] ?? strlen($names), strlen($metadata))
        . pack('V*', ...array_column($files, 0), ...array_column($files, 1), ...array_fill(0, count($files), 1000000000), ...array_fill(0, count($files), 0644), ...array_column($files, 2))
        . $names . $metadata . ($change['end'] ?? '');
    $header = pack('V', 0) . "\x20\x00" . pack('VV', 0, strlen($index)) . frame($index);
    $data = "<?php __HALT_COMPILER(); ?>\r\n" . pack('V', strlen($header)) . $header;
    return $data . pack('V', Phar::SHA256) . str(hash('sha256', $data, true)) . $block;
}
$good = ['a.php' => [0, 15, 1], 'a/' => [0, 0, 0], 'a/b.php' => [0, 15, 0], 'empty' => [0, 0, 0]];
$tests = [
    'good' => [$good],
    'no files, but a block' => [[]],
    'not sorted' => [['a/' => [0, 0, 0], 'a.php' => [0, 15, 0], 'b' => [0, 15, 0]]],
    'two equal names' => [$good, ['names' => "a.php\0a.php\0a/b.php\0empty\0"]],
    'file and directory' => [['a' => [0, 15, 0], 'a.php' => [0, 15, 0], 'a/' => [0, 0, 0]]],
    'empty name' => [['' => [0, 15, 0], 'b' => [0, 15, 0]]],
    'name "/"' => [['/' => [0, 0, 0], 'b' => [0, 30, 0]]],
    'last name without zero' => [$good, ['names' => "a.php\0a/\0a/b.php\0empty"]],
    'more names than files' => [$good, ['names' => "a.php\0a/\0a/b.php\0empty\0f\0"]],
    'fewer names than files' => [$good, ['names' => "a.php\0a/\0a/b.php\0"]],
    'more files than the index has' => [$good, ['files' => 0x40000000]],
    'names larger than the index' => [$good, ['names_size' => 0xffffffff]],
    'something behind the index' => [$good, ['end' => 'x']],
    'block that does not exist' => [['a' => [1, 15, 0], 'b' => [0, 15, 0]]],
    'file larger than its block' => [['a' => [0, 15, 0], 'b' => [0, 16, 0]]],
    'block with unused bytes' => [['a' => [0, 15, 0], 'b' => [0, 14, 0]]],
    'directory with contents' => [['a/' => [0, 15, 0], 'b' => [0, 15, 0]]],
    'metadata out of range' => [['a' => [0, 30, 10]]],
    'metadata too long' => [['a' => [0, 30, 1]], ['metadata' => "\xff\xff\xff\xffx"]],
    'metadata without a length' => [['a' => [0, 30, 1]], ['metadata' => 'x']],
];
foreach ($tests as $name => $args) {
    $file = __DIR__ . '/index' . md5($name) . '.phar';
    file_put_contents($file, archive(...$args));
    try {
        $phar = new Phar($file);
        echo $name, ': ', count($phar), ' files', $phar['a.php']->getMetadata() === 'm' ? '' : ' without metadata', "\n";
        var_dump(include "phar://$file/a.php", include "phar://$file/a/b.php", is_dir("phar://$file/a"), is_file("phar://$file/a"), file_exists("phar://$file/a.php/"), file_exists("phar://$file/b"), filesize("phar://$file/empty"), scandir("phar://$file/"));
    } catch (UnexpectedValueException $e) {
        echo $name, ': ', str_contains($e->getMessage(), 'internal corruption') ? 'refused' : $e->getMessage(), "\n";
    }
}
?>
--CLEAN--
<?php array_map(unlink(...), glob(__DIR__ . '/index*.phar')); ?>
--EXPECT--
good: 4 files
int(1)
int(2)
bool(true)
bool(false)
bool(true)
bool(false)
int(0)
array(3) {
  [0]=>
  string(1) "a"
  [1]=>
  string(5) "a.php"
  [2]=>
  string(5) "empty"
}
no files, but a block: refused
not sorted: refused
two equal names: refused
file and directory: refused
empty name: refused
name "/": refused
last name without zero: refused
more names than files: refused
fewer names than files: refused
more files than the index has: refused
names larger than the index: refused
something behind the index: refused
block that does not exist: refused
file larger than its block: refused
block with unused bytes: refused
directory with contents: refused
metadata out of range: refused
metadata too long: refused
metadata without a length: refused
