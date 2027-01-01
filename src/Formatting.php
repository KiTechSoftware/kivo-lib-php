<?php
declare(strict_types=1);
namespace KiTechSoftware\Kivo;
final class Formatting {
    public static function format(string $source,string $mode,Limits $lim): string{
        if(!in_array($mode,['standard','inline','compact'],true))throw new Failure('SYNTAX','format','unknown mode');
        $ts=Syntax::scan($source,$lim);(new Parser($ts,$lim))->statements();
        $chars=preg_split('//u',$source,-1,PREG_SPLIT_NO_EMPTY);
        $sub=fn($a,$b)=>implode('',array_slice($chars,$a,$b-$a));
        $open=fn($k)=>in_array($k,['{','[','('],true);$close=fn($k)=>in_array($k,['}',']',')'],true);
        $line=fn($t)=>$t['kind']==='comment'&&(str_starts_with($t['raw'],'#')||str_starts_with($t['raw'],'//'));
        $sig=[];foreach($ts as $i=>$t)if(!in_array($t['kind'],['nl','end','comment',',',';'],true))$sig[]=$i;
        $selectors=[];$path=false;foreach($sig as $j=>$i){$t=$ts[$i];if($j>0&&$ts[$sig[$j-1]]['end']!==$t['start'])$path=false;
            if(in_array($t['kind'],['$','...'],true)){$path=true;continue;}
            if($path){if($t['kind']==='[')$selectors[$j]=true;elseif(!in_array($t['kind'],[']','.','@',':','id','str','num'],true))$path=false;}
        }
        $multi=[];$opens=[];foreach($sig as $j=>$i){$k=$ts[$i]['kind'];if($open($k))$opens[]=$j;
            elseif($close($k)&&$opens){$a=array_pop($opens);$hard=false;foreach(array_slice($ts,$sig[$a]+1,$i-$sig[$a]-1) as $t)if($t['kind']==='multi'||$line($t)||($t['kind']==='comment'&&str_contains($t['raw'],"\n")))$hard=true;
                $multi[$a]=!isset($selectors[$a])&&($mode==='standard'||($mode==='inline'&&$hard));}
        }
        $out='';$stack=[];
        $newline=function($d,$n=1)use(&$out){$out.=str_repeat("\n",$n).str_repeat('    ',$d);};
        $comments=function($a,$z,$first,$last,$d,$force)use(&$out,$ts,$sub,$newline,$mode,$chars){
            $cursor=$a;$wrote=false;
            foreach(array_slice($ts,$first,$last-$first) as $t)if($t['kind']==='comment'){
                $n=substr_count($sub($cursor,$t['start']),"\n");if($n>0){if($cursor!==$a||$out!=='')$newline($d,$n);}
                elseif($out!==''&&($t['start']>$cursor||$mode!=='compact'))$out.=' ';
                $out.=$t['raw'];$cursor=$t['end'];$wrote=true;
            }
            if($wrote){$n=substr_count($sub($cursor,$z),"\n");if($n>0||$force)$newline($d,max($n,1));elseif($z<count($chars))$out.=' ';}
        };
        if(!$sig)$comments(0,count($chars),0,count($ts),0,false);
        else{
            $comments(0,$ts[$sig[0]]['start'],0,$sig[0],0,false);
            foreach($sig as $j=>$i){$t=$ts[$i];
                if($j>0){$pi=$sig[$j-1];$p=$ts[$pi];$gap=array_slice($ts,$pi+1,$i-$pi-1);$boundary=false;$comment=false;$linegap=false;
                    foreach($gap as $g){if(in_array($g['kind'],['nl',',',';'],true))$boundary=true;if($g['kind']==='comment')$comment=true;if($line($g))$linegap=true;}
                    $d=count($stack)-($close($t['kind'])&&$stack?1:0);$m=$stack?end($stack):false;
                    if($comment){
                        if($boundary&&!$open($p['kind'])&&!$close($t['kind'])){if($stack)$out.=',';elseif($mode==='compact'&&!$linegap)$out.=';';}
                        $comments($p['end'],$t['start'],$pi+1,$i,$d,($m&&($open($p['kind'])||$close($t['kind'])||$boundary))||(!$stack&&$boundary&&$mode!=='compact'));
                    }elseif($close($t['kind'])){if(!$open($p['kind'])&&$m)$newline($d);}
                    elseif($open($p['kind'])){if($m)$newline($d);}
                    elseif($boundary){if($d===0){if($mode==='compact')$out.=';';else $newline(0);}elseif($m){$out.=',';$newline($d);}else $out.=','.($mode==='compact'?'':' ');}
                    else{$space=true;if($t['kind']==='['&&isset($selectors[$j]))$space=false;
                        elseif(in_array($t['kind'],['=',':=','(','{','['],true)||in_array($p['kind'],['=',':='],true))$space=$mode!=='compact';
                        elseif(in_array($t['kind'],[':','.'],true)||in_array($p['kind'],[':','.','@','$','...'],true))$space=false;
                        if($space)$out.=' ';
                    }
                }
                if($close($t['kind'])&&$stack)array_pop($stack);$out.=$t['raw'];if($open($t['kind']))$stack[]=$multi[$j]??false;
            }
            $last=end($sig);$comments($ts[$last]['end'],count($chars),$last+1,count($ts),0,false);
        }
        if(!str_ends_with($out,"\n"))$out.="\n";
        if(strlen($out)>$lim->get('expansionBytes'))throw new Failure('RESOURCE','format','output budget exceeded');return $out;
    }
}
