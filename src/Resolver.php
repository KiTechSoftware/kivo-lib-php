<?php
declare(strict_types=1);
namespace KiTechSoftware\Kivo;
final class Scope {
    public array $definitions=[], $namespaces=[], $aliases=[];
    public function __construct(public ?self $parent,public string $identity,public int $depth){}
    public function find(string $kind,string $name): mixed{
        for($s=$this;$s!==null;$s=$s->parent)if(isset($s->{$kind}[$name]))return $s->{$kind}[$name];return null;
    }
    public function expand(Name $n): Name{
        if($n->ns==='')return $n;$uri=$this->find('namespaces',$n->ns);
        if($uri===null)throw new Failure('NAMESPACE','resolve','unknown namespace');return new Name($n->local,$uri);
    }
}
final class Binding {
    public int $state=0;
    public ?Value $value=null;
    public function __construct(public Expr $expr,public Scope $scope){}
}
final class Resolver {
    private int $visits=0,$bytes=0,$tokens=0,$imports=0,$expanded=0,$evalDepth=0;
    private array $active=['<input>'=>true],$cache=[],$heights=[];
    public array $schemas=[];
    public function __construct(private Limits $limits,private array $request){}
    private function fail(string $code,string $msg): never{throw new Failure($code,'resolve',$msg);}
    private function charge(): void{if(++$this->visits>$this->limits->get('visits'))$this->fail('RESOURCE','visit budget exceeded');}
    private function parse(string $source): array{
        // Avoid allocating a scalar array for large comment-only documents.
        if(strlen($source)>65536 && strlen($source)<=$this->limits->get('sourceBytes') && preg_match('//u',$source) &&
           preg_match('/\A[ \t\r\n]*(?:#[^\r\n]*|\/\/[^\r\n]*)[ \t\r\n]*\z/D',$source)){
            $this->bytes+=strlen($source);
            if($this->bytes>$this->limits->get('aggregateBytes'))$this->fail('RESOURCE','aggregate budget exceeded');
            return [];
        }
        $ts=Syntax::scan($source,$this->limits);$n=0;foreach($ts as $t)if(!in_array($t['kind'],['nl','comment','end'],true))$n++;
        $this->bytes+=strlen($source);$this->tokens+=$n;
        if($this->bytes>$this->limits->get('aggregateBytes')||$this->tokens>$this->limits->get('aggregateTokens'))$this->fail('RESOURCE','aggregate budget exceeded');
        return (new Parser($ts,$this->limits))->statements();
    }
    private function imported(Scope $s,string $raw): array{
        if($raw==='')$this->fail('AUTHORITY','empty import path');$path=str_ends_with($raw,'.kivo')?$raw:$raw.'.kivo';
        if(!in_array($path,$this->request['authority']['imports']??[],true))$this->fail('AUTHORITY','resource access denied');
        if(isset($this->active[$path]))$this->fail('CYCLE','circular import');
        if(isset($this->cache[$path])){[$result,$height]=$this->cache[$path];if($s->depth+1+$height>$this->limits->get('importDepth'))$this->fail('RESOURCE','import depth exceeded');$this->heights[$s->identity]=max($this->heights[$s->identity]??0,1+$height);return $result;}
        if(++$this->imports>$this->limits->get('importedDocuments')||$s->depth+1>$this->limits->get('importDepth'))$this->fail('RESOURCE','import limit exceeded');
        $content=null;foreach($this->request['resources']??[] as $r)if(($r['kind']??'')==='import'&&($r['identity']??'')===$path){$content=$r['content'];break;}
        if($content===null)$this->fail('IMPORT','resource unavailable');
        $this->active[$path]=true;try{
            $n=count($this->schemas);$st=$this->parse($content);$child=new Scope(null,$path,$s->depth+1);
            $this->collect($st,$child);$this->members($st,$child,false);$result=[];
            foreach($st as $t)if($t['export']){
                if($t['kind']==='define')$result[$t['name']->local]=$child->definitions[$t['name']->local];
                if($t['kind']==='import')foreach($t['names'] as $k)$result[$k]=$child->definitions[$k];
            }
            $this->schemas=array_slice($this->schemas,0,$n);$height=$this->heights[$path]??0;
            $this->heights[$s->identity]=max($this->heights[$s->identity]??0,1+$height);
            $this->cache[$path]=[$result,$height];return $result;
        }finally{unset($this->active[$path]);}
    }
    private function collect(array $st,Scope $s): void{
        foreach($st as $t){
            if($t['kind']==='define'){$k=$t['name']->local;if(isset($s->definitions[$k]))$this->fail('DUPLICATE','duplicate definition');$s->definitions[$k]=new Binding($t['value'],$s);}
            if($t['kind']==='namespace'){$k=$t['name']->local;$p=$t['path'];if(isset($s->namespaces[$k]))$this->fail('DUPLICATE','duplicate namespace');
                if(!preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:[\x21-\x7e]*$/D',$p)||preg_match('/%(?![0-9a-fA-F]{2})/',$p))$this->fail('NAMESPACE','namespace must be absolute URI');$s->namespaces[$k]=$p;}
        }
        foreach($st as $t)if($t['kind']==='import'){
            $pub=$this->imported($s,$t['path']);if($t['alias']!==''){if(isset($s->aliases[$t['alias']]))$this->fail('DUPLICATE','duplicate alias');$s->aliases[$t['alias']]=$pub;}
            foreach($t['names'] as $n){if(!isset($pub[$n]))$this->fail('IMPORT','definition is not public');if(isset($s->definitions[$n]))$this->fail('DUPLICATE','import collision');$s->definitions[$n]=$pub[$n];}
        }
    }
    private function bind(?Binding $b): Value{
        if($b===null)$this->fail('REFERENCE','missing definition');if($b->state===1)$this->fail('CYCLE','circular reference');
        if($b->state===0){$b->state=1;$b->value=$this->eval($b->expr,$b->scope);$b->state=2;}return $b->value;
    }
    private function copy(Value $v,int $d=0): void{
        if($d>$this->limits->get('nesting'))$this->fail('RESOURCE','value nesting exceeded');$this->charge();
        foreach([$v->attributes,$v->properties] as $map)foreach($map as [,$x])$this->copy($x,$d+1);
        foreach($v->items as [,$x])$this->copy($x,$d+1);
    }
    private function copyCharge(Value $v): void{$this->copy($v);$this->expanded+=strlen(Values::canonical($v));if($this->expanded>$this->limits->get('expansionBytes'))$this->fail('RESOURCE','expansion budget exceeded');}
    private function reference(array $r,Scope $s,bool $spread): Value{
        $b=$r['alias']===''?$s->find('definitions',$r['name']):($s->find('aliases',$r['alias'])[$r['name']]??null);
        $v=$this->bind($b);
        foreach($r['steps'] as [$kind,$n]){
            if($kind==='index'){if($v->kind!=='array'||!isset($v->items[$n]))$this->fail('REFERENCE','invalid index');$v=$v->items[$n][1];}
            else{$key=$s->expand($n)->key();$map=$kind==='attribute'?$v->attributes:$v->properties;if(!isset($map[$key]))$this->fail('REFERENCE','missing selector');$v=$map[$key][1];}
        }
        if(!$spread)$this->copyCharge($v);
        elseif($v->kind==='object')foreach($v->properties as [,$x])$this->copyCharge($x);
        elseif($v->kind==='array')foreach($v->items as [,$x])$this->copyCharge($x);
        return $v;
    }
    private function put(array &$map,Name $n,Value $v,bool $replace=false): void{
        $k=$n->key();$exists=isset($map[$k]);if($exists&&!$replace)$this->fail('DUPLICATE','duplicate name');
        if(!$exists&&$replace)$this->fail('REFERENCE','override target missing');$map[$k]=[$n,$v];
    }
    private function eval(Expr $e,Scope $s): Value{
        if(++$this->evalDepth>256)$this->fail('RESOURCE','evaluation depth exceeded');
        try{$this->charge();
            switch($e->kind){
                case 'scalar':$t=$e->token;
                    if(in_array($t['kind'],['str','multi'],true))$v=new Value('string',$t['text']);
                    elseif($t['kind']==='num')$v=new Value('number',Values::number($t['text']));
                    else $v=new Value($t['text']==='null'?'null':'boolean',$t['text']);break;
                case 'ref':$v=$this->reference($e->data,$s,false);break;
                case 'object':$child=new Scope($s,$s->identity,$s->depth);$this->collect($e->data,$child);$v=$this->members($e->data,$child,false);break;
                case 'array':$v=new Value('array');foreach($e->data as [$n,$x]){
                    if($x->kind==='spread'){$y=$this->reference($x->data,$s,true);if($y->kind!=='array')$this->fail('REFERENCE','spread requires array');array_push($v->items,...$y->items);}
                    else $v->items[]=[$n===null?null:$s->expand($n),$this->eval($x,$s)];
                }break;
                default:$this->fail('REFERENCE','invalid expression');
            }
            if($e->attrs){$a=$v->attributes;foreach($e->attrs as [$n,$x])$this->put($a,$s->expand($n),$this->eval($x,$s));$v=$v->with($a);}
            return $v;
        }finally{$this->evalDepth--;}
    }
    private function members(array $st,Scope $s,bool $root): Value{
        $v=new Value('object');foreach($st as $t)switch($t['kind']){
            case 'define':$this->bind($s->definitions[$t['name']->local]);break;
            case 'root':return $this->eval($t['value'],$s);
            case 'schema':if($root)$this->schemas[]=[isset($t['value'])?$this->eval($t['value'],$s):null,$t['path']??null];break;
            case 'property':case 'attribute':case 'override':
                $n=$s->expand($t['name']);$x=$this->eval($t['value'],$s);
                if($t['kind']==='attribute')$this->put($v->attributes,$n,$x);
                else $this->put($v->properties,$n,$x,$t['kind']==='override');break;
            case 'spread':$x=$this->reference($t['ref'],$s,true);if($x->kind!=='object')$this->fail('REFERENCE','spread requires object');foreach($x->properties as [$n,$y])$this->put($v->properties,$n,$y);break;
        }
        for($c=$s;$c!==null;$c=$c->parent)foreach($c->namespaces as $k=>$u)if(!isset($v->namespaces[$k]))$v->namespaces[$k]=$u;
        return $v;
    }
    public function read(string $source): Value{
        if(isset($this->request['specVersion'])&&$this->request['specVersion']!=='1.0')$this->fail('VERSION','unsupported specification version');
        $st=$this->parse($source);$s=new Scope(null,'<input>',0);$this->collect($st,$s);$v=$this->members($st,$s,true);
        if(strlen(Values::canonical($v))>$this->limits->get('expansionBytes')-$this->expanded)$this->fail('RESOURCE','expansion budget exceeded');return $v;
    }
}

