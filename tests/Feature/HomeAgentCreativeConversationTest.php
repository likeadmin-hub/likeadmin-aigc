<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\{
    AgentCapabilityCatalog, AgentSkillConfigService, CreativeSkills, AgentExecutionService as Engine, AgentStore as Store, AgentTextAdmission
};
use think\facade\{Config,Db};

require dirname(__DIR__,2).'/vendor/autoload.php';
(new think\App())->initialize();
require dirname(__DIR__).'/Support/HomeAgentFixture.php';
set_exception_handler(static function(Throwable $e) {
    fwrite(STDERR,$e->getMessage().' at '.$e->getFile().':'.$e->getLine().PHP_EOL);
    exit(1);
});

function demandCreative(bool $ok,string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

final class OfflineCreativeTransport
{
    public static int $n=0;
    public static array $guides=[];
    public static function generate(array $run,array $params,...$tail): array
    {
        $n=++self::$n;
        $names=array_column(array_column($params['tools']??[],'function'),'name');
        $prompt=$params['system_prompt'];
        $call=static function(string $tool,array $args) use ($names,$n) {
            demandCreative(in_array($tool,$names,true),'missing '.$tool.' on call '.$n);
            return ['content'=>'','finish_reason'=>'tool_calls','tool_calls'=>[
                ['id'=>'turn-'.$n,'type'=>'function','function'=>['name'=>$tool,'arguments'=>Store::encode($args)]]
            ]];
        };
        if ($n===1) {
            demandCreative(!in_array('save_document',$names,true),'draft allowed file');
            return $call('draft_aigc_image',['title'=>'新店开业','parameters'=>['prompt'=>'咖啡店开业海报，暖白色底搭配咖啡色手绘招牌。']]);
        }
        if ($n===2) {
            demandCreative(($params['tool_choice']??'auto')==='auto' && str_contains(Store::encode($params['messages']),'咖啡'),'lost plan or forced action');
            return ['content'=>'暖白底上用深蓝做小面积点缀，能突出店名。'];
        }
        if ($n===3) {
            demandCreative(!$names && str_contains($prompt,'品牌设计'),'explicit method or read-only restriction lost');
            return ['content'=>'把今天的第一杯留给自己。'];
        }
        if ($n===4) return $call('delegate',['target'=>'product-launch']);
        if ($n===5) {
            demandCreative(str_contains($prompt,'新品上市') && in_array('plan_creation',$names,true),'missing Neuron skill handoff');
            return ['content'=>'主视觉用一只白瓷杯衬托燕麦拿铁的颜色，文案沿用晨光意象。'];
        }
        if ($n===6) {
            demandCreative(!$names && ($params['response_format']['type']??'')==='json_object'
                && str_contains($prompt,'视频分镜'),'fallback protocol or method');
            return ['content'=>Store::encode(['action'=>'reply','text'=>'0–3 秒，俯拍咖啡落入杯中。'])];
        }
        if ($n===7) return $call('prepare_presentation',[
            'title'=>'新店培训','pages'=>4,'images'=>0,'approach'=>'按开店、接待、交接、复盘展开。',
        ]);
        if ($n===8) {
            demandCreative(!$names && str_contains($prompt,'视频分镜')
                && str_contains(Store::encode($params['messages']),'暖白'),'script request changed the draft or lost its context');
            return ['content'=>'0–4 秒，推近窗上的雨滴。4–8 秒，暖白灯光下冲泡咖啡。8–12 秒，招牌亮起。'];
        }
        if ($n===9) {
            demandCreative(str_contains($prompt,'requires')&&str_contains(Store::encode($params['tools']),'requires'),'missing native planning instructions');
            return $call('draft_aigc_image',['title'=>'雨天开业','parameters'=>['prompt'=>'临街咖啡店开业海报，深绿色木窗框，窗外下着小雨。'],
                'then'=>[
                    ['tool_code'=>'document','title'=>'开业文案','instruction'=>'整理为 Word','requires'=>[1]],
                    ['tool_code'=>'aigc_video','title'=>'宣传片','instruction'=>'保留海报的木窗框和雨滴，制作五秒宣传片','requires'=>[1]],
                ]]);
        }
        if ($n===10) {
            demandCreative(!$names && str_contains($prompt,self::$guides['script']),'script method failed to respect read-only instructions');
            return ['content'=>'顾客在雨天走进咖啡馆，店员递来一杯热拿铁。'];
        }
        if ($n===11) {
            demandCreative(str_contains($prompt,self::$guides['plan']) && !str_contains($prompt,self::$guides['script'])
                && in_array('draft_aigc_image',$names,true),'writing skill pinned the tool or leaked between turns');
            return $call('draft_aigc_image',['title'=>'市集招贴','parameters'=>['prompt'=>'午后的咖啡市集，暖黄色招贴。']]);
        }
        throw new RuntimeException('Unexpected additional inference '.$n);
    }
}

demandCreative(!class_exists(AgentTextAdmission::class,false)&&class_alias(OfflineCreativeTransport::class,AgentTextAdmission::class),'provider isolation');
HomeAgentFixture::isolatedWallets();
$pilot=['pilot'=>'1','observe'=>'','native_protocols'=>'openai_chat openai_responses anthropic_messages','decision_version'=>($argv[1]??'')==='v18'?18:17];
Config::set($pilot,'agent_engine');
request()->tenantId=1;
request()->userId=1;
request()->userInfo=['tenant_id'=>1,'user_id'=>1];
Db::startTrans();
try {
    $catalog=AgentCapabilityCatalog::configuration(1,1);
    $methods=$catalog['creative_skills']??[];
    $entries=array_column($catalog['skill_configs'],null,'id');
    $expected=['product-launch','brand-kit','storyboard'];
    if ($pilot['decision_version']===18) array_push($expected,'weekly-report','brand-pitch');
    $methodIds=$expected;
    foreach (['script','plan'] as $key) {
        if (empty($entries[$key]['enabled'])) continue;
        $expected[]=$key;
        OfflineCreativeTransport::$guides[$key]=AgentSkillConfigService::guide($entries[$key]);
    }
    $ids=array_column($methods,'id');
    sort($ids);sort($expected);
    demandCreative($ids===$expected && !array_column($methods,'guide') && !array_column($methods,'prompt'),'invalid public catalogue');
    $disabled=CreativeSkills::deskCatalogue(1,[['id'=>'script','enabled'=>0],['id'=>'image','enabled'=>1]]);
    $disabledIds=array_column($disabled,'id');
    sort($methodIds);
    sort($disabledIds);
    demandCreative($disabledIds===$methodIds && !CreativeSkills::writingSelection(1,'示例 /script 只写剧本')
        && !CreativeSkills::writingSelection(1,'/scripted') && !CreativeSkills::writingSelection(1,'/image'),'invalid skill source');
    $favorite=static fn(string $id,int $flag)=>Store::preferences(1,1,['favorite_skill'=>['id'=>$id,'favorite'=>$flag]]);
    $before=Store::preferences(1,1);
    $other=Store::preferences(1,2);
    $favorite('brand-kit',1);
    $saved=$favorite('brand-kit',1);
    demandCreative(count(array_keys($saved['skill_favorites'],'brand-kit',true))===1
        && $saved['models']===$before['models'] && $saved['mode']===$before['mode']
        && Store::preferences(1,2)===$other,'favorite escaped user scope or changed preferences');
    $settings=HomeAgentFixture::preferences();
    $send=static function(string $text,string $expected,int $n,int $sid=0) use ($settings): array {
        $input=['request_id'=>'creative-'.bin2hex(random_bytes(12)),'session_id'=>$sid,'content'=>$text,'task_client'=>'pc-v2',
            'presentation_client'=>'pc-v1','preferences'=>$settings];
        $r=Engine::submit(1,1,$input);
        $id=(int)$r['id'];
        demandCreative(Engine::tick(1,$id)===1,'run not claimed');
        $d=Engine::detail(1,1,$id);
        demandCreative($d['status']===$expected && OfflineCreativeTransport::$n===$n
            && !$d['task']['charges']['calls'] && !$d['task']['charges']['pending']
            && !array_filter(array_column($d['steps'],'task_id')),'turn '.$n.' '.$d['status'].' '.$d['error'].' calls '.OfflineCreativeTransport::$n);
        demandCreative((int)Engine::submit(1,1,$input)['id']===$id,'duplicate submission');
        echo 'PASS '.$n.' '.$text.PHP_EOL;
        return [$id,(int)$r['session_id'],$d];
    };
    [$id,$sid,$draft]=$send('不要只写文案，帮我做一张咖啡店开业海报，先看方案。','awaiting_confirmation',1);
    demandCreative(($draft['steps'][0]['tool_code']??'')==='aigc_image','missing image draft');
    $send('蓝色合适吗？','success',2,$sid);
    $after=Engine::detail(1,1,$id);
    demandCreative($after['status']==='awaiting_confirmation' && $draft['approval_hash']===$after['approval_hash'],'follow-up replaced draft');
    $send('/brand-kit 晨光咖啡只写文案，不调用工具','success',3);
    $send('帮我策划一组燕麦拿铁的上市物料','success',5);
    Config::set(['native_protocols'=>'']+$pilot,'agent_engine');
    $send('/storyboard 三秒咖啡短片，只要文字','success',6);
    Config::set($pilot,'agent_engine');
    [,,$slides]=$send('做一份咖啡店入职培训 PPT，4 页，先看方案','success',7);
    demandCreative(!$slides['steps'] && ($slides['presentation']['pages']??0)===4
        && !$slides['presentation']['project_id'],'missing unsubmitted presentation');
    $send('/storyboard 把雨天咖啡店拍成 12 秒竖屏短片，拆成三个镜头，只写分镜。','success',8,$sid);
    $after=Engine::detail(1,1,$id);
    demandCreative($after['status']==='awaiting_confirmation' && $draft['approval_hash']===$after['approval_hash'],'script replaced original poster');
    [,,$plan]=$send('请生成一张社区咖啡店的雨天开业海报，再导出一份包含开业文案的 Word 文档，最后用海报制作 5 秒宣传视频。','awaiting_confirmation',9);
    demandCreative($plan['sequence']['roadmap'][2]['requires']===[1] && $plan['sequence']['progress']['total']===3,'native plan lost dependencies');
    if (isset(OfflineCreativeTransport::$guides['script'],OfflineCreativeTransport::$guides['plan'])) {
        [,,$script]=$send('/script 写一段雨天咖啡店的剧本，只写文字，不调用工具','success',10);
        [,,$draft]=$send('/plan 为咖啡市集策划宣传海报，做一张主视觉，先看方案。','awaiting_confirmation',11);
        demandCreative(!isset($script['creation_intent']) && !isset($draft['creation_intent'])
            && ($draft['steps'][0]['tool_code']??'')==='aigc_image','a writing method must not act as a tool lock');
    }
    Config::set(['decision_version'=>16]+$pilot,'agent_engine');
    demandCreative(!isset(AgentCapabilityCatalog::configuration(1,1)['creative_skills']),'roll back did not hide methods');
    try {
        $favorite('storyboard',1);
        throw new RuntimeException('disabled method accepted');
    } catch (InvalidArgumentException $e) {
        demandCreative($e->getMessage()==='此技能暂不可收藏','unexpected favorite error');
    }
    demandCreative(!in_array('brand-kit',$favorite('brand-kit',0)['skill_favorites'],true),'disabled favorite cannot be removed');
} finally {
    Db::rollback();
}
