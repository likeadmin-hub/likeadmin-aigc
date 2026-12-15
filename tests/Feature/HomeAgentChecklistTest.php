<?php
declare(strict_types=1);

use app\common\service\agent\TaskCoordinator;
use app\common\service\app\aigc_llm\agent\{CreativeDelivery,AgentMediaOptions,AgentToolDelivery};

require dirname(__DIR__,2).'/vendor/autoload.php';

function checklist(bool $ok,string $label): void
{
    if (!$ok) throw new RuntimeException($label);
}

$p=['_task_mode'=>'pilot','_decision_version'=>($argv[1]??'')==='v18'?18:17,'mode'=>'auto'];
$run=['id'=>12,'session_id'=>41,'status'=>'success','content'=>'请生成一张产品海报，再用它制作5秒展示视频，另写两条社交文案'];
CreativeDelivery::capture($p,$run['content']);
checklist(array_column($p['_deliverables'],'kind')===['poster','video','copy'] && $p['_deliverables'][2]['count']===2,'wrong goals');
checklist(array_column(CreativeDelivery::targets('请制作一张海报和一条视频'),'tool')===['aigc_image','aigc_video'],'shared verb');
checklist(array_column(CreativeDelivery::targets('请用海报制作5秒视频，导出一份带有文案的 Word 文档'),'tool')===['aigc_video','document'],'source became a target');
$poster=['tool_code'=>'aigc_image','id'=>7,'task_id'=>81,'artifact_ids'=>[6],'status'=>'success','params'=>['ratio'=>'9:16']];
$video=['tool_code'=>'aigc_video','id'=>8,'task_id'=>82,'artifact_ids'=>[9],'status'=>'success','params'=>['duration'=>5]];
$observe=static function(array $prefs,array $views,int $pending=0) use($run) {
    $raw=array_fill(0,count($views),['result'=>'{}','prepared'=>'{}']);
    $delivery=AgentToolDelivery::snapshot([],$views,$raw);
    $summary=CreativeDelivery::review($run,$prefs,$delivery,[],$views,$raw);
    return TaskCoordinator::observe($run,'auto',null,[],['pending'=>$pending],null,$summary);
};
$task=$observe($p,[$poster,$video]);
checklist($task['state']==='attention'&&$task['delivery']['phase']==='incomplete'
    &&array_column($task['delivery']['items'],'received')===[1,1,0],'lost text not caught');
checklist(array_column($task['delivery']['unverified'],'fields')===[['ratio'],['duration']],'unmeasured is not verified');
$valid=['kind'=>'copy','text'=>'早上好，街角见。'];
foreach ([[],[$valid,$valid],[$valid,$valid+['extra'=>'unauthorized']],[['kind'=>'script']+$valid],
    [['text'=>'待生成']+$valid],[['text'=>'稍后提供文案']+$valid],[['kind'=>'copy','text'=>['bad']]],[$valid+['tool'=>'fake']]] as $bad) {
    try {
        \app\common\service\agent\CreativeOrder::writing($p['_deliverables'],$bad);
        throw new RuntimeException('Unrequested or duplicate text accepted');
    } catch (InvalidArgumentException) {}
}
$partial=$p;
$partial['_sequence']=['state'=>'needs_input'];
checklist($observe($partial,[$poster])['state']==='waiting' && $observe($partial,[$poster],1)['state']==='reconcile','progress precedence');
checklist($observe(['_decision_version'=>16]+$p,[$poster])['state']==='delivered','frozen version');
CreativeDelivery::amend($p,$run['content'],'取消文案');
checklist($observe($p,[$poster,$video])['state']==='delivered','retired goal');
foreach ([['removed'=>true],['superseded'=>true],['artifact_ids'=>[6]],['task_id'=>0],['delivery_issue'=>true]] as $bad) {
    checklist($observe($p,[$poster,$bad+$video])['state']==='attention','invalid or reused receipt');
}
CreativeDelivery::capture($p,'请生成一张海报');
checklist($observe($p,[['title'=>'新品 Logo']+$poster])['state']==='attention','a logo counted as a poster');
checklist($observe($p,[['title'=>'新品海报']+$poster])['state']==='delivered','poster not counted');
CreativeDelivery::capture($p,'请生成一张海报，再生成一张封面');
checklist($observe($p,[['artifact_ids'=>[6,9]]+$poster])['state']==='attention','variants counted as a second job');
checklist(array_column(CreativeDelivery::targets('做一个标志和海报、文案'),'kind')===['logo','poster','copy'],'implicit list');
checklist(CreativeDelivery::targets('写十二条文案')[0]['count']===12,'two-digit count');
checklist(!AgentMediaOptions::matchesRequest('aigc_image','Create 3 posters',['quantity'=>1]),'partial quantity');
checklist(!AgentMediaOptions::matchesRequest('aigc_image','生成三个封面',['quantity'=>1]),'classifier ignored');
$spec=['ratio'=>'9:16','duration'=>5];
$measured=['video_uri'=>'ok','width'=>720,'height'=>1280,'duration_seconds'=>5];
checklist(!AgentMediaOptions::unverified('aigc_video',$spec,[$measured],1),'measured');
checklist(AgentMediaOptions::unverified('aigc_video',$spec,[$measured,['video_uri'=>'b']],2)===['duration','ratio'],'one missing measurement');
echo "PASS canonical goals, real receipt coverage, missing copy, edits, duplicates, version isolation, measurements and reconciliation\n";
