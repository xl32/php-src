--TEST--
catch guard: loops, break, continue, return
--FILE--
<?php
function retry() {
    for ($i = 1; ; $i++) {
        try { throw new Exception("e", $i); }
        catch (Exception $e) when ($i < 4) { echo "retry $i\n"; continue; }
        catch (Exception $e) when ($e->getCode() === 4) { break; }
    }
    foreach ([1, 2] as $v) { try { throw new Exception; } catch (Exception) when ($v === 2) { return "ret $v"; } catch (Exception) { echo "skip $v\n"; } }
}
echo retry(), "\n";
?>
--EXPECT--
retry 1
retry 2
retry 3
skip 1
ret 2
