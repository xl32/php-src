--TEST--
catch guard: yield inside a guard, resumed and destroyed
--FILE--
<?php
function g() { try { throw new Exception("x"); } catch (Exception $e) when (yield "ask") { yield "body " . $e->getMessage(); } catch (Exception) { yield "second"; } }
$g = g(); echo $g->current(), "\n", $g->send(true), "\n";
$g = g(); $g->current(); echo $g->send(false), "\n";
$g = g(); $g->current(); unset($g); gc_collect_cycles(); echo "done\n";
?>
--EXPECT--
ask
body x
second
done
