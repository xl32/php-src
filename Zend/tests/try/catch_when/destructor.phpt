--TEST--
catch guard: no leaked or prematurely destroyed exception
--FILE--
<?php
class D extends Exception { function __destruct() { echo "destroyed\n"; } }
function a() { try { throw new D; } catch (D) when (print("guard\n")) { echo "body\n"; } }
function b() { try { throw new D; } catch (D) when (false) {} catch (D) { echo "second\n"; } }
function c() { try { throw new D; } catch (D $e) when (($e = null) ?? false) {} catch (D $e) { echo get_class($e), "\n"; } }
a(); b(); c(); echo "end\n";
?>
--EXPECT--
guard
destroyed
body
destroyed
second
D
destroyed
end
