<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\{AgentCapabilityCatalog,AgentContextService,AgentExecutionService as Engine,AgentPresentation,AgentStore as Store,AgentTextAdmission,AgentTranscriptionTool,AgentTurn,AgentWorkRequest,CreativeToolRegistry};
use app\common\service\open_platform\{OpenAssets,OpenStore};
use think\facade\{Cache,Config,Db};

require dirname(__DIR__,2).'/vendor/autoload.php';
(new think\App())->initialize();
require dirname(__DIR__).'/Support/HomeAgentFixture.php';
set_exception_handler(static function(Throwable $error): void {
    fwrite(STDERR,$error->getMessage().' ('.$error->getFile().':'.$error->getLine().')'.PHP_EOL);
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
            ['id'=>'work-fixture-'.self::$calls,'type'=>'function','function'=>['name'=>$name,'arguments'=>Store::encode($params)]],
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
    $turn=static function(string $content,Closure $respond,int $session=0,array $files=[],string $mode='ask',array $selection=[])use($settings): array {
        $input=['request_id'=>'work-request-'.bin2hex(random_bytes(12)),'session_id'=>$session,'content'=>$content,
            'task_client'=>'pc-v2','presentation_client'=>'pc-v2','attachments'=>$files,'preferences'=>['mode'=>$mode]+$settings]+$selection;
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
    // Exercise the same request through the general composer and an explicitly
    // selected tool. Both must reach the same adapter with the original count.
    $probe=['tenant_id'=>1,'user_id'=>1,'preferences'=>Store::encode($settings)];
    $model=AgentCapabilityCatalog::describe($probe,'aigc_image')['selected_model'];
    $conflict=AgentTurn::quantityConflict($model,2);
    foreach ([[],['creation_intent'=>['id'=>'image','quantity'=>2]]] as $selection) {
        $result=$turn('请设计两张春季读书会海报。',static function(array $req)use($menu,$conflict) {
            if ($conflict!==null) {
                $menu($req,['ask_for_detail']);
                return WorkTransport::action('ask_for_detail',['text'=>$conflict]);
            }
            $menu($req,['draft_aigc_image','ask_for_detail']);
            return WorkTransport::action('draft_aigc_image',['title'=>'春季读书会海报','parameters'=>['prompt'=>'春日读书会，花枝与书页。']]);
        },selection:$selection);
        if ($conflict!==null) {
            expectWork(!$result['steps'] && $result['task']['delivery']['phase']==='needs_input','unsupported batch must ask, without splitting or reducing it: '.($result['error']?:$result['reply']));
            continue;
        }
        $step=Store::owner('step',1,1)->where('run_id',$result['id'])->find();
        expectWork($result['status']==='awaiting_confirmation' && (int)($step['task_id']??-1)===0
            && (Store::json($step['prepared'])['params']['quantity']??0)===2,'two posters must be one matching quote: '.($result['error']?:$result['reply']));
    }
    $bound=AgentWorkRequest::bindParameters(['preferences'=>['_work_request'=>['item'=>['tool'=>'aigc_image','count'=>2]]]],'aigc_image',[]);
    expectWork(($bound['quantity']??0)===2,'requested count lost before quotation');
    $music=$turn('制作一首咖啡馆开业的纯音乐。',static function(array $req)use($menu) {
        $menu($req,['draft_aigc_music','ask_for_detail']);
        return WorkTransport::action('draft_aigc_music',['title'=>'咖啡馆开业','parameters'=>['prompt'=>'轻松的爵士纯音乐','instrumental'=>true]]);
    },selection:['creation_intent'=>['id'=>'music']]);
    expectWork($music['status']==='awaiting_confirmation' && $music['steps'][0]['tool_code']==='aigc_music','music receipt');
    $document=$turn('请生成一份活动 Word 文档。',static function(array $req)use($menu) {
        $menu($req,['save_document','ask_for_detail']);
        return WorkTransport::action('ask_for_detail',['text'=>'请提供要写入文档的活动主题。']);
    },selection:['creation_intent'=>['id'=>'document']]);
    expectWork($document['task']['delivery']['phase']==='needs_input','selected document intake');
    $answer=$turn('请生成一份活动 Word 文档。',static function(array $req) {
        $names=array_column(array_column($req['tools']??[],'function'),'name');
        expectWork(!in_array('save_document',$names,true),'text-only entry offered a file write');
        return ['content'=>'可以切换到文档工具。','finish_reason'=>'stop'];
    },selection:['creation_intent'=>['id'=>'chat']]);
    expectWork($answer['task']['state']==='answered','redirect from a text-only entry was counted as missing work');
    $specialist=static function(string $code,string $field,string $question): Closure {
        return static function(array $req)use($code,$field,$question) {
            $functions=array_column(array_column($req['tools']??[],'function'),null,'name');
            $payload=$functions['plan_creation']['parameters']['properties']['payload']??[];
            expectWork(($req['tool_choice']??null)==='required' && ($payload['properties']['tool_code']['enum']??[])===[$code]
                && in_array($field,$payload['properties']['parameters']['required']??[],true)
                && isset($functions['ask_for_detail']),'specialist did not receive the registered schema for '.$code);
            return WorkTransport::action('ask_for_detail',['payload'=>['text'=>$question]]);
        };
    };
    $intake=$turn('做AI试衣',static fn()=>['content'=>'请提供要试穿的服装和模特照片。','finish_reason'=>'stop']);
    expectWork($intake['task']['delivery']['phase']==='needs_input','try-on intake lost its registered identity');
    $fitting=$turn('先试一件白色衬衫。',$specialist('aigc_fitting','garment_images','请上传服装图和模特图。'),(int)$intake['session_id']);
    expectWork(!$fitting['steps'] && $fitting['task']['delivery']['phase']==='needs_input','missing fitting inputs submitted a task');
    $reader=$turn('把这段录音转成文字。',$specialist('audio_transcription','file_id','请上传要转写的录音。'));
    expectWork(!$reader['steps'] && $reader['task']['delivery']['phase']==='needs_input','reader intake was counted as a missing artifact');
    $speech=$turn('制作一段配音，朗读欢迎来到书屋。',static function(array $req) {
        $p=array_column(array_column($req['tools'],'function'),null,'name')['plan_creation']['parameters']['properties']['payload'];
        expectWork($p['properties']['tool_code']['enum']===['speech_synthesis'] && isset($p['properties']['parameters']['properties']['text']),'speech offered another adapter');
        return WorkTransport::action('plan_creation',['payload'=>['tool_code'=>'speech_synthesis','title'=>'书屋欢迎语','parameters'=>['text'=>'欢迎来到书屋。']]]);
    });
    expectWork($speech['status']==='awaiting_confirmation' && $speech['steps'][0]['tool_code']==='speech_synthesis','paid speech draft: '.($speech['error']?:$speech['reply']));
    $scope=Store::run(1,1,(int)$speech['id']);
    expectWork(array_column(CreativeToolRegistry::search($scope,''),'code')===['speech_synthesis'],'discovery disagrees with the active quote scope');

    // A source read needs its own quote. Its confirmed transcript feeds the
    // original document request, including when a worker resumes the turn.
    $uri='uploads/dispatch-'.bin2hex(random_bytes(12)).'.wav';
    $pcm=str_repeat("\0",16000);
    $wav=pack('a4Va4a4VvvVVvva4V','RIFF',36+strlen($pcm),'WAVE','fmt ',16,1,1,8000,16000,2,16,'data',strlen($pcm)).$pcm;
    $oldCache=config('cache');
    $cacheDir=sys_get_temp_dir().'/agent-work-cache-'.bin2hex(random_bytes(8)).'/';
    $cache=$oldCache;
    $cache['stores']['work_fixture']=['type'=>'file','path'=>$cacheDir,'prefix'=>'fixture'];
    $cache['default']='work_fixture';
    Config::set($cache,'cache');
    try {
        foreach (['STORAGE_ENGINE_TENANT_1','STORAGE_ENGINE_PLATFORM'] as $key) {
            Cache::set($key,['scope'=>'platform','default'=>'local','engine'=>['local'=>[]]]);
        }
        foreach (['STORAGE_DEFAULT_TENANT_1','STORAGE_DEFAULT_PLATFORM'] as $key) Cache::set($key,'local');
        expectWork(file_put_contents(public_path().$uri,$wav)===strlen($wav),'could not write fixture audio');
        $audio=OpenAssets::registerResult(1,1,'aigc_music',['audio_uri'=>$uri,'mime'=>'audio/wav','size'=>strlen($wav),
            'storage_scope'=>'platform','storage_engine'=>'local']);
        $read=$turn('把这段录音整理成一份会议 Word 文档。',static function(array $req)use($audio) {
            $functions=array_column(array_column($req['tools'],'function'),null,'name');
            $payload=$functions['plan_creation']['parameters']['properties']['payload']??[];
            expectWork(($payload['properties']['tool_code']['enum']??[])===['audio_transcription']
                && isset($functions['create_document']),'source reader and Word were not available together');
            return WorkTransport::action('plan_creation',['payload'=>['tool_code'=>'audio_transcription','title'=>'转写会议录音','parameters'=>['file_id'=>$audio]]]);
        },files:[$audio]);
        $id=(int)$read['id'];
        $stored=Store::run(1,1,$id);
        $step=Store::owner('step',1,1)->where('run_id',$id)->find();
        expectWork($read['status']==='awaiting_confirmation' && (int)($step['task_id']??-1)===0
            && $step['tool_code']==='audio_transcription' && !str_contains($read['reply'],'已保存')
            && Store::json($stored['preferences'])['_work_request']['item']['tool']==='document','source read was mistaken for a saved document: '.($read['error']?:$read['reply']));
        $words='书屋会议定于周六上午九点。';
        Store::owner('step',1,1)->where('id',$step['id'])->update(['status'=>'success','result'=>Store::encode(['transcription'=>['text'=>$words]])]);
        expectWork(AgentTranscriptionTool::resume($stored),'confirmed source read did not resume');
        expectWork(!AgentTranscriptionTool::resume(Store::run(1,1,$id)),'one receipt resumed twice');
        $reading=0;
        WorkTransport::$respond=static function(array $req)use(&$reading,$audio,$words) {
            $names=array_column(array_column($req['tools'],'function'),'name');
            expectWork(in_array('read_session_context',$names,true) && in_array('create_document',$names,true)
                && !in_array('plan_creation',$names,true),'resumed menu: '.implode(',',$names));
            if (++$reading===1) return WorkTransport::action('read_session_context',['payload'=>['action'=>'read_asset','file_id'=>$audio]]);
            expectWork($reading===2 && str_contains(Store::encode($req['messages']),$words),'Word was drafted without reading the transcript');
            return WorkTransport::action('create_document',['payload'=>['title'=>'会议纪要','content'=>$words]]);
        };
        expectWork(Engine::tick(1,$id)===1,'worker did not claim the resumed document');
        $out=Store::owner('artifact',1,1)->where(['run_id'=>$id,'kind'=>'document'])->find();
        expectWork($out && Store::run(1,1,$id)['status']==='success','original Word not delivered: '.Store::run(1,1,$id)['error']);
        $resultFile=Store::json($out['data'])['file_id'];
        $path=OpenStore::owner('file',1,1)->where('file_id',$resultFile)->value('uri');
        expectWork(str_starts_with($path,'uploads/aigc_llm/documents/1/') && is_file(public_path().$path),'DOCX receipt is not a local file');
        $doc=new ZipArchive();
        expectWork($doc->open(public_path().$path)===true && str_contains($doc->getFromName('word/document.xml'),$words),'DOCX lost source content');
        $doc->close();
        $transcribed=AgentContextService::transcripts($stored,[$photo,$audio]);
        expectWork(array_keys($transcribed)===[$audio] && $transcribed[$audio]['text']===$words
            && Store::owner('step',1,1)->where('run_id',$id)->count()===1,'duplicate or mismatched transcription after resume');
        echo "PASS audio-to-Word: one source quote, resumed transcript, real DOCX containing the source text\n";
    } finally {
        if (isset($path) && str_starts_with($path,'uploads/aigc_llm/documents/1/') && is_file(public_path().$path)) unlink(public_path().$path);
        if (is_file(public_path().$uri)) unlink(public_path().$uri);
        Cache::store('work_fixture')->clear();
        if (is_dir($cacheDir)) rmdir($cacheDir);
        Config::set($oldCache,'cache');
    }
    $pair='先设计一张春季海报，再基于海报制作一条短视频。';
    $group=$turn($pair,static fn()=>['content'=>'都安排好了。','finish_reason'=>'stop']);
    expectWork($group['status']==='failed' && !$group['steps'],'multi-tool promise reported success');
    $group=$turn($pair,static function(array $req) {
        $names=array_column(array_column($req['tools'],'function'),'name');
        expectWork($req['tool_choice']==='required' && in_array('ask_for_detail',$names,true),'missing multi-tool intake');
        return WorkTransport::action('ask_for_detail',['text'=>'这次春季活动的主题是什么？']);
    });
    $continued=$turn('社区读书会',static function(array $req) {
        $names=array_column(array_column($req['tools'],'function'),'name');
        expectWork($req['tool_choice']==='required' && in_array('draft_aigc_image',$names,true),'compound brief lost after clarification');
        return WorkTransport::action('draft_aigc_image',['title'=>'春季读书会海报','parameters'=>['prompt'=>'春风中的社区读书会海报'],
            'then'=>[['tool_code'=>'aigc_video','title'=>'读书会短视频','instruction'=>'根据第一步的海报制作读书会短视频。']]]);
    },(int)$group['session_id']);
    $sequence=Store::json(Store::run(1,1,(int)$continued['id'])['preferences'])['_sequence']??[];
    expectWork($continued['status']==='awaiting_confirmation' && $continued['steps'][0]['tool_code']==='aigc_image'
        && $continued['sequence']['pending']===['读书会短视频'] && array_column($sequence['pending'],'tool_code')===['aigc_video'],
        'multi-tool draft lost the video stage: '.($continued['error']?:$continued['reply']));
    $mixed=$turn('先制作一段社区书屋的欢迎配音，再制作一条开业短视频。',static function(array $req) {
        $functions=array_column(array_column($req['tools'],'function'),null,'name');
        $quoted=$functions['plan_creation']['parameters']['properties']['payload']['properties']['tool_code']['enum']??[];
        sort($quoted);
        expectWork($quoted===['aigc_video','speech_synthesis'] && isset($functions['plan_creation_followups'])
            && !isset($functions['create_document']),'specialist sequence offered incorrect tools');
        return WorkTransport::action('ask_for_detail',['payload'=>['text'=>'配音和短视频分别介绍哪些开业活动？']]);
    });
    expectWork($mixed['task']['delivery']['phase']==='needs_input' && !$mixed['steps'],'specialist sequence lost its requirements');
    $batch=$turn('制作两条社区书屋开业视频。',static function(array $req) {
        $functions=array_column(array_column($req['tools'],'function'),null,'name');
        expectWork($req['tool_choice']==='required' && isset($functions['draft_aigc_video'],$functions['ask_for_detail'])
            && !isset($functions['save_document']),'multi-video request was treated as ordinary text');
        return WorkTransport::action('ask_for_detail',['text'=>'两条视频分别面向哪类观众？']);
    });
    $items=AgentWorkRequest::items(Store::json(Store::run(1,1,(int)$batch['id'])['preferences'])['_work_request']);
    expectWork($items[0]['count']===2 && $batch['task']['delivery']['phase']==='needs_input','number of separate videos lost at intake');
    Db::name('power_market_product')->where(['resource_type'=>'app_api','upstream_app_code'=>'voice_tts','upstream_api_code'=>'stt'])->update(['status'=>0]);
    $disabled=$turn('把这段录音转成文字。',static function(array $req) {
        $names=array_column(array_column($req['tools'],'function'),'name');
        expectWork(!in_array('plan_creation',$names,true) && in_array('ask_for_detail',$names,true),'unavailable transcription was offered for quotation');
        return WorkTransport::action('ask_for_detail',['payload'=>['text'=>'语音转写服务暂不可用，可以提供已有的文字吗？']]);
    });
    expectWork(!$disabled['steps'] && $disabled['task']['delivery']['phase']==='needs_input','disabled media service was dispatched');
    echo "PASS fitting and transcription intake, speech quote, scoped discovery, multi-tool clarification and subsequent plan\n";
    echo "PASS tool entry and conversation share image batch, music and Word dispatch; text-only scope preserved\n";
    echo "PASS scoped work intake, continued PPT, genuine clarification, ordinary question, cancellation, refused prose, idempotency, video reference and unsubmitted quote\n";
} finally {
    Db::rollback();
}
