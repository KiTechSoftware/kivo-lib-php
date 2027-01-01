<?php
declare(strict_types=1);
namespace KiTechSoftware\Kivo;

final class Failure extends \Exception {
    public function __construct(public string $kind, public string $phase, string $message, public ?int $start=null, public ?int $end=null) { parent::__construct($message); }
}
final class Name {
    public function __construct(public string $local, public string $ns='') {}
    public function key(): string { return strlen($this->ns).':'.$this->ns.$this->local; }
    public static function cmp(self $a,self $b): int { return strcmp($a->ns,$b->ns) ?: strcmp($a->local,$b->local); }
}
final class Value {
    public array $properties=[], $attributes=[], $items=[], $namespaces=[];
    public function __construct(public string $kind,public string $text='') {}
    public function with(array $attrs): self { $v=clone $this;$v->attributes=$attrs;return $v; }
}
final class Limits {
    public array $v=['sourceBytes'=>1048576,'nesting'=>128,'tokens'=>100000,'visits'=>100000,'expansionBytes'=>8388608,
        'numericDigits'=>4096,'decimalExponent'=>10000,'commentDepth'=>64,'importedDocuments'=>256,'importDepth'=>32,
        'aggregateBytes'=>8388608,'aggregateTokens'=>800000,'patternLength'=>4096,'patternRepetition'=>1000,
        'patternWork'=>1000000,'schemaApplications'=>100000];
    public function __construct(array $v=[]) { foreach($v as $k=>$n) if(isset($this->v[$k]) && is_int($n)) $this->v[$k]=max(0,$n); }
    public function get(string $k): int { return $this->v[$k]; }
}
final class Syntax {
    private static ?array $ranges=null;
    public static function cp(string $c): int {
        $a=array_values(unpack('C*',$c));$n=$a[0];if($n<128)return $n;
        $n &= (1<<(7-count($a)))-1;foreach(array_slice($a,1) as $b)$n=($n<<6)|($b&63);return $n;
    }
    public static function scalar(int $n): string {
        if($n<0x80)return chr($n);
        if($n<0x800)return chr(0xc0|($n>>6)).chr(0x80|($n&63));
        if($n<0x10000)return chr(0xe0|($n>>12)).chr(0x80|(($n>>6)&63)).chr(0x80|($n&63));
        return chr(0xf0|($n>>18)).chr(0x80|(($n>>12)&63)).chr(0x80|(($n>>6)&63)).chr(0x80|($n&63));
    }
    public static function inside(string $c,string $key): bool {
        self::$ranges ??= json_decode(file_get_contents(__DIR__.'/xid-ranges.json'),true,512,JSON_THROW_ON_ERROR);
        $a=self::$ranges[$key];$n=self::cp($c);$l=0;$h=count($a);
        while($l<$h){$m=($l+$h)>>1;if($a[$m][1]<$n)$l=$m+1;else $h=$m;}
        return $l<count($a)&&$a[$l][0]<=$n;
    }
    public static function start(string $c): bool { return $c==='_' || ($c!=='' && self::inside($c,'XID_Start')); }
    public static function more(string $c): bool { return $c==='_'||$c==='-'||($c!=='' && self::inside($c,'XID_Continue')); }
    public static function name(string $s): bool {
        $a=preg_split('//u',$s,-1,PREG_SPLIT_NO_EMPTY);if(!$a||!self::start($a[0]))return false;
        foreach(array_slice($a,1) as $c)if(!self::more($c))return false;return true;
    }
    public static function scan(string $source,Limits $lim): array {
        if(!preg_match('//u',$source))throw new Failure('SYNTAX','lex','invalid UTF-8',0,strlen($source));
        if(strlen($source)>$lim->get('sourceBytes'))throw new Failure('RESOURCE','lex','source limit exceeded');
        $s=preg_split('//u',$source,-1,PREG_SPLIT_NO_EMPTY);$n=count($s);$off=[0];
        foreach($s as $c)$off[]=end($off)+strlen($c);
        $i=($s[0]??'')==="\u{feff}"?1:0;$out=[];$count=0;
        $at=function(string $x)use(&$i,$s,$n):bool{$a=preg_split('//u',$x,-1,PREG_SPLIT_NO_EMPTY);return $i+count($a)<=$n && array_slice($s,$i,count($a))===$a;};
        $add=function(string $k,int $a,?string $text=null)use(&$i,&$out,&$count,$s,$off,$lim):void{
            $raw=implode('',array_slice($s,$a,$i-$a));
            if(!in_array($k,['nl','comment','end'],true)&&++$count>$lim->get('tokens'))throw new Failure('RESOURCE','lex','token limit exceeded');
            $out[]=['kind'=>$k,'raw'=>$raw,'text'=>$text??$raw,'start'=>$i===$a?$a:$a,'end'=>$i,'byte'=>$off[$a],'byteEnd'=>$off[$i]];
        };
        $bad=function(int $a,int $b,string $m)use($off):never{throw new Failure('SYNTAX','lex',$m,$off[$a],$off[$b]);};
        while($i<$n){
            $a=$i;$c=$s[$i];
            if($c===' '||$c==="\t"){$i++;continue;}
            if($c==="\n"||$at("\r\n")){$i+=$c==="\r"?2:1;$add('nl',$a);continue;}
            if($c==='#'||$at('//')){while($i<$n&&!in_array($s[$i],["\r","\n"],true))$i++;$add('comment',$a);continue;}
            if($at('/*')){$i+=2;$d=1;while($i<$n&&$d){if($at('/*')){$i+=2;if(++$d>$lim->get('commentDepth'))throw new Failure('RESOURCE','lex','comment depth exceeded');}elseif($at('*/')){$i+=2;$d--;}else $i++;}if($d)$bad($a,$i,'unclosed comment');$add('comment',$a);continue;}
            if($c==='"'||$c==="'"){
                $del=$at($c.$c.$c)?$c.$c.$c:$c;$l=strlen($del);$i+=$l;$v='';
                while($i<$n&&!$at($del)){
                    $x=$s[$i++];if($l===1&&self::cp($x)<32)$bad($i-1,$i,'control in string');
                    if($c==='"'&&$x==='\\'){
                        if($i===$n)break;$e=$s[$i++];$esc=['"'=>'"','\\'=>'\\','/'=>'/','b'=>"\x08",'f'=>"\x0c",'n'=>"\n",'r'=>"\r",'t'=>"\t"];
                        if(isset($esc[$e]))$x=$esc[$e];
                        elseif($e==='u'){
                            $h=implode('',array_slice($s,$i,4));if(strlen($h)!==4||!ctype_xdigit($h))$bad($a,$i,'invalid Unicode escape');$u=hexdec($h);$i+=4;
                            if($u>=0xd800&&$u<=0xdbff){
                                if(!$at('\\u'))$bad($a,$i,'invalid surrogate');$i+=2;$h=implode('',array_slice($s,$i,4));
                                if(strlen($h)!==4||!ctype_xdigit($h)||hexdec($h)<0xdc00||hexdec($h)>0xdfff)$bad($a,$i,'invalid surrogate');
                                $u=0x10000+(($u-0xd800)<<10)+(hexdec($h)-0xdc00);$i+=4;
                            }elseif($u>=0xdc00&&$u<=0xdfff)$bad($a,$i,'invalid surrogate');
                            $x=self::scalar($u);
                        }else $bad($a,$i,'invalid escape');
                    }
                    $v.=$x;
                }
                if($i===$n)$bad($a,$i,'unclosed string');$i+=$l;$add($l===3?'multi':'str',$a,$v);continue;
            }
            if(self::start($c)){$i++;while($i<$n&&self::more($s[$i]))$i++;$add('id',$a);continue;}
            if(ctype_digit($c)||(($c==='+'||$c==='-')&&isset($s[$i+1])&&ctype_digit($s[$i+1]))){
                $i++;while($i<$n&&preg_match('/^[a-zA-Z0-9_.+-]$/D',$s[$i]))$i++;
                $raw=implode('',array_slice($s,$a,$i-$a));
                if(!preg_match('/^[+-]?(?:0[xX][0-9a-fA-F](?:_?[0-9a-fA-F])*|0[bB][01](?:_?[01])*|0[oO][0-7](?:_?[0-7])*|(?:0|[1-9](?:_?[0-9])*)(?:\.[0-9](?:_?[0-9])*)?(?:[eE][+-]?[0-9](?:_?[0-9])*)?)$/D',$raw))$bad($a,$i,'invalid number');
                $v=strtolower(str_replace('_','',ltrim($raw,'+-')));$rad=preg_match('/^0[xob]/',$v);
                $digits=$rad?strlen($v)-2:strlen(preg_replace('/[^0-9]/','',$v));
                if($digits>$lim->get('numericDigits'))throw new Failure('RESOURCE','lex','numeric digit limit exceeded');
                if(!$rad&&preg_match('/e([+-]?[0-9]+)$/',$v,$m)&&abs((float)$m[1])>$lim->get('decimalExponent'))throw new Failure('RESOURCE','lex','decimal exponent limit exceeded');
                $add('num',$a);continue;
            }
            if($at('...')){$i+=3;$add('...',$a);continue;}
            if($at(':=')){$i+=2;$add(':=',$a);continue;}
            if(str_contains('{}[](),;:=@$ .',$c)&&$c!==' '){$i++;$add($c,$a);continue;}
            $bad($a,$a+1,'unexpected character');
        }
        $add('end',$i);return $out;
    }
}
