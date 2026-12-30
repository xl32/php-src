<?php // usage: php scan.php CORPUS   counts realpath()/glob()/getRealPath() calls that a PHAR breaks
ini_set('memory_limit', '2G'); $root = $argv[1]; $n = []; $pk = []; $list = [];
$add = function ($k, $p, $where) use (&$n, &$pk, &$list) { $n[$k] = ($n[$k] ?? 0) + 1; $pk[$k][$p] = 1; $list[$k][] = $where; };
$files = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getExtension() !== 'php') continue;
    $path = $f->getPathname(); $rel = substr($path, strlen($root) + 1); $files++;
    if (preg_match('~/(tests?|fixtures|stubs|examples?)/~i', $rel)) continue;
    $src = file_get_contents($path);
    if (!preg_match('~realpath|glob\s*\(~i', $src)) continue;
    $p = strtok($rel, '/'); $t = array_values(array_filter(PhpToken::tokenize($src), fn($x) => !$x->isIgnorable()));
    foreach ($t as $i => $x) {
        $name = strtolower(ltrim($x->text, '\\'));
        if (!in_array($name, ['realpath', 'glob', 'getrealpath'], true) || ($t[$i + 1]->text ?? '') !== '(') continue;
        $prev = $t[$i - 1]->text ?? ''; $method = in_array($prev, ['->', '?->'], true);
        if (($name === 'getrealpath') !== $method || in_array(strtolower($prev), ['function', '::', 'new'], true)) continue;
        for ($d = 0, $j = $i + 1, $arg = ''; isset($t[$j]); $j++) { if ($t[$j]->text === '(') $d++; if ($t[$j]->text === ')' && --$d === 0) break; $arg .= $t[$j]->text; }
        $w = "$rel:{$x->line}"; $add($name, $p, $w);
        if ($name === 'getrealpath') continue;
        if (preg_match('~__DIR__|__FILE__~', $arg)) $add("$name(own code)", $p, $w);
        $next = $t[$j + 1]->text ?? '';
        if ($name === 'realpath' && ($next === '?' || $next === '?:')) $add('realpath with ?: fallback', $p, $w);
    }
    if (str_contains(strtolower($src), 'phar://') ) { $L = explode("\n", $src); foreach ($L as $i => $l) if (stripos($l, 'phar://') !== false && preg_match('~realpath|glob\s*\(~i', implode("\n", array_slice($L, max(0, $i - 6), 13)))) { $add('phar:// near realpath/glob', $p, "$rel:" . ($i + 1) . ' ' . trim(substr($l, 0, 140))); } }
}
echo "files $files\n"; foreach ($n as $k => $v) printf("%-30s calls %5d packages %4d\n", $k, $v, count($pk[$k]));
echo implode("\n", $list['phar:// near realpath/glob'] ?? []), "\n"; file_put_contents('/work/list.json', json_encode($list, JSON_PRETTY_PRINT));
