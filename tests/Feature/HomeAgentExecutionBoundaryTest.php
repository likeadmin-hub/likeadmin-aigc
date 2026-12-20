<?php
namespace app\common\service\app\aigc_llm\agent {
 final class AgentCapabilityCatalog {
  public static $onPrepare=null,$onSubmit=null,$onQuery=null;
  public static array $submitted=[],$queried=[];
  public static function withGenerationDefaults(int $t,array $p):array{return $p;}
  public static function prepare(array $run,string $code,array $params):array{if(self::$onPrepare)(self::$onPrepare)($run);return ['run_id'=>$run['id'],'capability'=>['code'=>$code,'version'=>'fixture'],'inputs'=>$params,'params'=>$params,'quote'=>['user'=>10,'tenant'=>1,'snapshot'=>[]]];}
  public static function submit(array $p):array{self::$submitted[]=$p['step_id'];if(self::$onSubmit)(self::$onSubmit)($p);return ['task_id'=>$p['step_id'],'status'=>'running','results'=>[]];}
  public static function query(array $r,string $c,int $id):array{self::$queried[]=$id;if(self::$onQuery)return (self::$onQuery)($r,$id);return ['task_id'=>$id,'status'=>'success','billing_status'=>'settled','results'=>[['image_uri'=>'uploads/lifecycle-probe-'.$id.'.png','storage_scope'=>'platform','storage_engine'=>'local','storage_domain'=>'']]];}
 }
}
namespace {
 require dirname(__DIR__,2).'/vendor/autoload.php';(new \think\App())->initialize();
 set_exception_handler(static function(\Throwable $e){fwrite(STDERR,$e->getMessage()."\n".$e->getTraceAsString()."\n");exit(1);});
 use think\facade\Db;
 use app\common\service\app\aigc_llm\agent\{AgentStore as S,AgentExecutionService as E,AgentCapabilityCatalog as F};
 use app\common\model\app\aigc_llm\{AigcLlmSession,AigcLlmMessage};
 function check($b,$m){if(!$b)throw new \RuntimeException($m);}
 function invoke($m,...$args){return (new \ReflectionMethod(E::class,$m))->invoke(null,...$args);}
 function fixture(callable $f){F::$onPrepare=F::$onSubmit=F::$onQuery=null;F::$submitted=F::$queried=[];Db::startTrans();try{
  $now=time();$s=AigcLlmSession::create(['tenant_id'=>1,'user_id'=>1,'title'=>'offline lifecycle probe','status'=>'idle','create_time'=>$now,'update_time'=>$now,'delete_time'=>0]);
  $m=AigcLlmMessage::create(['tenant_id'=>1,'user_id'=>1,'session_id'=>$s['id'],'role'=>'assistant','content'=>'fixture','seq'=>1,'status'=>'done','token_usage_json'=>[],'finish_reason'=>'done','create_time'=>$now,'update_time'=>$now,'delete_time'=>0]);
  $id=(int)S::table('run')->insertGetId(['tenant_id'=>1,'user_id'=>1,'session_id'=>$s['id'],'message_id'=>$m['id'],'request_id'=>'probe-'.bin2hex(random_bytes(12)),'payload_hash'=>str_repeat('a',64),'content'=>'offline probe','preferences'=>S::encode(['mode'=>'ask','models'=>[]]),'attachments'=>'[]','status'=>'running','phase'=>'tools','reply'=>'fixture','approval_hash'=>'probe','lease_token'=>'probe-lease','lease_until'=>$now+1500,'create_time'=>$now,'update_time'=>$now]);
  $steps=[];foreach(['first','second'] as $prompt){$p=F::prepare(S::run(1,1,$id),'aigc_image',['prompt'=>$prompt]);$steps[]=(int)S::table('step')->insertGetId(['tenant_id'=>1,'user_id'=>1,'run_id'=>$id,'step_key'=>hash('sha256',$prompt),'title'=>$prompt,'tool_code'=>'aigc_image','prepared'=>S::encode($p),'result'=>'','status'=>'proposed','create_time'=>$now,'update_time'=>$now]);}
  $f($id,$steps,(int)$s['id']);
 }finally{Db::rollback();}}
 $db=config('database.connections.mysql');check(PHP_SAPI==='cli'&&$db['hostname']==='127.0.0.1'&&in_array($db['database'],['x_cn','z_cn'],true),'Local rollback only');
 require_once dirname(__DIR__).'/Support/HomeAgentFixture.php';
 HomeAgentFixture::isolatedWallets();
 // Every claim below is scoped to its rollback fixture, so historical user queues remain untouched.
 $existingRuns=S::table('run')->order('id')->select()->toArray();
 $req=request();$req->tenantId=1;$req->userId=1;$req->userInfo=['tenant_id'=>1,'user_id'=>1];
 fixture(function($id,$steps){E::stop(1,1,$id);invoke('executeSteps',S::run(1,1,$id));check(F::$submitted===[]&&S::run(1,1,$id)['status']==='canceled','Pre-cancel unsafe');echo "PASS cancel_before_execution: zero submits\n";});
 fixture(function($id,$steps){F::$onPrepare=static function($r){F::$onPrepare=null;E::stop(1,1,(int)$r['id']);};invoke('executeSteps',S::run(1,1,$id));check(F::$submitted===[]&&S::run(1,1,$id)['status']==='canceled','Cancel during prepare submitted work');echo "PASS cancel_during_prepare: zero submits\n";});
 fixture(function($id,$steps){F::$onPrepare=static function($r){F::$onPrepare=null;S::table('run')->where('id',$r['id'])->update(['lease_token'=>'replacement']);};$error='';try{invoke('executeSteps',S::run(1,1,$id));}catch(\RuntimeException $e){$error=$e->getMessage();}check(F::$submitted===[]&&S::run(1,1,$id)['lease_token']==='replacement'&&S::table('step')->where('id',$steps[0])->value('status')==='proposed','Lost lease changed or submitted step');echo "PASS lost_lease_during_prepare: zero submits, replacement preserved\n";});
 fixture(function($id,$steps){F::$onSubmit=static function($p){E::stop(1,1,(int)$p['run_id']);};invoke('executeSteps',S::run(1,1,$id));check(F::$submitted===[$steps[0]],'Stop submitted later step');S::table('run')->where('id',$id)->update(['status'=>'running','lease_token'=>'poll','lease_until'=>time()+1500]);invoke('executeSteps',S::run(1,1,$id));check(S::run(1,1,$id)['status']==='canceled'&&S::table('artifact')->where('run_id',$id)->count()===1,'Late result lost');echo "PASS stop_during_submit: accepted result retained; no next step\n";});
 fixture(function($id,$steps){S::table('run')->where('id',$id)->update(['status'=>'awaiting_confirmation','lease_token'=>'','lease_until'=>0]);S::table('step')->where('id',$steps[0])->update(['status'=>'running','task_id'=>765432]);$sid=(int)S::run(1,1,$id)['session_id'];$params=['session_id'=>$sid,'content'=>'请调整下一张图片','request_id'=>'new-probe-'.bin2hex(random_bytes(12)),'preferences'=>['mode'=>'ask','models'=>[]]];
  $before=S::table('run')->count();try{E::submit(1,1,$params);throw new \LogicException('Mixed run accepted new instruction');}catch(\InvalidArgumentException $e){check(str_contains($e->getMessage(),'已提交'),'Wrong rejection');}
  check(S::run(1,1,$id)['status']==='awaiting_confirmation'&&S::table('run')->count()===$before&&F::$submitted===[],'Mixed plan mutated');
  $claim=invoke('claimNextRun',1,$id);check((int)$claim['id']===$id,'Waiting plan no longer claimable');invoke('pollConfirmedSteps',$claim);
  check(S::table('artifact')->where('run_id',$id)->count()===1&&S::table('step')->where('id',$steps[1])->value('status')==='proposed','Blocked new message lost existing result');
  $new=E::submit(1,1,$params);$again=E::submit(1,1,$params);check($new['id']===$again['id']&&S::run(1,1,$id)['status']==='canceled'&&F::$submitted===[],'Completed-result supersession or request idempotency regressed');
  echo "PASS mixed_approval: new message rejected while running; result collected; safe supersession/idempotency retained\n";});
 fixture(function($id,$steps){S::table('step')->where('id',$steps[0])->update(['status'=>'running','task_id'=>765432]);S::table('step')->where('id',$steps[1])->update(['status'=>'canceled']);S::table('run')->where('id',$id)->update(['lease_until'=>time()-1]);$r=invoke('claimNextRun',1,$id);check((int)$r['id']===$id,'Unexpected claimed run');invoke('executeSteps',$r);check(F::$submitted===[]&&F::$queried===[765432]&&S::table('artifact')->where('run_id',$id)->count()===1,'Known recovery replay/lost result');echo "PASS expired_lease_known_task: query same ID; one artifact; zero submits\n";});
 fixture(function($id,$steps){S::table('step')->where('id',$steps[0])->update(['status'=>'submitting','task_id'=>0]);S::table('run')->where('id',$id)->update(['lease_until'=>time()-1]);$r=invoke('claimNextRun',1,$id);check($r===null&&S::run(1,1,$id)['status']==='needs_review'&&F::$submitted===[],'Unknown submission replay');echo "PASS expired_lease_unknown_task: needs_review; zero replay\n";});
 fixture(function($id,$steps){S::table('step')->where('id',$steps[0])->update(['status'=>'running','task_id'=>765432]);S::table('step')->where('id',$steps[1])->update(['status'=>'canceled']);F::$onQuery=static function(){throw new \RuntimeException('temporary timeout');};invoke('executeSteps',S::run(1,1,$id));check(S::run(1,1,$id)['status']==='waiting_tasks','Query timeout failed run');F::$onQuery=null;S::table('run')->where('id',$id)->update(['status'=>'running','lease_token'=>'recover','lease_until'=>time()+1500]);invoke('executeSteps',S::run(1,1,$id));check(F::$submitted===[]&&F::$queried===[765432,765432]&&S::table('artifact')->where('run_id',$id)->count()===1,'Query recovery lost result');echo "PASS transient_query_failure: same task queried twice; one artifact; zero submits\n";});
 fixture(function($id,$steps){F::$onPrepare=static function($r){F::$onPrepare=null;S::table('run')->where('id',$r['id'])->update(['lease_token'=>'replacement']);invoke('executeSteps',S::run(1,1,(int)$r['id']));};try{invoke('executeSteps',S::run(1,1,$id));}catch(\RuntimeException $e){check(str_contains($e->getMessage(),'租约'),'Unexpected error');}check(F::$submitted===[$steps[0],$steps[1]]&&S::run(1,1,$id)['status']==='waiting_tasks','Overlapping worker duplicated submit or overwrote owner');echo "PASS overlapping_workers: each step submitted once\n";});
 fixture(function($id,$steps){$r=S::run(1,1,$id);$s=S::table('step')->where('id',$steps[0])->find();$p=S::json($s['prepared']);check(invoke('admitStep',$r,$s,$p)==='submitting'&&invoke('admitStep',$r,$s,$p)==='stale','Same step admitted twice');check(F::$submitted===[],'Admission called provider');echo "PASS repeated_admission: single submitting transition\n";});
 fixture(function($id,$steps){F::$onPrepare=static function($r){F::$onPrepare=null;E::stop(1,1,(int)$r['id']);throw new \RuntimeException('quote unavailable after stop');};invoke('executeSteps',S::run(1,1,$id));check(F::$submitted===[]&&S::run(1,1,$id)['status']==='canceled'&&S::table('step')->where('id',$steps[0])->value('status')==='canceled','Prepare failure overrode cancellation');echo "PASS cancel_with_prepare_failure\n";});
 fixture(function($id,$steps){F::$onPrepare=static function($r){F::$onPrepare=null;S::table('run')->where('id',$r['id'])->update(['lease_token'=>'replacement']);throw new \RuntimeException('late prepare failure');};invoke('executeSteps',S::run(1,1,$id));check(F::$submitted===[]&&S::table('step')->where('id',$steps[0])->value('status')==='proposed','Stale prepare failure overwrote step');echo "PASS lost_lease_with_prepare_failure\n";});
 fixture(function($id,$steps){S::table('step')->where('id',$steps[0])->update(['status'=>'running','task_id'=>765432]);F::$onPrepare=static function($r){F::$onPrepare=null;E::stop(1,1,(int)$r['id']);};invoke('executeSteps',S::run(1,1,$id));check(F::$submitted===[]&&F::$queried===[765432]&&S::table('artifact')->where('run_id',$id)->count()===1&&S::run(1,1,$id)['status']==='canceled','Cancel lost an earlier result');echo "PASS cancel_next_prepare_retains_previous_result\n";});
 fixture(function($id,$steps){S::table('run')->where('id',$id)->update(['status'=>'awaiting_confirmation','lease_token'=>'','lease_until'=>0]);$sid=(int)S::run(1,1,$id)['session_id'];$p=['session_id'=>$sid,'content'=>'换一个方案','request_id'=>'replace-'.bin2hex(random_bytes(12)),'preferences'=>['mode'=>'ask','models'=>[]]];$new=E::submit(1,1,$p);check(S::run(1,1,$id)['status']==='canceled'&&$new['status']==='queued'&&F::$submitted===[],'Unexecuted plan replacement regressed');echo "PASS unexecuted_plan_replacement\n";});
 fixture(function($id,$steps){S::table('run')->where('id',$id)->update(['status'=>'awaiting_confirmation','lease_token'=>'','lease_until'=>0]);S::table('step')->where('id',$steps[0])->update(['status'=>'submitting']);$sid=(int)S::run(1,1,$id)['session_id'];try{E::submit(1,1,['session_id'=>$sid,'content'=>'新方案','request_id'=>'unknown-'.bin2hex(random_bytes(12)),'preferences'=>['mode'=>'ask','models'=>[]]]);throw new \LogicException('Unknown submission superseded');}catch(\InvalidArgumentException){}check(S::run(1,1,$id)['status']==='awaiting_confirmation'&&F::$submitted===[],'Unknown state changed');echo "PASS unbound_submission_not_superseded\n";});
 fixture(function($id,$steps){$r=S::run(1,1,$id);$s=S::table('step')->where('id',$steps[0])->find();$p=S::json($s['prepared']);$p['quote']['user']=20;E::stop(1,1,$id);check(invoke('admitStep',$r,$s,$p)==='canceled'&&S::run(1,1,$id)['approval_hash']==='probe','Cancellation published new approval');echo "PASS cancel_wins_over_quote_change\n";});
 fixture(function($id,$steps){F::$onPrepare=static function($r){S::table('run')->where('id',$r['id'])->update(['lease_until'=>time()-1]);};invoke('executeSteps',S::run(1,1,$id));check(F::$submitted===[]&&S::table('step')->where('id',$steps[0])->value('status')==='proposed','Expired lease admitted');echo "PASS expired_lease_during_prepare\n";});
 fixture(function($id,$steps){
  foreach($steps as $i=>$step)S::table('step')->where('id',$step)->update(['status'=>'running','task_id'=>765470+$i]);
  F::$onQuery=static function($run,$task){
   if($task===765470)return ['task_id'=>$task,'status'=>'failed','billing_status'=>'refunded','results'=>[]];
   return ['task_id'=>$task,'status'=>'success','billing_status'=>'settled','results'=>[
    ['image_uri'=>'uploads/lifecycle-independent-'.$task.'.png','storage_scope'=>'platform','storage_engine'=>'local','storage_domain'=>'']]];
  };
  invoke('executeSteps',S::run(1,1,$id));
  check(F::$submitted===[]&&F::$queried===[765470,765471]&&S::run(1,1,$id)['status']==='partial_success'
   &&S::table('artifact')->where('run_id',$id)->column('step_id')==[$steps[1]],'Failed sibling lost independent output');
  echo "PASS rejected and refunded sibling: independent output collected, zero resubmission\n";
 });
 fixture(function($id,$steps,$session){
  $older=S::run(1,1,$id);
  $newer=AigcLlmMessage::create(['tenant_id'=>1,'user_id'=>1,'session_id'=>$session,'role'=>'assistant',
   'seq'=>2,'status'=>'streaming','content'=>'new reply','token_usage_json'=>[],'finish_reason'=>'',
   'create_time'=>time(),'update_time'=>time(),'delete_time'=>0]);
  AigcLlmSession::where('id',$session)->update(['status'=>'streaming']);
  invoke('finish',$older,'success');
  check(AigcLlmSession::where('id',$session)->value('status')==='streaming'
   && AigcLlmMessage::where('id',$newer['id'])->value('content')==='new reply','Late result released an in-progress reply');
  try {
   invoke('recoverFinishedSession',1,1,$session);
   throw new \LogicException('Recovered a reply without a terminal Agent receipt');
  } catch (\InvalidArgumentException $e) {
   check(str_contains($e->getMessage(),'等待'),'Unexpected streaming status error');
  }
  $next=array_replace($older,['message_id'=>$newer['id'],'request_id'=>'probe-'.bin2hex(random_bytes(12))]);
  unset($next['id']);
  $nextId=S::table('run')->insertGetId($next);
  $newer->save(['status'=>'done']);
  invoke('finishMessage',$older,'done');
  check(AigcLlmSession::where('id',$session)->value('status')==='streaming','Late result released a confirmed native task');
  invoke('finish',S::run(1,1,$nextId),'success');
  AigcLlmSession::where('id',$session)->update(['status'=>'streaming']);
  invoke('recoverFinishedSession',1,1,$session);
  check(AigcLlmSession::where('id',$session)->value('status')==='idle','Terminal latest receipt did not repair a legacy session');
  echo "PASS late receipt preserves newer streams and confirmed tasks; legacy terminal session recovers\n";
 });
 // Shadow only this connection's event table, so a duplicate can simulate a
 // failing final write without changing any constraint on the installed schema.
 $events=$db['prefix'].'aigc_llm_agent_event';
 $shadow='agent_event_'.bin2hex(random_bytes(6));
 Db::execute("CREATE TEMPORARY TABLE `$shadow` LIKE `$events`");
 Db::execute("CREATE TEMPORARY TABLE `$events` LIKE `$shadow`");
 Db::execute("ALTER TABLE `$events` ADD UNIQUE KEY injected_failure (run_id,event_type)");
 fixture(function($id,$steps,$session){
  $run=S::run(1,1,$id);
  AigcLlmMessage::where('id',$run['message_id'])->update(['status'=>'streaming','content'=>'before finish']);
  AigcLlmSession::where('id',$session)->update(['status'=>'streaming']);
  S::event($run,'run.completed',[]);
  try {
   invoke('finish',$run,'success');
   throw new \LogicException('Injected event failure did not reach the caller');
  } catch (\think\db\exception\PDOException $e) {
   check(str_contains($e->getMessage(),'injected_failure'),'Unexpected event failure');
  }
  check(S::run(1,1,$id)['status']==='running'
   && AigcLlmMessage::where('id',$run['message_id'])->value('content')==='before finish'
   && AigcLlmSession::where('id',$session)->value('status')==='streaming','Partial terminal state escaped rollback');
  S::owner('event',1,1)->where('run_id',$id)->delete();
  invoke('finish',$run,'success');
  invoke('finish',$run,'success');
  check(S::run(1,1,$id)['status']==='success'
   && AigcLlmMessage::where('id',$run['message_id'])->value('content')===$run['reply']
   && AigcLlmSession::where('id',$session)->value('status')==='idle'
   && S::owner('event',1,1)->where(['run_id'=>$id,'event_type'=>'run.completed'])->count()===1,
   'Retry did not commit exactly one terminal receipt');
  echo "PASS failed completion write rolls back run, message and session; retry commits once\n";
 });
 check(S::table('run')->order('id')->select()->toArray()===$existingRuns,'An unrelated run was changed');
 echo "Home Agent execution boundaries passed; all fixtures rolled back.\n";
}
