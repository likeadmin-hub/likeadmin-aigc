<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\{CreativeDelivery,CreativeImageReference as Source,CreativeProjectHistory};
use app\common\service\agent\CreativeOrder;
require dirname(__DIR__,2).'/vendor/autoload.php';

function referenceCheck(bool $ok,string $name): void {
    if (!$ok) throw new RuntimeException($name);
}
$p=['_task_mode'=>'pilot','_decision_version'=>18];
$file='of_'.str_repeat('a',32);
$asset=['file_id'=>$file,'mime'=>'image/png'];
$context=['focus_assets'=>[$asset],'focus'=>['source'=>'current_attachments','file_ids'=>[$file]]];
foreach ([
    '不要只写文案，我需要一张书屋开业海报。选定的标志仅作参考图，无需解读。等我确认再生成。'=>'reference',
    '用这个 Logo 再做一张开业海报'=>'reference',
    '把刚才那张图改成竖版，比例 3:4。保留主体、标题和配色，先出制作方案，等我确认后再生成。'=>'reference',
    '请把上一张海报改成横版'=>'reference','Make this image portrait.'=>'reference',
    '其他都不变，只把刚才那张海报的标题改成“周末，来读书”。'=>'exact',
    '其他都不变，只修改标题'=>'exact',
    '其他都不变，只修改标题，允许重绘'=>'',
    '帮我解释一下怎么把刚才那张图改成竖版'=>'','不要把刚才那张图改成竖版'=>'','只改标题是什么意思？'=>'',
    '用这个 Logo 做一张开业海报，先识别图里的文字'=>'','把前一张幻灯片只改标题'=>'',
    '设计两张海报，图仅作参考图'=>'','请把这张图片改成竖版的操作步骤整理为文档'=>'',
    '写一篇主题为“把刚才那张图改成竖版”的短文'=>'',
] as $text=>$expected) {
    $prefs=$p;
    CreativeDelivery::capture($prefs,$text);
    $intent=Source::intent($prefs,$text);
    referenceCheck($intent===$expected,$text.' got '.$intent);
    referenceCheck(Source::intent(['_decision_version'=>17]+$prefs,$text)==='','v17 changed');
    referenceCheck(Source::intent(['_workspace'=>['app'=>'aigc_canvas']]+$prefs,$text)==='','canvas changed');
    $run=['content'=>$text,'attachments'=>[$asset],'preferences'=>$prefs];
    $choice=Source::resolve($run,$prefs,$context);
    if ($expected==='exact') referenceCheck(($choice['reason']??'')==='flat_artwork','no flat warning');
    if ($expected!=='reference') continue;
    referenceCheck(($choice['input']['file_id']??'')===$file,'unbound');
    foreach ([$context+['other'=>1],['focus_assets'=>[$asset,$asset]]+$context] as $i=>$ctx) {
        if (!$i) $ctx['focus']['file_ids'][]='other';
        referenceCheck((Source::resolve($run,$prefs,$ctx)['reason']??'')==='select_original','ambiguous');
    }
    $run['preferences']['_image_input']=$choice['input'];
    referenceCheck(Source::bind($run,'aigc_image',[])===['reference_images'=>[$file]],'bind');
    foreach ([['aigc_video',[]],['aigc_image',['reference_images'=>['other']]],['aigc_image',['reference_images'=>[]]]] as [$code,$params]) {
        try { Source::bind($run,$code,$params); throw new RuntimeException('untrusted reference'); }
        catch (InvalidArgumentException) {}
    }
}
referenceCheck(CreativeOrder::requested('把刚才那张图改成竖版',false)===[],'legacy order');
$history=CreativeProjectHistory::indexes(['_image_input'=>['artifact_id'=>13],'_creative_project'=>['version'=>2]],[],14);
referenceCheck($history['parents']===[13],'missing link');
echo "PASS single original binding, refusal of substitutes, no-charge flat edit clarification and legacy isolation\n";
