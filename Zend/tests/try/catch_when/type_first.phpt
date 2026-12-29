--TEST--
catch guard: only evaluated when the type matches, in order, once
--FILE--
<?php
function g($n, $r) { echo "guard $n\n"; return $r; }
try { throw new RuntimeException; }
catch (LogicException $e) when (g(1, true)) { echo "no\n"; }
catch (LogicException|RuntimeException $e) when (g(2, 0)) { echo "no\n"; }
catch (Exception) when (g(3, "yes")) { echo "body\n"; }
catch (Exception $e) when (g(4, true)) { echo "no\n"; }
?>
--EXPECT--
guard 2
guard 3
body
