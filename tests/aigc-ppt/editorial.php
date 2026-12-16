<?php
declare(strict_types=1);

use app\common\service\app\aigc_ppt\{ArtDirection,Composition,CreativeDirection,Deck,DesignDirector,DesignReview,NativeLayout,StudioCheck,WorkPlan};

require dirname(__DIR__,2).'/vendor/autoload.php';

$checks=0;
function verifyLayout(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
    ++$GLOBALS['checks'];
}
function objectByText(array $slide,string $text): array {
    foreach ($slide['objects'] as $o) if (($o['text']??null)===$text) return $o;
    throw new RuntimeException('Missing text '.$text);
}
$cases=[
    ['intent'=>'opening','title'=>'听见城市的夜晚','summary'=>'声音档案展  /  田野录音与创作笔记'],
    ['intent'=>'comparison','title'=>'两种镜头，两个观察距离','summary'=>'先确定要让观众看清动作，还是看见动作发生的环境。',
        'blocks'=>['广角镜头保留街道与人群，让观众看清人物所处的空间。','长焦镜头收窄视野，突出人物的表情和细小动作。']],
    ['intent'=>'sequence','title'=>'第一次录音，先试录再收声',
        'blocks'=>['01   选择位置，避开风口与持续的机械噪声。','02   录一段环境声，戴上耳机检查底噪。','03   标记时间与地点，保存原始文件。']],
    ['intent'=>'evidence','title'=>'周末到馆人数增加','summary'=>'周日接待了 240 位观众，较周五增加一倍。',
        'rows'=>[['日期','人数'],['周五','120'],['周六','195'],['周日','240']],'native_chart'=>'bar','evidence'=>'模拟数据'],
    ['intent'=>'statement','title'=>'What can the first 30 days tell us about retention?',
        'summary'=>'A return visit is only one signal.',
        'blocks'=>['Compare cohorts with the same observation window.','Separate a repeat visit from a completed task.']],
    ['intent'=>'evidence','title'=>'试点门店的每周订单量','summary'=>'东区第三周暂缺记录，南区第二周确认为零。','evidence'=>'示例记录',
        'rows'=>[['门店','第 1 周','第 2 周','第 3 周'],['东区','12','17',''],['南区','8','0','6'],['北区','14','12','15']],'native_chart'=>'table'],
    ['intent'=>'comparison','title'=>'从 API 到离线文件，按更新频率选择数据交付方式',
        'blocks'=>['实时接口适合需要即时更新的库存查询。','每日快照适合固定时间核对的经营报表。','离线文件便于审计与留档，也能在无网络时读取。']],
    ['intent'=>'action','title'=>'下次观察，记录潮位与水温','summary'=>'把同一片潮间带在不同季节的记录放在一起比较。',
        'blocks'=>['出发前，确认点位编号，校准温度计。','到达后，在同一位置拍照，写下时间和读数。','返回后，核对记录并上传原图。']],
    ['intent'=>'statement','title'=>'留一点安静给观众。']
];
$light=['paper'=>'#FAF9F6','ink'=>'#162F36','accent'=>'#06755A'];
$dark=['paper'=>'#132038','ink'=>'#FAF8F2','accent'=>'#76DECD'];
$slides=[];
$base=['notes'=>'','evidence'=>'','rows'=>[],'summary'=>'','blocks'=>[]];
$context=['plan'=>$cases,'page_tasks'=>WorkPlan::tasks($cases,$cases)];
foreach ($cases as $i=>$case) {
    $p=$case+$base;
    $brief=DesignDirector::instruction($context,$i+1);
    $rules=['intent'=>$p['intent'],'subheading'=>$p['summary']]+$brief;
    $palette=in_array($i,[0,6,8],true)?$dark:$light;
    $layout=ArtDirection::recover($p,false,0,$palette,$rules);
    $s=$layout['slide'];
    DesignReview::style($s,$rules);
    StudioCheck::repair($s,$rules);
    $issues=ArtDirection::inspect($s);
    verifyLayout(!$issues,"$i ".implode(' / ',$issues));
    $copy=CreativeDirection::copy($p);
    $refs=array_combine(array_map(fn($k)=>'t'.$k,range(1,count($copy))),array_keys($copy));
    $fit=DesignDirector::textFit($p,$refs,$rules);
    verifyLayout($fit['t1']['role']==='title'&&$fit['t1']['min_height']>=$fit['t1']['size'],'title role');
    if (isset($fit['t2'])) verifyLayout($fit['t2']['role']===($p['summary']?'summary':'body'),'optional subtitle');
    $actual=array_column($s['objects'],'text');sort($actual);sort($copy);
    verifyLayout($copy===$actual,"$i content changed");
    verifyLayout($s['background']===$palette['paper'],"$i palette");
    if ($p['rows']) {
        $data=array_values(array_filter($s['objects'],fn($o)=>isset($o['rows'])));
        verifyLayout(count($data)===1&&$data[0]['rows']===$p['rows']&&($data[0]['chart']??$data[0]['kind'])===$p['native_chart']&&
            $data[0]['source']===$p['evidence']&&Composition::dataFits($s),"native rows $i");
    }
    if ($p['blocks']) {
        $a=objectByText($s,$p['blocks'][0])['box'];$b=objectByText($s,$p['blocks'][1])['box'];
        if ($p['intent']==='comparison') verifyLayout($a[1]===$b[1]&&$a[0]+$a[2]<$b[0],"comparison $i");
        if ($p['intent']==='sequence') verifyLayout($a[0]===$b[0]&&$a[1]+$a[3]<$b[1],"sequence $i");
    }
    $slides[]=$s;
    $context['rhythm'][$i+1]=DesignDirector::profile($s);
}
// Display typography responds to the available space. A title is still one editable string.
$cover=objectByText($slides[0],$cases[0]['title']);
$subtitle=objectByText($slides[0],$cases[0]['summary']);
verifyLayout($cover['align']==='center'&&$cover['fontSize']>100&&$subtitle['color']===$dark['accent'],'cover hierarchy');
foreach (['专项复盘','团队季度工作计划与关键里程碑','How to turn early pilot feedback into a product launch decision',
    "Part one\nWhy tides change",str_repeat('项目说明',15)] as $heading) {
    $source=['title'=>$heading,'summary'=>'围绕事实和证据给出结论。']+$base;
    $page=ArtDirection::recover($source,false,0,['accent'=>'#EFEFEF']+$light,['intent'=>'opening'])['slide'];
    $label=objectByText($page,$heading);
    $sub=objectByText($page,$source['summary']);
    verifyLayout($label['align']==='center'&&abs($label['box'][0]*2+$label['box'][2]-1280)<=1&&
        $label['box'][1]+$label['box'][3]<$sub['box'][1]&&!ArtDirection::inspect($page),'focal layout '.$heading);
    verifyLayout(ArtDirection::contrast($page['background'],$sub['color'])>=4.5,'accent contrast');
}
$body=$context['rhythm'][2]['heading'];
$headline=objectByText($slides[4],$cases[4]['title']);
verifyLayout($headline['box'][2]<1136&&
    ArtDirection::textExtent($headline['text'],(int)$headline['fontSize'],(int)$headline['box'][2])['lines']===2,'balance long heading');
verifyLayout($body&&$context['rhythm'][3]['heading']===$body,'body heading');
$context['rhythm']=[4=>['heading'=>['x'=>99]+$body],2=>['heading'=>$body],1=>['heading'=>['x'=>120]+$body]];
verifyLayout(DesignDirector::instruction($context,3)['body_heading']===$body,'equal distance');
verifyLayout(!isset(DesignDirector::instruction($context,1)['body_heading']),'cover independence');
$context['guides']=[['from'=>2,'instruction'=>'第2页改用大字居中']];
verifyLayout(!isset(DesignDirector::instruction($context,2)['body_heading']),'local instruction');
verifyLayout(DesignDirector::instruction($context,3)['body_heading']['x']===99,'ignore bespoke page');
$p=$cases[1]+$base;
$rules=['intent'=>'comparison','body_heading'=>$body];
foreach (['fixed_size','fixed_column','requested_style'] as $lock) {
    verifyLayout(NativeLayout::candidate($p,false,$light,[$lock=>true]+$rules)===null,$lock);
}
$photo=ArtDirection::recover($cases[0]+$base,true,124,$dark,['intent'=>'opening']);
$images=array_values(array_filter($photo['slide']['objects'],fn($o)=>$o['kind']==='image'));
verifyLayout(count($images)===1&&$images[0]['object_id']===$photo['photoId']&&$images[0]['asset_id']===124&&$images[0]['fit']==='cover','photo');
$near=['title'=>'九个汉字用于测试啊']+$base;
$draft=[['background'=>'#FFFFFF','objects'=>[['t1',72,52,446,190,52,'#123456',700,'left']]]];
foreach ([true,false] as $custom) {
    $s=ArtDirection::compose($draft,$near,false,0,['t1'=>'title'],['intent'=>'statement','requested_style'=>$custom])['slide'];
    $o=objectByText($s,$near['title']);
    verifyLayout($custom?(int)$o['fontSize']===52:ArtDirection::textExtent($o['text'],(int)$o['fontSize'],446)['lines']===1,'headline wrapping '.json_encode([$custom,$o]));
}
$small=$slides[1];
foreach ($small['objects'] as &$o) if ($o['kind']==='text') $o['fontSize']=18;
unset($o);
$pick=fn($s)=>StudioCheck::alternative($s,$rules,$p,null,$light,false,'摄影讲座');
verifyLayout($pick($small)!==null,'improve a cramped design');
$small['objects'][0]['manual_fields']=['fontSize'];
verifyLayout($pick($small)===null,'respect manual formatting');
$deck=Deck::check(['schema_version'=>'deck.v2','slides'=>$slides],count($slides),[]);
if (in_array('--json',$argv,true)) echo json_encode($deck,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
else echo "PASS editorial layouts ($checks checks)\n";
