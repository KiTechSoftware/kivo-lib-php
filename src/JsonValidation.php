<?php
declare(strict_types=1);
namespace KiTechSoftware\Kivo;
final class JsonValidation {
    private int $applications=0;
    public function __construct(private Limits $limits,private Validation $validation){}
    private function bad(): never{throw new Failure('SCHEMA','schema','invalid schema');}
    private function convert(Value $v): mixed{
        if($v->attributes)throw new Failure('REPRESENTATION','validate','attributes cannot be mapped');
        if($v->kind==='object'){$d=new \stdClass();foreach($v->properties as [$n,$x]){if($n->ns!=='')throw new Failure('REPRESENTATION','validate','namespaces cannot be mapped');$d->{$n->local}=$this->convert($x);}return $d;}
        if($v->kind==='array'){$a=[];foreach($v->items as [$n,$x]){if($n!==null)throw new Failure('REPRESENTATION','validate','named entries cannot be mapped');$a[]=$this->convert($x);}return $a;}
        if($v->kind==='number'){if(!is_finite((float)$v->text))throw new Failure('REPRESENTATION','validate','number cannot be mapped');return (float)$v->text;}
        return match($v->kind){'boolean'=>$v->text==='true','null'=>null,default=>$v->text};
    }
    private function check(mixed $s,int $depth): void{
        if($depth>$this->limits->get('nesting'))throw new Failure('RESOURCE','schema','schema nesting exceeded');
        if(is_bool($s))return;if(!$s instanceof \stdClass)$this->bad();
        if(property_exists($s,'type')){$ts=is_array($s->type)?$s->type:[$s->type];$allowed=['object','array','string','number','integer','boolean','null'];
            if(!$ts||count(array_unique($ts,SORT_REGULAR))!==count($ts))$this->bad();foreach($ts as $t)if(!is_string($t)||!in_array($t,$allowed,true))$this->bad();}
        foreach(['properties','patternProperties','dependentSchemas','$defs','definitions'] as $k)if(property_exists($s,$k)){
            if(!$s->$k instanceof \stdClass)$this->bad();foreach($s->$k as $x)$this->check($x,$depth+1);}
        foreach(['allOf','anyOf','oneOf','prefixItems'] as $k)if(property_exists($s,$k)){
            if(!is_array($s->$k)||!$s->$k)$this->bad();foreach($s->$k as $x)$this->check($x,$depth+1);}
        foreach(['items','contains','not','if','then','else','additionalProperties','unevaluatedProperties'] as $k)if(property_exists($s,$k))$this->check($s->$k,$depth+1);
    }
    private function equal(mixed $a,mixed $b): bool{
        if((is_int($a)||is_float($a))&&(is_int($b)||is_float($b)))return $a==$b;
        if($a instanceof \stdClass&&$b instanceof \stdClass){$x=(array)$a;$y=(array)$b;if(count($x)!==count($y))return false;foreach($x as $k=>$v)if(!array_key_exists($k,$y)||!$this->equal($v,$y[$k]))return false;return true;}
        if(is_array($a)&&is_array($b)){if(count($a)!==count($b))return false;foreach($a as $i=>$v)if(!$this->equal($v,$b[$i]))return false;return true;}
        return $a===$b;
    }
    private function type(string $t,mixed $v): bool{return match($t){
        'object'=>$v instanceof \stdClass,'array'=>is_array($v),'string'=>is_string($v),'null'=>$v===null,'boolean'=>is_bool($v),
        'number'=>is_int($v)||is_float($v),'integer'=>(is_int($v)||is_float($v))&&floor($v)==$v,default=>false};}
    private function path(array $p,string $kind,string|int $n): array{
        return $kind==='index'?[...$p,['kind'=>$kind,'index'=>$n]]:[...$p,['kind'=>$kind,'name'=>['local'=>$n]]];
    }
    private function walk(mixed $v,mixed $s,array $p,int $depth,bool $report,mixed $root): bool{
        if(++$this->applications>$this->limits->get('schemaApplications')||$depth>$this->limits->get('nesting'))throw new Failure('RESOURCE','validate','schema application budget exceeded');
        $ok=true;$fail=function($k,$q=null)use(&$ok,$report,$p){$ok=false;if($report)$this->validation->errors[]=['code'=>'KIVO_VALIDATION','phase'=>'validate','path'=>$q??$p,'message'=>'constraint failed: '.$k,'constraint'=>$k];};
        $trial=fn($x,$sub)=>$this->walk($x,$sub,$p,$depth+1,false,$root);
        if(is_bool($s)){if(!$s)$fail('false');return $ok;}
        foreach(['$ref','$dynamicRef'] as $k)if(isset($s->$k)){
            $ref=$s->$k;if(!is_string($ref)||!str_starts_with($ref,'#'))throw new Failure('AUTHORITY','schema','external JSON reference denied');
            $sub=$root;if($ref!=='#'){if(str_starts_with($ref,'#/')){foreach(explode('/',substr($ref,2)) as $part){$part=str_replace(['~1','~0'],['/','~'],$part);if(!$sub instanceof \stdClass||!property_exists($sub,$part))$this->bad();$sub=$sub->$part;}}
                elseif(!($root instanceof \stdClass&&(($root->{'$anchor'}??null)===substr($ref,1)||($root->{'$dynamicAnchor'}??null)===substr($ref,1))))$this->bad();}
            if(!$this->walk($v,$sub,$p,$depth+1,$report,$root))$ok=false;
        }
        if(isset($s->type)){ $ts=is_array($s->type)?$s->type:[$s->type];if(!array_filter($ts,fn($t)=>$this->type($t,$v)))$fail('type');}
        if(property_exists($s,'const')&&!$this->equal($v,$s->const))$fail('const');
        if(isset($s->enum)&&is_array($s->enum)&&!array_filter($s->enum,fn($x)=>$this->equal($v,$x)))$fail('enum');
        foreach(['allOf','anyOf','oneOf'] as $k)if(isset($s->$k)){
            if($k==='allOf'){foreach($s->$k as $sub)if(!$this->walk($v,$sub,$p,$depth+1,$report,$root))$ok=false;}
            else{$n=0;foreach($s->$k as $sub)if($trial($v,$sub))$n++;if(($k==='anyOf'&&$n===0)||($k==='oneOf'&&$n!==1))$fail($k);}
        }
        if(isset($s->not)&&$trial($v,$s->not))$fail('not');
        if(isset($s->if)){$k=$trial($v,$s->if)?'then':'else';if(isset($s->$k)&&!$this->walk($v,$s->$k,$p,$depth+1,$report,$root))$ok=false;}
        if(is_int($v)||is_float($v))foreach(['minimum','maximum','exclusiveMinimum','exclusiveMaximum','multipleOf'] as $k)if(isset($s->$k)){
            $b=$s->$k;if(($k==='minimum'&&$v<$b)||($k==='maximum'&&$v>$b)||($k==='exclusiveMinimum'&&$v<=$b)||($k==='exclusiveMaximum'&&$v>=$b)||($k==='multipleOf'&&($b<=0||floor($v/$b)!=$v/$b)))$fail($k);
        }
        if(is_string($v)){$n=preg_match_all('/./us',$v);
            if(isset($s->minLength)&&$n<$s->minLength)$fail('minLength');if(isset($s->maxLength)&&$n>$s->maxLength)$fail('maxLength');
            if(isset($s->pattern)){ $pat=str_replace('\\d','[0-9]',$s->pattern);$r='~'.str_replace('~','\~',$pat).'~u';if(@preg_match($r,'')===false)$this->bad();if(!preg_match($r,$v))$fail('pattern');}
        }
        if($v instanceof \stdClass){
            $props=(array)($s->properties??new \stdClass());$obj=(array)$v;
            foreach($s->required??[] as $k)if(!array_key_exists($k,$obj))$fail('required',$this->path($p,'property',$k));
            foreach($obj as $k=>$x){$k=(string)$k;$q=$this->path($p,'property',$k);
                if(array_key_exists($k,$props)){$sub=$props[$k];if(!$this->walk($x,$sub,$q,$depth+1,$report,$root))$ok=false;}
                elseif(property_exists($s,'additionalProperties')){if($s->additionalProperties===false)$fail('additionalProperties',$q);elseif(!$this->walk($x,$s->additionalProperties,$q,$depth+1,$report,$root))$ok=false;}
            }
            if(isset($s->minProperties)&&count($obj)<$s->minProperties)$fail('minProperties');if(isset($s->maxProperties)&&count($obj)>$s->maxProperties)$fail('maxProperties');
            foreach($s->dependentRequired??[] as $k=>$deps)if(array_key_exists($k,$obj))foreach($deps as $dep)if(!array_key_exists($dep,$obj))$fail('dependentRequired',$this->path($p,'property',$dep));
        }
        if(is_array($v)){
            if(isset($s->minItems)&&count($v)<$s->minItems)$fail('minItems');if(isset($s->maxItems)&&count($v)>$s->maxItems)$fail('maxItems');
            if(($s->uniqueItems??false)===true){foreach($v as $i=>$x)for($j=0;$j<$i;$j++)if($this->equal($x,$v[$j])){$fail('uniqueItems');break 2;}}
            foreach($v as $i=>$x){$sub=$s->prefixItems[$i]??$s->items??null;if($sub!==null&&!$this->walk($x,$sub,$this->path($p,'index',$i),$depth+1,$report,$root))$ok=false;}
            if(property_exists($s,'contains')){$n=0;foreach($v as $x)if($trial($x,$s->contains))$n++;if($n<($s->minContains??1)||$n>($s->maxContains??PHP_INT_MAX))$fail('contains');}
        }
        return $ok;
    }
    public function run(Value $v,mixed $schema): void{$this->check($schema,0);$instance=$this->convert($v);$this->walk($instance,$schema,[],0,true,$schema);}
}
