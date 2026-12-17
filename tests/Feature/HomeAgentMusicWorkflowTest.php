<?php
namespace { require dirname(__DIR__,2).'/vendor/autoload.php'; }
namespace { require dirname(__DIR__).'/Support/MusicMarketFixture.php'; }
namespace {
 (new think\App())->initialize();
 require dirname(__DIR__).'/Support/HomeAgentFixture.php';
 use think\facade\Db;
 use app\common\service\power\MusicMarketWireFixture as Fake;
 use app\common\service\app\aigc_llm\agent\{AgentStore as S,AgentExecutionService as E,AgentCapabilityCatalog as C,AgentArtifactService as A};
 use app\common\service\app\aigc_music\{AigcMusicService as Music,AigcMusicMarketService as NativeMarket};
 function check($ok,$message){if(!$ok)throw new \RuntimeException($message);}
 $db=config('database.connections.mysql');check(PHP_SAPI==='cli'&&$db['hostname']==='127.0.0.1'&&in_array($db['database'],['x_cn','z_cn'],true),'Local rollback test only');
 check(S::table('run')->whereIn('status',['queued','running','waiting_tasks'])->count()===0,'Do not run alongside active jobs');
 $request=request();$request->tenantId=1;$request->userId=1;$request->userInfo=['tenant_id'=>1,'user_id'=>1];
 HomeAgentFixture::isolatedWallets();
 $balance=fn()=>(float)Db::name('user')->where(['tenant_id'=>1,'id'=>1])->value('user_money');$before=$balance();
 Db::startTrans();try{
  S::preferences(1,1,HomeAgentFixture::preferences());
  $view=E::submit(1,1,['request_id'=>'music_test_'.bin2hex(random_bytes(12)),'content'=>'offline music fixture']);$run=S::run(1,1,(int)$view['id']);
  $prepared=C::prepare($run,'aigc_music',['prompt'=>'offline music fixture','instrumental'=>true,'duration'=>30]);
  check(C::describe($run,'aigc_music')['constraints']['duration_control']==='provider','Planner missing music duration limitation');
  check($prepared['constraints']['duration_control']==='provider','Plan snapshot missing duration limitation');
  S::table('step')->insert(['tenant_id'=>1,'user_id'=>1,'run_id'=>$run['id'],'step_key'=>hash('sha256',(string)$run['id']),'title'=>'Music fixture','tool_code'=>'aigc_music','prepared'=>S::encode($prepared),'result'=>'','create_time'=>time(),'update_time'=>time()]);
  S::table('run')->where('id',$run['id'])->update(['phase'=>'tools','status'=>'queued']);
  E::tick(1,(int)$run['id']);$view=E::detail(1,1,(int)$run['id']);check($view['status']==='waiting_tasks'&&count(array_filter(Fake::$calls, static fn($call)=>!empty($call[CURLOPT_POST])))===1,'Music submission failed');
  check(str_contains($view['steps'][0]['constraints']['duration_note'],'无法保证精确秒数'),'Plan UI API missing duration limitation');
  $task=(int)$view['steps'][0]['task_id'];check($task>0,'No native task mapping');
  $payload=S::json(Db::name('aigc_music_task')->where('id',$task)->value('provider_payload'));
  check($payload['generation']['instrumental']===true&&$payload['generation']['custom']===false,'Submitted music flags were not durably recorded');
  check(!empty($payload['home_agent_step_id']),'Music snapshot lost its durable Agent binding');
  S::table('run')->where('id',$run['id'])->update(['next_run_time'=>0]);E::tick(1,(int)$run['id']);
  check(E::detail(1,1,(int)$run['id'])['status']==='waiting_tasks'&&count(array_filter(Fake::$calls, static fn($call)=>!empty($call[CURLOPT_POST])))===1&&abs($before-$balance()-(float)$prepared['quote']['user'])<0.001,'Pending query changed reservation or run');
  Fake::$status='success';S::table('run')->where('id',$run['id'])->update(['next_run_time'=>0]);E::tick(1,(int)$run['id']);
  $view=E::detail(1,1,(int)$run['id']);check($view['status']==='success','Music completion failed');
  $items=A::lists(1,1,(int)$run['session_id']);check(count($items)===1&&$items[0]['kind']==='audio'&&$items[0]['generation']['prompt']==='offline music fixture','Audio artifact or submitted prompt missing');
  check(abs($before-$balance()-(float)$prepared['quote']['user'])<0.001,'Music price not settled exactly once');$settled=$balance();
  Music::taskDetail(1,$task,1);Music::taskDetail(1,$task,1);check($balance()===$settled&&count(array_filter(Fake::$calls, static fn($call)=>!empty($call[CURLOPT_POST])))===1,'Polling charged or submitted twice');
  A::favorite(1,1,(int)$items[0]['id'],true);check(A::lists(1,1,(int)$run['session_id'])[0]['favorite']===1,'Music favorite failed');
  foreach(['submit','result'] as $failure){
   Fake::$reject=$failure==='submit';Fake::$status=$failure==='result'?'failed':'running';$submits=count(array_filter(Fake::$calls, static fn($call)=>!empty($call[CURLOPT_POST])));
   $failed=E::submit(1,1,['request_id'=>'music_failure_'.bin2hex(random_bytes(12)),'content'=>'offline music '.$failure.' failure']);$failedRun=S::run(1,1,(int)$failed['id']);
   S::table('step')->insert(['tenant_id'=>1,'user_id'=>1,'run_id'=>$failedRun['id'],'step_key'=>hash('sha256',(string)$failedRun['id']),'title'=>'Music failure fixture','tool_code'=>'aigc_music','prepared'=>S::encode($prepared),'result'=>'','create_time'=>time(),'update_time'=>time()]);
   S::table('run')->where('id',$failedRun['id'])->update(['phase'=>'tools','status'=>'queued']);E::tick(1,(int)$failedRun['id']);
   S::table('run')->where('id',$failedRun['id'])->update(['next_run_time'=>0]);E::tick(1,(int)$failedRun['id']);
   $failed=E::detail(1,1,(int)$failedRun['id']);check($failed['status']==='failed','Confirmed music '.$failure.' rejection did not terminate');
   $failedTask=(int)$failed['steps'][0]['task_id'];check($failedTask>0,'Failed music task lost its mapping');
   Music::taskDetail(1,$failedTask,1);Music::taskDetail(1,$failedTask,1);E::tick(1,(int)$failedRun['id']);
   check($balance()===$settled&&count(array_filter(Fake::$calls, static fn($call)=>!empty($call[CURLOPT_POST])))===$submits+1,'Failed music task charged or resubmitted');
   check(A::lists(1,1,(int)$failedRun['session_id'])===[],'Failed music task exposed a result asset');
  }
  echo "Home Agent music workflow passed: real task/worker, mocked transport, audio artifact, exact single billing, repeated poll, favorite, submit rejection and asynchronous failure without charge/resubmit; rolled back\n";
 }finally{Db::rollback();}
 check($balance()===$before,'Rollback did not restore balance');
}
