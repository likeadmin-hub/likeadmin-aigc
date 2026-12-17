<?php
// Replace HTTP only. Real runtime, consumption rows, wallets, Agent worker and audit run in rollback transactions.
namespace app\common\service\update {
 class UpdateSourceClient {
  public static function getSource():array{return ['base_url'=>'https://fixture.invalid','api_key'=>'fixture-only'];}
  public static function sslVerify(array $source):bool{return true;}
 }
}
namespace app\common\service\power {
 final class BillingTransportFixture {
  public static int $calls=0;
  public static int $tokens=10000;
  public static string $mode='success';
  public static $beforeResponse=null;
 }
 function curl_init(){return new \stdClass();}
 function curl_setopt_array($handle,array $options){$handle->options=$options;return true;}
 function curl_exec($handle){
  BillingTransportFixture::$calls++;
  if(BillingTransportFixture::$beforeResponse)(BillingTransportFixture::$beforeResponse)();
  if (BillingTransportFixture::$mode==='offline'||
     (BillingTransportFixture::$mode==='reconnect'&&BillingTransportFixture::$calls===1)) {
   $handle->unsent=true;
   return false;
  }
  if (isset($handle->options[CURLOPT_HEADERFUNCTION])) {
   $headers = $handle->options[CURLOPT_HEADERFUNCTION];
   $headers($handle, "HTTP/1.1 200 OK\r\n");
   $headers($handle, "x-task-id: task_0123456789abcdef01234567\r\n");
  }
  $write=$handle->options[CURLOPT_WRITEFUNCTION];
  if(BillingTransportFixture::$mode==='reject'){$write($handle,json_encode(['error'=>['message'=>'fixture rejected']]));return true;}
  if(BillingTransportFixture::$mode==='timeout')return false;
  if(in_array(BillingTransportFixture::$mode,['responses_success','responses_incomplete'],true)){
   $done=BillingTransportFixture::$mode==='responses_success';
   foreach([
    ['type'=>'response.created','response'=>['id'=>'fixture-responses-receipt','status'=>'in_progress']],
    ['type'=>'response.output_text.delta','output_index'=>0,'content_index'=>0,'delta'=>'已收到的正文'],
    ['type'=>$done?'response.completed':'response.incomplete','response'=>['id'=>'fixture-responses-receipt','status'=>$done?'completed':'incomplete','output'=>[['type'=>'message','role'=>'assistant','content'=>[['type'=>'output_text','text'=>'已收到的正文']]]],'usage'=>['input_tokens'=>$done?BillingTransportFixture::$tokens:19,'output_tokens'=>$done?BillingTransportFixture::$tokens:1]]],
   ] as $event)$write($handle,'data: '.json_encode($event,JSON_UNESCAPED_UNICODE)."\n\n");
   return true;
  }
  if(BillingTransportFixture::$mode==='native_success'){
   foreach([
    ['type'=>'message_start','message'=>['id'=>'fixture-native-complete','usage'=>['input_tokens'=>BillingTransportFixture::$tokens,'output_tokens'=>0]]],
    ['type'=>'content_block_delta','index'=>0,'delta'=>['type'=>'text_delta','text'=>'可信正文，已保留。']],
    ['type'=>'message_delta','delta'=>['stop_reason'=>'end_turn'],'usage'=>['output_tokens'=>BillingTransportFixture::$tokens]],
    ['type'=>'message_stop'],
   ] as $event)$write($handle,'data: '.json_encode($event,JSON_UNESCAPED_UNICODE)."\n\n");
   return true;
  }
  if(in_array(BillingTransportFixture::$mode,['native_incomplete','native_timeout'],true)){
   foreach([
    ['type'=>'message_start','message'=>['id'=>'fixture-native-receipt','usage'=>['input_tokens'=>19,'output_tokens'=>0]]],
    ['type'=>'content_block_delta','index'=>0,'delta'=>['type'=>'text_delta','text'=>'已收到的正文']],
    ['type'=>'content_block_start','index'=>1,'content_block'=>['type'=>'tool_use','id'=>'partial','name'=>'lookup','input'=>[]]],
    ['type'=>'content_block_delta','index'=>1,'delta'=>['type'=>'input_json_delta','partial_json'=>'{"name":']],
   ] as $event)$write($handle,'data: '.json_encode($event,JSON_UNESCAPED_UNICODE)."\n\n");
   return true;
  }
  $chunks=[['id'=>'fixture-request','choices'=>[['delta'=>['content'=>'可信正文，已保留。']]]]];
  if(BillingTransportFixture::$mode==='split_review'){
   $chunks[]=['choices'=>[['delta'=>['content'=>'最后一句。'],'finish_reason'=>'stop']]];
  }
  if(!in_array(BillingTransportFixture::$mode,['no_usage','partial_usage'],true))$chunks[]=['choices'=>[],'usage'=>['prompt_tokens'=>BillingTransportFixture::$tokens,'completion_tokens'=>BillingTransportFixture::$tokens,'total_tokens'=>2*BillingTransportFixture::$tokens]];
  foreach($chunks as $chunk)$write($handle,'data: '.json_encode($chunk,JSON_UNESCAPED_UNICODE)."\n\n");
  if(BillingTransportFixture::$mode==='partial_usage')$write($handle,'data: '.json_encode(['choices'=>[],'usage'=>['prompt_tokens'=>BillingTransportFixture::$tokens,'total_tokens'=>2*BillingTransportFixture::$tokens]])."\n\n");
  $write($handle,"data: [DONE]\n\n");return true;
 }
 function curl_errno($handle){return !empty($handle->unsent)?7:(in_array(BillingTransportFixture::$mode,['timeout','native_timeout'],true)?28:0);}
 function curl_error($handle){return in_array(BillingTransportFixture::$mode,['timeout','native_timeout'],true)?'Operation timed out':'';}
 function curl_getinfo($handle,$option=0){
  if(!empty($handle->unsent))return ['request_size'=>0,'size_upload'=>0,'size_download'=>0,'pretransfer_time'=>0,'http_code'=>0,'header_size'=>0];
  $status=BillingTransportFixture::$mode==='reject'?400:200;return $option===0 ? ['http_code'=>$status] : $status;
 }
 function curl_close($handle){}
}
namespace app\common\service\app\aigc_llm\agent {
 final class TextReceiptFault {public static bool $failWrite=false;public static array $owned=[];}
 function fopen($path,$mode){
  if(str_contains($path,'home-agent-text-receipts/')){
   if(TextReceiptFault::$failWrite)return false;
   if($mode==='xb'&&preg_match('/^(.*\/C[0-9a-f]+\.json)\.[0-9a-f]+\.tmp$/iD',$path,$m)&&!is_file($m[1]))TextReceiptFault::$owned[$m[1]]=true;
  }
  return \fopen($path,$mode);
 }
}
namespace {
 require dirname(__DIR__,2).'/vendor/autoload.php';(new think\App())->initialize();
 require dirname(__DIR__).'/Support/HomeAgentFixture.php';
 set_exception_handler(static function(\Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL.$e->getTraceAsString().PHP_EOL);exit(1);});
 use think\facade\Db;
 use app\common\model\ai\{AiConsumptionLog,AiAppTask};
 use app\common\service\power\{MarketTextModelRuntimeService as R,TextSettlementPending,BillingTransportFixture as F};
 use app\common\service\ai\MarketTaskReconciliationService as Audit;
 use app\common\service\point\{PointService,UserPointService};
 use app\common\service\app\aigc_llm\agent\{AgentStore as S,AgentExecutionService as E};
 use app\common\service\app\aigc_llm\agent\{AgentContextService,AgentDialogueDecision,AgentTopicService};
 function check($ok,$message){if(!$ok)throw new \RuntimeException($message);}
 function invoke(string $method,...$args){return (new \ReflectionMethod(R::class,$method))->invoke(null,...$args);}
 function balance(){return (float)Db::name('user')->where('id',1)->value('user_money');}
 function issueCodes(int $id){return array_column((new \ReflectionMethod(Audit::class,'issues'))->invoke(null,AiConsumptionLog::findOrEmpty($id)->toArray()),'code');}
 function fixture(callable $test){\app\common\service\app\aigc_llm\agent\TextReceiptFault::$owned=[];$before=balance();Db::startTrans();try{F::$calls=0;F::$mode='success';F::$beforeResponse=null;$test();}finally{Db::rollback();F::$beforeResponse=null;\app\common\service\app\aigc_llm\agent\TextReceiptFault::$failWrite=false;foreach(\app\common\service\app\aigc_llm\agent\TextReceiptFault::$owned as $file=>$_)if(is_file($file))unlink($file);}check(balance()===$before,'Fixture changed real balance');}
 $db=config('database.connections.mysql');check(PHP_SAPI==='cli'&&$db['hostname']==='127.0.0.1'&&in_array($db['database'],['x_cn','z_cn'],true),'Local rollback test only');
 $request=request();$request->tenantId=1;$request->userId=1;$request->userInfo=['tenant_id'=>1,'user_id'=>1];
 HomeAgentFixture::isolatedWallets();
 $selection=HomeAgentFixture::textSelection();$model=R::resolveAgentModel(1,$selection);
 // Size the fake response to both local wallets. No topping up balances or
 // bypassing real admission, quote, debit, refund or reconciliation checks.
 $tenantFunds=(float)Db::name('tenant')->where('id',1)->value('point_balance');
 while(F::$tokens>100) {
  $sample=invoke('quote',$model,F::$tokens,F::$tokens);
  if($sample['tenant_cost_points']<$tenantFunds&&$sample['user_charge_points']<balance())break;
  F::$tokens=intdiv(F::$tokens,10);
 }
 $expected=invoke('quote',$model,F::$tokens,F::$tokens);check($expected['user_charge_points']>0&&$expected['user_charge_points']<balance(),'Fixture needs a priced model within local wallet');
 $params=['content'=>'离线计费验收','model_selection'=>$selection,'source_app_code'=>'aigc_llm','business_table'=>'aigc_llm_agent_run','business_id'=>0,'_disable_model_fallback'=>true,'_disable_transient_retry'=>true,'_agent_tool_history'=>true];
 foreach(['edit','limit','cancel','lease'] as $scenario)fixture(function()use($params,$selection,$scenario){
  $id=(int)E::submit(1,1,['request_id'=>'admit-fixture-'.bin2hex(random_bytes(10)),'content'=>'准备一份活动方案',
     'task_client'=>'pc-v2','preferences'=>['mode'=>'ask','models'=>['text'=>$selection]]])['id'];
  $run=S::run(1,1,$id);
  $prefs=['_task_mode'=>'pilot','_guide_v2'=>true,'_decision_version'=>14]+S::json($run['preferences']);
  if($scenario==='limit')$prefs['_pilot_limit']=1000;
  $claim=static fn()=>['status'=>'running','lease_until'=>time()+180,'lease_token'=>bin2hex(random_bytes(16))];
  S::update($run,$claim()+['preferences'=>S::encode($prefs)]);
  $run=S::run(1,1,$id);
  $change=in_array($scenario,['edit','limit'],true);
  if($change) \app\common\service\app\aigc_llm\agent\AgentGuidance::request(1,1,[
      'run_id'=>$id,'session_id'=>$run['session_id'],'request_id'=>'admission-correction-1','content'=>'改到周日']);
  else S::update($run,$scenario==='cancel'?['cancel_requested'=>1]:['lease_until'=>time()-1]);
  $count=AiConsumptionLog::count();$tasks=AiAppTask::count();$before=balance();
  $reserved=static fn()=>S::owner('event',1,1)->where(['run_id'=>$id,'event_type'=>'task.reserved'])->count();
  $call=static fn($r)=>\app\common\service\app\aigc_llm\agent\AgentTextAdmission::generate($r,
      ['business_id'=>$id,'content'=>$r['content']]+$params);
  try{$call($run);throw new RuntimeException('obsolete call admitted');}
  catch(\app\common\service\app\aigc_llm\agent\AgentPlanRequeued $e){check($change,'unexpected handoff');}
  catch(\InvalidArgumentException $e){check(!$change&&str_contains($e->getMessage(),'执行状态已变化'),'unexpected rejection');}
  check(F::$calls===0&&AiConsumptionLog::count()===$count&&AiAppTask::count()===$tasks&&balance()===$before&&!$reserved(),
      'admission created a receipt, provider call or budget slot for superseded work');
  if($change){
    $next=S::run(1,1,$id);
    check($next['status']==='queued'&&str_ends_with($next['content'],'改到周日'),'correction rolled back with old charge');
    S::update($next,$claim());
    $call(S::run(1,1,$id));
    check(F::$calls===1&&AiConsumptionLog::count()===$count+1&&$reserved()===($scenario==='limit'?1:0),
        'replacement could not consume exactly one attempt');
  }
 });
 echo "PASS pre-admission correction, cancellation and expired lease create zero obsolete tasks or charges\n";
 foreach(['tenant','user'] as $side)fixture(function()use($params,$selection,$side){
  $id=(int)E::submit(1,1,['request_id'=>'capped-review-'.bin2hex(random_bytes(10)),'content'=>'写三句门店开业文案，只要文字。',
    'task_client'=>'pc-v2','preferences'=>['mode'=>'ask','models'=>['text'=>$selection]]])['id'];
  $run=S::run(1,1,$id);
  $prefs=['_task_mode'=>'pilot','_decision_version'=>17,'_pilot_limit'=>1000]+S::json($run['preferences']);
  S::update($run,['status'=>'running','lease_until'=>time()+180,'lease_token'=>bin2hex(random_bytes(16)),'preferences'=>S::encode($prefs)]);
  $run=S::run(1,1,$id);
  // Temporary wallet tables only. A penny passes ordinary text admission.
  Db::name($side)->where('id',1)->update([$side==='tenant'?'point_balance':'user_money'=>0.01]);
  $count=AiConsumptionLog::count();$tasks=AiAppTask::count();
  try{
   \app\common\service\app\aigc_llm\agent\AgentTextAdmission::generate($run,['business_id'=>$id,'content'=>$run['content']]+$params);
   throw new RuntimeException('Insufficient trial balance reached the provider');
  }catch(\app\common\service\power\TextAdmissionRejected $e){
   check(str_contains($e->getMessage(),'不足'),'Wrong trial shortage reason');
  }
  check(!F::$calls&&AiConsumptionLog::count()===$count&&AiAppTask::count()===$tasks
    &&!S::owner('event',1,1)->where(['run_id'=>$id,'event_type'=>'task.reserved'])->count(),'Rejected trial created a task, charge or reservation');
 });
 echo "PASS capped creative trials reject insufficient tenant or user balances before provider I/O\n";
 foreach(['reconnect','offline','correct','cancel','timeout'] as $scenario)fixture(function()use($params,$selection,$scenario,$expected){
  $id=(int)E::submit(1,1,['request_id'=>'connect-fixture-'.bin2hex(random_bytes(10)),'content'=>'先讨论活动方案',
      'task_client'=>'pc-v2','presentation_client'=>'pc-v1','preferences'=>['mode'=>'ask','models'=>['text'=>$selection]]])['id'];
  $run=S::run(1,1,$id);
  $prefs=S::json($run['preferences']);
  $prefs['_task_mode']='pilot';
  $prefs['_guide_v2']=true;
  S::update($run,['status'=>'running','lease_until'=>time()+180,'lease_token'=>bin2hex(random_bytes(16)),'preferences'=>S::encode($prefs)]);
  $run=S::run(1,1,$id);
  F::$mode=in_array($scenario,['correct','cancel'],true)?'offline':$scenario;
  if($scenario==='correct') F::$beforeResponse=static function()use($run){
   \app\common\service\app\aigc_llm\agent\AgentGuidance::request(1,1,['run_id'=>$run['id'],'session_id'=>$run['session_id'],
      'request_id'=>'test-change-in-flight','content'=>'改为周日']);
  };
  if($scenario==='cancel') F::$beforeResponse=static fn()=>S::update($run,['cancel_requested'=>1]);
  $before=balance();$count=AiConsumptionLog::count();
  try{
   $result=\app\common\service\app\aigc_llm\agent\AgentTextAdmission::generate($run,['business_id'=>$id]+$params,static function(){});
   check($scenario==='reconnect'&&$result['content']==='可信正文，已保留。','Unexpected reconnect output');
  }catch(\app\common\service\app\aigc_llm\agent\AgentPlanRequeued $e){
   $next=S::run(1,1,$id);
   check($scenario==='correct'&&$next['status']==='queued'&&str_ends_with($next['content'],'改为周日'),'Lost correction');
  }catch(\app\common\service\app\aigc_llm\agent\AgentRequestNotSent $e){
   check(in_array($scenario,['offline','cancel'],true),'Unexpected local failure');
  }catch(TextSettlementPending $e){
   $log=AiConsumptionLog::findOrEmpty($e->consumptionId);
   check($scenario==='timeout'&&$log['upstream_task_id']==='task_0123456789abcdef01234567'
      &&$log['billing_status']==='settlement_failed','Lost gateway acknowledgement');
  }
  $retried=in_array($scenario,['reconnect','offline'],true);
  check(F::$calls===($retried?2:1)&&AiConsumptionLog::count()===$count+1,'Unexpected attempts or duplicate receipts');
  check(S::owner('event',1,1)->where(['run_id'=>$id,'event_type'=>'model.reconnecting'])->count()===($retried?1:0),'Reconnect progress diverged');
  check(abs($before-balance()-($scenario==='reconnect'?$expected['user_charge_points']:0))<0.001,'Reconnect settlement mismatch');
 });
 foreach(['success','native_success','responses_success'] as $successMode)fixture(function()use($params,$expected,$successMode){
  F::$mode=$successMode;
  $before=balance();$result=R::generate(1,1,$params,static function(){});$cid=(int)$result['consumption_id'];
  check($result['usage']['prompt_tokens']===F::$tokens&&$result['usage']['completion_tokens']===F::$tokens,'Caller did not receive normalized token usage');
  check(abs($before-balance()-$expected['user_charge_points'])<0.001,'Actual token settlement changed');
  $receipt=\app\common\service\app\aigc_llm\agent\AgentTextReceipt::read(1,1,$cid);
  check($receipt['complete']===true&&$receipt['result']['content']===$result['content'],'Complete private receipt lost');
  $disk=runtime_path().'home-agent-text-receipts/'.AiConsumptionLog::where('id',$cid)->value('consume_no').'.json';
  check((fileperms($disk)&0777)===0600&&!str_contains(file_get_contents($disk),$result['content']),'Private receipt exposed');
  foreach([[2,1],[1,2]] as [$tenant,$user]){try{\app\common\service\app\aigc_llm\agent\AgentTextReceipt::read($tenant,$user,$cid);throw new \LogicException('Foreign receipt read');}catch(\InvalidArgumentException){}}
  check(issueCodes($cid)===[],'Settled text call missing a payer log');$settled=balance();
  $c=AiConsumptionLog::findOrEmpty($cid);$ctx=['consumption'=>$c];
  $gatewayTask='task_0123456789abcdef01234567';
  check($c['upstream_task_id']===$gatewayTask && $c['upstream_request_id']!=='', 'Gateway task ID must be retained separately from the provider response ID');
  $tasks=\app\common\service\ai\AiUsageService::appTaskLists(['keyword'=>$gatewayTask],1);
  check((int)$tasks['count']===1 && (int)$tasks['rows'][0]['id']===(int)$c['app_task_id'], 'Lookup by gateway task ID missed the local task');
  check((int)\app\common\service\ai\AiUsageService::appTaskLists(['keyword'=>$gatewayTask],2)['count']===0, 'Gateway task search crossed tenants');
  $detail=\app\common\service\ai\AiUsageService::appTaskDetail((int)$c['app_task_id'],1);
  check($detail['upstream_task_id']===$gatewayTask && $detail['provider_task_id']===$c['upstream_request_id'], 'Task detail did not separate the two identifiers');
  check($detail['user_charge_points']===$expected['user_charge_points'] && $detail['tenant_cost_points']===$expected['tenant_cost_points'], 'Task detail mixed user charge and tenant deduction');
  check(($c['response_summary']['protocol_evidence']??null)===$result['protocol_evidence'],'Future parser protocol observations were not persisted with the successful receipt');
  invoke('settle',$ctx,$expected,$result['usage'],$result,1);invoke('fail',$ctx,'late callback','fixture');R::failAppTask((int)$c['app_task_id'],'late timeout');
  check(balance()===$settled&&F::$calls===1,'Duplicate settlement, late failure or timeout changed the charge');
  check(AiAppTask::where('id',$c['app_task_id'])->value('status')==='success','Late timeout downgraded a completed task');
  Db::name('user_account_log')->where(['user_id'=>1,'source_sn'=>$c['user_point_sn']])->delete();
  check(in_array('user_billing_log_not_idempotent',issueCodes($cid),true),'Audit missed the deliberately removed fixture log');
 });
 fixture(function()use($params){
  $result=R::generate(1,1,array_replace($params,['app_code'=>'aigc_canvas','source_app_code'=>'aigc_canvas']),static function(){});
  $cid=(int)$result['consumption_id'];
  check(AiConsumptionLog::where('id',$cid)->value('app_code')==='aigc_canvas','Canvas text billed to home Agent');
  $receipt=\app\common\service\app\aigc_llm\agent\AgentTextReceipt::read(1,1,$cid);
  check($receipt['complete']===true&&$receipt['result']['content']===$result['content'],'Canvas text lost durable recovery receipt');
 });
 fixture(function()use($params){
  F::$mode='no_usage';$before=balance();$result=R::generate(1,1,$params,static function(){});
  check(\app\common\service\app\aigc_llm\agent\AgentWorkerHealth::report()['text_review']['pending_usage']>0,'Health missed unsettled text');
  check(balance()===$before&&in_array('text_usage_pending',issueCodes($result['consumption_id']),true),'Missing actual usage charged or escaped audit');
  $detail=\app\common\service\ai\AiUsageService::appTaskDetail((int)$result['app_task_id'],1);
  check($detail['user_charge_points']===0.0 && $detail['tenant_cost_points']===0.0, 'Pending estimates must not be shown as actual deductions');
  check($result['protocol_evidence']['usage_event_count']===0&&$result['protocol_evidence']['usage_sources']===[],'Missing usage evidence was replaced by an estimated provider usage source');
  $report=Audit::audit(1,'aigc_llm',500,'aigc_llm_agent_run',999999);check($report['checked']===0,'Audit crossed user filter');
 });
 foreach(['native_incomplete','native_timeout','responses_incomplete'] as $nativeMode)fixture(function()use($params,$nativeMode){
  F::$mode=$nativeMode;$before=balance();
  // Shared non-Agent callers must not retry after receiving a native receipt either.
  if($nativeMode==='native_timeout'){$params['_agent_tool_history']=false;$params['_disable_transient_retry']=false;}
  try{R::generate(1,1,$params,static function(){});throw new \LogicException('Incomplete native stream succeeded');}
  catch(TextSettlementPending $e){
   $c=AiConsumptionLog::findOrEmpty($e->consumptionId);
   check($c['billing_status']==='settlement_failed'&&$c['error_code']==='provider_stream_incomplete','Unknown native result incorrectly refunded');
   check(!in_array('reservation_not_released',issueCodes($e->consumptionId),true)&&in_array('settlement_failed',issueCodes($e->consumptionId),true),'Zero reservation falsely reported as held funds');
   $reserved=$c->toArray();$reserved['reserved_user_price']=1;
   check(in_array('reservation_not_released',array_column((new ReflectionMethod(Audit::class,'issues'))->invoke(null,$reserved),'code'),true),'Real reservation stopped being audited');
   check($c['upstream_request_id']===($nativeMode==='responses_incomplete'?'fixture-responses-receipt':'fixture-native-receipt')&&$c['usage_snapshot']['prompt_tokens']===19&&$c['usage_snapshot']['usage_complete']===false,'Partial receipt evidence lost');
   check(\app\common\service\app\aigc_llm\agent\AgentTextReceipt::read(1,1,$e->consumptionId)['complete']===false,'Partial receipt falsely marked complete');
   check($e->result['content']==='已收到的正文'&&$e->result['tool_calls']===[],'Partial calls escaped into Neuron');
   invoke('fail',['consumption'=>$c],'late error','fixture');
   check(balance()===$before&&F::$calls===1&&AiConsumptionLog::where('id',$c['id'])->value('billing_status')==='settlement_failed','Unknown result charged, refunded or resubmitted');
  }
 });
 foreach(['reject','timeout'] as $mode)fixture(function()use($params,$mode,$expected){
  F::$mode=$mode;$before=balance();try{R::generate(1,1,$params,static function(){});throw new \LogicException('Fixture must fail');}catch(\Exception $e){check(!$e instanceof \LogicException,'Provider error unexpectedly succeeded');}
  $c=AiConsumptionLog::where(['tenant_id'=>1,'user_id'=>1])->order('id','desc')->findOrEmpty();
  check($c['billing_status']==='refunded'&&balance()===$before&&F::$calls===1,'Failed provider was charged or replayed');
  try{invoke('settle',['consumption'=>$c],$expected,['prompt_tokens'=>F::$tokens,'completion_tokens'=>F::$tokens,'total_tokens'=>2*F::$tokens,'provider_reported'=>true],['content'=>'late'],1);throw new \LogicException('Refunded call settled again');}catch(\Exception $e){check(!$e instanceof \LogicException,'Late settlement recharged refunded task');}
  check(balance()===$before&&AiConsumptionLog::where('id',$c['id'])->value('billing_status')==='refunded','Refunded record mutated');
 });
 fixture(function()use($params){
  F::$beforeResponse=static fn()=>UserPointService::consume(1,balance(),'fixture-wallet-depletion','Rollback-only fixture');
  try{R::generate(1,1,$params,static function(){});throw new \RuntimeException('Expected settlement failure');}
  catch(TextSettlementPending $e){
   $c=AiConsumptionLog::findOrEmpty($e->consumptionId);check($c['billing_status']==='settlement_failed'&&$c['run_status']==='success','Known result became provider failure');
   check((int)$c['usage_snapshot']['total_tokens']===2*F::$tokens&&$c['upstream_request_id']==='fixture-request','Trusted usage or upstream reference lost');
   check(!str_contains(json_encode($c->toArray(),JSON_UNESCAPED_UNICODE),'可信正文'),'Raw private reply leaked into audit metadata');
   invoke('fail',['consumption'=>$c],'late error','fixture');R::failAppTask((int)$c['app_task_id'],'abandoned');
   check(AiConsumptionLog::where('id',$c['id'])->value('billing_status')==='settlement_failed'&&F::$calls===1,'Pending review refunded or resubmitted');
   check(in_array('settlement_failed',issueCodes($e->consumptionId),true),'Settlement failure escaped audit');
  }
 });
 fixture(function()use($selection){
  $view=E::submit(1,1,['request_id'=>'billing-fixture-'.bin2hex(random_bytes(10)),'content'=>'你好',
   'preferences'=>['mode'=>'ask','models'=>['text'=>$selection]]]);
  $id=(int)$view['id'];
  F::$beforeResponse=static fn()=>UserPointService::consume(1,balance(),'fixture-worker-depletion','Rollback-only fixture');
  E::tick(1,$id);$view=E::detail(1,1,$id);
  check($view['status']==='needs_review'&&$view['reply']==='可信正文，已保留。','Agent lost the known reply or offered an unsafe retry');
  check(str_contains($view['error'],'费用结算待核对'),'Agent review reason missing');
  check(E::tick(1,$id)===0&&F::$calls===1,'Worker replayed pending billing');
 });
 fixture(function()use($selection){
  $config=config('agent_engine');
  \think\facade\Config::set(['pilot'=>'1','native_protocols'=>'openai_chat openai_responses anthropic_messages','decision_version'=>($argv[1]??'')==='v18'?18:17],'agent_engine');
  try{
   $view=E::submit(1,1,['request_id'=>'billing-review-'.bin2hex(random_bytes(10)),'content'=>'只要文字，不调用工具，写两句门店文案',
    'task_client'=>'pc-v2','preferences'=>['mode'=>'ask','models'=>['text'=>$selection]]]);
   $id=(int)$view['id'];
   F::$mode='split_review';
   $testBalance=balance();
   F::$beforeResponse=static fn()=>UserPointService::consume(1,balance(),'fixture-split-depletion','Rollback-only fixture');
   E::tick(1,$id);
   $view=E::detail(1,1,$id);
   check($view['status']==='needs_review'&&($view['text_review']['complete']??false)
    &&$view['text_review']['answer']==='可信正文，已保留。最后一句。','Missing complete review text');
   $run=S::run(1,1,$id);
   $charges=$view['task']['charges'];
   foreach([['user_id'=>2],['content'=>'changed'],['reply'=>'different'],['cancel_requested'=>1]] as $diff){
    check(\app\common\service\app\aigc_llm\agent\AgentDecisionReceipt::reviewText($diff+$run,$charges)===null,'Unmatched text shown');
   }
   check($charges['pending']===1&&!$view['steps']&&E::tick(1,$id)===0&&F::$calls===1,'Review changed the ledger or repeated generation');
   // Restore only the connection-local fixture so the next user message can be admitted.
   Db::name('user')->where('id',1)->update(['user_money'=>$testBalance]);
   F::$beforeResponse=null;
   $next=E::submit(1,1,['request_id'=>'review-follow-'.bin2hex(random_bytes(10)),'content'=>'改第二句，只要文字',
    'session_id'=>$run['session_id'],'task_client'=>'pc-v2','preferences'=>['mode'=>'ask','models'=>['text'=>$selection]]]);
   $follow=AgentTopicService::resolve(S::run(1,1,(int)$next['id']),static fn()=>throw new RuntimeException('Unexpected topic call'));
   $context=AgentContextService::build($follow);
   $wire=AgentDialogueDecision::messages($context);
   check(array_column($wire,'role')===['user','assistant','user']&&$wire[1]['content']===$view['text_review']['answer']
    &&!str_contains(S::encode($wire),'"unanswered":'),'Visible reply missing or duplicated as unanswered');
   check(F::$calls===1&&E::detail(1,1,$id)['task']['charges']===$charges,'Follow-up replayed an unsettled turn');
   Db::name('aigc_llm_message')->where('id',$run['message_id'])->update(['delete_time'=>time()]);
   check(!str_contains(S::encode(AgentContextService::build($follow)['recent']),'最后一句。'),'Deleted assistant message reappeared');
  }finally{\think\facade\Config::set($config,'agent_engine');}
 });
 foreach(['tenant','user'] as $side)fixture(function()use($params,$side){
  Db::name($side)->where('id',1)->update([$side==='tenant'?'point_balance':'user_money'=>0]);$before=AiConsumptionLog::count();
  try{R::generate(1,1,$params);throw new \LogicException('Zero balance admitted');}catch(\app\common\service\power\TextAdmissionRejected $e){check(str_contains($e->getMessage(),'不足'),'Wrong shortage error');}
  check(F::$calls===0&&AiConsumptionLog::count()===$before,'Shortage reached provider or created billing');
 });
 fixture(function()use($params){
  $before=balance();$params['_result_validator']=static function(){throw new \RuntimeException('parse/storage failed after response');};
  try{R::generate(1,1,$params);throw new \LogicException('Expected post-response failure');}catch(TextSettlementPending $e){
   $receipt=\app\common\service\app\aigc_llm\agent\AgentTextReceipt::read(1,1,$e->consumptionId);
   check($receipt['complete']&&$receipt['result']['content']==='可信正文，已保留。','Paid reply lost after parser failure');
   check(balance()===$before&&F::$calls===1&&AiConsumptionLog::where('id',$e->consumptionId)->value('billing_status')==='settlement_failed','Post-response failure refunded, charged or retried');
  }
 });
 fixture(function()use($selection){
  $dir=public_path().'uploads/receipt-test-'.bin2hex(random_bytes(8));mkdir($dir,0700,true);$path=$dir.'/source.txt';file_put_contents($path,'receipt source document');
  try{
   $file='of_'.bin2hex(random_bytes(16));
   \app\common\service\open_platform\OpenStore::table('file')->insert(['tenant_id'=>1,'user_id'=>1,'file_id'=>$file,'uri'=>substr($path,strlen(public_path())),'name'=>'source.txt','mime'=>'text/plain','size'=>filesize($path),'storage_scope'=>'platform','storage_engine'=>'local','storage_domain'=>'']+\app\common\service\open_platform\OpenStore::timestamp());
   $view=E::submit(1,1,['request_id'=>'receipt-read-'.bin2hex(random_bytes(10)),'content'=>'阅读资料']);$id=(int)$view['id'];
   S::table('run')->where('id',$id)->update(['preferences'=>S::encode(['mode'=>'ask','models'=>['text'=>$selection]]),'attachments'=>S::encode([['file_id'=>$file]]),'status'=>'running','lease_token'=>'fixture']);
   $run=S::run(1,1,$id);\app\common\service\app\aigc_llm\agent\AgentLongReadService::begin($run,$file);
   S::table('run')->where('id',$id)->update(['phase'=>'reading']);$run=S::run(1,1,$id);
   $wallet=balance();$billCount=AiConsumptionLog::count();Db::name('user')->where('id',1)->update(['user_money'=>0]);
   \app\common\service\app\aigc_llm\agent\AgentLongReadService::work($run);
   check(S::run(1,1,$id)['status']==='failed'&&F::$calls===0&&AiConsumptionLog::count()===$billCount,'Unpaid reading admission became review-only or billed');
   Db::name('user')->where('id',1)->update(['user_money'=>$wallet]);
   \app\common\service\app\aigc_llm\agent\AgentLongReadService::resume(1,1,$id);
   S::table('run')->where('id',$id)->update(['status'=>'running','lease_token'=>'fixture']);$run=S::run(1,1,$id);
   \app\common\service\app\aigc_llm\agent\AgentLongReadService::work($run);
   $c=AiConsumptionLog::order('id','desc')->find();$receipt=\app\common\service\app\aigc_llm\agent\AgentTextReceipt::read(1,1,(int)$c['id']);
   check($c['billing_status']==='settled'&&$receipt['reading_source']['file_id']===$file&&$receipt['reading_source']['offset']===0,'Reading receipt cannot identify paid source segment');
   check(S::run(1,1,$id)['status']==='needs_review'&&E::tick(1,$id)===0&&F::$calls===1,'Invalid summary automatically repeated paid reading');
   \app\common\service\open_platform\OpenStore::table('file')->where('file_id',$file)->delete();
   try{\app\common\service\app\aigc_llm\agent\AgentTextReceipt::read(1,1,(int)$c['id']);throw new \LogicException('Deleted material readable through receipt');}catch(\InvalidArgumentException|\app\common\service\open_platform\OpenException){}
  }finally{unlink($path);rmdir($dir);}
 });
 fixture(function()use($params){
  F::$beforeResponse=static fn()=>\app\common\service\app\aigc_llm\agent\TextReceiptFault::$failWrite=true;
  $before=balance();try{R::generate(1,1,$params);throw new \LogicException('Expected receipt persistence failure');}catch(TextSettlementPending $e){
   check(F::$calls===1&&balance()===$before&&AiConsumptionLog::where('id',$e->consumptionId)->value('billing_status')==='settlement_failed','Receipt failure charged, refunded or replayed');
   check($e->result['content']==='可信正文，已保留。','Failed journal discarded in-memory reply');
  }
 });
 fixture(function()use($model){
  foreach(['user'=>'tenant_price','tenant'=>'platform_price'] as $side=>$price){
   $free=$model;$free['input'][$price]=0;$free['output'][$price]=0;
   $field=$side==='user'?'user_money':'point_balance';$before=Db::name($side)->where('id',1)->value($field);Db::name($side)->where('id',1)->update([$field=>0]);
   R::assertCanStartTextGeneration(1,1,$free);
   Db::name($side)->where('id',1)->update([$field=>$before]);
  }
  check(F::$calls===0,'Free-side admission called provider');
 });
 fixture(function()use($params){
  // The shared runtime now checks both payers for every text entry.
  $params['source_app_code']='aigc_short_drama';$params['business_table']='aigc_short_drama_script_task';
  F::$mode='no_usage';$before=balance();Db::name('user')->where('id',1)->update(['user_money'=>0]);
  $files=glob(runtime_path().'home-agent-text-receipts/*')?:[];
  $counts=[AiAppTask::count(),AiConsumptionLog::count()];
  try{R::generate(1,1,$params);throw new \LogicException('Unfunded shared text entry was admitted');}
  catch(\app\common\service\power\TextAdmissionRejected){}
  check(F::$calls===0&&$counts===[AiAppTask::count(),AiConsumptionLog::count()]&&(glob(runtime_path().'home-agent-text-receipts/*')?:[])===$files,'Rejected shared entry wrote a task or called upstream');
  Db::name('user')->where('id',1)->update(['user_money'=>$before]);
  $result=R::generate(1,1,$params);
  check(F::$calls===1&&$result['billing']['billing_status']==='pending_usage'&&(glob(runtime_path().'home-agent-text-receipts/*')?:[])===$files,'Funded shared consumer lost pending usage compatibility');
 });
 // Legacy reservations still release exactly once using the shared wallet services.
 fixture(function()use($model){
  $ctx=invoke('createConsumption',1,1,$model,'fixture',[],['tenant_cost_points'=>1,'user_charge_points'=>2],0,'aigc_llm','aigc_llm_agent_run',0);
  $c=$ctx['consumption'];$before=balance();$sn=(string)$c['consume_no'];
  PointService::reserveBusinessAmountsInCurrentTransaction(1,1,1,2,$sn.'-reserve','Rollback-only fixture');
  $c->save(['billing_status'=>'reserved','reserved_tenant_cost'=>1,'reserved_user_price'=>2]);
  invoke('fail',$ctx,'fixture reject','fixture');invoke('fail',$ctx,'duplicate reject','fixture');
  check(balance()===$before,'Reservation was not refunded exactly once');
  check(Db::name('user_account_log')->where(['user_id'=>1,'source_sn'=>$sn.'-release'])->count()===1,'Refund log duplicated');
  check(issueCodes((int)$c['id'])===[],'Valid refund failed audit');
  Db::name('user_account_log')->where(['user_id'=>1,'source_sn'=>$sn.'-release'])->delete();
  check(in_array('user_refund_log_not_idempotent',issueCodes((int)$c['id']),true),'Audit missed the deliberately removed fixture refund');
 });
 foreach(['aigc_llm','aigc_short_drama'] as $app)fixture(function()use($params,$app){
  F::$mode='partial_usage';$before=balance();$p=$params;$p['source_app_code']=$app;$p['business_table']=$app==='aigc_llm'?'aigc_llm_agent_run':'aigc_short_drama_script_task';
  $r=R::generate(1,1,$p,static function(){});$c=AiConsumptionLog::findOrEmpty($r['consumption_id']);
  check($c['billing_status']==='pending_usage'&&balance()===$before&&$r['billing']['user_charge_points']==0&&F::$calls===1,'Incomplete usage charged or replayed');
  check($r['content']!==''&&$c['usage_snapshot']['token_fields']['output']===false,'Missing usage or response evidence lost');
 });
 require dirname(__DIR__).'/Support/HomeAgentSettledDecisionCases.php';
 echo "Home Agent billing recovery passed: trusted usage, missing usage audit, exact-once payment/refund, reject/timeout, wallet failure, late events and worker review; all fixtures rolled back\n";
}
