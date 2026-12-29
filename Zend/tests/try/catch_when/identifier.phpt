--TEST--
catch guard: when is not reserved
--FILE--
<?php
namespace when;
const WHEN = 1;
class When { const when = 2; public $when = 3; function when() { return 4; } }
function when($x) { return $x; }
try { throw new \Exception; } catch (\Exception $when) WHEN (when(true)) { echo WHEN, When::when, (new When)->when, (new When)->when(), "\n"; }
?>
--EXPECT--
1234
