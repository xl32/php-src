--TEST--
catch guard: constant guards
--FILE--
<?php
function f() { try { throw new Exception("x"); } catch (Exception $e) when (true) { return "true"; } }
function g() { try { throw new Exception("x"); } catch (Exception $e) when (false) { return "no"; } }
function h() { try { throw new Exception("x"); } catch (Exception) when (false) { return "no"; } catch (Exception) { return "next"; } }
echo f(), "\n", h(), "\n";
try { g(); } catch (Exception $e) { echo "propagated\n"; }
?>
--EXPECT--
true
next
propagated
