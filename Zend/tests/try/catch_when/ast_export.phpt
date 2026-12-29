--TEST--
catch guard: AST export
--INI--
zend.assertions=1
assert.exception=1
--FILE--
<?php
try { assert((function () { try { a(); } catch (A|B $e) when ($e->x > 1) { b(); } catch (C) when (true) {} catch (D $e) {} }) && false); }
catch (AssertionError $e) { echo $e->getMessage(), "\n"; }
?>
--EXPECT--
assert(function () {
    try {
        a();
    } catch (A|B $e) when ($e->x > 1) {
        b();
    } catch (C) when (true) {
    } catch (D $e) {
    }
} && false)
