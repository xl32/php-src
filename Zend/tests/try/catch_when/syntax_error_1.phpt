--TEST--
catch guard: unknown contextual keyword
--FILE--
<?php
try { eval('try {} catch (Exception $e) unless (true) {}'); } catch (ParseError $e) { echo $e->getMessage(), "\n"; }
try { eval('try {} catch (Exception $e) when {}'); } catch (ParseError $e) { echo $e->getMessage(), "\n"; }
try { eval('try {} catch (Exception $e) when () {}'); } catch (ParseError $e) { echo $e->getMessage(), "\n"; }
?>
--EXPECT--
syntax error, unexpected identifier "unless", expecting "when" or "{"
syntax error, unexpected token "{", expecting "("
syntax error, unexpected token ")"
