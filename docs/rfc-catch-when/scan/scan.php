<?php
// Usage: php scan.php <shard> <shards>   Reads file list from /work/files.txt, prints JSON lines.
require '/work/parser/vendor/autoload.php';
use PhpParser\Node; use PhpParser\Node\Stmt; use PhpParser\Node\Expr;
ini_set('memory_limit', '1G');
[$_, $k, $n] = $argv;
$parser = (new PhpParser\ParserFactory)->createForNewestSupportedVersion();
$finder = new PhpParser\NodeFinder;
$isRethrow = fn($s, $v) => $s instanceof Stmt\Expression && $s->expr instanceof Expr\Throw_ && $s->expr->expr instanceof Expr\Variable && $s->expr->expr->name === $v;
$endsRethrow = fn(array $st, $v) => $st && $isRethrow(end($st), $v);
$leaves = fn(array $st) => $st && (($l = end($st)) instanceof Stmt\Return_ || $l instanceof Stmt\Continue_ || $l instanceof Stmt\Break_);
$uses = fn($cond, $v) => (bool)$finder->findFirst($cond, fn($x) => $x instanceof Expr\Variable && $x->name === $v);
$t = ['files' => 0, 'errors' => 0, 'catch' => 0];
foreach (file('/work/files.txt', FILE_IGNORE_NEW_LINES) as $i => $f) {
    if ($i % $n != $k) continue;
    try { $ast = $parser->parse(file_get_contents($f)); } catch (Throwable) { $t['errors']++; continue; }
    $t['files']++;
    foreach ($finder->findInstanceOf($ast, Stmt\TryCatch::class) as $try) foreach ($try->catches as $ci => $c) {
        $t['catch']++;
        if (!$c->var) continue;
        $v = $c->var->name;
        $b = array_values(array_filter($c->stmts, fn($s) => !$s instanceof Stmt\Nop));
        if (!$b) continue;
        $kind = $cond = null;
        // A: if (cond) { throw $e; } ...handle      (only a rethrow in the branch)
        if ($b[0] instanceof Stmt\If_ && !$b[0]->else && !$b[0]->elseifs && count($b[0]->stmts) == 1 && $isRethrow($b[0]->stmts[0], $v)) { $kind = 'A'; $cond = $b[0]->cond; }
        // B: if (cond) { ...; return|continue|break; } throw $e;   and nothing else
        elseif (count($b) == 2 && $b[0] instanceof Stmt\If_ && !$b[0]->else && !$b[0]->elseifs && $leaves($b[0]->stmts) && $isRethrow($b[1], $v)) { $kind = 'B'; $cond = $b[0]->cond; }
        // C: if (cond) {...} else { throw $e; }  as the whole body, either way round
        elseif (count($b) == 1 && $b[0] instanceof Stmt\If_ && $b[0]->else && !$b[0]->elseifs
            && ((count($b[0]->stmts) == 1 && $isRethrow($b[0]->stmts[0], $v)) || (count($b[0]->else->stmts) == 1 && $isRethrow($b[0]->else->stmts[0], $v)))) { $kind = 'C'; $cond = $b[0]->cond; }
        if ($kind) echo json_encode(['f' => substr($f, 13), 'l' => $c->getStartLine(), 'k' => $kind, 'e' => $uses($cond, $v), 'sib' => $ci + 1 < count($try->catches)], JSON_UNESCAPED_SLASHES), "\n";
    }
}
echo json_encode(['T' => $t]), "\n";
