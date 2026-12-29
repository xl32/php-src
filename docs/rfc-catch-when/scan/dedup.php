<?php // De-duplicate split packages (laravel/framework vs illuminate/*, symfony/symfony vs components): same file name + same 12 lines of code
$seen=[]; $k=['A'=>0,'B'=>0,'C'=>0]; $pk=[]; $sib=$e=0; $list=[];
foreach (glob('/work/out.*') as $o) foreach (file($o) as $l) { $r=json_decode($l,true); if (isset($r['T'])||preg_match('#/(tests?|fixtures?|vendor|examples?)/#i',$r['f'])) continue;
 $h=md5(basename($r['f']).implode('',array_slice(file("/work/corpus/$r[f]"),$r['l']-1,12))); if (isset($seen[$h])) continue; $seen[$h]=1; $k[$r['k']]++; $sib+=$r['sib']; $e+=$r['e']; $pk[explode('/',$r['f'])[0]]=1; $list[]=$r; }
// total catch clauses, de-duplicated by file content
$fs=[]; foreach (file('/work/files.txt',FILE_IGNORE_NEW_LINES) as $f) if (!preg_match('#/(tests?|fixtures?|vendor|examples?)/#i',$f)) $fs[md5_file($f)]=$f;
$c=0; foreach ($fs as $f) foreach (token_get_all(file_get_contents($f)) as $t) if (is_array($t)&&$t[0]===T_CATCH) $c++;
echo json_encode(['unique'=>array_sum($k),'kinds'=>$k,'packages'=>count($pk),'later_sibling'=>$sib,'cond_uses_e'=>$e,'unique_catch_clauses'=>$c,'unique_files'=>count($fs)]),"\n";
foreach ($list as $r) if ($r['sib']) echo "SIB $r[f]:$r[l]\n";
