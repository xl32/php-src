--TEST--
Phar::stripComments()
--EXTENSIONS--
phar
tokenizer
--INI--
phar.readonly=0
--FILE--
<?php
$file = __DIR__ . '/strip.phar';
$files = [
    'a.php' => <<<'PHP'
    <?php
    /**
     * Doc comment
     */
    #[Attribute]   # hash
    class A { /* block */ const X = "// no comment";
    \t// line ?>
    text /* not PHP */ <?= A::X // end ?>

    <?php
        echo <<<X
            /* heredoc */ {$a /* in it */ }
          X;
        $b/**/=/**/1;
        }
    PHP,
    'run' => "#!/usr/bin/env php\n<?php\n// comment\necho __LINE__;",
    'crlf.php' => "<?php\r\n// one\r\n\r\necho __LINE__; // two\r\n",
    'halt.php' => "<?php /* stays */ echo __COMPILER_HALT_OFFSET__; __halt_compiler();data",
    'broken.php' => "<?php /* never closed",
    'text.txt' => "// text <?php // text",
];
function tokens(string $code, bool $docs): array {
    $r = [];
    foreach (PhpToken::tokenize($code) as $t) {
        if (!$t->is([T_WHITESPACE, T_COMMENT, $docs ? T_WHITESPACE : T_DOC_COMMENT])) $r[] = [$t->id, $t->text, $t->line];
    }
    return $r;
}
$phar = new Phar($file);
foreach ([true, false] as $docs) {
    foreach ($files as $name => $code) $phar[$name] = $code;
    $phar->stripComments(keepDocComments: $docs);
    foreach (['a.php', 'crlf.php', 'broken.php'] as $name) {
        var_dump(tokens($files[$name], $docs) === tokens($phar[$name]->getContent(), $docs));
    }
    var_dump(str_contains($phar['a.php']->getContent(), 'Doc comment'), str_contains($phar['a.php']->getContent(), 'block'));
}
echo $phar['a.php']->getContent(), "\n";
echo json_encode($phar['run']->getContent()), "\n";
echo json_encode($phar['crlf.php']->getContent()), "\n";
var_dump($phar['halt.php']->getContent() === $files['halt.php'], $phar['text.txt']->getContent() === $files['text.txt']);
include "phar://$file/run";
?>
--CLEAN--
<?php @unlink(__DIR__ . '/strip.phar'); ?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
bool(false)
bool(true)
bool(true)
bool(true)
bool(false)
bool(false)
<?php



#[Attribute]  
class A {   const X = "// no comment";
\t ?>
text /* not PHP */ <?= A::X  ?>

<?php
 echo <<<X
        /* heredoc */ {$a   }
      X;
$b = 1;
}
"<?php\n\n \necho __LINE__;"
"<?php\r\n \n\necho __LINE__;  \n"
bool(true)
bool(true)
4
