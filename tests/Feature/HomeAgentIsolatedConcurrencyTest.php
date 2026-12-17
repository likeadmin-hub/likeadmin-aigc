<?php
// Independent processes use uniquely prefixed cloned tables. Real workers cannot claim these fixtures.
namespace app\common\service\app {
 final class AppAccessService {public static function assertTenantCanUse(...$args){return null;}}
}
namespace app\common\service\app\aigc_llm {
 final class AigcLlmService {public static function executionConfig(int $tenant):array{return ['status'=>1];}}
}
namespace app\common\service\point {
 // No real account tables, wallet or reservation in this process test.
 final class PointService {
  public static function assertCanConsumeAmounts(int $t,int $u,float $tenant,float $user):void {
   if($t!==1||$u!==1||$tenant!==1.0||$user!==10.0)throw new \LogicException('Unexpected test quote');
  }
 }
}
namespace app\common\service\open_platform {
 final class OpenAssets {
  public static function registerResult(int $tenant,int $user,string $code,array $row):string {
   if($tenant!==1||$user!==1||$code!=='aigc_image')throw new \LogicException('Result owner changed');
   return 'fixture_'.hash('sha256',$row['image_uri']);
  }
 }
}
namespace app\common\service\app\aigc_llm\agent {
 final class AgentWorkerWakeup { public static function notify():void {} }
 final class AgentCapabilityCatalog {
  public static string $audit='';public static bool $crash=false;
  public static function prepare(array $r,string $c,array $p):array{return ['capability'=>['version'=>'fixture'],'inputs'=>$p,'params'=>$p,'quote'=>['user'=>10,'tenant'=>1,'snapshot'=>[]]];}
  public static function submit(array $p):array{
   $task=990000+(int)$p['step_id'];
   file_put_contents(self::$audit,"submit $task\n",FILE_APPEND|LOCK_EX);
   if(self::$crash)exit(77);
   usleep(200000);
   return ['task_id'=>$task,'status'=>'running','results'=>[]];
  }
  public static function query(array $r,string $c,int $id):array{
   file_put_contents(self::$audit,"query $id\n",FILE_APPEND|LOCK_EX);
   return ['task_id'=>$id,'status'=>'success','billing_status'=>'settled','results'=>[[
    'image_uri'=>"uploads/fixture-$id.png",'storage_scope'=>'platform','storage_engine'=>'local','storage_domain'=>''
   ]]];
  }
 }
}
namespace {
 require dirname(__DIR__,2).'/vendor/autoload.php';(new think\App())->initialize();
 set_exception_handler(static function(Throwable $e){fwrite(STDERR,$e->getMessage()."\n".$e->getTraceAsString()."\n");exit(1);});
 use think\facade\Db;
 use app\common\service\app\aigc_llm\agent\{AgentStore as S,AgentExecutionService as E,AgentCapabilityCatalog as C};
 use app\common\service\app\aigc_llm\agent\AgentCapabilityCatalog as Fake;
 function check($ok,$why){if(!$ok)throw new RuntimeException($why);}
 $db=config('database.connections.mysql');check(PHP_SAPI==='cli'&&$db['hostname']==='127.0.0.1'&&in_array($db['database'],['x_cn','z_cn'],true),'Local fixture only');
 function isolated(string $prefix):void{check((bool)preg_match('/^agent_probe_[a-f0-9]{16}_$/D',$prefix),'Invalid isolated prefix');$config=config('database');$config['connections']['agent_isolated']=$config['connections']['mysql'];$config['connections']['agent_isolated']['prefix']=$prefix;$config['default']='agent_isolated';app()->config->set($config,'database');}
 if(($argv[1]??'')==='child'){
  $dir=$argv[2]??'';check(str_starts_with($dir,sys_get_temp_dir().'/home-agent-concurrency-')&&is_file($dir.'/fixture.json'),'Missing test ownership marker');
  $fixture=json_decode(file_get_contents($dir.'/fixture.json'),true);$ids=$fixture['ids'];isolated($fixture['prefix']);
  check(S::table('run')->whereIn('status',['queued','running','waiting_tasks'])->whereNotIn('id',$ids)->count()===0,'Unrelated active task detected');
  Fake::$audit=$dir.'/calls';Fake::$crash=($argv[3]??'')==='crash';
  if(($argv[3]??'')==='confirm'){
   foreach($ids as $id)E::confirm(1,1,$id,hash('sha256','fixture-'.$id));
   exit(0);
  }
  for($i=0;$i<12;$i++){E::tick();usleep(50000);}exit(0);
 }
 $dir=sys_get_temp_dir().'/home-agent-concurrency-'.bin2hex(random_bytes(8));mkdir($dir,0700);$ids=[];$sessions=[];$children=[];
 $request=request();$request->tenantId=1;$request->userId=1;$request->userInfo=['user_id'=>1,'tenant_id'=>1];
 $prefix='agent_probe_'.bin2hex(random_bytes(8)).'_';$admin=Db::connect();$created=[];
 $tables=['aigc_llm_session','aigc_llm_message','aigc_llm_agent_run','aigc_llm_agent_step','aigc_llm_agent_event','aigc_llm_agent_artifact','aigc_llm_agent_context'];
 $launch=function(string $mode='')use($dir,&$children){
  $log=fopen($dir.'/child-'.count($children).'.log','w');
  $process=proc_open([PHP_BINARY,'-d','disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client',__FILE__,'child',$dir,$mode],[0=>['file','/dev/null','r'],1=>$log,2=>$log],$pipes);
  check(is_resource($process),'Child start failed');$children[]=[$process,$log];
 };
 $wait=function()use(&$children){$codes=[];foreach($children as [$process,$log]){$codes[]=proc_close($process);fclose($log);}$children=[];return $codes;};
 $create=function()use(&$ids,&$sessions,$dir,$prefix){
  $now=time();$session=Db::name('aigc_llm_session')->insertGetId(['tenant_id'=>1,'user_id'=>1,'title'=>'离线并发夹具','model_code'=>'fixture','status'=>'idle','last_message_at'=>$now,'message_count'=>0,'create_time'=>$now,'update_time'=>$now,'delete_time'=>0]);$sessions[]=$session;
  $id=S::table('run')->insertGetId(['tenant_id'=>1,'user_id'=>1,'session_id'=>$session,'message_id'=>0,'request_id'=>'concurrency-'.bin2hex(random_bytes(12)),'payload_hash'=>str_repeat('d',64),'content'=>'离线并发验收','preferences'=>S::encode(['mode'=>'ask','models'=>[]]),'attachments'=>'[]','status'=>'awaiting_confirmation','phase'=>'tools','reply'=>'','create_time'=>$now,'update_time'=>$now]);
  $ids[]=$id;$run=S::run(1,1,$id);$prepared=C::prepare($run,'aigc_image',['prompt'=>'offline concurrency fixture']);
  S::table('step')->insert(['tenant_id'=>1,'user_id'=>1,'run_id'=>$id,'step_key'=>hash('sha256',(string)$id),'title'=>'fixture','tool_code'=>'aigc_image','prepared'=>S::encode($prepared),'result'=>'','create_time'=>$now,'update_time'=>$now]);
  S::table('run')->where('id',$id)->update(['phase'=>'chat','approval_hash'=>hash('sha256','fixture-'.$id)]);
  file_put_contents($dir.'/fixture.json',json_encode(['ids'=>$ids,'prefix'=>$prefix]));return $id;
 };
 try{
  foreach($tables as $table){$target=$prefix.$table;$source=$db['prefix'].$table;check((bool)preg_match('/^[a-zA-Z0-9_]+$/D',$source),'Invalid source identifier');$admin->execute("CREATE TABLE `$target` LIKE `$source`");$created[]=$target;file_put_contents($dir.'/tables.json',json_encode($created));}
  isolated($prefix);
  for($i=0;$i<6;$i++)$create();
  for($i=0;$i<3;$i++)$launch('confirm');
  check($wait()===[0,0,0],'Concurrent confirmation failed');
  check(S::table('event')->where('event_type','plan.confirmed')->count()===6&&!is_file($dir.'/calls'),'Repeated confirmation');
  for($i=0;$i<3;$i++)$launch();check($wait()===[0,0,0],'Concurrent workers failed; inspect '.$dir);
  check(is_file($dir.'/calls'),'No native submit: '.json_encode(S::table('run')->whereIn('id',$ids)->field('id,status,error')->select(),JSON_UNESCAPED_UNICODE));
  $calls=static function(string $op)use($dir):array {
   $ids=[];
   foreach(file($dir.'/calls',FILE_IGNORE_NEW_LINES) as $line) {
    [$action,$id]=explode(' ',$line);
    if($action===$op)$ids[]=(int)$id;
   }
   sort($ids);
   return $ids;
  };
  $submitted=$calls('submit');
  check(count(array_unique($submitted))===6&&count($submitted)===6,'Concurrent submit duplicated or lost');
  check(S::table('run')->whereIn('id',$ids)->where('status','waiting_tasks')->count()===6,'Submitted task state lost');
  // Simulate process loss after durable task binding. Recovery may query, never submit.
  S::table('run')->whereIn('id',$ids)->update(['status'=>'running','lease_token'=>'lost-fixture','lease_until'=>time()-1]);
  for($i=0;$i<3;$i++)$launch();check($wait()===[0,0,0],'Restart recovery failed');
  check(S::table('run')->whereIn('id',$ids)->where('status','success')->count()===6,'Restart did not recover all results');
  check($calls('submit')===$submitted&&$calls('query')===$submitted,'Recovery replayed generation or queried a different task');
  // PDO may return insert IDs as strings while the fetched column is numeric.
  $artifacts=array_map('intval',S::table('artifact')->order('run_id')->column('run_id'));
  $expected=array_map('intval',$ids);
  check($artifacts===$expected,'Unexpected output owners '.json_encode([$artifacts,$expected]));
  check(S::table('event')->where('event_type','artifact.created')->count()===6,'Duplicate delivery event');
  // A real child exits immediately after submission begins, before receiving/binding a result.
  $crash=$create();
  E::confirm(1,1,$crash,hash('sha256','fixture-'.$crash));
  $launch('crash');check($wait()===[77],'Crash fixture did not exit at submission boundary');
  S::table('run')->where('id',$crash)->update(['lease_until'=>time()-1]);
  for($i=0;$i<2;$i++)$launch();check($wait()===[0,0],'Unknown recovery failed');
  check(S::run(1,1,$crash)['status']==='needs_review','Unknown submit not quarantined');
  check(count($calls('submit'))===7&&$calls('query')===$submitted&&S::table('artifact')->count()===6,'Unknown submit was replayed');
  echo "Isolated concurrent Agent passed: 18 confirmations on 6 runs, one admission, submit, query and output per run; unbound child crash quarantined, no provider calls\n";
 }finally{
  foreach($children as [$process,$log]){proc_terminate($process);proc_close($process);fclose($log);}
  foreach(glob($dir.'/child-*.log')?:[] as $file)if(filesize($file))fwrite(STDERR,file_get_contents($file));
  foreach(array_reverse($created) as $table)$admin->execute("DROP TABLE `$table`");
  foreach(glob($dir.'/*')?:[] as $file)unlink($file);rmdir($dir);
 }
}
