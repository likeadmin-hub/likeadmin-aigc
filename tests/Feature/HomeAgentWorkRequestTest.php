<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\{AgentExecutionService as Engine,AgentPresentation,AgentStore as Store,AgentTextAdmission};
use app\common\service\open_platform\OpenAssets;
use think\facade\{Config,Db};

require dirname(__DIR__,2).'/vendor/autoload.php';
(new think\App())->initialize();
require dirname(__DIR__).'/Support/HomeAgentFixture.php';
set_exception_handler(static function(Throwable $error): void {
    fwrite(STDERR,$error->getMessage().PHP_EOL);
    exit(1);
});

function expectWork(bool $ok,string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

// Only the model response is substituted. Submission, persistence, topic,
// confirmations, access checks, quotes and delivery observation are real.
final class WorkTransport
{
    public static Closure $respond;
    public static int $calls=0;

    public static function generate(array $run,array $request,...$rest): array
    {
        $topics=Store::json($request['content']??'')['topics']??null;
        if ($topics!==null) {
            expectWork(count($topics)===1,'the fixture follow-up has one candidate topic');
            return ['content'=>Store::encode(['action'=>'continue','topic_id'=>$topics[0]['topic_id']])];
        }
        ++self::$calls;
        return (self::$respond)($request);
    }

    public static function action(string $name,array $params): array
    {
        return ['content'=>'','finish_reason'=>'tool_calls','tool_calls'=>[
            ['id'=>'work-fixture-call','type'=>'function','function'=>['name'=>$name,'arguments'=>Store::encode($params)]],
        ]];
    }
}
expectWork(!class_exists(AgentTextAdmission::class,false) && class_alias(WorkTransport::class,AgentTextAdmission::class),'fixture isolation');
HomeAgentFixture::isolatedWallets();
Config::set(['pilot'=>'1','observe'=>'','native_protocols'=>'openai_chat openai_responses anthropic_messages','decision_version'=>18],'agent_engine');
request()->tenantId=1; request()->userId=1; request()->userInfo=['tenant_id'=>1,'user_id'=>1];
Db::startTrans();
try {
    $settings=HomeAgentFixture::preferences();
    $turn=static function(string $content,Closure $respond,int $session=0,array $files=[],string $mode='ask')use($settings): array {
        $input=['request_id'=>'work-request-'.bin2hex(random_bytes(12)),'session_id'=>$session,'content'=>$content,
            'task_client'=>'pc-v2','presentation_client'=>'pc-v2','attachments'=>$files,'preferences'=>['mode'=>$mode]+$settings];
        WorkTransport::$respond=$respond;
        $before=WorkTransport::$calls;
        $accepted=Engine::submit(1,1,$input);
        $id=(int)$accepted['id'];
        expectWork(Engine::tick(1,$id)===1,'worker should claim a new turn');
        $result=Engine::detail(1,1,$id);
        expectWork((int)Engine::submit(1,1,$input)['id']===$id,'duplicate turn submission');
        expectWork(WorkTransport::$calls===$before+1,'expected one dialogue decision for '.$content.'; result: '.($result['error']?:$result['reply']));
        return $result;
    };
    $menu=static function(array $req,array $expected): void {
        $names=array_column(array_column($req['tools']??[],'function'),'name');
        expectWork(($req['tool_choice']??null)==='required' && $names===$expected,'unexpected menu: '.implode(',',$names));
    };
    $deck='你能给我生成一份6页的新人入职培训ppt吗？';
    $clarify=static function(array $req)use($menu) {
        $menu($req,['prepare_presentation','ask_for_detail']);
        return WorkTransport::action('ask_for_detail',['text'=>'培训偏重企业文化还是制度流程？']);
    };
    $first=$turn($deck,$clarify);
    expectWork($first['task']['state']==='waiting' && $first['task']['delivery']['phase']==='needs_input','clarification is an open goal');
    $source=(int)$first['id'];
    $continued=$turn('偏重企业文化',static function(array $req)use($menu,$deck) {
        $menu($req,['prepare_presentation','ask_for_detail']);
        $history=Store::encode($req['messages']);
        expectWork(str_contains($history,$deck) && str_contains($history,'偏重企业文化'),'brief continuity');
        return WorkTransport::action('prepare_presentation',['title'=>'新人入职培训','pages'=>6,'images'=>0,'approach'=>'企业文化与协作。']);
    },(int)$first['session_id']);
    expectWork(($continued['presentation']['pages']??0)===6 && empty($continued['presentation']['project_id']),'real six-slide proposal in confirmation mode');
    $run=Store::run(1,1,(int)$continued['id']);
    expectWork(Store::json($run['preferences'])['_work_request']['origin']===$source && AgentPresentation::prepared($run),'linked receipt');

    $automatic=$turn('请制作一份6页新人入职培训PPT。',$clarify,0,[],'auto');
    $queued=$turn('偏重企业文化',static fn()=>WorkTransport::action('prepare_presentation',[
        'title'=>'新人入职培训','pages'=>6,'images'=>0,'approach'=>'企业文化与协作。'
    ]),(int)$automatic['session_id'],[],'auto');
    expectWork(($queued['presentation']['project_id']??0)>0,'direct mode failed to queue the clarified, authorized deck');

    $first=$turn($deck,$clarify);
    $side=$turn('取消，不做了。',static fn()=>['content'=>'好的。','finish_reason'=>'stop'],(int)$first['session_id']);
    expectWork($side['status']==='success' && empty($side['presentation']) && !$side['steps'],'canceled conversation created work');
    $question=$turn('你能给我生成图片吗？',static fn()=>['content'=>'可以生成图片。','finish_reason'=>'stop']);
    expectWork($question['task']['state']==='answered' && !$question['steps'],'plain capability question created work');
    $bad=$turn($deck,static fn()=>['content'=>'我会给你做一个大纲。','finish_reason'=>'stop']);
    expectWork($bad['status']==='failed' && empty($bad['presentation']) && !$bad['steps'],'promise reported as a completed job');

    // A provider-bound reference needs an owned, externally usable origin.
    // This configuration and the receipt exist only inside the test transaction.
    $domain='https://fixture-1234567890.cos.ap-guangzhou.myqcloud.com';
    $config=['tenant_id'=>1,'type'=>'storage','name'=>'qcloud'];
    $storage=['value'=>Store::encode(['bucket'=>'fixture-1234567890','region'=>'ap-guangzhou',
        'domain'=>$domain,'access_key'=>'fixture-id','secret_key'=>'fixture-secret'])];
    if (Db::name('tenant_config')->where($config)->find()) Db::name('tenant_config')->where($config)->update($storage);
    else Db::name('tenant_config')->insert($config+$storage);
    $photo=OpenAssets::registerResult(1,1,'aigc_image',['image_uri'=>'uploads/agent-work-'.bin2hex(random_bytes(5)).'.png',
        'storage_scope'=>'tenant','storage_engine'=>'qcloud','storage_domain'=>$domain]);
    $story='镜头一推开咖啡店的门，镜头二端起咖啡看向镜头说出欢迎语。';
    $script=$turn('给我写一条咖啡店口播视频的拍摄脚本，只要文字。',static fn()=>['content'=>$story,'finish_reason'=>'stop']);
    $videoRequest='能把视频中的人物换成我上传的这个人物吗？用我上传的人物重新给我生成一条一样的视频。';
    $video=$turn($videoRequest,static function(array $req)use($menu,$photo,$story) {
        $menu($req,['draft_aigc_video','ask_for_detail']);
        expectWork(str_contains(Store::encode($req['messages']),$story),'the video decision lost the preceding storyboard');
        expectWork(!str_contains(Store::encode($req['tools']),$photo),'model should not select storage IDs');
        return WorkTransport::action('draft_aigc_video',['title'=>'人物口播重拍','parameters'=>['prompt'=>'用所选人物作主体。'.$story],'summary'=>'沿用口播节奏。']);
    },(int)$script['session_id'],[$photo]);
    expectWork($video['status']==='awaiting_confirmation' && count($video['steps'])===1,'missing video plan: '.($video['error']?:$video['reply']));
    $step=Store::owner('step',1,1)->where('run_id',$video['id'])->find();
    expectWork($step['tool_code']==='aigc_video' && (int)$step['task_id']===0
        && Store::json($step['prepared'])['inputs']['reference_images']===[$photo],'video draft lost the owned reference or submitted early');
    echo "PASS scoped work intake, continued PPT, genuine clarification, ordinary question, cancellation, refused prose, idempotency, video reference and unsubmitted quote\n";
} finally {
    Db::rollback();
}
