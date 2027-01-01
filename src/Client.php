<?php
declare(strict_types=1);
namespace KiTechSoftware\Kivo;
final class Kivo {
    public static function read(string $source): Value{return (new Resolver(new Limits(),[]))->read($source);}
    public static function canonical(Value $v): string{return Values::canonical($v);}
    public static function format(string $source,string $mode='standard'): string{return Formatting::format($source,$mode,new Limits());}
    public static function execute(string $json): array{
        try{$obj=json_decode($json,false,256,JSON_THROW_ON_ERROR);$r=json_decode($json,true,256,JSON_THROW_ON_ERROR);}
        catch(\JsonException){return ['error'=>'Invalid request JSON'];}
        if(!is_array($r)||!is_string($r['source']??null)||!is_string($r['operation']??null))return ['error'=>'Invalid request'];
        $op=$r['operation'];$source=$r['source'];
        if(!in_array($op,['read','canonical','format','validate','schema'],true))return ['error'=>'Unknown operation'];
        $limits=new Limits($r['limits']??[]);
        $resource=function(string $path)use($r):string{
            if(!in_array($path,$r['authority']['schemas']??[],true))throw new Failure('AUTHORITY','schema','schema access denied');
            foreach($r['resources']??[] as $x)if(($x['kind']??'')==='schema'&&($x['identity']??'')===$path)return $x['content'];
            throw new Failure('IMPORT','schema','schema unavailable');
        };
        try{
            $resolver=new Resolver($limits,$r);$root=$resolver->read($source);$val=new Validation($limits);
            if($op==='validate'||$op==='schema'){
                foreach($resolver->schemas as [$s,$p]){$s??=(new Resolver($limits,$r))->read($resource($p));$val->native($root,$s,$op==='schema');}
                foreach($r['schemas']??[] as $i=>$a){
                    $content=isset($a['resource'])?$resource($a['resource']):null;
                    if(($a['format']??'')==='kivo'){
                        $content??=$a['inline']??null;if(!is_string($content))throw new Failure('SCHEMA','schema','invalid native schema');
                        $s=(new Resolver($limits,$r))->read($content);$val->native($root,$s,$op==='schema');
                    }elseif(($a['format']??'')==='json'){
                        $mapping=$r['mapping']['profile']??($r['mapping']??null);
                        if($mapping!=='json-compatible')throw new Failure('REPRESENTATION','validate','JSON mapping required');
                        if($content!==null){try{$schema=json_decode($content,false,256,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new Failure('SCHEMA','schema','invalid JSON schema');}}
                        else $schema=$obj->schemas[$i]->inline??null;
                        (new JsonValidation($limits,$val))->run($root,$schema);
                    }else throw new Failure('SCHEMA','schema','unknown schema format');
                }
                if($val->errors){$val->sort();return ['diagnostics'=>$val->errors];}
            }
            $native=Values::envelope($root);
            if($op==='canonical')return ['native'=>$native,'text'=>Values::canonical($root)];
            if($op==='format')return ['native'=>$native,'text'=>Formatting::format($source,($r['mode']??'')?:'standard',$limits)];
            return ['native'=>$native];
        }catch(Failure $e){
            $d=['code'=>'KIVO_'.$e->kind,'phase'=>$e->phase,'path'=>[],'message'=>$e->getMessage()];
            if($e->kind==='SYNTAX'){$d['source']='<input>';$d['span']=['start'=>$e->start??0,'end'=>$e->end??$e->start??0];}
            return ['diagnostics'=>[$d]];
        }
    }
}
