<?php
declare(strict_types=1);
namespace KiTechSoftware\Kivo;
final class Expr {
    public array $attrs=[], $data=[];
    public function __construct(public string $kind,public array $token) {}
    public function with(array $a): self {$this->attrs=array_merge($a,$this->attrs);return $this;}
}
final class Parser {
    private array $ts;
    private int $i=0,$depth=0;
    public function __construct(array $ts,private Limits $limits){$this->ts=array_values(array_filter($ts,fn($t)=>$t['kind']!=='comment'));}
    private function peek(int $n=0): array{return $this->ts[min($this->i+$n,count($this->ts)-1)];}
    private function take(): array {$t=$this->peek();if($t['kind']!=='end')$this->i++;return $t;}
    private function is(string $k): bool{return $this->peek()['kind']===$k;}
    private function accept(string $k): bool{if(!$this->is($k))return false;$this->take();return true;}
    private function word(string $w,int $n=0): bool{$t=$this->peek($n);return $t['kind']==='id'&&$t['text']===$w;}
    private function bad(string $m): never{$t=$this->peek();throw new Failure('SYNTAX','parse',$m,$t['byte'],$t['byteEnd']);}
    private function need(string $k): void{if(!$this->accept($k))$this->bad('expected '.$k);}
    private function enter(): void{if(++$this->depth>$this->limits->get('nesting'))throw new Failure('RESOURCE','parse','nesting exceeded');}
    private function lines(): void{while($this->accept('nl')){}}
    private function boundary(array $punct): void{$ok=false;while($this->accept('nl'))$ok=true;if(in_array($this->peek()['kind'],$punct,true)){$this->take();$this->lines();$ok=true;}if(!$ok)$this->bad('expected separator');}
    private function name(): Name{
        $t=$this->take();if(!in_array($t['kind'],['id','str'],true))$this->bad('expected name');
        if($t['kind']==='id'&&$this->accept(':')){$u=$this->take();if(!in_array($u['kind'],['id','str'],true))$this->bad('expected qualified name');return new Name($u['text'],$t['text']);}
        return new Name($t['text']);
    }
    private function reference(array $start): array{
        $t=$this->take();if($t['kind']!=='id'||$t['start']!==$start['end'])$this->bad('reference must be contiguous');
        $r=['alias'=>'','name'=>$t['text'],'steps'=>[]];$end=$t['end'];
        if($this->is(':')&&$this->peek()['start']===$end){$this->take();$u=$this->take();if($u['kind']!=='id'||$u['start']!==$end+1)$this->bad('invalid imported reference');$r['alias']=$r['name'];$r['name']=$u['text'];$end=$u['end'];}
        while(in_array($this->peek()['kind'],['.','['],true)&&$this->peek()['start']===$end){
            $mark=$this->take();$attr=$this->accept('@');$u=$this->take();
            if($u['start']!==$mark['end']+(int)$attr)$this->bad('selector must be contiguous');
            if($mark['kind']==='.'){
                if($u['kind']!=='id')$this->bad('invalid selector');$name=new Name($u['text']);$end=$u['end'];
                if($this->is(':')&&$this->peek()['start']===$end){$this->take();$v=$this->take();if(!in_array($v['kind'],['id','str'],true)||$v['start']!==$end+1)$this->bad('invalid selector');$name=new Name($v['text'],$u['text']);$end=$v['end'];}
                $r['steps'][]=[$attr?'attribute':'property',$name];
            }else{
                if($u['kind']==='str')$r['steps'][]=[$attr?'attribute':'property',new Name($u['text'])];
                elseif(!$attr&&$u['kind']==='num'&&preg_match('/^(0|[1-9][0-9]{0,17})$/D',$u['raw']))$r['steps'][]=['index',(int)$u['raw']];
                else $this->bad('invalid selector');
                $close=$this->take();if($close['kind']!==']'||$close['start']!==$u['end'])$this->bad('invalid selector closing');$end=$close['end'];
            }
        }return $r;
    }
    private function attrs(): array{
        $this->need('(');$this->enter();try{$this->lines();$a=[];
        while(!$this->is(')')){$this->need('@');$n=$this->name();$nested=$this->is('(')?$this->attrs():[];$this->need('=');$a[]=[$n,$this->value()->with($nested)];if(!$this->is(')'))$this->boundary([',']);}
        if(!$a)$this->bad('empty attributes');$this->take();return $a;}finally{$this->depth--;}
    }
    private function named(): bool{
        $n=0;if(!in_array($this->peek($n)['kind'],['id','str'],true))return false;$n++;
        if($this->peek($n)['kind']===':'){$n++;if(!in_array($this->peek($n)['kind'],['id','str'],true))return false;$n++;}
        if($this->peek($n)['kind']==='('){$d=0;do{$k=$this->peek($n++)['kind'];if($k==='end')return false;if($k==='(')$d++;if($k===')')$d--;}while($d);}
        return in_array($this->peek($n)['kind'],['=',':=','{'],true);
    }
    private function selective(): bool{
        if($this->peek(1)['kind']!=='{')return false;$n=1;$d=0;
        do{$k=$this->peek($n++)['kind'];if($k==='end')return false;if($k==='{')$d++;if($k==='}')$d--;}while($d);return $this->word('from',$n);
    }
    private function value(): Expr{
        $a=$this->is('(')?$this->attrs():[];$t=$this->peek();
        if($this->accept('{')){$this->enter();try{$v=new Expr('object',$t);$v->data=$this->statements('}',false);$this->need('}');}finally{$this->depth--;}}
        elseif($this->accept('[')){$this->enter();try{$this->lines();$v=new Expr('array',$t);
            while(!$this->is(']')){
                if($this->is('...')){$p=$this->take();$e=new Expr('spread',$p);$e->data=$this->reference($p);$v->data[]=[null,$e];}
                elseif($this->named()){$n=$this->name();$z=$this->is('(')?$this->attrs():[];if($this->is(':='))$this->bad('override requires an object member');$this->accept('=');$v->data[]=[$n,$this->value()->with($z)];}
                else $v->data[]=[null,$this->value()];
                if(!$this->is(']'))$this->boundary([',']);
            }$this->take();}finally{$this->depth--;}}
        elseif($this->accept('$')){$v=new Expr('ref',$t);$v->data=$this->reference($t);}
        elseif(in_array($t['kind'],['str','multi','num'],true)||($t['kind']==='id'&&in_array($t['text'],['true','false','null'],true))){$this->take();$v=new Expr('scalar',$t);}
        else $this->bad('expected value');
        $v->attrs=$a;return $v;
    }
    public function statements(string $end='end',bool $root=true): array{
        $out=[];$content=false;$this->lines();
        while(!$this->is($end)){
            $export=false;if($root&&$this->word('pub')&&($this->word('define',1)||$this->word('import',1))){$this->take();$export=true;if($this->word('import')&&!$this->selective())$this->bad('only selective imports may be exported');}
            $t=$this->peek();$s=['kind'=>'','export'=>$export];if($t['kind']==='end')$this->bad('unexpected end');
            if($this->word('define')&&$this->peek(1)['kind']==='id'){
                $this->take();$s['kind']='define';$s['name']=new Name($this->take()['text']);if(!$this->accept('=')&&!$this->is('{'))$this->bad('expected definition');$s['value']=$this->value();
            }elseif($this->word('namespace')&&$this->peek(1)['kind']==='id'){
                $this->take();$s['kind']='namespace';$s['name']=new Name($this->take()['text']);$this->need('=');$u=$this->take();if($u['kind']!=='str')$this->bad('expected URI');$s['path']=$u['text'];
            }elseif($this->word('import')&&($this->peek(1)['kind']==='str'||$this->selective())){
                $this->take();$s['kind']='import';$s['names']=[];$s['alias']='';
                if($this->accept('{')){do{$n=$this->take();if($n['kind']!=='id')$this->bad('expected imported name');$s['names'][]=$n['text'];}while($this->accept(','));$this->need('}');if(!$this->word('from'))$this->bad('expected from');$this->take();}
                $p=$this->take();if($p['kind']!=='str')$this->bad('expected import path');$s['path']=$p['text'];
                if(!$s['names']){if(!$this->word('as'))$this->bad('expected as');$this->take();$a=$this->take();if($a['kind']!=='id')$this->bad('expected alias');$s['alias']=$a['text'];}
            }elseif($root&&$this->word('schema')&&in_array($this->peek(1)['kind'],['{','str'],true)){
                $this->take();$s['kind']='schema';if($this->is('str'))$s['path']=$this->take()['text'];else $s['value']=$this->value();
            }elseif($this->accept('...')){$s['kind']='spread';$s['ref']=$this->reference($t);$content=true;}
            elseif(!$root&&$this->accept('@')){$s['kind']='attribute';$s['name']=$this->name();$a=$this->is('(')?$this->attrs():[];$this->need('=');$s['value']=$this->value()->with($a);}
            elseif($this->word('override')&&in_array($this->peek(1)['kind'],['id','str'],true)){$this->take();$s['kind']='override';$s['name']=$this->name();$this->need('=');$s['value']=$this->value();$content=true;}
            elseif($this->named()){$s['name']=$this->name();$a=$this->is('(')?$this->attrs():[];if($this->is(':=')&&$a)$this->bad('override cannot have header attributes');$s['kind']=$this->accept(':=')?'override':'property';if($s['kind']==='property')$this->accept('=');$s['value']=$this->value()->with($a);$content=true;}
            elseif($root&&!$content){$s['kind']='root';$s['value']=$this->value();}
            else $this->bad('expected declaration');
            $out[]=$s;if($s['kind']==='root'){$this->lines();if(!$this->is($end))$this->bad('unexpected root content');break;}
            if(!$this->is($end))$this->boundary($root?[';']:[',',';']);
        }return $out;
    }
}
