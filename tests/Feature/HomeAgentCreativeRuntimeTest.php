<?php
declare(strict_types=1);

use app\common\service\agent\{AgentPilot,CreativeAccess,TurnInput};
use app\common\service\app\aigc_llm\agent\{AgentFunctionTool,AgentToolSession,CreativeAgent,CreativeSkills,MarketNeuronProvider};
use NeuronAI\Chat\Messages\UserMessage;

require dirname(__DIR__,2).'/vendor/autoload.php';

function verifyCreative(bool $ok,string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$prefs=[];
$config=['pilot'=>'1','decision_version'=>17,'native_protocols'=>'openai_chat'];
AgentPilot::enroll(1,'pc-v2',$prefs,$config);
AgentPilot::configureDecision($prefs,['protocol'=>'openai_chat'],$config);
verifyCreative(AgentPilot::creative($prefs) && !AgentPilot::creative(['_decision_version'=>16]+$prefs)
    && !AgentPilot::creative(['_workspace'=>'canvas']+$prefs) && !AgentPilot::creative(['_task_mode'=>'observe']+$prefs),'rollout');
foreach ([
    ['不要只写文案，帮我做一张咖啡店开业海报，先看方案。',false,true,false],
    ['只写文案，不要出图',true,false,false],
    ['/storyboard 把雨天咖啡店拍成 12 秒竖屏短片，拆成三个镜头，只写分镜。',true,false,false],
    ['只给我脚本，沿用海报的配色',true,false,false],
    ['不要只写分镜，先给视频方案',false,true,false],
    ['请直接生成一张带有“只写分镜”字样的海报',false,false,false],
    ['只看方案，不要创建任务',false,true,false],
    ['请直接生成一张海报',false,false,true],
    ['如果报价低，直接生成一张海报',false,false,false],
    ['解释“直接生成一张海报”是什么意思',false,false,false],
    ['不调用工具，直接生成一张海报',true,false,false],
    ['不要保存文件，只给建议',true,false,false],
] as [$input,$read,$draft,$charge]) {
    $policy=CreativeAccess::policy(TurnInput::fromEvents($input,null,''),true,false,'',false);
    verifyCreative($policy->readOnly===$read && $policy->draftOnly===$draft
        && $policy->authorized($input)===$charge && !$policy->authorized('生成'),'authority '.$input);
}
echo "PASS pilot and effect limits\n";

function callCreative(string $name,string $id,array $payload): array
{
    return ['type'=>'function','id'=>$id,'function'=>['name'=>$name,'arguments'=>json_encode(['payload'=>$payload])]];
}

foreach (['compatibility','neuron'] as $engine) {
    $writes=$round=$seals=0;
    $schema=['type'=>'object','properties'=>['title'=>['type'=>'string']],'required'=>['title']];
    $save=new AgentFunctionTool('plan_creation','save',$schema,static function(array $args) use (&$writes) {
        ++$writes;
        return ['receipt'=>$args['title']];
    });
    $provider=new MarketNeuronProvider('offline',static function(array $request) use (&$round,&$writes) {
        $history=json_encode($request['messages'],JSON_UNESCAPED_UNICODE);
        $n=++$round;
        verifyCreative(str_contains($history,'original-user') && str_contains($request['system_prompt'],'original-system'),'lost context');
        $call=callCreative('plan_creation','save'.$n,['title'=>'accepted']);
        if ($n===1) return ['tool_calls'=>[callCreative('read_creative_skill','read',['name'=>'storyboard']),$call]];
        verifyCreative(str_contains($history,'景别') && str_contains($history,'save1'),'missing method or receipt');
        if ($n===2) verifyCreative($writes===0,'write in read batch');
        if ($n===2||$n===3) return ['tool_calls'=>[$call]];
        verifyCreative($n===4 && str_contains($history,'receipt'),'lost save result');
        return ['content'=>'finished'];
    });
    $checkpoint=static function(bool $seal) use (&$seals) { if ($seal) ++$seals; };
    $args=[$provider,'original-system',[$save,CreativeSkills::reader()],[new UserMessage('original-user')],$checkpoint];
    $answer=$engine==='neuron'?CreativeAgent::respond('offline',...$args):AgentToolSession::run(...$args);
    verifyCreative($answer==='finished'&&$writes===1&&$round===4&&$seals>0,'execution '.$engine);
    echo "PASS $engine read before write, receipts, replay and final answer\n";
}
$reader=new AgentFunctionTool('read_long_asset','read',$schema,static fn()=>['status'=>'pending']);
$round=0;
$provider=new MarketNeuronProvider('offline',static function() use (&$round) {
    verifyCreative(++$round===1,'inference restarted after yield');
    return ['tool_calls'=>[callCreative('read_long_asset','asset',['title'=>'abc'])]];
});
verifyCreative(CreativeAgent::respond('pending',$provider,'test',[$reader],[new UserMessage('read')],static fn()=>null)==='','yield');
echo "PASS async yield\n";
