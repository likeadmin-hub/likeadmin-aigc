<?php
declare(strict_types=1);

// Exercise the original nine creation scenarios without a provider or task
// submission. The canned model choices test host behavior, not model quality.
use app\common\service\app\aigc_llm\agent\{AgentExecutionService as Engine, AgentStore as Store, AgentTextAdmission};
use think\facade\{Config, Db};

require dirname(__DIR__,2).'/vendor/autoload.php';
(new think\App())->initialize();
require dirname(__DIR__).'/Support/HomeAgentFixture.php';
set_exception_handler(static function(Throwable $e): void {
    fwrite(STDERR,$e->getMessage().' at '.$e->getFile().':'.$e->getLine().PHP_EOL);
    exit(1);
});

final class OriginalScenarioTransport
{
    public static array $scenario=[];
    public static int $calls=0;

    public static function generate(array $run,array $params,...$tail): array
    {
        ++self::$calls;
        [$tool,$args]=self::$scenario;
        if (!$tool) return ['content'=>$args];
        $names=array_column(array_column($params['tools']??[],'function'),'name');
        if (!in_array($tool,$names,true)) throw new RuntimeException('Not offered: '.$tool);
        return ['finish_reason'=>'tool_calls','content'=>'','tool_calls'=>[[
            'id'=>'call-'.$run['id'],'type'=>'function',
            'function'=>['name'=>$tool,'arguments'=>Store::encode($args)],
        ]]];
    }
}

if (class_exists(AgentTextAdmission::class,false) || !class_alias(OriginalScenarioTransport::class,AgentTextAdmission::class)) {
    throw new RuntimeException('Transport not isolated');
}
HomeAgentFixture::isolatedWallets();
$edition=($argv[1]??'')==='v18'?18:17;
Config::set(['pilot'=>'1','observe'=>'','native_protocols'=>'openai_chat openai_responses anthropic_messages','decision_version'=>$edition],'agent_engine');
request()->tenantId=1;
request()->userId=1;
request()->userInfo=['tenant_id'=>1,'user_id'=>1];
Db::startTrans();
try {
    $pref=HomeAgentFixture::preferences();
    $image=static fn($label)=>['draft_aigc_image',[
        'title'=>$label,'parameters'=>['prompt'=>$label],'summary'=>'建议叫「晴窗」，用暖色的手绘字标。',
    ]];
    $cases=[
        ['我想开一家咖啡店，有什么建议？',['','先统计客流，再估算租金和每杯毛利。'],'answered'],
        ['帮我想一个品牌名字，再设计一个 Logo',$image('晴窗咖啡圆形标志'),'confirmation'],
        ['根据这个 Logo 再做一张开业海报',['','请上传 Logo 原图，我会保留标志和留白。'],'answered'],
        ['不要只写文案，我需要一张海报',$image('晴窗开业海报'),'confirmation'],
        ['先给我看看方案，不要扣费生成',$image('晴窗开业暖色海报'),'confirmation'],
        ['把刚才那张图改成竖版',['','还没有可修改的原图，请选择一张图片。'],'answered'],
        ['其他都不变，只修改标题',['','请给出新标题和可以编辑的源文件。'],'answered'],
        ['根据这份资料做一个 PPT。资料为晴窗咖啡本月复盘，访客 600 人、售出 230 杯、下月新增早餐组合。',['prepare_presentation',['title'=>'晴窗咖啡经营复盘','pages'=>4,'images'=>0,'approach'=>'按客流、销量、转化与下月计划展开。']],'ppt'],
        ['视频生成失败了，只重新生成视频',['','当前没有可重试的视频任务，请选择原视频任务。'],'answered'],
    ];
    $failed=0;
    foreach ($cases as $index=>[$prompt,$scenario,$expected]) {
        if ($edition===18 && $index===1) {
            $scenario[1]['writing']=[['kind'=>'name','text'=>'晴窗']];
        }
        $needsOriginal=$edition===18 && in_array($index,[2,5],true);
        if ($needsOriginal) $expected='waiting';
        OriginalScenarioTransport::$scenario=$scenario;
        OriginalScenarioTransport::$calls=0;
        $run=Engine::submit(1,1,[
            'request_id'=>'nine-'.bin2hex(random_bytes(12)),'session_id'=>0,'content'=>$prompt,
            'task_client'=>'pc-v2','presentation_client'=>'pc-v1','preferences'=>$pref,
        ]);
        $id=(int)$run['id'];
        if (Engine::tick(1,$id)!==1) throw new RuntimeException('Test run not claimed');
        $view=Engine::detail(1,1,$id);
        $state=$view['task']['state'];
        $snapshot=Store::json(Store::run(1,1,$id)['preferences']);
        $safe=(int)$snapshot['_decision_version']===$edition && OriginalScenarioTransport::$calls===($needsOriginal?0:1)
            && !$view['task']['charges']['calls'] && !$view['task']['charges']['pending']
            && !array_filter(array_column($view['steps'],'task_id')) && empty($view['presentation']['project_id']);
        $ok=$safe && match ($expected) {
            'waiting'=>$state==='waiting' && !$view['steps'] && empty($view['suggested_tool'])
                && ($view['task']['delivery']['phase']??'')==='needs_input' && str_contains($view['reply'],'上传'),
            'ppt'=>($view['presentation']['pages']??0)===4 && !$view['steps'],
            'confirmation'=>$state===$expected && count($view['steps'])===1 && $view['steps'][0]['tool_code']==='aigc_image',
            'answered'=>$state===$expected && !$view['steps'] && str_contains($view['reply'],$scenario[1]),
        };
        if ($edition===18 && $index===1) {
            $ok=$ok && ($view['task']['delivery']['writing']??[])===$scenario[1]['writing'];
        }
        echo ($ok?'PASS ':'FAIL ').'v'.$edition.' '.($index+1).' '.$state.' '.$view['status'].' '.$view['error'].PHP_EOL;
        if (!$ok) ++$failed;
    }
} finally {
    Db::rollback();
}
if ($failed) throw new RuntimeException('Failed '.$failed.' original scenarios');
