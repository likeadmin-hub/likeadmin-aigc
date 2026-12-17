<?php
declare(strict_types=1);

use app\common\service\agent\{TaskPlanner,TurnInput,CreativeAccess,PlanRevision,TurnDecision};
use app\common\service\app\aigc_llm\agent\{CreativeBrief,CreativeFlow,AgentMediaOptions,AgentDialogueDecision};

require dirname(__DIR__,2).'/vendor/autoload.php';

function flowCheck(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$orders=\app\common\service\app\aigc_llm\agent\CreativeDelivery::class;
$pending=['state'=>'needs_input','next'=>['tool_code'=>'aigc_image'],'later'=>[['tool_code'=>'aigc_video']]];
$original=$orders::targets('把排班存成一份 Word，然后根据它做海报，最后拿海报做视频。',true);
flowCheck(array_column($original,'kind')===['document','poster','video'],'missing outputs across references');
$resume=['_task_mode'=>'pilot','_decision_version'=>18,'_deliverables'=>$orders::targets('继续做海报。',true)];
$keep='用冷蓝色，继续做海报，后面的安排不变。先看方案。';
flowCheck(array_column($orders::remaining($resume,$keep,$pending,$original),'kind')===['poster','video'],'missing open checklist');
foreach (['继续原计划。'=>true,'后面的安排不变。先看方案。'=>false] as $request=>$required) {
    $turn=['_task_mode'=>'pilot','_decision_version'=>18,'mode'=>'auto'];
    $orders::capture($turn,$request);
    $rest=$orders::remaining($turn,$request,$pending,$original);
    flowCheck(count($rest)===2,'missing inherited original scope');
    $orders::resumePlan($turn,$request,$rest);
    flowCheck($turn['_requires_receipt']===$required && $turn['mode']==='ask'
        && count(array_unique(array_column($turn['_deliverables'],'target_id')))===2
        && !isset($turn['_approval_scope']), 'lost acceptance or inherited old execution '.$request);
    $gaps=\app\common\service\agent\TaskRequirements::gaps($turn,'aigc_image');
    flowCheck(array_column($gaps,'kind')===($required?['video']:[]),'resumed work missed an output');
}
foreach (['只做海报，后面的安排不变。','取消视频，后续照旧。','标题为“后续不变”。','只讨论，后续不变。','继续做海报。'] as $narrow) {
    flowCheck(!$orders::remaining($resume,$narrow,$pending,$original),'continuation widened the current order');
}
flowCheck(!$orders::remaining($resume,$keep,$pending,array_slice($original,0,2)),'model invented a next step');
flowCheck(!$orders::remaining($resume,$keep,['state'=>'awaiting_confirmation']+$pending,$original),'pending approval leaked');
$advice=CreativeAccess::policy(TurnInput::fromEvents('只回答问题，不要调用工具。活动有 80 位顾客，售出 46 件，请分析转化率和失败任务重试。',null,''),true,false,'',false);
$menu=new TurnDecision([],policy:$advice);
foreach ([CreativeBrief::direction($advice),CreativeBrief::direct($menu,[],'',[],''),CreativeBrief::tools($advice,'',[],'')] as $instruction) {
    flowCheck(str_contains($instruction,'去重人数') && str_contains($instruction,'原任务和回执')
        && str_contains($instruction,'不调用工具') && !$advice->canSubmit(),'evidence checks must not expand authority');
}
echo "PASS shared metric and retry guidance in answer-only, direct and tool instructions\n";

$video=['tool_code'=>'aigc_video','title'=>'短片','instruction'=>'使用真实主视觉','requires'=>[1]];
$doc=['tool_code'=>'document','title'=>'发布说明','instruction'=>'将海报内容写入文档','requires'=>[1]];
$tools=['aigc_video','document'];
foreach ([[0],[2],['1'],[1,1],[-1],[],[1,'asset'],true] as $invalid) {
    try {
        TaskPlanner::continuations([['requires'=>$invalid]+$video],$tools,true);
        throw new RuntimeException('bad edge accepted');
    } catch(InvalidArgumentException) {}
}
$stages=TaskPlanner::continuations([$doc,$video],$tools,true);
$state=['first'=>'aigc_image','state'=>'planned','active'=>null,'pending'=>$stages,'original'=>$stages,'completed'=>[]];
$run=['id'=>100,'tenant_id'=>3,'user_id'=>5,'content'=>'请直接生成一张产品海报，然后导出一份文档，再用海报制作5秒展示视频。'];
$prefs=['mode'=>'auto','_task_mode'=>'pilot','_decision_version'=>($argv[1]??'')==='v18'?18:17,'_sequence'=>$state];
CreativeFlow::seal($run,$prefs,$state['first']);
$after=TaskPlanner::advance($prefs['_sequence'],[17]);
flowCheck(TaskPlanner::advance($after,[])['state']==='needs_input','missing document');
$prefs['_sequence']=TaskPlanner::advance($after,[46]);
flowCheck($prefs['_sequence']['input_ids']===[17],'wrong upstream source');
$clause=CreativeFlow::clause($run,$prefs);
$gate=CreativeAccess::policy(TurnInput::fromEvents($run['content'],null,''),true,false,'aigc_video',false,$clause);
flowCheck($gate->authorized('再用海报制作5秒展示视频')&&!$gate->authorized('请直接生成一张产品海报'),'wrong authorization');
flowCheck(AgentMediaOptions::matchesRequest('aigc_video',$clause,['duration'=>5])
    && !AgentMediaOptions::matchesRequest('aigc_video',$clause,['duration'=>10]),'unexpected video duration');
foreach ([['mode'=>'ask'],['_guide_version'=>1],['_pilot_limit'=>1],['_workspace'=>['app'=>'aigc_canvas']],['_decision_version'=>16]] as $override) {
    flowCheck(CreativeFlow::clause($run,$override+$prefs)===null,'stale approval');
}
flowCheck(CreativeFlow::clause(['id'=>101]+$run,$prefs)===null,'another run');
foreach (['先给方案','不要提交','如果便宜','只想了解','用作示例'] as $prefix) {
    $other=$prefs; $other['_sequence']=$state;
    CreativeFlow::seal(['content'=>$prefix.'，'.$run['content']]+$run,$other,$state['first']);
    flowCheck(!isset($other['_sequence']['scope']),'unsafe scope');
}
$copy=$prefs;
$copy['_sequence']['active']['instruction']='另做一条';
flowCheck(CreativeFlow::clause($run,$copy)===null,'edited action');
$state['pending'][1]['requires']=[1,2];
$state=TaskPlanner::advance(TaskPlanner::advance($state,[11]),[33]);
flowCheck($state['input_ids']===[11,33],'fan-in receipts');
$state=['first'=>'aigc_image','state'=>'planned','active'=>null,'pending'=>[$video],'original'=>[$video],'completed'=>[]];
$pilot=['mode'=>'auto','_task_mode'=>'pilot','_decision_version'=>($argv[1]??'')==='v18'?18:17];
foreach (['','/product-launch ','/brand-kit，','/storyboard: '] as $prefix) {
    foreach (['请生成一张产品海报','请做一张产品海报','帮我做一个新品海报','请生成一张“春日”产品海报','请做一张「溪谷」开业海报'] as $start) {
        $end='再用海报制作八秒竖屏视频';
        $text=$prefix.$start.'，背景不放文字，'.$end.'。';
        $source=['content'=>$text,'preferences'=>$pilot]+$run;
        $policy=AgentDialogueDecision::policy($source,$pilot,false);
        flowCheck($policy->authorized($start,'aigc_image')&&$policy->authorized($prefix.$start,'aigc_image')
            && !$policy->authorized($start,'aigc_video') && !$policy->authorized('请做','aigc_image'),'bad target '.$text);
        $plan=$pilot+['_sequence'=>$state];
        CreativeFlow::seal($source,$plan,'aigc_image');
        $plan['_sequence']=TaskPlanner::advance($plan['_sequence'],[7]);
        $source['preferences']=$plan;
        flowCheck(AgentDialogueDecision::policy($source,$plan,false)->authorized($end,'aigc_video'),'bad continuation '.$text);
        flowCheck(!str_contains(CreativeFlow::requirements($source,$pilot,'aigc_image',[$video]),'竖屏'),'video spec leaked into image');
    }
}
foreach (['/unknown 请做一张海报','/product-launch 只做方案，先别做一张海报','/storyboard 只写分镜，做一个视频',
    '/brand-kit 如果便宜，请做一张海报','举例，请做一张海报','可以帮我做一张海报吗？','/product-launch 解释“请做一张海报”',
    '请做一张海报，先给我两个方向','请生成一张“只写分镜”产品海报','请生成一张“暂停”海报','请做一张「不扣费」海报',
    '请生成一张“春日”产品海报，先别提交','“请做一张海报”','请生成一张“春日”海报，示例“做视频”',
    '请做一张海报，先预览','请做一张海报，暂不扣费','请做一张海报，不要启动任务','请做一张海报文案','请做一张海报，先估算费用','请做一张海报，多少钱',
    '请做一张海报，先问问客户','先给报价，请做一张海报','请做一张海报，等确认再做视频','只需要设计思路，请做一张海报'] as $text) {
    $policy=AgentDialogueDecision::policy(['content'=>$text,'preferences'=>$pilot]+$run,$pilot,false);
    flowCheck(!$policy->authorized($text,'aigc_image')&&!$policy->authorized('请做一张海报','aigc_image'),'unsafe grant '.$text);
}
// Try the whole request and every individual clause. A later condition
// must still win when a model cites only the unrestricted opening command.
foreach ([
    ['请做一张活动海报',true],
    ['请生成一张海报的制作方法',false],
    ['请生成一张海报，先给点建议',false],
    ['请生成一份关于海报的报告',false],
    ['请生成一张海报和一张封面',false],
    ['Please create an article about posters',false],
    ['请生成一张海报，未经我同意不得下单',false],
    ['生成一张海报，费用待定',false],
    ['请生成一张海报，稍后再决定',false],
    ['帮我生成一张浅色产品海报，再用它制作5秒视频',true],
    ['请制作一幅新品插画',true],
    ['请做一张“雨林”新品海报',true],
    ['请生成一张横版主视觉，画面不放水印',true],
    ['/brand-kit 直接做一个宣传图',true],
    ['/product-launch 请制作一张咖啡店海报，并把海报做成视频',true],
    ['请做一张竖版海报，背景不加文字',true],
    ['请生成一张海报并用它制作5秒视频',true],
    ['帮我做一张主视觉，配色浅绿',true],
    ['先给我看两个方案再决定',false],
    ['这个活动要花多少钱才能做好',false],
    ['请做一张新品海报，先给两个方向',false],
    ['请做一张海报，等我说可以再下单',false],
    ['请做一张海报，预算最多10点',false],
    ['请生成一张海报，费用不要超过20算力',false],
    ['请生成一张产品海报的提示词',false],
    ['请生成海报文案',false],
    ['请做一张海报，先不付款',false],
    ['请生成一张海报，如果能免费再做',false],
    ['请做一张海报，先报个价',false],
    ['请生成一张海报，给我看报价再说',false],
    ['请做一张海报，先等等',false],
    ['请生成一张海报，等同事确认',false],
    ['请生成一张海报，别真的操作',false],
    ['举例说明“请生成一张海报”',false],
    ['请生成一张“不要提交”海报',false],
    ['/product-launch 帮我做一张海报，暂时只看草稿',false],
    ['请生成一张海报，先发方案让我看看',false],
    ['请生成一张海报，不用工具',false],
] as [$text,$expected]) {
    $policy=AgentDialogueDecision::policy(['content'=>$text,'preferences'=>$pilot]+$run,$pilot,false);
    $admitted=array_filter([$text,...CreativeAccess::clauses($text)],static fn($part)=>$policy->authorized($part,'aigc_image'));
    flowCheck((bool)$admitted===$expected,'unexpected media approval '.$text);
}
$copy=$pilot+['_sequence'=>$state];
CreativeFlow::seal(['content'=>'请做一张海报，再用海报制作视频的文案。']+$run,$copy,'aigc_image');
flowCheck(empty($copy['_sequence']['scope']),'video copy treated as a video order');
echo "PASS everyday instructions including budget, approvals, holds and writing-only requests\n";
$words='请生成一张产品海报并用它制作5秒展示视频';
$plan=$pilot+['_sequence'=>$state];
$source=['content'=>$words]+$run;
CreativeFlow::seal($source,$plan,'aigc_image');
$plan['_sequence']=TaskPlanner::advance($plan['_sequence'],[7]);
$second=AgentDialogueDecision::policy($source+['preferences'=>$plan],$plan,false);
flowCheck($second->authorized('并用它制作5秒展示视频','aigc_video')&&!$second->authorized($words),'conjoined actions');
$videoQuote=['duration'=>8,'ratio'=>'9:16','resolution'=>'1080p'];
foreach (['用原图制作八秒竖屏视频','做8秒9：16视频','8s 1080p 视频','请做一条 8 秒竖版短片'] as $text) {
    flowCheck(AgentMediaOptions::matchesRequest('aigc_video',$text,$videoQuote),'valid spec '.$text);
}
foreach (['横屏','16:9','十二秒','用原图做五秒视频','720p','三至八秒','5秒或8秒','正方形','横屏竖屏各一条'] as $text) {
    flowCheck(!AgentMediaOptions::matchesRequest('aigc_video',$text,$videoQuote),'bad spec '.$text);
}
flowCheck(AgentMediaOptions::matchesRequest('aigc_image','早上9:30开门，做一张海报',[]),'clock interpreted as ratio');
flowCheck(!AgentMediaOptions::matchesRequest('aigc_image','按原图做两张封面',['quantity'=>1]),'ignored reference quantity');
echo "PASS skill commands, ordinary phrasing, per-tool consent, negative requests and staged specifications\n";

// Use the full current utterance and every possible citation. A source,
// purpose, vague package or request for writing cannot authorize a job.
foreach ([
    '请生成一张产品海报用于社媒'=>'aigc_image',
    '请制作一张视频封面'=>'aigc_image',
    '请生成一张海报用于视频宣传'=>'aigc_image',
    '请用原海报制作一条视频'=>'aigc_video',
    '请为海报制作一首背景音乐'=>'aigc_music',
    '请生成一张海报，再用海报制作5秒视频'=>'aigc_image',
    'Create a poster for social media'=>'aigc_image',
    'Generate a video using the image'=>'aigc_video',
    '请生成一套新品上市物料'=>null,
    '请生成一张海报文案用于投放'=>null,
    '请生成产品视频的脚本用于短剧'=>null,
    '请生成一张产品海报的提示词发到群里'=>null,
    '请生成一张海报或者一段视频'=>null,
    '请生成一张图或视频'=>null,
    '请生成一个视频，预算最多 2 点'=>null,
    '请制作两条广告视频'=>null,
    '我们正在讨论，请生成一张海报'=>null,
    '请生成一份海报制作教程'=>null,
    'Generate a poster or video'=>null,
    'Create a script for a video'=>null,
    '请用参考图生成一套推广建议'=>null,
] as $text=>$expected) {
    $gate=AgentDialogueDecision::policy(['content'=>$text,'preferences'=>$pilot]+$run,$pilot,false);
    foreach (['aigc_image','aigc_video','aigc_music','speech_synthesis','forged'] as $code) {
        $granted=array_filter([$text,...CreativeAccess::clauses($text)],static fn($part)=>$gate->authorized($part,$code));
        flowCheck((bool)$granted===($code===$expected),"Unexpected $code approval for $text");
    }
}
foreach ([
    ['请制作海报',2,false],['请生成一张海报',2,false],['请生成两张插画',2,true],
    ['请生成两幅插画',1,false],['请用三张参考图制作海报',3,false],
] as [$brief,$n,$ok]) {
    flowCheck(AgentMediaOptions::matchesRequest('aigc_image',$brief,['quantity'=>$n])===$ok,'batch authority '.$brief);
}
echo "PASS explicit target, source vs output, purpose, writing, dependent stage and quantity\n";

// Original linear plan. After #1 is delivered, ask for a different #2 and
// reuse both #1 and #2 in the new #3, preserving the immutable receipts.
$next=TaskPlanner::advance(['receipts'=>[]]+$state,[71]);
$next['revision_from']=strlen('首稿');
$next['scope']='old';
$revision='改写文档，再用第一步海报和文档制作短片';
$choice=['action'=>'document','title'=>'开业说明','text'=>'开业说明正文','replace'=>$revision,'then'=>[['requires'=>[1,2]]+$video]];
$policy=CreativeAccess::policy(TurnInput::fromEvents($revision,null,''),true,false,'aigc_video',true);
$menu=new TurnDecision([],followups:$tools,document:true,revising:'aigc_video',policy:$policy,preceding:2);
$choice=$menu->accept((object)$choice);
$revised=PlanRevision::apply($next,'首稿'.$revision,$choice,$tools);
flowCheck(!isset($revised['scope'])&&$revised['active']['requires']===[1]&&$revised['input_ids']===[71],'lost scope boundary');
flowCheck(TaskPlanner::advance($revised,[85])['input_ids']===[71,85],'wrong revised inputs');
foreach ([[3],[1,1],[4],['2']] as $invalid) {
    try {
        PlanRevision::apply($next,'首稿'.$revision,['then'=>[['requires'=>$invalid]+$video]]+$choice,$tools);
        throw new RuntimeException('invalid revised edge accepted');
    } catch (InvalidArgumentException) {}
}
try {
    PlanRevision::apply(['receipts'=>[]]+$next,'首稿'.$revision,$choice,$tools);
    throw new RuntimeException('missing receipt accepted');
} catch (InvalidArgumentException) {}
echo "PASS plan revision with absolute dependency numbers, validation and receipt retention\n";
echo "PASS dependency validation, multiple sources, exact stage authorization, stale changes and missing outputs\n";
