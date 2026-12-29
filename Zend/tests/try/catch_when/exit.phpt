--TEST--
catch guard: exit() inside a guard
--FILE--
<?php
try { throw new Exception("x"); } catch (Exception $e) when (exit("bye\n")) {} finally { echo "no\n"; }
?>
--EXPECT--
bye
