<?php
declare(strict_types=1);
use app\common\service\agent\{TaskCoordinator,TaskDelivery};
use app\common\service\app\aigc_llm\agent\{AgentToolDelivery,AgentMediaOptions};
use app\common\service\app\aigc_llm\agent\AgentDocument;
require dirname(__DIR__,2).'/vendor/autoload.php';

$root=['id'=>11,'session_id'=>21,'status'=>'success'];
function expectDelivery(bool $ok): void {
    if (!$ok) throw new RuntimeException('Delivery invariant failed');
}
$view=static fn(array $files,array $documents=[],int $pending=0)=>TaskCoordinator::observe($root,'auto',
    null,[],['pending'=>$pending],null,TaskDelivery::snapshot($files,$documents));
$video=['task_id'=>13,'status'=>'success','artifact_ids'=>[45,46]];
$old=['task_id'=>14,'status'=>'failed','artifact_ids'=>[],'superseded'=>true];
expectDelivery($view([])['state']==='answered');
expectDelivery($view([],[7])['state']==='delivered');
expectDelivery($view([$video,$old],[43])['delivery']===['total'=>2,'completed'=>2,'artifact_ids'=>[43,45,46],'phase'=>'ready']);
expectDelivery($view([$video],[],1)['state']==='reconcile');
expectDelivery($view([['artifact_ids'=>[]]+$video])['state']==='attention');
expectDelivery($view([['task_id'=>0]+$video])['state']==='attention');
expectDelivery($view([['saving'=>true,'status'=>'running']+$video])['delivery']['phase']==='saving');
$mismatch=$view([['delivery_issue'=>true]+$video]);
expectDelivery($mismatch['state']==='attention'&&$mismatch['delivery']['completed']===0&&$mismatch['delivery']['artifact_ids']===[45,46]);
$spec=['ratio'=>'9:16','resolution'=>'1080p','duration'=>8];
$native=['video_uri'=>'fixture.mp4','width'=>1080,'height'=>1920,'duration_seconds'=>8];
$issue=static fn(array $override)=>AgentMediaOptions::deliveryIssue('aigc_video',$spec,[$override+$native],1);
expectDelivery($issue([])===''&&$issue(['height'=>1918])===''&&$issue(['width'=>0,'height'=>0])==='');
expectDelivery($issue(['duration_seconds'=>5])!==''&&$issue(['width'=>1920,'height'=>1080])!=='');
expectDelivery($issue(['width'=>720,'height'=>1280])!==''&&$issue(['video_uri'=>'','image_uri'=>'x.png'])!=='');
expectDelivery(AgentMediaOptions::deliveryIssue('aigc_image',['quantity'=>2],[['image_uri'=>'a.png']],1)!=='');
expectDelivery(AgentMediaOptions::deliveryIssue('aigc_video',$spec,[['video_uri'=>'x.mp4','quality'=>'5s','ratio'=>'16:9']],1)==='');
$links=AgentToolDelivery::links($root,[['tool_code'=>'aigc_video']+$video,['tool_code'=>'aigc_image']+$old,
    ['tool_code'=>'aigc_music','task_id'=>91],['tool_code'=>'aigc_image','task_id'=>0],
    ['tool_code'=>'speech_synthesis','task_id'=>68,'id'=>12],['tool_code'=>'audio_transcription','task_id'=>52,'id'=>13]]);
expectDelivery($links===['aigc_llm_agent_run'=>[11],'aigc_video_task'=>[13],'aigc_image_task'=>[14],
    'aigc_music_task'=>[91],'aigc_llm_agent_step'=>[12,13]]);
$original=AgentDocument::paragraphs('邀请函','周六见。');
$revised=AgentDocument::paragraphs('邀请函','周日见。',false);
expectDelivery($revised===str_replace('六','日',$original));
$literal=AgentDocument::paragraphs('邀请函',"# 不是标题\n**原样**\n- <内容>",false);
expectDelivery(str_contains($literal,'# 不是标题')&&str_contains($literal,'**原样**')&&str_contains($literal,'- &lt;内容&gt;'));
$layout=['first_line_indent'=>true,'signatures'=>['行政部','12月20日']];
$body="各位同事：\n按下表交接。\n| 日期 | 值班人 |\n| --- | --- |\n| 周一 | 林宁 |\n行政部\n12月20日";
$outline=\app\common\service\app\aigc_llm\agent\WordLayout::outline('值班通知',$body,true,$layout);
expectDelivery(array_column($outline['blocks'],'role')===['recipient','prose','table','signature','signature']);
$word=\app\common\service\app\aigc_llm\agent\WordLayout::xml('值班通知',$outline);
expectDelivery(str_contains($word,'<w:tbl>') && substr_count($word,'<w:tc>')===4 && substr_count($word,'w:val="right"')===2);
foreach (["正文","正文\n行政部","正文\n行政部\n12月20日"] as $variant) {
    expectDelivery(\app\common\service\app\aigc_llm\agent\WordLayout::withSignatures($variant,$layout['signatures'])==="正文\n行政部\n12月20日");
}
// A title or old tool classification must never select an editorial template.
foreach (['通知'=>'notice','工作报告'=>'report','会议纪要'=>'minutes','活动方案'=>'general'] as $title=>$genre) {
    $other=\app\common\service\app\aigc_llm\agent\WordLayout::outline($title,"## 改进计划\n第一段。\n## 事实",true,['genre'=>$genre]);
    expectDelivery(array_column($other['blocks'],'role')===['heading','body','heading']);
    expectDelivery(array_column($other['blocks'],'text')===['改进计划','第一段。','事实']);
}
echo "PASS tool-neutral delivery, stable document layout, retired steps, pending charges, scoped billing links\n";
