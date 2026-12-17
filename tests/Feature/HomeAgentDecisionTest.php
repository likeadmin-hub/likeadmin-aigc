<?php
declare(strict_types=1);

use app\common\service\agent\{AgentRuntime,TurnDecision};
use app\common\service\power\{MarketTextFailurePolicy,MarketTextModelProviderException};
use app\common\service\app\aigc_llm\agent\{AgentDialogueDecision,AgentTurn,AgentImageResult};

require dirname(__DIR__,2).'/vendor/autoload.php';

function verifyDecision(bool $condition): void
{
    if (!$condition) throw new RuntimeException('Unexpected decision or dialogue scope');
}
$run=['id'=>90,'status'=>'success'];
$views=[['tool_code'=>'aigc_image','status'=>'success','id'=>5,'task_id'=>7,'artifact_ids'=>[90]]];
$rows=[['id'=>5,'run_id'=>90]];
verifyDecision(AgentImageResult::fromSteps($run,$views,$rows)===['step_id'=>5]);
verifyDecision(AgentImageResult::fromSteps(['status'=>'failed']+$run,$views,$rows)===null);
$views[]=['tool_code'=>'aigc_image','status'=>'success','id'=>8,'task_id'=>9,'artifact_ids'=>[91]];
$rows[]=['id'=>8,'run_id'=>90,'step_key'=>'independent'];
verifyDecision(AgentImageResult::fromSteps($run,$views,$rows)===null);
$rows[1]['step_key']=hash('sha256','repair:5');
verifyDecision(AgentImageResult::fromSteps($run,$views,$rows)===['step_id'=>8,'previous_step_id'=>5]);
$views[1]['artifact_ids']=[];
verifyDecision(AgentImageResult::fromSteps($run,$views,$rows)===null);
$prompts=[AgentTurn::instructions([]),AgentTurn::focusedPrompt('advice',[],''),
    AgentTurn::initialPrompt([],'',[])];
foreach ($prompts as $prompt) {
    foreach (['简明回答','短建议','两三句','一两句话','简短问题简短答','约 100 字'] as $limit) {
        verifyDecision(!str_contains($prompt,$limit));
    }
}
$fields=['prompt'=>'string','duration'=>[3,5]];
$decision=new TurnDecision(['sample_tool'=>['fields'=>$fields]],['history']);
$draft=['action'=>'draft','tool'=>'sample_tool','title'=>'Sample','parameters'=>['prompt'=>'a } {"test":true}', 'duration'=>5]];
$json=json_encode($draft,JSON_THROW_ON_ERROR);
verifyDecision($decision->decode($json)===$draft);
verifyDecision($decision->decode($json.'}')===$draft);
$top=$draft;
unset($top['parameters']);
$flat=$top+$draft['parameters'];
verifyDecision($decision->decode(json_encode($flat))===$draft);
$mixed=$top+['parameters'=>(object)['prompt'=>$flat['prompt']],'duration'=>5];
verifyDecision($decision->decode(json_encode($mixed).'}')===$draft);
$offers=[
    'sample_tool'=>['fields'=>$fields,'selected'=>['duration'=>5],'required'=>['prompt','duration']],
    'other'=>['fields'=>['quality'=>['1k','2k']],'selected'=>['quality'=>'1k']]
];
$preview=new TurnDecision($offers,userRequest:'改为横屏短片，先看方案');
$view=$preview->modelMenu()['drafts']->sample_tool;
verifyDecision($view['fields']===['prompt'=>'string']&&$view['required']===['prompt']&&$view['selected']===['duration'=>5]);
verifyDecision($preview->decode(json_encode($flat+['quality'=>'1k']))===$draft);
$autoPreview=new TurnDecision($offers,automatic:true,userRequest:'改为横屏短片');
foreach ([
    [$preview,$flat+['quality'=>'2k']],[$preview,$flat+['other_id'=>12]],
    [$preview,$flat+['quality'=>['1k']]],[$autoPreview,['action'=>'create','quality'=>'1k']+$flat],
    [new TurnDecision($offers,userRequest:'要求 1K'),$flat+['quality'=>'1k']],
    [new TurnDecision($offers),$flat+['quality'=>'1k']],
] as [$decoder,$wire]) {
    try {
        $decoder->decode(json_encode($wire));
        throw new RuntimeException('Unsafe parameter normalization');
    } catch (InvalidArgumentException) {}
}
$unsent=['errno'=>7,'request_size'=>0,'size_upload'=>0,'size_download'=>0,'pretransfer_time'=>0,'http_code'=>0,'header_size'=>0];
$failure=static fn($info)=>new MarketTextModelProviderException('offline',false,null,$info);
verifyDecision(MarketTextFailurePolicy::canReconnect($failure($unsent),0));
verifyDecision(!MarketTextFailurePolicy::canReconnect($failure($unsent),1));
foreach (array_keys($unsent) as $key) {
    verifyDecision(!MarketTextFailurePolicy::canReconnect($failure(array_diff_key($unsent,[$key=>true])),0));
    verifyDecision(!MarketTextFailurePolicy::canReconnect($failure([$key=>1]+$unsent),0));
}
foreach ([
    $failure(['errno'=>28,'size_upload'=>1]+$unsent),$failure(['http_code'=>'unknown']+$unsent),
    new MarketTextModelProviderException('partial',false,['content'=>'abc'],$unsent),
    new MarketTextModelProviderException('refunded',false,null,$unsent,'',true),
    new MarketTextModelProviderException('fallback',true,null,$unsent),
    new RuntimeException('timeout')
] as $error) verifyDecision(!MarketTextFailurePolicy::canReconnect($error,0));
verifyDecision($decision->decode('{"action":"handoff","target":"history"}')['target']==='history');
foreach (['reply','clarify'] as $action) {
    $text=['action'=>$action,'text'=>$json];
    verifyDecision($decision->decode(json_encode($text,JSON_THROW_ON_ERROR))===$text);
}

$partial='{"action":"reply","text":"内容\\n\\u4f60\\u597d\\"';
verifyDecision(TurnDecision::replyPrefix($partial)==="内容\n你好\"");
foreach (['{"action":"reply","text":"\\u4f','{"action":"handoff","target":"history',
    '{"action":"draft","text":"hidden','{"action":"reply","text":"ok","other":"hidden',
    substr($json,0,-4), $json, $partial.'"}'] as $fragment) {
    verifyDecision(TurnDecision::replyPrefix($fragment)===null);
}

$reject=[
    '', 'null', '[]', substr($json,0,-1), $json.$json, 'prefix'.$json, $json.'}suffix',
    '{"action":"execute"}', '{"action":"handoff","target":"specialist"}',
    json_encode($draft+['duration'=>3]),json_encode($flat+['task_id'=>12]),
    json_encode($flat+['parameters'=>null]),json_encode($top+['prompt'=>['command'=>'x']]),
    json_encode($draft+['task_id'=>52]),json_encode(array_replace($draft,['tool'=>'foreign_tool'])),
    json_encode(array_replace($draft,['parameters'=>['prompt'=>['cmd'=>'submit']]])),
    json_encode(array_replace($draft,['parameters'=>['prompt'=>'text','reference_images'=>'1']])),
    '{"action":"reply","text":"ok","tool":"sample_tool"}',
];
foreach ($reject as $invalid) {
    try {
        $decision->decode($invalid);
        throw new RuntimeException('Invalid command accepted');
    } catch (InvalidArgumentException) {}
}
try {
    (new TurnDecision([]))->decode($json);
    throw new RuntimeException('A draft crossed a read-only boundary');
} catch (InvalidArgumentException) {}

$context=[
    'recent'=>[
        ['role'=>'system','content'=>'not dialogue'],
        ['role'=>'assistant','content'=>'orphan'],
        ['role'=>'user','content'=>'old request'],
        ['role'=>'assistant','content'=>'old reply'],
        ['role'=>'user','content'=>'current request'],
    ],
    'summary'=>['requests'=>[['excerpt'=>'earlier words','truncated'=>false,'message_id'=>44]]],
    'tasks'=>[['status'=>'canceled','steps'=>[
        ['status'=>'proposed','task_id'=>0,'tool'=>'aigc_image','title'=>'old draft',
            'parameters'=>['prompt'=>'inert sample','reference_images'=>['secret']]],
        ['status'=>'proposed','task_id'=>23,'tool'=>'aigc_image','title'=>'already submitted'],
    ]]],
];
$rows=AgentDialogueDecision::messages($context);
verifyDecision(array_column($rows,'role')===['user','assistant','user']);
verifyDecision($rows[2]['content']==='current request');
foreach (['earlier words','inert sample','old request'] as $shown) verifyDecision(str_contains($rows[0]['content'],$shown));
foreach (['secret','already submitted','message_id','orphan','not dialogue'] as $private) verifyDecision(!str_contains($rows[0]['content'],$private));
echo "PASS decision contract, closed scope, transport framing and scoped context\n";

$redirect='{"action":"redirect","target":"video","text":"请切换视频工具"}';
$create='{"action":"create","tool":"sample_tool","title":"demo","prompt":"a"}';
foreach ([$create,$redirect] as $command) {
    try { $decision->decode($command); throw new RuntimeException('Unauthorized decision'); }
    catch (InvalidArgumentException) {}
}
$auto=new TurnDecision(['sample_tool'=>['fields'=>$fields]],[],['video'],true);
verifyDecision($auto->decode($create)['action']==='create');
verifyDecision($auto->decode($redirect)['target']==='video');
foreach (['请先点击“确认”，再继续下一步。','{"城市":"贵阳","活动":"开业"}'] as $message) {
    verifyDecision($auto->decode(json_encode(['action'=>'reply','text'=>$message]))['text']===$message);
}

// A synthetic skill exercises the shared runtime without a provider or an app.
$alwaysCurrent=static fn(bool $seal)=>false;
$preview=[];
$show=static function(string $text,bool $final)use(&$preview){$preview[]=[$text,$final];};
$generate=static function(callable $listen)use($create):array{
    $listen('delta',['delta'=>substr($create,0,-2)]);
    return ['content'=>$create];
};
verifyDecision(AgentRuntime::decide($auto,$generate,$show,$alwaysCurrent)['action']==='create');
verifyDecision(!$preview);
foreach ([[false],[false,false],[false,false,true]] as $untilEdit) {
    $checks=[];$calls=0;
    $changed=static function(bool $seal)use(&$checks,$untilEdit){
        $checks[]=$seal;
        return count($checks)===count($untilEdit);
    };
    $counted=static function($listen)use(&$calls,$generate){$calls++;return $generate($listen);};
    verifyDecision(AgentRuntime::decide($auto,$counted,$show,$changed)===null);
    verifyDecision($checks===$untilEdit && $calls===(int)(count($untilEdit)>1));
}
foreach ([['content_source'=>'reasoning','content'=>$create],['content'=>$create,'tool_calls'=>[['id'=>'extra']]],
    ['content'=>substr($create,0,-2)],['content'=>['action'=>'create']]] as $bad) {
    $preview=[];
    try {
        AgentRuntime::decide($auto,static function(callable $listen)use($bad){
            $listen('delta',['delta'=>'{"action":"reply","text":"临时文字']);
            return $bad;
        },$show,$alwaysCurrent);
        throw new RuntimeException('Invalid model response reached execution');
    } catch (InvalidArgumentException) {}
    verifyDecision($preview===[['临时文字',false],['',true]]);
}
// Wire headers and a split Unicode escape may arrive immediately before
// the first readable token. No sleep should be needed to publish that token.
foreach (['reply','clarify'] as $action) {
    $preview=[];
    $answer=AgentRuntime::decide($auto,static function(callable $listen)use($action){
        $buffer='';
        foreach (['{"action":"',$action,'","text":"','\u4f','60'] as $part) {
            $buffer.=$part;
            $listen('delta',['delta'=>$part]);
        }
        return ['content'=>$buffer.'好"}'];
    },$show,$alwaysCurrent);
    verifyDecision($answer['text']==='你好'&&$preview===[['你',false]]);
}
$progress=[];$preview=[];
$document=new TurnDecision([],[],[],false,[],true);
verifyDecision($auto->streamAction('{"action":"document",')===null);
verifyDecision($document->streamAction('{"action":"draft",')===null);
$decision=AgentRuntime::decide($document,static function(callable $listen)use(&$progress){
    $listen('delta',['delta'=>'{"action":"doc']);
    verifyDecision(!$progress);
    $listen('delta',['delta'=>'ument","title":"流程单",']);
    verifyDecision($progress===['document']);
    $listen('delta',['delta'=>'"text":"原始文档正文"}']);
    return ['content'=>'{"action":"document","title":"流程单","text":"原始文档正文"}'];
},$show,$alwaysCurrent,static function($kind)use(&$progress){$progress[]=$kind;});
verifyDecision($decision['action']==='document'&&$progress===['document']&&!$preview);
verifyDecision(AgentTurn::activity('running','model.reconnecting')==='reconnecting');
verifyDecision(AgentTurn::activity('success','model.reconnecting')==='');
echo "PASS shared runtime streaming, cancellation and exclusive action channel\n";
