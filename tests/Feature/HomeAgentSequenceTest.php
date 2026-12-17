<?php
// No provider calls: exercise real Neuron, run/step/artifact persistence and approval transitions.
namespace app\common\service\app\aigc_llm\agent {
 final class AgentCapabilityCatalog {
  public const TYPES=['aigc_image'=>'image','aigc_video'=>'video'];
  public static array $submits=[]; public static string $outcome='success'; public static array $measured=[]; public static bool $refunded=false;
  public static function all(int $t,int $u):array{return ['aigc_image'=>['code'=>'aigc_image','name'=>'图片','description'=>'图片'],'aigc_video'=>['code'=>'aigc_video','name'=>'视频','description'=>'视频']];}
  public static function describe(array $run,string $code):array{return ['selected_model'=>['name'=>'用户所选模型'],'code'=>$code,'schema'=>['type'=>'object','properties'=>['prompt'=>['type'=>'string']],'required'=>['prompt']]];}
  public static function prepare(array $run,string $code,array $params):array{
   if(!isset(self::TYPES[$code]))throw new \InvalidArgumentException('unsupported');
   foreach($params['reference_images']??[] as $id)\app\common\service\open_platform\OpenAssets::detail((int)$run['tenant_id'],(int)$run['user_id'],$id);
   return ['run_id'=>$run['id'],'capability'=>['code'=>$code,'name'=>$code,'version'=>'fixture'],'params'=>$params+['model_id'=>AgentStore::json($run['preferences'])['models'][self::TYPES[$code]]],'inputs'=>$params,'quote'=>['user'=>$code==='aigc_image'?30:80,'snapshot'=>[]]];
  }
  public static bool $library=false;
  public static ?\Closure $render=null;
  public static function submit(array $p):array{
   self::$submits[]=$p;
   $id=self::$render ? random_int(100000000,300000000) : $p['step_id'];
   if (self::$library && $p['capability']['code']==='aigc_image') {
    $owner=['tenant_id'=>1,'user_id'=>1,'create_time'=>time()];
    $id=\think\facade\Db::name('aigc_image_task')->insertGetId($owner+['status'=>'success','prompt'=>'offline studio fixture','quantity'=>1,'ratio'=>'1:1','quality'=>'1k']);
    \think\facade\Db::name('aigc_image_result')->insert($owner+['task_id'=>$id,'image_uri'=>'uploads/sequence-fixture-'.$p['run_id'].'-'.$id.'.png',
     'storage_scope'=>'platform','storage_engine'=>'local','storage_domain'=>'']);
   }
   return ['task_id'=>$id,'status'=>'running'];
  }
  public static function query(array $run,string $code,int $id):array{
   if(self::$render && self::$outcome==='success') {
    return ['status'=>'success','task_id'=>$id,'results'=>[(self::$render)($code,$id)]];
   }
   $field=$code==='aigc_image'?'image_uri':'video_uri';
   return (self::$refunded?['billing_status'=>'refunded']:[])+['status'=>self::$outcome==='empty'?'success':self::$outcome,'results'=>self::$outcome==='success'?[self::$measured+[$field=>'uploads/sequence-fixture-'.$run['id'].'-'.$id.($code==='aigc_image'?'.png':'.mp4'),'mime'=>$code==='aigc_image'?'image/png':'video/mp4','storage_scope'=>'platform','storage_engine'=>'local','storage_domain'=>'']]:[]];
  }
 }
}
namespace app\common\service\storage {
 final class Driver {
  private string $path;
  public static array $texts=[];
  public function setUploadFileByReal(string $path):void{$this->path=$path;}
  public function upload(string $dir):bool{
   self::$texts[]=\app\common\service\app\aigc_llm\agent\AgentDocumentReader::extract($this->path,'result.docx');
   return true;
  }
  public function getFileName():string{return bin2hex(random_bytes(12)).'.docx';}
 }
}
namespace app\common\service\power {
 final class MarketTextModelRuntimeService {
  public static ?\Closure $decision = null;
  public static string $change='';
  public static array $calls=[]; public static bool $missing=false; public static array $streamViews=[]; public static bool $interrupt=false;
  public static array $followups=[['tool_code'=>'aigc_video','title'=>'将生成图制作成视频','instruction'=>'使用上一步生成的图片制作5秒视频']];
  public static function textOptions(int $t): array {
   // The catalogue and dialogue resolver must agree on both metered SKUs
   // when the local PPT policy follows the conversation's model.
   $dialog=\app\common\service\app\aigc_llm\AigcLlmService::executionConfig($t)['config_json']['agent_text_model']??'';
   $ids=[preg_match('/^market_text_(\d+)$/D',$dialog,$matches)?(int)$matches[1]:900001];
   $rates=['usage_unit_size'=>1000000,'platform_price'=>1,'tenant_price'=>2];
   foreach ([0,$t] as $tenant) {
    $settings=\app\common\service\app\aigc_ppt\ModelPolicy::current($tenant);
    foreach ($settings['roles'] as $role) {
     foreach (['model','backup'] as $key) {
      if (!$id=($role[$key]??'')) continue;
      $ids[]=(int)$id;
     }
    }
   }
   return array_values(array_map(static fn($id)=>['id'=>$id,'market_product_id'=>$id,'model_code'=>'fixture-'.$id,'name'=>'Fixture',
     'input'=>['sku_id'=>1]+$rates,'output'=>['sku_id'=>2]+$rates,'protocol'=>'openai_chat','supports_vision'=>false],array_unique($ids)));
  }
  public static function resolveAgentModel(int $t,string $m,bool $vision=false):array{
   if (str_starts_with($m,'market_text_')) {
    foreach (self::textOptions($t) as $candidate) if ($m==='market_text_'.$candidate['id']) return $candidate;
   }
   return [];
  }
  public static function resolveModel(int $t,$m,bool $vision=false):array{throw new \InvalidArgumentException('offline');}
  public static function modelGroups(int $t):array{return [['options'=>self::textOptions($t)]];}
  public static function generate(int $t,int $u,array $params,?callable $event=null):array{
   $S=\app\common\service\app\aigc_llm\agent\AgentStore::class;$Q=\app\common\service\app\aigc_llm\agent\AgentSequenceService::class;
   $run=$S::run($t,$u,(int)$params['business_id']);$active=$Q::state($run)['active']??null;
   $key=$run['id'].':'.($active['tool_code']??'first');$n=count(self::$calls[$key]??[]);self::$calls[$key][]=$params;
   if (self::$decision && ($answer=(self::$decision)($run,$params,$active,$n))!==null) return $answer;
   if (isset($params['response_format'])) {
    if (($S::json($run['preferences'])['_decision_version']??0)===17) {
     $later=[['requires'=>[1]]+self::$followups[0]];
     if(str_contains($run['content'],'文档'))array_unshift($later,[
      'tool_code'=>'document','title'=>'开业文案','instruction'=>'根据首张海报整理开业宣传文案','requires'=>[1]]);
     if(!str_contains($params['system_prompt'],'requires'))throw new \RuntimeException('Missing JSON planning instructions');
     return ['content'=>json_encode(['action'=>'create','authorization'=>explode('，',$run['content'])[0],'tool'=>'aigc_image',
       'title'=>'产品图','parameters'=>['prompt'=>'白色包装'],'then'=>$later])];
    }
    return ['content'=>json_encode(['action'=>'draft','tool'=>'aigc_image','title'=>'产品图','prompt'=>'白色包装','then'=>self::$followups])];
   }
   if($active&&self::$missing)return ['content'=>'请补充视频时长。'];
   $call=static fn($name,$payload)=>['id'=>$name.'-'.$n,'function'=>['name'=>$name,'arguments'=>json_encode(['payload'=>$payload])]];
   $visible=$n===0?($active?'下一阶段分析：使用刚生成的结果。':'第一阶段分析：先生成产品图。'):'方案说明：保持主体一致。';
   if($event){$event('delta',['delta'=>$visible]);self::$streamViews[]=\app\common\service\app\aigc_llm\agent\AgentExecutionService::detail($t,$u,(int)$run['id']);}
   if(self::$interrupt){$event('delta',['delta'=>'未节流保存的末尾。']);throw new \RuntimeException('fixture stream interrupted');}
   if($active&&self::$change!=='') {
    if ($n!==0||$active['tool_code']==='aigc_image') return ['content'=>'调整完毕。'];
    $stop=self::$change==='取消后续';
    $args=['replace'=>self::$change];
    if (!$stop) $args+=['tool_code'=>'aigc_image','title'=>'水彩版','parameters'=>['prompt'=>'按上一步作品转换为水彩']];
    return ['content'=>'','tool_calls'=>[$call($stop?'stop_followups':'plan_creation',$args)]];
   }
   if($n===0){
    if(!$active)return ['content'=>$visible,'tool_calls'=>[$call('plan_creation_followups',['stages'=>self::$followups]),$call('plan_creation',['tool_code'=>'aigc_image','title'=>'生成产品图','parameters'=>['prompt'=>'产品图']])]];
    $files=$Q::outputs($run);$file=$files[0]['file_id'];
    if(!str_contains(json_encode($params['messages']),$file))throw new \RuntimeException('Generated image not attached to resumed model');
    if($active['tool_code']==='document')return ['content'=>'','tool_calls'=>[$call('create_document',[
     'title'=>'开业文案','content'=>'雨落窗外，好咖啡值得等。'])]];
    $clauses=explode('，',$run['content']);
    $auth=($S::json($run['preferences'])['_decision_version']??0)===17?['authorization'=>end($clauses)]:[];
    return ['content'=>$visible,'tool_calls'=>[$call('plan_creation',$auth+['tool_code'=>$active['tool_code'],'title'=>$active['title'],'parameters'=>['prompt'=>$active['instruction'],'reference_images'=>[$file]]+($active['tool_code']==='aigc_video'?['duration'=>5]:[])])]];
   }
   return ['content'=>$visible];
  }
 }
}
namespace {
 require dirname(__DIR__,2).'/vendor/autoload.php';(new think\App())->initialize();
 set_exception_handler(static function(\Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL.$e->getTraceAsString().PHP_EOL);exit(1);});
 use think\facade\Db;
 use app\common\model\app\aigc_llm\{AigcLlmSession,AigcLlmMessage};
 use app\common\service\app\aigc_llm\agent\{AgentStore as S,AgentExecutionService as E,AgentSequenceService as Q,AgentPlanService as P,AgentCapabilityCatalog as Fake};
 use app\common\service\power\MarketTextModelRuntimeService as TextFake;
 function check($value,$message){if(!$value)throw new \RuntimeException($message);}
 function rejects(callable $fn){try{$fn();}catch(\InvalidArgumentException){return;}throw new \RuntimeException('Expected rejection');}
 $db=config('database.connections.mysql');check(PHP_SAPI==='cli'&&$db['hostname']==='127.0.0.1'&&in_array($db['database'],['x_cn','z_cn'],true),'Local rollback test only');
 $request=request();$request->tenantId=1;$request->userId=1;$request->userInfo=['tenant_id'=>1,'user_id'=>1];
 require dirname(__DIR__).'/Support/HomeAgentFixture.php';
 HomeAgentFixture::isolatedWallets();
 $balances=fn()=>[Db::name('user')->where('id',1)->value('user_money'),Db::name('tenant')->where('id',1)->value('point_balance')];$before=$balances();
 Db::startTrans();try{
  $fixture=static function(string $mode='auto',?int $budget=null,string $text='先生成产品图，再做5秒展示视频'):int{
   $now=time();$session=AigcLlmSession::create(['tenant_id'=>1,'user_id'=>1,'title'=>'offline sequence','model_code'=>'text-preferred','status'=>'streaming','create_time'=>$now,'update_time'=>$now,'delete_time'=>0]);
   $base=['tenant_id'=>1,'user_id'=>1,'session_id'=>$session['id'],'create_time'=>$now,'update_time'=>$now,'delete_time'=>0,'token_usage_json'=>[],'finish_reason'=>''];
   $m=AigcLlmMessage::create($base+['role'=>'user','content'=>$text,'seq'=>1,'status'=>'done','parent_user_message_id'=>0]);
   $a=AigcLlmMessage::create($base+['role'=>'assistant','content'=>'','seq'=>2,'status'=>'streaming','parent_user_message_id'=>$m['id']]);
   return (int)S::table('run')->insertGetId(['tenant_id'=>1,'user_id'=>1,'session_id'=>$session['id'],'message_id'=>$a['id'],'request_id'=>'sequence-'.bin2hex(random_bytes(12)),'payload_hash'=>str_repeat('a',64),'content'=>$m['content'],'preferences'=>S::encode(['mode'=>$mode,'models'=>['text'=>'text-preferred','image'=>'image-preferred','video'=>'video-preferred']]+($budget===null?[]:['budget'=>$budget])),'attachments'=>'[]','status'=>'queued','phase'=>'chat','reply'=>'','create_time'=>$now,'update_time'=>$now]);
  };
  // Claim only our fixture, never tick another user's queued task.
  $work=static function(int $id):array{
   $run=S::run(1,1,$id);check(in_array($run['status'],['queued','waiting_tasks'],true),'fixture not executable');
   S::table('run')->where('id',$id)->update(['status'=>'running','lease_token'=>bin2hex(random_bytes(16)),'lease_until'=>time()+1500]);
   $run=S::run(1,1,$id);$method=new \ReflectionMethod(E::class,$run['phase']==='chat'?'chat':'executeSteps');$method->setAccessible(true);$method->invoke(null,$run);return E::detail(1,1,$id);
  };
  foreach([['ask',null],['auto',null],['auto',200],['auto',85]] as [$mode,$budget]){
   $start=count(Fake::$submits);$id=$fixture($mode,$budget);$view=$work($id);$hash=$view['approval_hash'];
   check($view['sequence']['pending']===['将生成图制作成视频'],'No durable upcoming step');
   check(count(Fake::$submits)===$start,'Planning submitted paid work');
   check(str_contains($view['reply'],'第一阶段分析')&&str_contains($view['reply'],'方案说明'),'Tool-loop prose replaced');
   check(count($view['stages'])===1&&!$view['stages'][0]['streaming'],'Completed SSE not marked complete');
   if($mode==='ask'){$view=E::confirm(1,1,$id,$hash);E::confirm(1,1,$id,$hash);}
   $work($id);$view=$work($id);check($view['status']==='queued'&&$view['phase']==='chat','Success did not queue continuation');
   check(count($view['stages'])===2&&$view['stages'][1]['streaming']&&$view['stages'][0]['step_ids']===array_map('intval',array_column($view['steps'],'id')),'Queued continuation moved old output into new stage');
   $oldRun=S::run(1,1,$id);rejects(fn()=>Q::advance($oldRun));
   $view=$work($id);check($view['estimated_points']==110&&$view['pending_points']==80,'Cumulative/current quote confused');
   rejects(fn()=>E::confirm(1,1,$id,$hash));
   if($mode==='ask'){
    check($view['status']==='awaiting_confirmation','Second phase bypassed consent');
    $snapshot=S::run(1,1,$id);
    $p=S::json($snapshot['preferences']);
    $p['_task_mode']='pilot';
    S::table('run')->where('id',$id)->update(['preferences'=>S::encode($p)]);
    check(\app\common\service\app\aigc_llm\agent\AgentContinuity::retainable(1,1,$id),
        'An unrelated question would cancel the second-stage offer after a committed first stage');
    S::table('run')->where('id',$id)->update(['preferences'=>$snapshot['preferences']]);
    E::confirm(1,1,$id,$view['approval_hash']);
   }else{
    // Frozen legacy budget values no longer override explicit auto mode.
    check($view['status']==='queued'&&$view['confirmation_reason']==='','Unexpected automatic phase interruption');
   }
   $work($id);$view=$work($id);
   check($view['status']==='success'&&$view['sequence']['state']==='completed','Sequence incomplete');
   check(count(Fake::$submits)===$start+2,'Repeat paid submit');
   check(count($view['stages'])===2,'Stage boundaries lost');
   check(substr_count($view['reply'],'第一阶段分析')===1&&substr_count($view['reply'],'下一阶段分析')===1&&substr_count($view['reply'],'方案说明')===2,'Stream and final response duplicated');
   check(str_contains($view['stages'][0]['reply'],'第一阶段分析')&&!str_contains($view['stages'][0]['reply'],'下一阶段分析')&&str_contains($view['stages'][1]['reply'],'下一阶段分析'),'Stage prose mixed');
   foreach($view['stages'] as $i=>$stage){check(!$stage['streaming']&&$stage['step_ids']===[(int)$view['steps'][$i]['id']]&&count($stage['artifact_ids'])===1,'Wrong stage ownership');}
   check(E::detail(1,1,$id)['stages']===$view['stages'],'Refresh changes timeline');
   $second=Fake::$submits[$start+1];check($second['params']['model_id']==='video-preferred','Model preference not preserved');
   check(count(Q::outputs(S::run(1,1,$id)))===2,'Intermediate outputs lost');
   check(count(S::json(AigcLlmMessage::where('id',$view['message_id'])->value('token_usage_json'))['calls'])===4,'Text usage overwritten across phases');
   check(count($second['inputs']['reference_images'])===1,'No result binding');
   rejects(fn()=>E::detail(2,1,$id));rejects(fn()=>E::detail(1,2,$id));
  }
  foreach(TextFake::$streamViews as $stream){check(end($stream['stages'])['streaming'],'Copy exposed during SSE');}
  $interrupted=$fixture();TextFake::$interrupt=true;
  try{$work($interrupted);throw new \LogicException('Expected stream interruption');}catch(\RuntimeException $e){check($e->getMessage()==='fixture stream interrupted','Unexpected interruption');}
  TextFake::$interrupt=false;S::table('run')->where('id',$interrupted)->update(['status'=>'failed','lease_token'=>'']);
  $interruptedView=E::detail(1,1,$interrupted);check(str_ends_with($interruptedView['reply'],'未节流保存的末尾。')&&!$interruptedView['stages'][0]['streaming'],'Interrupted stream lost its last delta');
  // A pilot turn uses the structured plan first and the engine's native
  // loop for its image-bound continuation. Neither stage may grant the next.
  $id=$fixture('ask');$start=count(Fake::$submits);
  $prefs=S::json(S::run(1,1,$id)['preferences'])+['_task_mode'=>'pilot','_guide_v2'=>true,'_allow_guide'=>true];
  S::table('run')->where('id',$id)->update(['preferences'=>S::encode($prefs)]);
  $draft=$work($id);
  check($draft['status']==='awaiting_confirmation'&&count($draft['sequence']['pending'])===1,'Typed sequence was lost');
  E::confirm(1,1,$id,$draft['approval_hash']);$work($id);$work($id);
  $between=S::run(1,1,$id);
  $input=Q::outputs($between)[0]['file_id'];
  check(Q::bindInputs($between,'aigc_video',[])['reference_images']===[$input],'Single predecessor was not bound');
  rejects(fn()=>Q::bindInputs($between,'aigc_video',['reference_images'=>['unrelated']]));
  $next=$work($id);
  check($next['status']==='awaiting_confirmation'&&count(Fake::$submits)===$start+1,'Continuation bypassed approval');
  rejects(fn()=>E::confirm(1,1,$id,$draft['approval_hash']));
  E::confirm(1,1,$id,$next['approval_hash']);$work($id);$done=$work($id);
  check($done['sequence']['state']==='completed'&&count(Fake::$submits)===$start+2,'Pilot sequence incomplete');
  check(Fake::$submits[$start+1]['inputs']['reference_images']===[$input],'Input changed after approval');

  $id=$fixture('auto',null,'请直接生成一张产品海报，再用海报制作5秒展示视频。');
  $start=count(Fake::$submits);
  $prefs=S::json(S::run(1,1,$id)['preferences'])+['_task_mode'=>'pilot','_guide_v2'=>true,'_allow_guide'=>true,'_decision_version'=>17];
  S::table('run')->where('id',$id)->update(['preferences'=>S::encode($prefs)]);
  $draft=$work($id);
  check($draft['status']==='queued'&&$draft['sequence']['roadmap'][1]['requires']===[1],'Missing one-turn plan '.S::encode([$draft['status'],$draft['error'],$draft['reply']]));
  $work($id);$work($id);
  $between=S::run(1,1,$id);
  $input=Q::outputs($between)[0]['file_id'];
  $next=$work($id);
  check($next['status']==='queued'&&$next['phase']==='tools','Explicit second stage was not admitted '.S::encode([$next['status'],$next['error'],$next['reply']]));
  $work($id);$done=$work($id);
  check($done['status']==='success' && $done['sequence']['state']==='completed'
    && count(Fake::$submits)===$start+2 && Fake::$submits[$start+1]['inputs']['reference_images']===[$input],'Unexpected output or replay');
  echo "PASS explicit one-turn poster to video using the first receipt without manual confirmation\n";
  $id=$fixture('auto',null,'请生成一张社区咖啡店的雨天开业海报，再导出一份包含开业文案的 Word 文档，最后用海报制作 5 秒宣传视频。');
  $start=count(Fake::$submits);
  S::table('run')->where('id',$id)->update(['preferences'=>S::encode($prefs)]);
  $plan=$work($id);
  check($plan['sequence']['progress']['total']===3,'wrong plan size');
  $work($id);$work($id);
  $input=Q::outputs(S::run(1,1,$id))[0]['file_id'];
  $afterDocument=$work($id);
  check($afterDocument['status']==='queued' && $afterDocument['sequence']['progress']['completed']===2
   && str_contains(implode('',\app\common\service\storage\Driver::$texts),'好咖啡值得等'),'missing document '.S::encode([$afterDocument['status'],$afterDocument['reply']]));
  check(array_column(Q::outputs(S::run(1,1,$id)),'file_id')===[$input],'video received the document instead of the image');
  $video=$work($id);
  check($video['status']==='queued'&&$video['phase']==='tools','missing video proposal');
  $work($id);$done=$work($id);
  check($done['status']==='success'&&$done['sequence']['progress']['completed']===3&&count(Fake::$submits)===$start+2
    && Fake::$submits[$start+1]['inputs']['reference_images']===[$input],'third stage did not use first output');
  echo "PASS poster to Word and video, DOCX reopened and original image bound to video\n";
  $id=$fixture('auto',null,'请直接生成一张产品海报，再用海报制作8秒展示视频。');
  $start=count(Fake::$submits);
  S::table('run')->where('id',$id)->update(['preferences'=>S::encode($prefs)]);
  $work($id);$work($id);$work($id);
  $wrong=$work($id);
  check($wrong['status']==='awaiting_confirmation'&&count(Fake::$submits)===$start+1,'mismatched 5s quote executed for an 8s request');
  echo "PASS differing downstream duration stopped before second dispatch\n";

  check(end($wrong['steps'])['spec_review'],'missing review reason');
  $id=$fixture('auto',null,'/product-launch 请做一张产品海报，再用海报制作八秒竖屏视频。');
  $start=count(Fake::$submits);
  S::table('run')->where('id',$id)->update(['preferences'=>S::encode($prefs)]);
  $work($id);$work($id);$work($id);
  $wrong=$work($id);
  check($wrong['status']==='awaiting_confirmation'&&end($wrong['steps'])['spec_review']
    &&count(Fake::$submits)===$start+1,'method or Chinese quote handling failed');
  $id=$fixture('auto',null,'请生成一张竖屏产品海报，再用海报制作5秒视频。');
  S::table('run')->where('id',$id)->update(['preferences'=>S::encode($prefs)]);
  $first=$work($id);
  check($first['status']==='awaiting_confirmation'&&$first['steps'][0]['spec_review']
    && count(Fake::$submits)===$start+1,'unverified first stage was charged');

  $id=$fixture('auto',null,'/brand-kit 请做一张产品海报，再用海报制作5秒展示视频。');
  S::table('run')->where('id',$id)->update(['preferences'=>S::encode($prefs)]);
  $work($id);$work($id);$work($id);$work($id);$work($id);
  Fake::$measured=['duration_seconds'=>9];
  $partial=$work($id);
  Fake::$measured=[];
  check($partial['status']==='partial_success' && $partial['steps'][1]['delivery_issue']
    && !$partial['steps'][1]['retryable'] && $partial['steps'][1]['artifact_ids']
    && count(Fake::$submits)===$start+3,'bad delivery silently completed or retried');
  echo "PASS method execution, first-step and continuation checks, partial file retention without replay\n";

  $id=$fixture('auto',null,'请生成一张“春日”产品海报，再用海报制作5秒展示视频。');
  $start=count(Fake::$submits);
  S::table('run')->where('id',$id)->update(['preferences'=>S::encode($prefs)]);
  $work($id);$work($id);$work($id);
  $input=Q::outputs(S::run(1,1,$id))[0]['file_id'];
  $work($id);$work($id);
  Fake::$outcome='failed';
  $failed=$work($id);
  $step=$failed['steps'][1];
  check($failed['status']==='partial_success'&&$step['retryable']&&count(Fake::$submits)===$start+2,'second-stage failure not preserved');
  $retry=fn()=>P::retry(1,1,$id,$step['id'],$step['version']);
  rejects($retry);
  Fake::$refunded=true;
  $pending=$retry();
  $repeat=$retry();
  Fake::$refunded=false;Fake::$outcome='success';
  check($pending['status']==='awaiting_confirmation'&&$pending['pending_points']==80
    &&$repeat['approval_hash']===$pending['approval_hash']&&count(Fake::$submits)===$start+2,'retry skipped approval or repeated work');
  E::confirm(1,1,$id,$pending['approval_hash']);
  $work($id);$done=$work($id);
  check($done['status']==='success'&&$done['sequence']['state']==='completed'
    && $done['steps'][0]['artifact_ids']===$failed['steps'][0]['artifact_ids']
    && count(Fake::$submits)===$start+3&&Fake::$submits[$start+2]['inputs']['reference_images']===[$input],'retry lost poster or repeated completed work');
  echo "PASS quoted title, refund gate and isolated video retry with original poster\n";

  // Native multimodal continuations obey the same revision rules as a
  // document-based decision. Only the original image was ever approved.
  foreach (['改成水彩风格图片','取消后续'] as $change) {
   $id=$fixture('ask');$start=count(Fake::$submits);
   $prefs=S::json(S::run(1,1,$id)['preferences'])+['_task_mode'=>'pilot','_guide_v2'=>true,'_allow_guide'=>true];
   S::table('run')->where('id',$id)->update(['preferences'=>S::encode($prefs)]);
   $draft=$work($id);
   E::confirm(1,1,$id,$draft['approval_hash']);$work($id);$work($id);
   $between=S::run(1,1,$id);$output=Q::outputs($between)[0]['file_id'];
   \app\common\service\app\aigc_llm\agent\AgentGuidance::request(1,1,['session_id'=>$between['session_id'],
    'run_id'=>$id,'request_id'=>'sequence-guide-'.bin2hex(random_bytes(12)),'content'=>$change]);
   TextFake::$change=$change;
   $work($id);$changed=$work($id);
   TextFake::$change='';
   check(count(Fake::$submits)===$start+1,'Native replan was billed');
   if ($change==='取消后续') {
    check($changed['sequence']['state']==='stopped'&&count($changed['steps'])===1,'Native cancel left a task');
    check(empty($changed['can_guide']) && $changed['status']!=='failed','A sealed stop reopened or failed');
   } else {
    check($changed['status']==='awaiting_confirmation'&&$changed['sequence']['active']==='水彩版','Native stage stayed on old tool');
    check($changed['steps'][1]['params']['reference_images']===[$output],'Native replan lost owned input');
   }
  }

  $original=TextFake::$followups;
  TextFake::$followups=[['tool_code'=>'aigc_image','title'=>'换风格','instruction'=>'使用刚生成的产品图换成水彩风格'],...$original];
  $id=$fixture();$start=count(Fake::$submits);
  for($phase=0;$phase<3;$phase++){
   $work($id);$work($id);$view=$work($id);
   if($phase<2)check(count(Q::outputs(S::run(1,1,$id)))===1,'Downstream saw stale inputs');
  }
  check($view['status']==='success'&&count(Fake::$submits)===$start+3&&$view['estimated_points']==140,'Three-stage sequence failed');
  check(count(Q::outputs(S::run(1,1,$id)))===3&&count($view['sequence']['completed'])===2,'Three-stage outputs lost');
  TextFake::$followups=$original;
  foreach(['failed','empty','stop','partial_success'] as $outcome){
   $id=$fixture();$start=count(Fake::$submits);$work($id);$work($id);
   if($outcome==='stop')E::stop(1,1,$id);else Fake::$outcome=$outcome;
   $view=$work($id);
   if(in_array($outcome,['empty','partial_success'],true)){
    $original=$view['steps'][0]['task_id'];
    for($poll=1;$poll<3;++$poll){
     check($view['status']==='waiting_tasks'&&$view['phase']==='tools'&&count($view['steps'])===1
        &&$view['steps'][0]['task_id']===$original&&count(Fake::$submits)===$start+1,'Empty result started another task');
     $view=$work($id);
    }
    check($view['status']==='needs_review'&&$view['steps'][0]['checkable']&&!$view['steps'][0]['retryable']
        &&!Q::outputs(S::run(1,1,$id)),'Empty receipt did not stop at the recovery limit');
   }
   check(!in_array($view['status'],['queued','waiting_tasks'],true),'Failure/empty/cancel advanced');check(count(Fake::$submits)===$start+1,'Failure/cancel submitted downstream');
   if($outcome==='stop')check(count(Q::outputs(S::run(1,1,$id)))===1,'Stop discarded known output');Fake::$outcome='success';
  }
  $id=$fixture();$work($id);$work($id);$work($id);TextFake::$missing=true;$view=$work($id);TextFake::$missing=false;
  check($view['status']==='success'&&$view['sequence']['state']==='needs_input','Clarification did not pause continuation');
  check(str_contains($view['reply'],'请补充视频时长')&&count($view['steps'])===1,'Clarification replayed first step or lost question');
  $id=$fixture();S::table('run')->where('id',$id)->update(['lease_token'=>'fixture','status'=>'running']);$r=S::run(1,1,$id);
  rejects(fn()=>Q::configure($r,[['tool_code'=>'aigc_short_drama','title'=>'studio','instruction'=>'no']]));
  rejects(fn()=>Q::configure($r,array_fill(0,4,['tool_code'=>'aigc_video','title'=>'too many','instruction'=>'no'])));
  Q::configure($r,[['tool_code'=>'aigc_video','title'=>'one','instruction'=>'video']]);
  rejects(fn()=>Q::configure($r,[['tool_code'=>'document','title'=>'changed','instruction'=>'doc']]));
  check($balances()===$before,'Offline sequence changed balance');
  foreach ([17,18] as $edition) {
    echo "Offline acceptance v".$edition.PHP_EOL;
    (require dirname(__DIR__).'/Support/HomeAgentAcceptanceCases.php')($fixture,$work,$edition);
    $journey=require dirname(__DIR__).'/Support/HomeAgentBrandJourney.php';
    if ($edition===18 && ($argv[1]??'')==='files') {
        (require dirname(__DIR__).'/Support/HomeAgentLocalJourney.php')(static fn()=>$journey($fixture,$work,$edition));
    } else $journey($fixture,$work,$edition);
  }
  (require dirname(__DIR__).'/Support/HomeAgentStudioJourney.php')($fixture,$work);
  (require dirname(__DIR__).'/Support/HomeAgentProjectJourney.php')($fixture,$work);
  check($balances()===$before,'Extended offline cases changed a real balance');
  echo "Home Agent sequence passed: real Neuron/DB, owned output handoff, ask/auto/retired budget, stale approval, recovery, cancellation, failure, empty result, clarification, limits and isolation; provider adapters mocked\n";
 }finally{Db::rollback();}
 check($balances()===$before,'Rollback failed');
}
