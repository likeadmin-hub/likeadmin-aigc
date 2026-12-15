<?php
declare(strict_types=1);

use app\common\service\agent\{TaskPlanner,TurnInput,CreativeAccess};
use app\common\service\app\aigc_llm\agent\{CreativeFlow,AgentMediaOptions};

require dirname(__DIR__,2).'/vendor/autoload.php';

function flowCheck(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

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
$prefs=['mode'=>'auto','_task_mode'=>'pilot','_decision_version'=>17,'_sequence'=>$state];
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
echo "PASS dependency validation, multiple sources, exact stage authorization, stale changes and missing outputs\n";
