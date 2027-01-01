<?php
declare(strict_types=1);
namespace KiTechSoftware\Kivo;
final class Validation {
    public array $errors=[];
    private int $applications=0,$work=0;
    public function __construct(private Limits $limits){}
    private function bad(): never{throw new Failure('SCHEMA','schema','invalid schema');}
    private function field(Value $v,string $k): ?Value{return $v->properties[(new Name($k))->key()][1]??null;}
    private function integer(Value $v): bool{
        if($v->kind!=='number')return false;$s=strtolower($v->text);if(str_starts_with(ltrim($s,'-'),'0x'))return true;
        $e=explode('e',$s);$m=explode('.',$e[0]);return (int)($e[1]??0)>=strlen($m[1]??'');
    }
    private function matches(string $t,Value $v): bool{return $t==='integer'?$this->integer($v):($t==='decimal'?$v->kind==='number'&&!$this->integer($v):$t===$v->kind);}
    private function dep(string $s,Value $schema): Name{
        $p=explode(':',$s,2);if(count($p)===1)return new Name($s);
        if(!isset($schema->namespaces[$p[0]]))$this->bad();return new Name($p[1],$schema->namespaces[$p[0]]);
    }
    private function pattern(string $p): string{
        if(preg_match_all('/./us',$p)>$this->limits->get('patternLength'))throw new Failure('RESOURCE','schema','pattern length exceeded');
        if(preg_match('/(?:^|\()\||\|(?:$|\)|\|)|[\^$][?*+{]/',$p))$this->bad();
        if(preg_match('/\(\?|\\\\[A-Za-z0-9]|(?:\*|\+|\?|\})[?+]/',$p))$this->bad();
        if(preg_match_all('/\{([0-9]+)(?:,([0-9]*))?\}/',$p,$m,PREG_SET_ORDER))foreach($m as $x)if((int)$x[1]>$this->limits->get('patternRepetition')||(int)($x[2]??0)>$this->limits->get('patternRepetition'))throw new Failure('RESOURCE','schema','pattern repetition exceeded');
        $r='~'.str_replace('~','\~',$p).'~u';if(@preg_match($r,'')===false)$this->bad();return $r;
    }
    private function check(Value $s,bool $child=false,int $depth=0): void{
        if($depth>$this->limits->get('nesting'))throw new Failure('RESOURCE','schema','schema nesting exceeded');
        if($s->kind!=='object')$this->bad();
        $types=['object','array','string','number','integer','decimal','boolean','null'];
        $keys=['type','attributes','additionalAttributes','required','enum','default','properties','additionalProperties','dependentRequired','minimum','maximum','exclusiveMinimum','exclusiveMaximum','minLength','maxLength','pattern','minItems','maxItems','uniqueItems','items','elementNames','additionalElementNames'];
        $ts=[];$t=$this->field($s,'type');if($t!==null){$list=$t->kind==='array'?array_map(fn($x)=>$x[1],$t->items):[$t];if(!$list)$this->bad();foreach($list as $x){if($x->kind!=='string'||!in_array($x->text,$types,true)||in_array($x->text,$ts,true))$this->bad();$ts[]=$x->text;}}
        $group=fn($a)=>!$ts||count(array_intersect($a,$ts))>0;
        foreach($s->properties as [$n,$v]){
            $k=$n->local;if($n->ns!==''||!in_array($k,$keys,true))$this->bad();
            if(in_array($k,['minimum','maximum','exclusiveMinimum','exclusiveMaximum'],true)&&(!$group(['number','integer','decimal'])||$v->kind!=='number'))$this->bad();
            if(in_array($k,['minLength','maxLength','minItems','maxItems'],true)&&(!$this->integer($v)||(float)$v->text<0))$this->bad();
            if(in_array($k,['minLength','maxLength','pattern'],true)&&!$group(['string']))$this->bad();
            if(in_array($k,['minItems','maxItems','uniqueItems','items','elementNames','additionalElementNames'],true)&&!$group(['array']))$this->bad();
            if(in_array($k,['properties','additionalProperties','dependentRequired'],true)&&!$group(['object']))$this->bad();
            if(in_array($k,['required','additionalProperties','additionalAttributes','additionalElementNames','uniqueItems'],true)&&$v->kind!=='boolean')$this->bad();
            if($k==='required'&&!$child)$this->bad();
            if($k==='pattern'){if($v->kind!=='string')$this->bad();$this->pattern($v->text);}
            if(in_array($k,['properties','attributes','elementNames'],true)){if($v->kind!=='object')$this->bad();foreach($v->properties as [,$x])$this->check($x,$k!=='elementNames',$depth+1);}
            if($k==='items')$this->check($v,false,$depth+1);
            if($k==='enum'){$seen=[];if($v->kind!=='array'||!$v->items)$this->bad();foreach($v->items as [$n,$x]){$key=Values::canonical($x);if($n!==null||isset($seen[$key]))$this->bad();$seen[$key]=true;}}
            if($k==='dependentRequired'){if($v->kind!=='object')$this->bad();foreach($v->properties as [,$x]){$seen=[];if($x->kind!=='array')$this->bad();foreach($x->items as [$n,$y]){if($n!==null||$y->kind!=='string')$this->bad();$key=$this->dep($y->text,$s)->key();if(isset($seen[$key]))$this->bad();$seen[$key]=true;}}}
        }
        foreach([['minLength','maxLength'],['minItems','maxItems'],['minimum','maximum'],['exclusiveMinimum','maximum'],['minimum','exclusiveMaximum'],['exclusiveMinimum','exclusiveMaximum']] as [$lo,$hi]){
            $a=$this->field($s,$lo);$b=$this->field($s,$hi);if($a&&$b&&((float)$a->text>(float)$b->text||((float)$a->text===(float)$b->text&&(str_starts_with($lo,'exclusive')||str_starts_with($hi,'exclusive')))))$this->bad();
        }
        $d=$this->field($s,'default');if($d&&$ts&&!array_filter($ts,fn($t)=>$this->matches($t,$d)))$this->bad();
    }
    private function path(array $p,string $kind,?Name $n=null,int $i=0): array{
        if($kind==='index')return [...$p,['kind'=>$kind,'index'=>$i]];
        $name=['local'=>$n->local];if($n->ns!=='')$name['namespace']=$n->ns;return [...$p,['kind'=>$kind,'name'=>$name]];
    }
    private function invalid(string $k,array $p): void{$this->errors[]=['code'=>'KIVO_VALIDATION','phase'=>'validate','path'=>$p,'message'=>'constraint failed: '.$k,'constraint'=>$k];}
    private function walk(Value $v,Value $s,array $p,int $depth): void{
        if(++$this->applications>$this->limits->get('schemaApplications')||$depth>$this->limits->get('nesting'))throw new Failure('RESOURCE','validate','schema application budget exceeded');
        $t=$this->field($s,'type');if($t){$types=$t->kind==='array'?array_map(fn($x)=>$x[1]->text,$t->items):[$t->text];if(!array_filter($types,fn($x)=>$this->matches($x,$v)))$this->invalid('type',$p);}
        $en=$this->field($s,'enum');if($en&&!array_filter($en->items,fn($x)=>Values::canonical($x[1])===Values::canonical($v)))$this->invalid('enum',$p);
        if($v->kind==='number')foreach(['minimum','maximum','exclusiveMinimum','exclusiveMaximum'] as $k)if($x=$this->field($s,$k)){
            $a=(float)$v->text;$b=(float)$x->text;if(($k==='minimum'&&$a<$b)||($k==='maximum'&&$a>$b)||($k==='exclusiveMinimum'&&$a<=$b)||($k==='exclusiveMaximum'&&$a>=$b))$this->invalid($k,$p);
        }
        if(in_array($v->kind,['string','array'],true)){
            $arr=$v->kind==='array';$n=$arr?count($v->items):preg_match_all('/./us',$v->text);
            $lo=$arr?'minItems':'minLength';$hi=$arr?'maxItems':'maxLength';
            if(($x=$this->field($s,$lo))&&$n<(float)$x->text)$this->invalid($lo,$p);
            if(($x=$this->field($s,$hi))&&$n>(float)$x->text)$this->invalid($hi,$p);
        }
        if(($pat=$this->field($s,'pattern'))&&$v->kind==='string'){
            $this->work+=(preg_match_all('/./us',$pat->text)+1)*(preg_match_all('/./us',$v->text)+1);
            if($this->work>$this->limits->get('patternWork'))throw new Failure('RESOURCE','schema','pattern work exceeded');
            if(!preg_match($this->pattern($pat->text),$v->text))$this->invalid('pattern',$p);
        }
        foreach([['properties','additionalProperties','property',$v->kind==='object'?$v->properties:[]],['attributes','additionalAttributes','attribute',$v->attributes]] as [$key,$extra,$kind,$actual]){
            if($kind==='property'&&$v->kind!=='object')continue;$map=$this->field($s,$key)?->properties??[];
            foreach($map as [$n,$sub]){$q=$this->path($p,$kind,$n);if(isset($actual[$n->key()]))$this->walk($actual[$n->key()][1],$sub,$q,$depth+1);elseif($this->field($sub,'required')?->text==='true')$this->invalid('required',$q);}
            if($this->field($s,$extra)?->text==='false')foreach($actual as [$n,])if(!isset($map[$n->key()]))$this->invalid($extra,$this->path($p,$kind,$n));
        }
        if($v->kind==='object'&&($deps=$this->field($s,'dependentRequired')))foreach($deps->properties as [$n,$a])if(isset($v->properties[$n->key()]))foreach($a->items as [,$x]){$key=$this->dep($x->text,$s);if(!isset($v->properties[$key->key()]))$this->invalid('dependentRequired',$this->path($p,'property',$key));}
        if($v->kind==='array'){
            if($this->field($s,'uniqueItems')?->text==='true'){$seen=[];foreach($v->items as [$n,$x]){$key=($n?->key()??'!')."\0".Values::canonical($x);if(isset($seen[$key])){$this->invalid('uniqueItems',$p);break;}$seen[$key]=true;}}
            foreach($v->items as $i=>[$n,$x]){$q=$this->path($p,'index',null,$i);if($sub=$this->field($s,'items'))$this->walk($x,$sub,$q,$depth+1);
                if($n!==null){$sub=$this->field($s,'elementNames')?->properties[$n->key()][1]??null;if($sub)$this->walk($x,$sub,$q,$depth+1);elseif($this->field($s,'additionalElementNames')?->text==='false')$this->invalid('additionalElementNames',$q);}
            }
        }
    }
    public function native(Value $v,Value $s,bool $checkOnly=false): void{$this->check($s);if(!$checkOnly)$this->walk($v,$s,[],0);}
    public function sort(): void{
        $key=function($d){$a=[];foreach($d['path'] as $x){$n=$x['name']??[];$a[]=($x['kind']??'').':'.($n['namespace']??'').':'.($n['local']??'').':'.sprintf('%020d',$x['index']??0);}return implode('/',$a).':'.$d['constraint'];};
        usort($this->errors,fn($a,$b)=>strcmp($key($a),$key($b)));
    }
}
