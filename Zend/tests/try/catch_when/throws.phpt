--TEST--
catch guard: an exception thrown by the guard leaves the try statement and chains the original
--FILE--
<?php
try {
    try { throw new Exception("original"); }
    catch (Exception $e) when (throw new LogicException("guard")) { echo "no\n"; }
    catch (LogicException $e) { echo "sibling must not catch\n"; }
    finally { echo "finally\n"; }
} catch (LogicException $x) { echo $x->getMessage(), " <- ", $x->getPrevious()->getMessage(), "\n"; }
// Rethrowing the same object must not create a cycle.
try {
    try { throw new Exception("same"); } catch (Exception $e) when (throw $e) {}
} catch (Exception $x) { echo $x->getMessage(), " ", var_export($x->getPrevious(), true), "\n"; }
?>
--EXPECT--
finally
guard <- original
same NULL
