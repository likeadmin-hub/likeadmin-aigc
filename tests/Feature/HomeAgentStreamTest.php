<?php
require dirname(__DIR__,2).'/vendor/autoload.php';(new think\App())->initialize();
set_exception_handler(static function(\Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL.$e->getTraceAsString().PHP_EOL);exit(1);});
use app\common\service\app\aigc_llm\agent\{AgentStore as S,AgentStreamService as Stream};
use think\facade\Db;
function check($ok,$message){if(!$ok)throw new RuntimeException($message);}
$db=config('database.connections.mysql');check($db['hostname']==='127.0.0.1'&&in_array($db['database'],['x_cn','z_cn'],true),'Local rollback test only');
$r=request();$r->tenantId=1;$r->userId=1;$r->userInfo=['tenant_id'=>1,'user_id'=>1];
Db::startTrans();try{
 $now=time();
 $session=\app\common\model\app\aigc_llm\AigcLlmSession::create(['tenant_id'=>1,'user_id'=>1,'title'=>'offline stream','model_code'=>'fixture','status'=>'streaming','create_time'=>$now,'update_time'=>$now,'delete_time'=>0]);
 $fixture=S::table('run')->insertGetId(['tenant_id'=>1,'user_id'=>1,'session_id'=>$session['id'],'message_id'=>0,'request_id'=>'stream-fixture-'.bin2hex(random_bytes(12)),'payload_hash'=>str_repeat('a',64),'content'=>'offline stream fixture','preferences'=>'{}','attachments'=>'[]','status'=>'success','phase'=>'chat','reply'=>'','create_time'=>$now,'update_time'=>$now]);
 $base=S::run(1,1,(int)$fixture);
 $id=(int)$base['id'];$prefs=S::json($base['preferences']);unset($prefs['_reply_stages'],$prefs['_sequence']);
 S::owner('run',1,1)->where('id',$id)->update(['reply'=>'你','status'=>'running','phase'=>'chat','preferences'=>S::encode($prefs)]);
 $events=[];
 Stream::follow(1,1,$id,function($event,$data)use(&$events,$id){
  $events[]=[$event,$data];
  if($event==='run.snapshot'&&$data['run']['reply']==='你')S::owner('run',1,1)->where('id',$id)->update(['reply'=>'你好','status'=>'success']);
 },static fn()=>true,1);
 check(array_column($events,0)===['run.snapshot','run.snapshot','done'],'Live updates or terminal event missing');
 check($events[1][1]['run']['reply']==='你好','Final reply lost');
 check(!isset($events[0][1]['run']['preferences'],$events[0][1]['run']['lease_token']),'Private run data leaked');
 $replay=[];Stream::follow(1,1,$id,function($e,$d)use(&$replay){$replay[]=[$e,$d];},static fn()=>true);
 check($replay[0][1]['run']['reply']==='你好'&&count($replay)===2,'Reconnect did not send authoritative snapshot');
 foreach([[2,1],[1,999999]] as [$tenant,$user]){
  $leaked=false;try{Stream::follow($tenant,$user,$id,function()use(&$leaked){$leaked=true;},static fn()=>true,0);throw new RuntimeException('Ownership was not checked');}catch(InvalidArgumentException){}
  check(!$leaked,'Foreign run emitted');
 }
 Stream::follow(1,1,$id,static function(){throw new RuntimeException('Disconnected stream emitted');},static fn()=>false);
 S::owner('run',1,1)->where('id',$id)->update(['status'=>'running']);
 $bounded=[];Stream::follow(1,1,$id,function($e)use(&$bounded){$bounded[]=$e;},static fn()=>true,0);
 check($bounded===['run.snapshot','reconnect'],'Connection must be bounded');
 S::owner('run',1,1)->where('id',$id)->update(['reply'=>'','preferences'=>S::encode(['_task_mode'=>'pilot','_decision_version'=>14])]);
 foreach ([['decision.started',2,2],['composing.document',0,null],['decision.started',0,null],['decision.started','2',null]] as [$type,$sources,$expected]){
  S::event($base,$type,['sources'=>$sources,'internal'=>'private-candidate']);
  $snapshot=[];
  Stream::follow(1,1,$id,function($e,$d)use(&$snapshot){if($e==='run.snapshot')$snapshot=$d['run'];},static fn()=>true,0);
  check(($snapshot['prepared_sources']??null)===$expected&&!str_contains(S::encode($snapshot),'private-candidate'),
      'source count was stale, fabricated or leaked the underlying event');
 }
 $long=str_repeat('跨段保留',6500);
 \app\common\service\app\aigc_llm\agent\AgentReplyService::begin($base);
 \app\common\service\app\aigc_llm\agent\AgentReplyService::publish($base,$long,true);
 $new=S::run(1,1,$id);
 check($new['reply']===$long && S::json($new['preferences'])['_reply_stages'][0]['reply']===$long,'Long response changed on reopen');
}finally{Db::rollback();}
echo "Home Agent stream passed: live/final snapshots, reconnect, ownership, disconnect and bounded connection; rolled back\n";
