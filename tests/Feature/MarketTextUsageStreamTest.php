<?php
// Standalone transport contract regression; no database or provider request.
require dirname(__DIR__,2).'/vendor/autoload.php';
use app\common\service\power\MarketTextModelRuntimeService as Runtime;
function check($ok,string $message): void { if(!$ok)throw new RuntimeException($message); }
function method(string $name): ReflectionMethod {$m=new ReflectionMethod(Runtime::class,$name);$m->setAccessible(true);return $m;}
$generation=method('generationParams');$payload=method('requestPayload');$parse=method('parseSseBlock');$apply=method('applyStreamEvent');$normalize=method('normalizeUsage');
foreach(['openai_chat','openai_responses','anthropic_messages'] as $protocol){
    $model=['model_code'=>'fixture','protocols'=>$protocol,'default_params'=>[],'params_schema'=>[]];
    $params=$generation->invoke(null,$model,[]);
    $body=$payload->invoke(null,$protocol,$model,[['role'=>'user','content'=>'test']],'',128,$params);
    check($protocol==='openai_chat'?($body['stream_options']['include_usage']??false)===true:!isset($body['stream_options']),'Usage option violates selected protocol');
}
$resolveLimit = method('resolveMaxTokens');
$transport = method('transportPayload');
$outputLimitKeys = array_fill_keys(['max_tokens', 'max_completion_tokens', 'max_output_tokens'], true);
foreach (['openai_chat', 'openai_responses', 'anthropic_messages'] as $protocol) {
    $model = ['model_code' => 'fixture', 'protocols' => [$protocol], 'default_params' => ['max_tokens' => 1024]];
    $limit = $resolveLimit->invoke(null, $model, [], true);
    $options = $protocol === 'anthropic_messages' ? [] : ['max_output_tokens' => 500, 'max_completion_tokens' => 700];
    $body = $transport->invoke(null, $protocol, $model, [['role' => 'user', 'content' => 'fixture']], '', $limit, $options, []);
    check(array_intersect_key($body, $outputLimitKeys) === ($protocol === 'anthropic_messages' ? ['max_tokens' => 1024] : []),
        'Provider budget should omit all optional wire limits and preserve mandatory Messages max_tokens');
    check($resolveLimit->invoke(null, $model, ['max_tokens' => 500]) === 500, 'Another text workflow lost its explicit budget');
}
$messagesModel = ['model_code' => 'fixture', 'protocols' => ['anthropic_messages'], 'max_output_tokens' => 64000];
check($resolveLimit->invoke(null, $messagesModel, [], true) === 64000,
    'Mandatory Messages budget used the runtime fallback instead of the declared model capacity');
$retry=method('compatibleGenerationParams')->invoke(null,'unknown parameter: stream_options',['stream_options'=>['include_usage'=>true]]);
check($retry!==null&&!isset($retry['params']['stream_options']),'Usage option cannot be removed for incompatible provider');
$state=['content'=>'','reasoning'=>'','usage'=>[],'request_id'=>'','emitted_request_id'=>'','tool_calls'=>[]];$emitted=[];
$emit=static function($type,$data)use(&$emitted){if($type==='delta')$emitted[]=$data['delta'];};
foreach([
    ['choices'=>[['delta'=>['content'=>'完成'],'finish_reason'=>null]],'usage'=>null],
    ['choices'=>[['delta'=>[],'finish_reason'=>'stop']]],
    ['choices'=>[],'usage'=>['prompt_tokens'=>120,'completion_tokens'=>8,'total_tokens'=>128]],
] as $json){$event=$parse->invoke(null,'data: '.json_encode($json));check($event!==null,'SSE usage chunk discarded');$apply->invokeArgs(null,[$event,&$state,$emit]);}
check($state['content']==='完成'&&$emitted===['完成'],'Usage chunk changed visible text');
check($normalize->invoke(null,$state['usage'])['total_tokens']===128,'Final usage-only chunk lost');
$state['usage']=[];
foreach([
    ['type'=>'message_start','message'=>['id'=>'fixture','usage'=>['input_tokens'=>123,'output_tokens'=>0]]],
    ['type'=>'message_delta','delta'=>['stop_reason'=>'end_turn'],'usage'=>['output_tokens'=>17]],
    ['type'=>'message_stop'],
] as $json){$event=$parse->invoke(null,'data: '.json_encode($json));if($event)$apply->invokeArgs(null,[$event,&$state,$emit]);}
$usage=$normalize->invoke(null,$state['usage']);
check($usage['prompt_tokens']===123&&$usage['completion_tokens']===17&&$usage['total_tokens']===140,'Partial usage replaced earlier token counters');
check($normalize->invoke(null,[])['provider_reported']===false,'Missing usage was invented');
$toolFrame = json_encode(['choices'=>[['delta'=>['tool_calls'=>[
    ['id'=>'tool-truncated', 'function'=>['name'=>'updateElement', 'arguments'=>'{}']],
]], 'finish_reason'=>'length']]], JSON_THROW_ON_ERROR);
$toolEvent = $parse->invoke(null, 'data: '.$toolFrame);
$bufferedTool = method('parseJsonResponse')->invoke(null, $toolFrame, false);
check($toolEvent['finish_reason'] === 'length' && $bufferedTool['finish_reason'] === 'length'
    && $toolEvent['tool_calls'][0]['id'] === 'tool-truncated', 'A tool-only reply lost its truncation status');
echo "Market text usage stream passed: protocol-specific request, usage-only tail, incremental usage, compatibility and no guessed tokens\n";

$settle=method('canSettleUsageFromSnapshot');$same=['input'=>['platform_price'=>1,'tenant_price'=>2],'output'=>['platform_price'=>1,'tenant_price'=>2]];
$unequal=['input'=>['platform_price'=>1,'tenant_price'=>2],'output'=>['platform_price'=>3,'tenant_price'=>4]];
foreach([
 [['prompt_tokens'=>10,'completion_tokens'=>2,'total_tokens'=>12],true,true],
 [['input_tokens'=>10,'output_tokens'=>0],true,true],
 [['prompt_tokens'=>10,'total_tokens'=>12],false,false],
 [['completion_tokens'=>2],false,false],
 [['prompt_tokens'=>10,'completion_tokens'=>2,'total_tokens'=>15],false,false],
 [['prompt_tokens'=>10,'completion_tokens'=>2,'total_tokens'=>0],false,false],
 [['prompt_tokens'=>10,'completion_tokens'=>-1],false,false],
 [['prompt_tokens'=>10,'completion_tokens'=>'bad'],false,false],
 [['total_tokens'=>12],true,false],
 [[],false,false],
] as [$raw,$equalExpected,$unequalExpected]){
 $u=$normalize->invoke(null,$raw);check($settle->invoke(null,$same,$u)===$equalExpected&&$settle->invoke(null,$unequal,$u)===$unequalExpected,'Incomplete/inconsistent counters settled or valid pricing regressed');
 check($normalize->invoke(null,$u)===$u,'Normalization lost usage field provenance');
}
echo "Usage completeness passed: missing/invalid counters, explicit zero, totals consistency and equal-price total-only compatibility\n";
$partial=method('providerException')->invoke(null,'Synthetic interrupted stream',true,['content'=>'已收到正文','delta_count'=>1,'request_id'=>'synthetic-openai-id','usage'=>[]]);
check($partial instanceof \app\common\service\power\MarketTextModelProviderException && $partial->partialResult['content']==='已收到正文' && !$partial->allowsModelFallback,'OpenAI partial text was treated as an unaccepted provider failure');
$toolPartial=method('providerException')->invoke(null,'Synthetic interrupted tools',true,['tool_calls'=>[['id'=>'partial-call']],'usage'=>[]]);
check($toolPartial->partialResult!==null && $toolPartial->partialResult['tool_calls']===[] && !$toolPartial->allowsModelFallback,'Partial tools could be executed or retried');
$usageOnly=method('providerException')->invoke(null,'Synthetic usage-only failure',true,['usage'=>['prompt_tokens'=>20,'completion_tokens'=>0]]);
check($usageOnly->partialResult['usage']['prompt_tokens']===20 && !$usageOnly->allowsModelFallback,'Usage-only provider evidence was discarded or allowed automatic retry');
$rejection=method('providerException')->invoke(null,'Synthetic local rejection',true,[]);
check($rejection->partialResult===null && $rejection->allowsModelFallback,'Output-free definitive rejection lost its original retry contract');
$units=$same;$units['input']['usage_unit_size']=1000;$units['output']['usage_unit_size']=1000000;
check(!$settle->invoke(null,$units,$normalize->invoke(null,['total_tokens'=>12])),'Different effective token rates settled from total only');
$complete=method('assertStreamComplete');
foreach([
 ['content'=>'partial','request_id'=>'fixture','delta_count'=>1,'usage'=>[]],
 ['content'=>'valid JSON is still partial','request_id'=>'fixture','delta_count'=>1,'usage'=>['total_tokens'=>2]],
 ['content'=>'','request_id'=>'fixture','usage'=>['prompt_tokens'=>120,'completion_tokens'=>0]],
]as$partial){
 try{$complete->invoke(null,$partial);throw new RuntimeException('Legacy stream without terminal was accepted');}
 catch(\app\common\service\power\MarketTextModelProviderException $e){check($e->partialResult!==null,'Legacy output was discarded/refunded');check($e->partialResult['tool_calls']===[],'Partial tools escaped');}
}
$complete->invoke(null,['content'=>'done','legacy_terminal_seen'=>true]);
echo "Legacy terminal validation passed: no success or tool dispatch from a truncated stream\n";
