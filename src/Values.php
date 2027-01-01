<?php
declare(strict_types=1);
namespace KiTechSoftware\Kivo;
final class Values {
    public static function number(string $raw): string {
        $s=strtolower(str_replace('_','',$raw));$s=ltrim($s,'+');$neg=str_starts_with($s,'-');if($neg)$s=substr($s,1);
        $power=0;
        if(preg_match('/^0([xob])(.+)$/',$s,$m)){
            $base=['x'=>16,'o'=>8,'b'=>2][$m[1]];$d=[0];
            foreach(str_split($m[2]) as $c){$carry=hexdec($c);foreach($d as &$x){$v=$x*$base+$carry;$x=$v%10;$carry=intdiv($v,10);}unset($x);while($carry){$d[]=$carry%10;$carry=intdiv($carry,10);}}
            $digits=implode('',array_reverse($d));
        }else{
            $e=explode('e',$s);$m=explode('.',$e[0]);$digits=implode('',$m);$power=(int)($e[1]??0)-strlen($m[1]??'');
        }
        $digits=ltrim($digits,'0');if($digits==='')return '0';
        $trim=rtrim($digits,'0');$power+=strlen($digits)-strlen($trim);$digits=$trim;
        $count=fn(int $p):int=>$p>=0?strlen($digits)+$p:(strlen($digits)+$p>0?strlen($digits):1-$p);
        $plain=function(int $p)use($digits):string{if($p>=0)return $digits.str_repeat('0',$p);$n=strlen($digits)+$p;if($n>0)return substr($digits,0,$n).'.'.substr($digits,$n);return '0.'.str_repeat('0',-$n).$digits;};
        $sign=$neg?'-':'';if($count($power)<=4096)return $sign.$plain($power);
        $best=null;$ranges=[[-10000,-10000],[-9999,-1000],[-999,-100],[-99,-10],[-9,-1],[0,0],[1,9],[10,99],[100,999],[1000,9999],[10000,10000]];
        foreach($ranges as [$lo,$hi])foreach([$power,$power+strlen($digits)-1,0] as $x){
            $e=max($lo,min($hi,$x));$cost=$count($power-$e)+strlen((string)abs($e));$candidate=[$cost,abs($e),$e];
            if($cost<=4096&&($best===null||$candidate<$best))$best=$candidate;
        }
        if($best!==null)return $sign.$plain($power-$best[2]).'e'.$best[2];
        if($power>=0){$d=array_map('intval',str_split($digits.str_repeat('0',$power)));$start=0;$hex='';
            while($start<count($d)){$rem=0;for($i=$start;$i<count($d);$i++){$x=$rem*10+$d[$i];$d[$i]=intdiv($x,16);$rem=$x%16;}$hex.=dechex($rem);while($start<count($d)&&$d[$start]===0)$start++;}
            if(strlen($hex)<=4096)return $sign.'0x'.strrev($hex);
        }
        throw new Failure('RESOURCE','lex','number outside canonical profile');
    }
    public static function quote(string $s): string {return json_encode($s,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
    public static function rows(array $map): array {$a=array_values($map);usort($a,fn($x,$y)=>Name::cmp($x[0],$y[0]));return $a;}
    public static function namespaces(Value $v): array {
        $found=[];$walk=function(Value $x)use(&$walk,&$found):void{
            foreach([$x->attributes,$x->properties] as $map)foreach($map as [$n,$y]){if($n->ns!=='')$found[$n->ns]=true;$walk($y);}
            foreach($x->items as [$n,$y]){if($n!==null&&$n->ns!=='')$found[$n->ns]=true;$walk($y);}
        };$walk($v);$keys=array_keys($found);sort($keys,SORT_STRING);$out=[];foreach($keys as $i=>$k)$out[$k]='ns'.($i+1);return $out;
    }
    public static function canonical(Value $root): string {
        $ns=self::namespaces($root);$out='';foreach($ns as $uri=>$p)$out.='namespace '.$p.' = '.self::quote($uri)."\n";
        $indent=fn($d)=>str_repeat('    ',$d);
        $name=fn(Name $n)=>($n->ns===''?'':$ns[$n->ns].':').(Syntax::name($n->local)?$n->local:self::quote($n->local));
        $attrs=$named=$value=null;
        $attrs=function(Value $v,int $d)use(&$attrs,&$value,$indent,$name):string{
            if(!$v->attributes)return '';$rows=[];
            foreach(self::rows($v->attributes) as [$n,$x])$rows[]=$indent($d+1).'@'.$name($n).(!$x->attributes?'':' '.$attrs($x,$d+1)).' = '.$value($x,$d+1,true);
            return "(\n".implode(",\n",$rows)."\n".$indent($d).')';
        };
        $named=function(Name $n,Value $v,int $d,bool $top)use(&$attrs,&$value,$name):string{
            return $name($n).(!$v->attributes?'':' '.$attrs($v,$d)).($v->kind==='object'&&!($top&&$n->ns===''&&$n->local==='schema')?' ':' = ').$value($v,$d,true);
        };
        $value=function(Value $v,int $d,bool $omit)use(&$value,&$attrs,&$named,$indent):string{
            $prefix=!$omit&&$v->attributes?$attrs($v,$d).' ':'';$rows=[];
            if($v->kind==='object'){
                foreach(self::rows($v->properties) as [$n,$x])$rows[]=$indent($d+1).$named($n,$x,$d+1,false);
                $body=!$rows?'{}':"{\n".implode(",\n",$rows)."\n".$indent($d).'}';
            }elseif($v->kind==='array'){
                foreach($v->items as [$n,$x])$rows[]=$indent($d+1).($n!==null?$named($n,$x,$d+1,false):$value($x,$d+1,false));
                $body=!$rows?'[]':"[\n".implode(",\n",$rows)."\n".$indent($d).']';
            }else $body=$v->kind==='string'?self::quote($v->text):$v->text;
            return $prefix.$body;
        };
        if($root->kind==='object'&&!$root->attributes&&$root->properties){foreach(self::rows($root->properties) as [$n,$v])$out.=$named($n,$v,0,true)."\n";}
        else $out.=$value($root,0,false)."\n";return $out;
    }
    public static function envelope(Value $root): array {
        $ns=self::namespaces($root);$prefix=[];foreach($ns as $uri=>$p)$prefix[$p]=$uri;
        $name=function(Name $n)use($ns):array{$x=['local'=>$n->local];if($n->ns!=='')$x['namespace']=$ns[$n->ns];return $x;};
        $node=$entry=null;
        $entry=function(Name $n,Value $v)use(&$node,$name):array{return ['@name'=>$name($n),'@value'=>$node($v)];};
        $node=function(Value $v)use(&$node,&$entry):array{
            $out=['@type'=>$v->kind];
            if($v->kind==='object')$out['@value']=array_map(fn($a)=>$entry(...$a),self::rows($v->properties));
            elseif($v->kind==='array')$out['@value']=array_map(fn($a)=>$a[0]!==null?$entry(...$a):$node($a[1]),$v->items);
            elseif($v->kind==='boolean')$out['@value']=$v->text==='true';
            elseif($v->kind!=='null')$out['@value']=$v->text;
            if($v->attributes)$out['@attributes']=array_map(fn($a)=>$entry(...$a),self::rows($v->attributes));return $out;
        };
        return ['@namespaces'=>(object)$prefix,'@value'=>$node($root)];
    }
}
