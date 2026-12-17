<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\{CreativeDelivery,CreativeImageReference as Source,CreativeProjectHistory};
use app\common\service\agent\{CreativeOrder,CreativeAccess,TurnInput,DecisionStream,TurnDecision,DecisionTools};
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
    '只改海报上的活动日期，其他都不变。'=>'exact',
    '只把海报活动日期换成周五'=>'exact',
    'Only change the event date on this poster.'=>'exact',
    '活动日期怎么修改？'=>'','只改幻灯片活动日期'=>'','只改日期，允许重绘'=>'',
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
$brief='不要只写文案，我需要一张书屋开业海报。选定的纸船标志仅作参考图，无需解读。等我确认再生成。';
$policy=CreativeAccess::policy(TurnInput::fromEvents($brief,null,''),false,false,'',false,targets:CreativeDelivery::targets($brief,true),extended:true,boundImage:true);
referenceCheck($policy->reviewTool()==='aigc_image' && !$policy->offers('aigc_video') && !$policy->canSubmit(),'closed review');
$seen=[];
$stream=new DecisionStream(new TurnDecision([],policy:$policy),new DecisionTools(),static function($s)use(&$seen){$seen[]=$s;},null);
foreach (['【当前','阶段指令】','只调用 draft_aigc_image'] as $part) $stream('delta',['delta'=>$part]);
try {
    $stream->resolve(['content'=>'【当前阶段指令】只调用 draft_aigc_image','finish_reason'=>'stop']);
    throw new RuntimeException('routing notes were returned');
} catch (InvalidArgumentException) {}
referenceCheck(!$seen,'routing notes were streamed');
$stream=new DecisionStream(new TurnDecision([],policy:$policy),new DecisionTools(),static function($s)use(&$seen){$seen[]=$s;},null);
foreach (['[','上下文摘','要]',"分段内容\n",'[/上下文','摘要]'] as $part) $stream('delta',['delta'=>$part]);
referenceCheck(!$seen,'partial context should stay hidden');
$stream('delta',['delta'=>"\n两个方向"]);
$clean=$stream->resolve(['content'=>"[上下文摘要]分段内容\n[/上下文摘要]\n两个方向",'finish_reason'=>'stop']);
referenceCheck($clean['text']==='两个方向'&&$seen===['两个方向'],'strip only the hidden preamble');
referenceCheck(DecisionStream::body('[上下文摘要] 示例','请展示 [上下文摘要]')==='[上下文摘要] 示例','literal marker in user content');
referenceCheck(DecisionStream::body('代码 [上下文摘要]','')==='代码 [上下文摘要]','literal marker in body');
referenceCheck(DecisionStream::body('[上下文摘要]未完成','')==='','unclosed recap');
$claim='我没有提交任何生成，也没有扣费。你可以选定 A 或 B。';
referenceCheck(DecisionStream::body($claim,'先看两个方案，不要扣费生成。')==='我没有提交任何生成。对话费用以账单为准。你可以选定 A 或 B。','do not misstate the chat bill');
referenceCheck(DecisionStream::body('海报写“本次预览完全免费”。','先看方案')==='海报写“本次预览完全免费”。','do not rewrite creative copy');
referenceCheck(DecisionStream::body('本次预览没有扣费。','只要报价')==='对话费用以账单为准。','preview scope');
echo "PASS single original binding, refusal of substitutes, no-charge flat edit clarification and legacy isolation\n";
