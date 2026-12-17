<?php
declare(strict_types=1);

// Exercise the real session, decision, quote and queue paths with an offline
// provider and temporary wallets. The transaction never publishes a worker job.
use app\common\service\app\aigc_llm\agent\{
    AgentExecutionService as Engine, AgentStore as Store, AgentTextAdmission, AgentPresentation, AgentContinuity
};
use think\facade\{Config, Db};

require dirname(__DIR__,2).'/vendor/autoload.php';
(new think\App())->initialize();
require dirname(__DIR__).'/Support/HomeAgentFixture.php';
set_exception_handler(static function(Throwable $e) {
    fwrite(STDERR,$e->getMessage().' at '.$e->getFile().':'.$e->getLine().PHP_EOL);
    exit(1);
});
function verifyFlow(bool $condition,string $failure): void
{
    if (!$condition) throw new RuntimeException($failure);
}

final class OfflineProposalTransport
{
    public static int $index=0;
    public static array $calls=[];
    private static function tool(string $name,array $payload,array $names): array
    {
        verifyFlow(in_array($name,$names,true),'missing '.$name.' on turn '.self::$index);
        return ['content'=>'','finish_reason'=>'tool_calls','tool_calls'=>[
            ['id'=>'turn-'.self::$index,'type'=>'function','function'=>['name'=>$name,'arguments'=>Store::encode($payload)]]
        ]];
    }

    public static function generate(array $run,array $params,...$tail): array
    {
        $n=self::$index;
        verifyFlow(!isset(self::$calls[$n]),'unexpected additional call on turn '.$n);
        self::$calls[$n]=$run['id'];
        $tools=array_column(array_column($params['tools']??[],'function'),'name');
        $prompt=$params['system_prompt'];
        $history=Store::encode($params['messages']);
        if ($n>=30) {
            if ($n===39) throw new RuntimeException('A named direct brief should reach the studio without a routing call');
            if (in_array($n,[30,31,40,41],true)) {
                verifyFlow($tools===['prepare_presentation','ask_for_detail']&&$params['tool_choice']==='required',
                    'standalone presentation allowed a text-only success on turn '.$n);
                if ($n===40) return self::tool('ask_for_detail',['text'=>'要介绍哪个团队的工作流程？'],$tools);
                if ($n===41) return ['content'=>'我会制作这份 PPT。','finish_reason'=>'stop'];
            }
            $plan=['title'=>'新人入职培训','pages'=>4,'images'=>0,'approach'=>'从入职准备、团队分工到首周实践。'];
            if ($n===34) { $plan['pages']=8; $plan['images']=2; }
            if ($n===37) {
                $index=array_search('prepare_presentation',$tools,true);
                $schema=$params['tools'][$index]['function']['parameters']['properties']['payload']['properties']??[];
                verifyFlow($index!==false&&($schema['pages']['enum']??[])===[4]&&($schema['images']['maximum']??null)===0,
                    'selected slides lost the user’s fixed scope');
                return self::tool('prepare_presentation',['payload'=>$plan],$tools);
            }
            if ($n===38) Db::name('user')->where(['tenant_id'=>1,'id'=>1])->update(['user_money'=>'0.00']);
            return isset($params['response_format'])
                ?['content'=>Store::encode(['action'=>'proposal','tool'=>'presentation']+$plan)]
                :self::tool('prepare_presentation',$plan,$tools);
        }
        if ($n>=11) {
            $json=isset($params['response_format']);
            if (in_array($n,[11,12,16],true)) {
                verifyFlow(!$tools&&str_contains($prompt,$n===11?'回应问候':'本轮只回答'),'greeting or capability unexpectedly got tools');
                return ['content'=>'可以帮你写文档，或者根据主题制作幻灯片。','finish_reason'=>'stop'];
            }
            if (in_array($n,[13,17,18,19],true)) {
                verifyFlow(!$tools&&!str_contains($prompt,'"proposals"')&&str_contains($prompt,'只说了想要哪类成品'),'incomplete request offered tools');
                $question='这份作品想讲什么主题？';
                return ['content'=>$json?Store::encode(['action'=>'reply','text'=>$question]):$question,'finish_reason'=>'stop'];
            }
            verifyFlow(str_contains($prompt,'主题不明时')&&str_contains($history,'新人入职'),'missing brief');
            $proposal=['title'=>'新人入职','pages'=>$n===14?8:4,'images'=>0,'approach'=>'按入职、学习和实操展开。','context'=>'新人入职培训'];
            if ($n===15) verifyFlow(str_contains($history,'按入职、学习和实操展开'),'revision lost draft');
            return $json?['content'=>Store::encode(['action'=>'proposal','tool'=>'presentation']+$proposal)]
                :self::tool('prepare_presentation',$proposal,$tools);
        }
        if ($n>=6) {
            verifyFlow(!$tools&&($params['response_format']['type']??'')==='json_object','expected JSON-only transport');
            if ($n===6||$n===9) {
                verifyFlow(str_contains($prompt,'本轮只回答'),'expected inquiry without tool grants');
                return ['content'=>Store::encode(['action'=>'reply','text'=>'这轮只回答，不更改方案。'])];
            }
            if ($n===8) {
                verifyFlow(substr_count($history,'以岗位分工和开店流程为主')===1,'duplicate or missing plan in dialogue');
                return ['content'=>Store::encode(['action'=>'draft','tool'=>'aigc_image','title'=>'迎新海报',
                    'parameters'=>['prompt'=>'门店新员工欢迎海报，明亮暖色，留出签名区域。']])];
            }
            verifyFlow(in_array($n,[7,10],true)&&str_contains($prompt,'"proposals"')
                &&!str_contains($prompt,'如演示文稿、配音'),'ambiguous JSON handoff');
            $tail[0]('delta',['delta'=>'{"action":"proposal",']);
            return ['content'=>Store::encode(['action'=>'proposal','tool'=>'presentation','title'=>'门店入职培训',
                'pages'=>4,'images'=>0,'approach'=>$n===7?'以岗位分工和开店流程为主。':'从开门、接待、交接和复盘四个实际场景展开。'])];
        }
        if ($n===0||$n===3) {
            verifyFlow(!$tools&&str_contains($prompt,'幻灯片')&&str_contains($prompt,'本轮只回答'),'capability scope or facts lost');
            return ['content'=>'模型针对本次咨询的答复 '.$n,'finish_reason'=>'stop'];
        }
        if ($n===1||$n===2) {
            verifyFlow(str_contains($history,'你会做ppt吗'),'lost original question');
            if ($n===2) verifyFlow(str_contains($history.$prompt,'第一稿')&&str_contains($history,'入职培训'),'lost previous brief');
            return self::tool('prepare_presentation',[
                'title'=>$n===1?'第一稿':'新版培训','pages'=>4,'images'=>0,
                'approach'=>$n===1?'按公司、团队、制度、工作流程展开。':"改为新人行动清单。\n".str_repeat('提供一个可现场练习的情景。',10),
                'context'=>'新人入职培训，共四页'
            ],$tools);
        }
        if ($n===4) return self::tool('keep_draft_and_answer',['text'=>'建议留出十分钟练习。'],$tools);
        if ($n===5) return self::tool('cancel_draft_only',['withdraw'=>'不要这份方案了'],$tools);
        throw new RuntimeException('unplanned call');
    }
}

function rejectOldQuote(int $source): void
{
    try {
        AgentPresentation::dispatch(1,1,['agent_run_id'=>$source],false);
        throw new RuntimeException('stale proposal still quotable');
    } catch (InvalidArgumentException $e) {
        verifyFlow(str_contains($e->getMessage(),'要求已更新'),'unexpected denial '.$e->getMessage());
    }
}

verifyFlow(!class_exists(AgentTextAdmission::class,false)&&class_alias(OfflineProposalTransport::class,AgentTextAdmission::class),
    'cannot isolate provider');
HomeAgentFixture::isolatedWallets();
Config::set(['pilot'=>'1','observe'=>'','native_protocols'=>'openai_chat openai_responses anthropic_messages',
    'decision_version'=>16],'agent_engine');
request()->tenantId=1;
request()->userId=1;
request()->userInfo=['tenant_id'=>1,'user_id'=>1];
$prefix='proposal-fixture-'.bin2hex(random_bytes(8));
$sid=0;
$ids=[];
Db::startTrans();
try {
    $settings=HomeAgentFixture::preferences();
    foreach (['你会做ppt吗','入职培训，4页','重新做一份','你会什么','这样的培训适合多久？','不要这份方案了'] as $n=>$text) {
        OfflineProposalTransport::$index=$n;
        $input=['request_id'=>$prefix.$n,'session_id'=>$sid,'content'=>$text,'task_client'=>'pc-v2',
            'presentation_client'=>'pc-v1','preferences'=>$settings];
        $r=Engine::submit(1,1,$input);
        $sid=(int)$r['session_id'];
        $id=$ids[$n]=(int)$r['id'];
        verifyFlow(Engine::tick(1,$id)===1,'not claimed');
        $d=Engine::detail(1,1,$id);
        $events=Store::owner('event',1,1)->where('run_id',$id)->column('event_type');
        verifyFlow($d['status']==='success'&&!$d['steps']&&!$d['task']['charges']['calls']&&!$d['task']['charges']['pending']
            &&isset(OfflineProposalTransport::$calls[$n])&&!array_intersect(['topic.resolving','task.reserved','decision.handoff'],$events),
            'turn '.$n.' '.$d['status'].' '.$d['error'].' '.implode(',',$events));
        verifyFlow((int)Engine::submit(1,1,$input)['id']===$id,'duplicate submission');
        if ($n===0||$n===3) verifyFlow($d['reply']==='模型针对本次咨询的答复 '.$n,'capability text was replaced');
        if ($n===1||$n===2) {
            verifyFlow(($d['presentation']['pages']??0)===4&&!$d['presentation']['project_id'],'missing or auto-submitted proposal');
            if ($n===2) {
                verifyFlow($d['reply']==="改为新人行动清单。\n".str_repeat('提供一个可现场练习的情景。',10),'rewrote longer response');
                rejectOldQuote($ids[1]);
            }
        } else verifyFlow(empty($d['presentation']),'duplicated proposal card');
        if ($n===3||$n===4) {
            verifyFlow(($d['pending_proposal']??null)===['adapter'=>'presentation','id'=>$ids[2]],'lost current proposal');
            verifyFlow(AgentContinuity::pendingPresentation(1,1,$sid)===$ids[2],'incorrect active proposal');
            verifyFlow(!empty(AgentPresentation::dispatch(1,1,['agent_run_id'=>$ids[2]],false)['quote_id']),'missing current quote');
            rejectOldQuote($ids[1]);
        }
        if ($n===5) {
            verifyFlow(in_array('plan.retired',$events,true)&&empty($d['pending_proposal'])
                &&AgentContinuity::pendingPresentation(1,1,$sid)===null,'withdrawal did not retire proposal');
            rejectOldQuote($ids[2]);
        }
        echo 'PASS turn '.($n+1).' '.$text.PHP_EOL;
    }
    verifyFlow(count(OfflineProposalTransport::$calls)===6,'expected one call per turn');
    Config::set(['pilot'=>'1','observe'=>'','native_protocols'=>'','decision_version'=>16],'agent_engine');
    $sid=0;
    foreach ([6=>'你会做ppt吗',7=>'门店入职培训，4页',8=>'换成一张门店迎新海报，先给方案',
        9=>'你会什么',10=>'改回之前的培训稿，4页，从真实场景讲'] as $n=>$text) {
        OfflineProposalTransport::$index=$n;
        $input=['request_id'=>$prefix.$n,'session_id'=>$sid,'content'=>$text,'task_client'=>'pc-v2',
            'presentation_client'=>'pc-v1','preferences'=>$settings];
        $r=Engine::submit(1,1,$input);
        $sid=(int)$r['session_id'];
        $id=$ids[$n]=(int)$r['id'];
        verifyFlow(Engine::tick(1,$id)===1,'JSON turn not claimed');
        $d=Engine::detail(1,1,$id);
        $events=Store::owner('event',1,1)->where('run_id',$id)->column('event_type');
        verifyFlow($d['status']===($n===8?'awaiting_confirmation':'success')&&isset(OfflineProposalTransport::$calls[$n])
            &&!$d['task']['charges']['calls']&&!array_filter(array_column($d['steps'],'task_id'))
            &&!array_intersect(['topic.resolving','task.reserved','decision.handoff'],$events),
            'JSON turn '.$n.' '.$d['status'].' '.$d['error'].' '.implode(',',$events));
        if ($n===7||$n===10) {
            verifyFlow(in_array('composing.proposal',$events,true)&&$d['presentation']['pages']===4
                &&!$d['presentation']['project_id']&&!$d['steps'],'missing proposal preview');
        }
        if ($n===8) {
            verifyFlow(count($d['steps'])===1&&$d['steps'][0]['tool_code']==='aigc_image'
                &&$d['steps'][0]['status']==='proposed','expected a single unsubmitted image plan');
            rejectOldQuote($ids[7]);
        }
        if ($n===9) verifyFlow($d['prior_plan']['status']==='awaiting_confirmation'&&!$d['steps'],'inquiry lost the image plan');
        if ($n===10) {
            verifyFlow($d['prior_plan']['status']==='canceled'&&AgentContinuity::pendingPresentation(1,1,$sid)===$id,
                'replacement did not retire the image plan');
            rejectOldQuote($ids[7]);
        }
        echo 'PASS JSON turn '.$n.' '.$text.PHP_EOL;
    }
    // Replay the shape of the reported dialogue. A faulty tool call cannot
    // turn a request for the missing subject into an estimate in either channel.
    $sid=0;
    foreach ([11=>'你好','你会什么','我想做一份ppt','关于新人入职的新人培训ppt','我只要4页。',
        '你能写文档吗？','我想做一份PPT','生成一张图片','我想做一份ppt','关于新人入职的新人培训ppt'] as $n=>$text) {
        OfflineProposalTransport::$index=$n;
        Config::set(['pilot'=>'1','observe'=>'','native_protocols'=>$n>=19?'':'openai_chat openai_responses anthropic_messages',
            'decision_version'=>18],'agent_engine');
        if (in_array($n,[17,18,19],true)) $sid=0;
        $input=['request_id'=>$prefix.$n,'session_id'=>$sid,'content'=>$text,'task_client'=>'pc-v2',
            'presentation_client'=>'pc-v1','preferences'=>$settings];
        if ($n===17) $input+=['creation_intent'=>['id'=>'slides'],'presentation_options'=>['pages'=>8]];
        $r=Engine::submit(1,1,$input);
        $sid=(int)$r['session_id'];
        $id=(int)$r['id'];
        verifyFlow(Engine::tick(1,$id)===1,'not claimed');
        $d=Engine::detail(1,1,$id);
        $events=Store::owner('event',1,1)->where('run_id',$id)->column('event_type');
        verifyFlow($d['status']==='success'&&!$d['steps']&&isset(OfflineProposalTransport::$calls[$n])
            &&!array_intersect(['topic.resolving','task.reserved','decision.handoff'],$events),
            'intake '.$n.' '.$d['status'].' '.$d['error'].' '.implode(',',$events));
        if (in_array($n,[14,15,20],true)) {
            verifyFlow(($d['presentation']['pages']??0)===($n===14?8:4)&&!$d['presentation']['project_id'],'missing draft after subject '.$n);
        } else {
            verifyFlow(empty($d['presentation'])&&!AgentPresentation::prepared(Store::run(1,1,$id)),'created premature draft '.$n);
            if (in_array($n,[13,17,18,19],true)) {
                verifyFlow($d['reply']==='这份作品想讲什么主题？'&&!AgentContinuity::pendingPresentation(1,1,$sid),'not a standalone clarification');
            }
            if ($n===16) verifyFlow(in_array('capability.requested',$events,true)&&!empty($d['pending_proposal']),'document question superseded PPT');
        }
        echo 'PASS intake '.$n.' '.$text.PHP_EOL;
    }
    foreach ([30=>['auto','请制作4页新人入职培训PPT。',true],
        ['ask','请制作4页新人入职培训PPT。',false],
        ['auto','请先给我4页新人入职培训PPT的方案，确认后再生成。',false],
        ['auto','请制作4页新人入职培训PPT。',true],
        ['auto','请制作4页《新人入职培训》PPT，包含封面，不生成图片。',true],
        ['auto','请制作4页新人入职培训PPT，先让我看大纲。',false],
        ['auto','请制作4页新人入职培训PPT，先给报价。',false],
        ['auto','请直接制作一份共4页的新人培训PPT，包含封面，不生图。',true],
        ['auto','请制作4页新人入职培训PPT。',false],
        ['auto','请制作4页《新人入职指南》PPT，包含封面、入职准备、团队协作和首周行动。面向新同事，采用简洁商务风格。不生成图片。',true],
        ['ask','请制作4页团队培训PPT。',false],
        ['auto','请制作4页团队培训PPT。',false]] as $n=>[$mode,$text,$automatic]) {
        OfflineProposalTransport::$index=$n;
        Config::set(['pilot'=>'1','observe'=>'','native_protocols'=>$n===33?'':'openai_chat openai_responses anthropic_messages',
            'decision_version'=>18],'agent_engine');
        $input=['request_id'=>$prefix.$n,'session_id'=>0,'content'=>$text,'preferences'=>['mode'=>$mode]+$settings,
            'task_client'=>'pc-v2','presentation_client'=>'pc-v2'];
        if ($n===37) $input+=['creation_intent'=>['id'=>'slides'],'presentation_options'=>['pages'=>4]];
        if ($n===39) $input['task_limit']=70;
        if ($n===38) $walletBefore=Db::name('user')->where(['tenant_id'=>1,'id'=>1])->value('user_money');
        $submitted=Engine::submit(1,1,$input);
        $id=(int)$submitted['id'];
        verifyFlow(Engine::tick(1,$id)===1,'deck worker not claimed');
        $d=Engine::detail(1,1,$id);
        if ($n===40||$n===41) {
            verifyFlow(empty($d['presentation']['project_id']),'unexpected project on clarification or invalid reply');
            if ($n===40) verifyFlow($d['task']['delivery']['phase']==='needs_input'&&$d['task']['state']==='waiting',
                'clarification did not wait for input: '.Store::encode([$d['status'],$d['error'],$d['reply'],$d['task']['state'],$d['task']['delivery']['phase']??null]));
            else verifyFlow($d['status']!=='success'&&!str_contains($d['reply'],'我会制作'),'accepted a bare promise as a delivered deck');
            echo 'PASS '.($n===40?'clarification waits for input':'bare provider promise cannot complete a deck order').PHP_EOL;
            continue;
        }
        if ($n===38) {
            $links=Store::owner('event',1,1)->where(['run_id'=>$id,'event_type'=>'task.linked'])->count();
            verifyFlow(!$links&&empty($d['presentation']['project_id'])&&str_contains($d['reply'].$d['error'],'不足'),
                'unfunded automatic deck should stop before enqueue: '.$d['reply'].' '.$d['error']);
            Db::name('user')->where(['tenant_id'=>1,'id'=>1])->update(['user_money'=>$walletBefore]);
            echo "PASS insufficient test wallet leaves no submitted deck\n";
            continue;
        }
        verifyFlow($d['status']==='success'&&isset($d['presentation']),'deck admission '.$n.' '.$d['status'].' '.$d['error'].' '.$d['reply']);
        $saved=AgentPresentation::proposalContext(Store::run(1,1,$id));
        verifyFlow($saved['pages']===4&&$saved['images']===0,'did not respect the requested deck scope');
        $book=(int)$d['presentation']['project_id'];
        verifyFlow($automatic===($book>0),'unexpected confirmation count on turn '.$n);
        if ($n===39) {
            verifyFlow(!isset(OfflineProposalTransport::$calls[$n])&&$saved['title']==='新人入职指南','lost the explicit brief');
            verifyFlow($d['task']['state']==='running'&&($d['task']['delivery']['phase']??null)!=='incomplete',
                'a queued presentation must not be reported missing');
        }
        $offer=AgentPresentation::dispatch(1,1,['agent_run_id'=>$id],false);
        if ($automatic) {
            verifyFlow(($offer['project_id']??0)===$book,'repeat estimate lost the queued document');
        } else {
            verifyFlow(isset($offer['quote_id'])&&!Engine::detail(1,1,$id)['presentation']['project_id'],'reading quote created a job');
            $approved=['agent_run_id'=>$id,'quote_id'=>$offer['quote_id']];
            $first=AgentPresentation::dispatch(1,1,$approved,true);
            $book=(int)$first['id'];
            verifyFlow($book>0&&(int)AgentPresentation::dispatch(1,1,$approved,true)['id']===$book,'confirmation queued a duplicate');
        }
        $child=Db::name(\app\common\service\app\aigc_ppt\Projects::RUN)->where('project_id',$book)->select()->toArray();
        verifyFlow(count($child)===1&&$child[0]['state']==='queued'&&!empty(Store::json($child[0]['policy'])['brief_confirmed']),'studio lost approved brief');
        verifyFlow((int)Engine::submit(1,1,$input)['id']===$id,'a retried message created another run');
        echo 'PASS continuous '.$n.' '.$mode.' '.($automatic?'automatic':'single confirmation').PHP_EOL;
    }
} finally {
    Db::rollback();
}
verifyFlow(!Store::owner('run',1,1)->whereLike('request_id',$prefix.'%')->count(),'rollback failed');
echo "PASS conversation, replacement, side questions, withdrawal and rollback\n";
