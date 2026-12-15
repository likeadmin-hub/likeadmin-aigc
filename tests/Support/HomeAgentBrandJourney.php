<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\{AgentStore as S, AgentSequenceService as Q, AgentExecutionService as E, AgentPlanService as P, AgentCapabilityCatalog as Fake};
use app\common\service\power\MarketTextModelRuntimeService as Model;

// Exercised inside HomeAgentSequenceTest's isolated transaction.
return static function (Closure $fixture,Closure $work,int $edition): void {
    $brief='帮我想一个品牌名字，再设计一个 Logo，再用 Logo 做一张开业海报，再用海报制作5秒展示视频，另写两条社交文案';
    $duration=$edition===18?15:5;
    if ($edition===18) {
        $brief='帮我想一个品牌名字，再设计一个 Logo，再用 Logo 做一张开业海报，再用海报制作一条 15 秒展示视频，另写两条小红书文案。海报和视频用同一个产品主视觉。';
    }
    $writing=[['kind'=>'name','text'=>'溪岸'],['kind'=>'copy','text'=>'一杯手冲，认识你的新邻居。'],['kind'=>'copy','text'=>'周六开门，一起喝杯咖啡。']];
    $setup=static function(string $text)use($fixture,$edition):int{
        $id=$fixture('auto',null,$text);
        $prefs=S::json(S::run(1,1,$id)['preferences'])+['_task_mode'=>'pilot','_guide_v2'=>true,
            '_allow_guide'=>true,'_decision_channel'=>'native','_decision_version'=>$edition];
        if ($edition===18) \app\common\service\app\aigc_llm\agent\CreativeDelivery::capture($prefs,$text);
        S::table('run')->where('id',$id)->update(['preferences'=>S::encode($prefs)]);
        return $id;
    };
    $start=count(Fake::$submits);
    try {
        $id=$setup($brief);
        $project=bin2hex(random_bytes(12));
        $key='creative:'.$project;
        $prefs=S::json(S::run(1,1,$id)['preferences']);
        $prefs['_creative_project']=['id'=>$project,'version'=>1];
        S::table('run')->where('id',$id)->update(['preferences'=>S::encode($prefs)]);
        S::table('preference')->insert(['tenant_id'=>1,'user_id'=>1,'workspace_key'=>$key,
            'preferences'=>S::encode(['id'=>$project,'name'=>'雨天品牌','brief'=>'','version'=>1,'latest'=>[],'facts'=>[]]),
            'create_time'=>time(),'update_time'=>time()]);
        $remembered=static fn()=>S::json(S::owner('preference',1,1)->where('workspace_key',$key)->value('preferences'));
        Model::$decision=static function(array $run,array $request,?array $active,int $round) use ($writing,$duration) {
            $clauses=explode('，',$run['content']);
            if ($round) return ['content'=>'已按当前要求准备。','finish_reason'=>'stop'];
            $fn='create_aigc_image';
            if (!$active) {
                $payload=['title'=>'咖啡店 Logo','parameters'=>['prompt'=>'溪岸咖啡杯标志'],
                    'authorization'=>$clauses[1],'writing'=>$writing,'then'=>[
                        ['tool_code'=>'aigc_image','title'=>'开业海报','instruction'=>'根据标志制作开业海报','requires'=>[1]],
                        ['tool_code'=>'aigc_video','title'=>'开业视频','instruction'=>'将海报制作成'.$duration.'秒视频','requires'=>$duration===15?[]:[2]],
                    ]];
            } else {
                $files=Q::outputs($run);
                check(count($files)===1,'Unexpected number of dependencies');
                $fn='plan_creation';
                $video=$active['tool_code']==='aigc_video';
                $payload=['payload'=>['title'=>$active['title'],'tool_code'=>$active['tool_code'],
                    'authorization'=>$clauses[$video?3:2],
                    'parameters'=>['prompt'=>$active['instruction'],'reference_images'=>[$files[0]['file_id']]]+($video?['duration'=>$duration]:[])]];
            }
            return ['content'=>'','finish_reason'=>'tool_calls','tool_calls'=>[['id'=>'plan-'.($active['tool_code']??'logo'),
                'type'=>'function','function'=>['name'=>$fn,'arguments'=>S::encode($payload)]]]];
        };
        foreach (['aigc_image','aigc_image','aigc_video'] as $index=>$code) {
            $next=$work($id);
            check($next['status']==='queued' && $next['phase']==='tools'
                && $next['steps'][$index]['tool_code']===$code,'Unexpected stage '.$index.' '.S::encode([$next['status'],$next['error'],$next['reply']]));
            $work($id);
            check(count(Fake::$submits)===$start+$index+1,'A stage fired twice');
            if ($index>0) check(Fake::$submits[$start+$index]['inputs']['reference_images']===[$previous],'Wrong reference');
            if ($index===2) {
                check(Fake::$submits[$start+2]['inputs']['duration']===$duration,'Video duration changed');
                Fake::$outcome='failed';
            }
            $result=$work($id);
            if ($index<2) $previous=Q::outputs(S::run(1,1,$id))[0]['file_id'];
        }
        $result=E::detail(1,1,$id);
        $delivery=$result['task']['delivery'];
        check($result['status']==='partial_success' && $result['task']['state']==='attention'
            && $delivery['writing']===$writing && array_column($delivery['items'],'received')===[1,1,1,0,2],
            'Failure lost earlier results '.S::encode($delivery));
        $afterFailure=$remembered();
        check(array_keys($afterFailure['works']??[])===[$result['steps'][1]['artifact_ids'][0],$result['steps'][0]['artifact_ids'][0]]
            && !$afterFailure['latest'] && !$afterFailure['facts'],'Partial job lost good receipts or leaked unfinished goals');
        $failed=$result['steps'][2];
        $retry=static fn()=>P::retry(1,1,$id,$failed['id'],$failed['version']);
        rejects($retry);
        Fake::$refunded=true;
        $pending=$retry();
        check($pending['status']==='awaiting_confirmation' && $retry()['approval_hash']===$pending['approval_hash']
            && count(Fake::$submits)===$start+3,'Retry bypassed approval');
        Fake::$refunded=false;
        Fake::$outcome='success';
        Fake::$measured=['duration_seconds'=>$duration];
        E::confirm(1,1,$id,$pending['approval_hash']);
        $work($id);
        $done=$work($id);
        $final=$done['task']['delivery'];
        check($done['task']['state']==='delivered' && $final['writing']===$writing
            && array_column($final['items'],'received')===[1,1,1,1,2]
            && $done['steps'][0]['artifact_ids']===$result['steps'][0]['artifact_ids']
            && $done['steps'][1]['artifact_ids']===$result['steps'][1]['artifact_ids']
            && count(Fake::$submits)===$start+4 && Fake::$submits[$start+3]['inputs']['duration']===$duration
            && Fake::$submits[$start+3]['inputs']['reference_images']===[$previous],
            'Retried more than the failed video '.S::encode([$done['task']['state'],$final]));
        if (Fake::$render) {
            $attempts=array_values(array_filter($done['steps'],static fn($row)=>$row['tool_code']==='aigc_video'));
            check(count($attempts)===2 && $attempts[0]['id']===$failed['id'] && $attempts[0]['superseded']
                && !$attempts[0]['artifact_ids'] && $attempts[1]['status']==='success' && count($attempts[1]['artifact_ids'])===1
                && $attempts[1]['id']!==$failed['id'] && $attempts[1]['task_id']!==$failed['task_id'],
                'Could not separate the failed video from its retry '.S::encode(array_column($attempts,'status','id')));
            $read=$final['measurements']??[];
            check(empty($final['unverified']) && array_column($read,'width')===[320,360,360]
                && array_column($read,'height')===[320,640,640] && $read[2]['first_frame']===true
                && $read[2]['duration_seconds']==15 && $read[2]['step_id']===(int)$attempts[1]['id'],
                'Missing file measurements in the final receipt '.S::encode($read));
            echo "PASS owned files and 15-second video measured on the same recovered task\n";
        }
        $afterRetry=$remembered();
        check(count($afterRetry['works'])===3 && count($afterRetry['latest'])===1,'Retry duplicated project works');
        echo "PASS partial project retained only logo and poster; completed video indexed once after retry\n";
        echo "PASS name, logo, poster, {$duration}s video and two copies; video-only retry preserves earlier receipts\n";

        $id=$setup('请生成一张开业海报');
        S::table('run')->where('id',$id)->update(['status'=>'running','lease_token'=>'test','lease_until'=>time()+120]);
        $live=S::run(1,1,$id);
        $offer=static fn(string $prompt)=>E::propose($live,['tool_code'=>'aigc_image','parameters'=>['prompt'=>$prompt]]);
        check($offer('开业海报')['step_id']===$offer('开业海报')['step_id'],'Lost idempotent replay');
        rejects(static fn()=>$offer('更换背景，再生成一张'));
        check(S::table('step')->where('run_id',$id)->count()===1,'One citation admitted two different automatic jobs');
        echo "PASS automatic offer is idempotent and cannot expand a stage\n";
    } finally {
        Model::$decision=null;
        Fake::$outcome='success';
        Fake::$refunded=false;
        Fake::$measured=[];
    }
};
