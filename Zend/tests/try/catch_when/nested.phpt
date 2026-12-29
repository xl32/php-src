--TEST--
catch guard: try/catch and closures inside a guard
--FILE--
<?php
function inner() { try { throw new Exception("i"); } catch (Exception) when (false) {} catch (Exception $e) { return $e->getMessage() === "i"; } }
$limit = 5;
try { throw new Exception("x", 5); }
catch (Exception $e) when (inner() && (fn() => $e->getCode() === $limit)()) { echo "ok\n"; }
?>
--EXPECT--
ok
