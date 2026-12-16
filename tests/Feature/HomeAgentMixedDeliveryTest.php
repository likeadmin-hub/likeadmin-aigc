<?php
declare(strict_types=1);

use app\common\service\agent\{TaskCoordinator,TaskRequirements};
use app\common\service\app\aigc_llm\agent\{AgentPresentation,CreativeDelivery};

require dirname(__DIR__,2).'/vendor/autoload.php';

function mixedCheck(bool $ok,string $why): void
{
    if (!$ok) throw new RuntimeException($why);
}

$root=['id'=>21,'session_id'=>3,'status'=>'success'];
$deck=['state'=>'delivered','artifact_id'=>17,'revision'=>2,'verified_revision'=>2];
$task=TaskCoordinator::observe($root,'auto',$deck,[]);
$prefs=['_task_mode'=>'pilot','_decision_version'=>18,'mode'=>'auto','_ppt_client'=>true];
foreach ([
    '请做一张开业海报，再做一份 4 页招商 PPT。'=>['poster'],
    '生成一张开业海报、两条小红书文案，最后整理成 4 页招商 PPT。'=>['poster','copy'],
    '写一份 Word 文档，再做一份 4 页招商 PPT。'=>['document'],
    '做一份 4 页招商 PPT，然后给两条小红书文案。'=>['copy'],
    '先做 1 条宣传视频，最后做一份 4 页招商 PPT。'=>['video'],
] as $text=>$expected) {
    CreativeDelivery::capture($prefs,$text);
    $gap=TaskRequirements::gaps($prefs,'presentation');
    mixedCheck(array_column($gap,'kind')===$expected,'proposal coverage: '.$text);
    mixedCheck(AgentPresentation::direct($prefs)===($expected===['copy']),'lost presentation boundary');
    $review=CreativeDelivery::review($root,$prefs,null,[],[],[],$task);
    $parent=TaskCoordinator::withDelivery($task,$review);
    mixedCheck($parent['state']==='attention' && $parent['verified_revision']===2 && $review['phase']==='incomplete'
        && array_column($review['missing'],'kind')===$expected && array_sum(array_column($review['items'],'received'))===1,'child completed parent');
    $held=TaskCoordinator::observe($root,'auto',$deck,[],['pending'=>1],null,$review);
    mixedCheck($held['state']==='reconcile' && $held['verified_revision']===null,'missed uncertain payment');
    foreach (['confirmation','failed','canceled','draft','waiting','running','unavailable'] as $status) {
        $snapshot=TaskCoordinator::observe($root,'auto',['state'=>$status]+$deck,[],null,null,$review);
        mixedCheck($snapshot['state']===$status,'lost child status '.$status);
    }
}
CreativeDelivery::capture($prefs,'做一份 4 页招商 PPT，然后给两条小红书文案。');
$copy=[['kind'=>'copy','text'=>'第一条'],['kind'=>'copy','text'=>'第二条']];
mixedCheck(TaskRequirements::gaps($prefs,'presentation',[],[$copy[0]])[0]['count']===1,'one copy missing');
mixedCheck(!TaskRequirements::gaps($prefs,'presentation',[],$copy),'writing rejected');
$ready=CreativeDelivery::review($root,['_delivered_writing'=>$copy]+$prefs,null,[],[],[],$task);
mixedCheck(TaskCoordinator::withDelivery($task,$ready)['state']==='delivered','copy plus verified deck');
CreativeDelivery::capture($prefs,'请做一张开业海报，再做一份 4 页招商 PPT。');
mixedCheck(!TaskRequirements::gaps($prefs,'aigc_image',[['tool_code'=>'presentation']]),'complete plan refused');
mixedCheck(TaskRequirements::gaps($prefs,'aigc_image')[0]['tool']==='presentation','missing last stage');
$prefs['_sequence']=['first'=>'aigc_image','completed'=>[],'active'=>['tool_code'=>'presentation'],'pending'=>[]];
mixedCheck(AgentPresentation::direct($prefs),'final deck unavailable');
// A verified final deck completes only its own target. Neither a
// duplicate media ID nor a superseded job can prove another output.
CreativeDelivery::capture($prefs,'做一张海报，再做一条宣传视频，最后做一份 4 页招商 PPT。');
$prefs['_sequence']=['state'=>'studio','first'=>'aigc_image','completed'=>[['tool_code'=>'aigc_video']],
    'active'=>['tool_code'=>'presentation'],'pending'=>[]];
$media=['phase'=>'ready','total'=>2,'completed'=>2,'artifact_ids'=>[71,72]];
$image=['id'=>31,'tool_code'=>'aigc_image','status'=>'success','task_id'=>401,'artifact_ids'=>[71],'params'=>[]];
$video=['id'=>32,'tool_code'=>'aigc_video','status'=>'success','task_id'=>402,'artifact_ids'=>[72],'params'=>[]];
$all=CreativeDelivery::review($root,$prefs,$media,[],[$image,$video],[],$task);
mixedCheck($all['phase']==='ready' && $all['completed']===3 && $all['total']===3 && empty($all['missing'])
    && array_column($all['items'],'received','kind')===['poster'=>1,'video'=>1,'slides'=>1]
    && TaskCoordinator::withDelivery($task,$all)['state']==='delivered','verified three-stage receipt');
foreach ([['artifact_ids'=>[71]],['superseded'=>true],['removed'=>true],['delivery_issue'=>true]] as $replace) {
    $partial=CreativeDelivery::review($root,$prefs,$media,[],[$image,$replace+$video],[],$task);
    $parent=TaskCoordinator::withDelivery($task,$partial);
    mixedCheck($parent['state']==='attention' && $parent['verified_revision']===2
        && array_column($partial['missing'],'count','kind')===['video'=>1],'reused or invalid media receipt');
}
CreativeDelivery::capture($prefs,'做两张海报，再做一条宣传视频，最后做一份 4 页招商 PPT。');
$oneShort=CreativeDelivery::review($root,$prefs,$media,[],[['artifact_ids'=>[71,71]]+$image,$video],[],$task);
mixedCheck($oneShort['phase']==='incomplete' && array_column($oneShort['missing'],'count','kind')===['poster'=>1],
    'duplicate photo filled missing quantity');
unset($prefs['_sequence']);
CreativeDelivery::capture($prefs,'帮我做一份 4 页招商 PPT。');
mixedCheck(!TaskRequirements::gaps($prefs,'presentation') && AgentPresentation::direct($prefs),'stand-alone deck');
$draft=TaskCoordinator::observe($root,'auto',['verified_revision'=>1]+$deck,[]);
mixedCheck(TaskCoordinator::withDelivery($draft,$ready)['state']==='draft','stale studio revision');
echo "PASS mixed task plan coverage, five incomplete decks, writing counts, distinct media, terminal stage, revision and payment precedence\n";
