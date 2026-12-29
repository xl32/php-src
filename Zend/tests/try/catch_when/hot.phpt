--TEST--
catch guard: hot loop (JIT)
--FILE--
<?php
function f(int $i) { try { if ($i % 3 === 0) throw new RuntimeException("r", $i); return 1; } catch (RuntimeException $e) when ($e->getCode() % 2 === 0) { return 10; } catch (RuntimeException $e) { return 100; } }
$s = 0; for ($i = 0; $i < 6000; $i++) $s += f($i); echo $s, "\n";
?>
--EXPECT--
114000
