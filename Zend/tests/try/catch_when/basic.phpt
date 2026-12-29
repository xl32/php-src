--TEST--
catch guard: clause order, fallthrough to siblings, propagation
--FILE--
<?php
class A extends Exception {}
class B extends A {}
function t(int $code) {
    try {
        try { throw new B("m$code", $code); }
        catch (B $e) when ($e->getCode() === 1) { return "first"; }
        catch (A|LogicException $e) when ($e->getCode() === 2) { return "second"; }
        catch (A $e) when ($e->getCode() === 3) { return "third"; }
        finally { echo "finally, "; }
    } catch (Exception $o) {
        return "outer " . $o->getMessage() . ", line " . $o->getLine() . ", previous " . var_export($o->getPrevious(), true);
    }
}
foreach ([1, 2, 3, 4] as $c) echo t($c), "\n";
?>
--EXPECT--
finally, first
finally, second
finally, third
finally, outer m4, line 6, previous NULL
