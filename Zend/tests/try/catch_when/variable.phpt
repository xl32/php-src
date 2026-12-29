--TEST--
catch guard: variable stays assigned after a false guard
--FILE--
<?php
function f() {
    $e = "before";
    try { try { throw new Exception("x"); } catch (Exception $e) when (false) {} }
    catch (Exception) { echo get_debug_type($e), "\n"; }
    $e = "before";
    try { throw new Exception("x"); } catch (LogicException $e) when (true) {} catch (Exception) { var_dump($e); }
}
f();
?>
--EXPECT--
Exception
string(6) "before"
