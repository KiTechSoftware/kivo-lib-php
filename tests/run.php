<?php
require dirname(__DIR__).'/autoload.php';
use KiTechSoftware\Kivo\Kivo;
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$doc=Kivo::read("host = \"localhost\"\nport = 8080\n");$canonical=Kivo::canonical($doc);
check(Kivo::canonical(Kivo::read($canonical))===$canonical,'round trip');
try{Kivo::read("x = 1\nx = 2\n");throw new RuntimeException('duplicate accepted');}catch(\KiTechSoftware\Kivo\Failure $e){check($e->kind==='DUPLICATE','duplicate code');}
check(Kivo::format("a=1\n")==="a = 1\n",'format');
check(Kivo::canonical(Kivo::read("x = 1\nx := 2"))===Kivo::canonical(Kivo::read("x = 2")),'colon override');
foreach(["x := 2","a = [x := 2]","x = 1\nx (@tag = true) := 2"] as $source){
    try{Kivo::read($source);throw new RuntimeException('invalid override accepted');}
    catch(\KiTechSoftware\Kivo\Failure $e){}
}
echo "PHP tests passed\n";
