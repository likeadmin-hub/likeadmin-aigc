<?php
declare(strict_types=1);
use app\common\service\app\aigc_ppt\Deck;
require_once dirname(__DIR__,2).'/app/common/service/app/aigc_ppt/Deck.php';
function verifyStyle(bool $ok,string $name): void {
    if (!$ok) throw new RuntimeException($name);
    echo "PASS $name\n";
}
$page=['slide_id'=>'main','background'=>'#123456','notes'=>'notes','objects'=>[
    ['object_id'=>'caption','kind'=>'text','text'=>"First\nSecond",'box'=>[50,50,600,140]],
    ['object_id'=>'chart','kind'=>'chart','chart'=>'line','rows'=>[['x','y'],['1','29'],['2','-3']],'box'=>[50,220,640,400]],
    ['object_id'=>'table','kind'=>'table','rows'=>[['name','age'],['Lee','30']],'box'=>[720,240,520,400]]
]];
$old=Deck::check(['schema_version'=>'deck.v2','slides'=>[$page]],5,[]);
verifyStyle(Deck::check($old,5,[])===$old,'plain v2 needs no migration');
$page['section']='Overview';
$page['paint']=['type'=>'image','asset_id'=>7,'opacity'=>92];
$page['objects'][0]+=['list'=>'number','link'=>'https://www.example.org/a?q=1&b=2','lineHeight'=>48,'underline'=>true,
    'strike'=>true,'align'=>'center','vAlign'=>'bottom','textOpacity'=>74,
    'stroke'=>['color'=>'#aabbcc','width'=>3,'dash'=>'dot','opacity'=>70],
    'shadow'=>['color'=>'#123456','blur'=>12,'x'=>-4,'y'=>10,'opacity'=>30],
    'paint'=>['type'=>'gradient','angle'=>45,'end'=>'#002447','opacity'=>50]];
$page['objects'][1]+=['legend'=>false,'axes'=>false,'gridlines'=>false,'values'=>true,'seriesColors'=>['#444444','#cdcdcd']];
$page['objects'][2]+=['cells'=>['1:0'=>['fill'=>'#aabbcc','italic'=>true,'vAlign'=>'middle']],'colWidths'=>[4,7],'rowHeights'=>[9,7],
    'merges'=>[[0,0,1,2]],'headerColumn'=>true,'borders'=>'inside','headerRow'=>false,'bandedRows'=>false,'link'=>'#main'];
foreach (Deck::CHARTS as $type) {
    $page['objects'][1]['chart']=$type;
    $canonical=Deck::check(['schema_version'=>'deck.v2','slides'=>[$page]],5,[7],$old,true);
    $read=Deck::check(json_decode(Deck::encode($canonical),true),5,[7],$canonical,true);
    verifyStyle($canonical==$read&&$canonical['slides'][0]['objects'][1]['chart']===$type,'reopen '.$type);
}
$stored=$canonical['slides'][0];
verifyStyle($stored['paint']==$page['paint']&&$stored['section']==='Overview','image fill and section');
$untitled=['slide_id'=>'second','section'=>'','objects'=>[]];
$continued=['slide_id'=>'third','objects'=>[]];
$sections=Deck::check(['schema_version'=>'deck.v2','slides'=>[$page,$untitled,$continued]],5,[7]);
$sections=Deck::check(json_decode(Deck::encode($sections),true),5,[7]);
verifyStyle(($sections['slides'][1]['section']??null)===''&&!isset($sections['slides'][2]['section']),'untitled section survives save and reopen');
foreach ($page['objects'] as $i=>$o) verifyStyle($o==array_diff_key($stored['objects'][$i],['manual_fields'=>1]),'persist item '.$i.' including false and zero');
verifyStyle(Deck::slideImages($stored)===[7],'fill participates in ownership checks');
foreach (['stroke','link','vAlign','lineHeight','strike','shadow'] as $key) verifyStyle(in_array($key,$stored['objects'][0]['manual_fields'],true),'protected '.$key);
$result=Deck::propose($canonical,[['object_id'=>'caption','set'=>['link'=>'https://example.com','paint'=>['type'=>'none']]]],['main'],[],[7]);
verifyStyle(empty($result['operations']),'AI edits cannot inject decorations or links');
function rejectStyle(array $test,string $why): void {
    try {Deck::check($test,5,[7]);}
    catch (InvalidArgumentException) {verifyStyle(true,'reject '.$why);return;}
    throw new RuntimeException('accepted '.$why);
}
$candidate=$canonical;
$candidate['slides'][0]['objects'][0]['text']="甲🌷日\nEnd";
$marks=[['start'=>1,'end'=>2,'bold'=>false,'color'=>'#5687aa'],['start'=>4,'end'=>7,'underline'=>false,'fontSize'=>48,'textOpacity'=>0]];
$candidate['slides'][0]['objects'][0]['runs']=$marks;
$rich=Deck::check($candidate,5,[7],$canonical,true);
$caption=$rich['slides'][0]['objects'][0];
verifyStyle($caption['runs']==$marks&&in_array('runs',$caption['manual_fields'],true),'unicode text runs and manual styles');
verifyStyle(Deck::check($rich,5,[7],$rich)===$rich,'styled text reopen');
$untouched=Deck::check($candidate,5,[7]);
$result=Deck::propose($untouched,[['object_id'=>'caption','set'=>['text'=>'A','runs'=>[]]]],['main'],[],[7]);
verifyStyle(empty($result['operations']),'protect ranged lettering on rewrite');
foreach ([[-1,3],[1,1],[2,1],[6,8],['1',2],[1.25,2]] as [$start,$end]) {
    $test=$rich;
    $test['slides'][0]['objects'][0]['runs']=[compact('start','end')+['bold'=>true]];
    rejectStyle($test,'out-of-bounds text run');
}
$test=$rich;
$test['slides'][0]['objects'][0]['runs'][1]['start']=1;
rejectStyle($test,'overlapping text runs');
$test=$rich;
$test['slides'][0]['objects'][1]['runs']=$marks;
rejectStyle($test,'text runs on charts');
foreach (['javascript:alert(1)','//host','file:///file','data:text/html,x','https://user:pass@example.org','https://a" x="b',"https://a\nb",'#page/a'] as $i=>$link) {
    $candidate=$canonical;
    $candidate['slides'][0]['objects'][0]['link']=$link;
    rejectStyle($candidate,'invalid link '.$i);
}
foreach (['paint'=>['type'=>'image','asset_id'=>99],'shadow'=>['blur'=>1e8],'textOpacity'=>500,'lineHeight'=>0] as $k=>$v) {
    $candidate=$canonical;
    $candidate['slides'][0]['objects'][0][$k]=$v;
    rejectStyle($candidate,$k);
}
$candidate=$canonical;
$candidate['slides'][0]['paint']['asset_id']=12;
rejectStyle($candidate,'foreign page asset');
$candidate=$canonical;
$candidate['slides'][0]['objects'][2]['cells']['2:0']=['fill'=>'#ffffff'];
rejectStyle($candidate,'out of bounds cell');
foreach ([[1,1,1,2],[0,0,2,2],[-1,0,2,2],[0,0,1,1]] as $m) {
    $candidate=$canonical;
    $candidate['slides'][0]['objects'][2]['merges'][]=$m;
    rejectStyle($candidate,'invalid or overlapping table span');
}

// The review renderer must always read owned images as the caller, even after
// drawing a polygon whose midpoint previously shadowed the user argument.
require_once dirname(__DIR__,2).'/app/common/service/app/aigc_ppt/SlideProof.php';
use app\common\service\app\aigc_ppt\SlideProof;
final class ProofImages {
    static function image(int $t,int $u,int $id): string {
        if ($t!==123||$u!==456||$id!==7) throw new RuntimeException('incorrect owner');
        $img=imagecreatetruecolor(4,4);
        imagefill($img,0,0,0x00cc00);
        ob_start();imagepng($img);return (string)ob_get_clean();
    }
}
if (SlideProof::available()) {
    class_alias(ProofImages::class,'app\common\service\app\aigc_ppt\Assets');
    $slide=['background'=>'#ff0000','paint'=>['type'=>'gradient','end'=>'#0000ff','angle'=>90],'objects'=>[
        ['kind'=>'shape','box'=>[10,20,210,210],'geometry'=>'diamond'],
        ['kind'=>'image','box'=>[560,285,160,150],'asset_id'=>7],
        ['kind'=>'text','box'=>[460,500,240,100],'text'=>"Hello\nWorld",'vAlign'=>'bottom','list'=>'number','underline'=>true],
        $stored['objects'][2]
    ]];
    require_once dirname(__DIR__,2).'/app/common/service/app/aigc_ppt/ArtDirection.php';
    $raster=imagecreatefromstring(SlideProof::jpeg(123,456,$slide));
    verifyStyle((imagecolorat($raster,640,360)&0xff00)>0xb000,'owned picture after non-rectangular shapes');
    verifyStyle(imagecolorat($raster,20,4)>0xe00000&&(imagecolorat($raster,1250,4)&255)>210,'gradient raster matches the page direction');
    $example=['background'=>'#ffffff','objects'=>[['kind'=>'text','box'=>[80,60,840,300],'text'=>"新人培训\n开始",'color'=>'#0033ff',
        'fontSize'=>64,'runs'=>[['start'=>2,'end'=>4,'bold'=>true,'color'=>'#ee3312','fontSize'=>86,'underline'=>true]]]]];
    $proof=imagecreatefromstring(SlideProof::jpeg(123,456,$example));
    $blue=$red=0;
    for ($y=60;$y<180;$y+=2) for ($x=80;$x<470;$x+=2) {
        $pixel=imagecolorat($proof,$x,$y);
        if (($pixel>>16)-($pixel&255)>90) $red++;
        if (($pixel&255)-($pixel>>16)>90) $blue++;
    }
    verifyStyle($blue>60&&$red>60,'review raster shows both text styles');

}
