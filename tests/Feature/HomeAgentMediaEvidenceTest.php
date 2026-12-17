<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\{AgentMediaOptions as Spec,AgentMediaReader as Reader,
    CreativeDelivery,CreativeMediaEvidence as Evidence,AgentToolDelivery};
use think\facade\Db;

require dirname(__DIR__,2).'/vendor/autoload.php';
(new think\App())->initialize();
require dirname(__DIR__).'/Support/HomeAgentFixture.php';
HomeAgentFixture::isolatedWallets();
function evidence(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
}

$dir='uploads/agent-output-fixture-'.bin2hex(random_bytes(10));
$root=public_path().$dir;
if (!mkdir($root,0700,true)) throw new RuntimeException('Missing fixture folder');
$movie=$root.'/clip.mp4';
$picture=$root.'/poster.png';
$prefs=['_decision_version'=>18,'_task_mode'=>'pilot'];
$run=['id'=>1,'tenant_id'=>1,'user_id'=>1,'session_id'=>12,'preferences'=>$prefs,'status'=>'success','content'=>'制作一条15秒视频'];
$task=random_int(100000000,300000000);
$step=['id'=>5,'artifact_ids'=>[45],'task_id'=>$task,'tool_code'=>'aigc_video','status'=>'success',
    'params'=>['duration'=>15,'ratio'=>'9:16','resolution'=>'360p']];
$owner=['tenant_id'=>1,'user_id'=>1,'task_id'=>$task,'storage_scope'=>'platform','storage_engine'=>'local','storage_domain'=>'',
    'width'=>1,'height'=>1,'create_time'=>time(),'delete_time'=>0];
Db::startTrans();
try {
    // All media is local. A changing test pattern also permits a complete
    // offline decode check independent of the first-frame worker check.
    Reader::command(['/usr/bin/ffmpeg','-v','error','-nostdin','-f','lavfi','-i','testsrc2=size=360x640:rate=12:duration=15',
        '-c:v','mpeg4','-threads','1','-q:v','6',$movie]);
    $decoded=Reader::command(['/usr/bin/ffmpeg','-v','error','-nostdin','-xerror','-i',$movie,'-an','-threads','1','-f','framemd5','pipe:1']);
    evidence(preg_match_all('/^0,\s*\d+/m',$decoded)===180,'incomplete video fixture');
    $native=$owner+['video_uri'=>$dir.'/clip.mp4'];
    $native['id']=Db::name('aigc_video_result')->insertGetId($native);
    $original=['status'=>'success','task_id'=>$task,'results'=>[$native]];
    $noId=$native;
    unset($noId['id']);
    $reported=['duration_seconds'=>15,'width'=>360,'height'=>640,'_agent_readable'=>true]+$noId;
    $unowned=Evidence::inspect($run,$step,['results'=>[$reported]]+$original);
    evidence(Spec::unverified('aigc_video',$step['params'],$unowned['results'],1)===['readability']
        && !Evidence::project(5,'aigc_video',$unowned['results'],1),'unowned file marked as verified');
    $result=Evidence::inspect($run,$step,$original);
    $row=$result['results'][0];
    evidence(($row['_agent_readable']??null)===true && $row['width']===360 && $row['height']===640
        && $row['duration_seconds']===15.0,'measured specs '.json_encode(array_keys($row)));
    evidence(!Spec::unverified('aigc_video',$step['params'],[$row],1),'unknown specs');
    evidence(!Spec::deliveryIssue('aigc_video',$step['params'],[$row],1),'unexpected size mismatch');
    foreach (['duration'=>30,'resolution'=>'720p','ratio'=>'16:9'] as $field=>$value) {
        evidence(Spec::deliveryIssue('aigc_video',[$field=>$value],[$row],1)!=='','missed '.$field);
    }
    $raw=[['result'=>$result,'prepared'=>[]]];
    $delivery=AgentToolDelivery::snapshot([],[$step],$raw);
    $projected=CreativeDelivery::review($run,$prefs,$delivery,[],[$step],$raw);
    evidence(($projected['measurements'][0]??[])===['step_id'=>5,'position'=>1,'width'=>360,'height'=>640,
        'duration_seconds'=>15.0,'first_frame'=>true],'wrong public measurements');
    evidence(Evidence::inspect(['preferences'=>['_decision_version'=>17]+$prefs]+$run,$step,$original)===$original,'legacy replay mutated');
    foreach ([['tenant_id'=>2],['user_id'=>2]] as $other) {
        $denied=Evidence::inspect($other+$run,$step,$original);
        evidence($denied['results'][0]['_agent_readable']===false,'foreign source');
    }
    foreach ([['storage_domain'=>'unknown'],['video_uri'=>$dir.'/another.mp4']] as $other) {
        $denied=Evidence::inspect($run,$step,['results'=>[$other+$native]]+$original);
        evidence($denied['results'][0]['_agent_readable']===false,'substituted source');
    }
    Db::name('aigc_video_result')->where('id',$native['id'])->update(['delete_time'=>time()]);
    evidence(!Evidence::inspect($run,$step,$original)['results'][0]['_agent_readable'],'deleted source');
    echo "PASS 15-second portrait MP4, 180 frames decoded, real width, height, duration, ownership, revocation and no URL projection\n";
    $im=imagecreatetruecolor(320,240);
    imagepng($im,$picture);
    $poster=['image_uri'=>$dir.'/poster.png']+$owner;
    $poster['id']=Db::name('aigc_image_result')->insertGetId($poster);
    $image=static fn()=>Evidence::inspect($run,['tool_code'=>'aigc_image']+$step,['results'=>[$poster]]+$original)['results'][0];
    $read=$image();
    evidence($read['_agent_readable'] && $read['width']===320 && $read['height']===240,'actual PNG size');
    evidence(!Spec::deliveryIssue('aigc_image',['size'=>'320x240'],[$read],1),'PNG exact dimensions');
    evidence(Spec::deliveryIssue('aigc_image',['size'=>'640x480'],[$read],1)!=='','PNG smaller, same ratio');
    evidence(Spec::unverified('aigc_image',['size'=>'320×240'],[['image_uri'=>'missing']],1)===['dimensions'],'PNG size unknown');
    file_put_contents($picture,'not an image');
    $broken=$image();
    evidence(Spec::unverified('aigc_image',[],[$broken],1)===['readability'],'invalid image reported as readable');
    evidence(Spec::unverified('aigc_video',$step['params'],[['video_uri'=>'no facts','_agent_readable'=>false]],1)
        ===['duration','ratio','resolution','readability'],'missing fields');
    echo "PASS native PNG dimensions, same ratio with wrong size, corrupt image, unavailable video data\n";
} finally {
    Db::rollback();
    foreach ([$movie,$picture] as $path) if (is_file($path)) unlink($path);
    rmdir($root);
}
