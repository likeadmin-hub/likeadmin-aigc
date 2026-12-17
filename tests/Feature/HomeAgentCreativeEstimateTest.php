<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\{AgentStore as S,AgentExecutionService as Engine,CreativeEstimate,AgentCapabilityCatalog,AgentDialogueDecision};
use think\facade\{Config,Db};

require dirname(__DIR__,2).'/vendor/autoload.php';
(new think\App())->initialize();
require dirname(__DIR__).'/Support/HomeAgentFixture.php';
set_exception_handler(static function(Throwable $e) {
    fwrite(STDERR,get_class($e).' '.basename($e->getFile()).':'.$e->getLine().' '.$e->getMessage().PHP_EOL);
    exit(1);
});
function checkExample(bool $pass,string $why): void {
    if (!$pass) throw new RuntimeException($why);
}

$text='先给我看看方案，不要扣费生成。列出两个发布方向和预估制作费。选定后我需要一张竖版海报、一条 15 秒视频和两条文案，共用同一张主视觉。';
$cases=['aigc_image'=>['quantity'=>1],'aigc_video'=>['duration'=>15]];
checkExample(CreativeEstimate::samples($text)===$cases,'sample each medium once');
checkExample(CreativeEstimate::samples('先看两种方案，不要制作。我要海报和15秒视频。')===$cases,'scoped preview');
foreach (['不要调用工具。'.$text,'海报文案请用“询问报价，15秒视频”','帮我画一张海报','不要报价，只写 15 秒的视频方案',
    '15秒或者20秒的视频怎么报价？','视频5到15秒，估价。','15.5秒视频，报价多少','100秒视频多少钱，先报价'] as $invalid) {
    checkExample(!CreativeEstimate::samples($invalid),'ineligible or ambiguous request '.$invalid);
}
HomeAgentFixture::isolatedWallets();
Config::set(['pilot'=>'1','observe'=>'','native_protocols'=>'openai_chat openai_responses anthropic_messages','decision_version'=>18],'agent_engine');
request()->tenantId=1;request()->userId=1;request()->userInfo=['tenant_id'=>1,'user_id'=>1];
Db::startTrans();
try {
    $params=['task_client'=>'pc-v2','presentation_client'=>'pc-v1','task_limit'=>5,'preferences'=>HomeAgentFixture::preferences(),
        'request_id'=>'creative-prices-'.bin2hex(random_bytes(12)),'content'=>$text];
    $response=Engine::submit(1,1,$params);
    $id=(int)$response['id'];
    $run=S::run(1,1,$id);
    $prefs=S::json($run['preferences']);
    checkExample(!isset($response['sample_prices']) && isset($prefs['_sample_prices']),'only show public examples after the response');
    $image=AgentCapabilityCatalog::prepare($run,'aigc_image',['prompt'=>'产品展示','quantity'=>1]);
    $examples=$prefs['_sample_prices'];
    checkExample($examples[0]['tool']==='aigc_image' && $examples[0]['points']==$image['quote']['user'],'native quote mismatch');
    foreach ($examples as $sample) {
        checkExample(!array_diff(array_keys($sample),['tool','points','fixed','duration','quantity']),'supplier data exposed');
        checkExample(isset($cases[$sample['tool']]) && !array_diff_assoc($cases[$sample['tool']],$sample),'sample size changed');
    }
    $decision=AgentDialogueDecision::create($run,$prefs,'',false);
    $wire=$decision->request($run,['recent'=>[['role'=>'user','content'=>$text]],'tasks'=>[]],100000);
    checkExample(!str_contains($wire['system_prompt'],S::encode($examples))&&str_contains($wire['system_prompt'],'平台费用由需要用户确认的操作卡展示'),'keep platform prices in the confirmation UI');
    checkExample(CreativeEstimate::guidance(['_guided'=>true]+$prefs)===CreativeEstimate::guidance([]),'no stale price examples after correction');
    S::table('run')->where('id',$id)->update(['status'=>'success','reply'=>'两个方向均未制作']);
    $detail=Engine::detail(1,1,$id);
    checkExample($detail['sample_prices']===$examples&&empty($detail['steps'])&&empty($detail['approval_hash']),'preview is not a pending order');
    checkExample(Engine::submit(1,1,$params)['sample_prices']===$examples,'idempotent snapshot');
    checkExample(!Db::name('ai_app_task')->where(['business_table'=>'aigc_llm_agent_run','business_id'=>$id])->count(),'preview triggered work');
    unset($prefs['_sample_prices']);
    $prefs['_decision_version']=17;
    CreativeEstimate::capture(1,1,$prefs,$text);
    checkExample(!isset($prefs['_sample_prices']),'legacy leak');
    echo "PASS scoped unit prices, provider privacy, immutable replay, no payment or approval\n";
} finally {
    Db::rollback();
}
