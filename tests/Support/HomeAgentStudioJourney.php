<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\{
    AgentCapabilityCatalog as Fake, AgentExecutionService as E, AgentPresentation, AgentSequenceService as Q,
    AgentStore as S, CreativeDelivery, CreativePresentationSources as Sources
};
use app\common\service\app\aigc_ppt\Assets;
use app\common\service\power\MarketTextModelRuntimeService as Model;
use think\facade\Db;

// Runs inside HomeAgentSequenceTest's local, rollback-only transaction.
return static function (Closure $fixture,Closure $work): void {
    $brief='设计一个 Logo，另做一张开业海报，根据海报导出一份 Word 文档，使用海报制作5秒视频，写两条社交文案，最后做 5 页招商 PPT。';
    $stages=[
        ['tool_code'=>'aigc_image','title'=>'开业海报','instruction'=>'独立绘制竖版开业海报','requires'=>[]],
        ['tool_code'=>'document','title'=>'招商说明','instruction'=>'根据海报写完整说明','requires'=>[2]],
        ['tool_code'=>'aigc_video','title'=>'开业视频','instruction'=>'用开业海报制作5秒短片','requires'=>[2]],
        ['tool_code'=>'presentation','title'=>'招商计划','instruction'=>'以招商说明为主线，使用海报和标志','requires'=>[3,2,1]],
    ];
    $copies=[['kind'=>'copy','text'=>'手冲新店开幕，来认识新朋友。'],['kind'=>'copy','text'=>'带着一份好奇，遇见今天的豆子。']];
    $id=$fixture('ask',null,$brief);
    $prefs=S::json(S::run(1,1,$id)['preferences'])+['_task_mode'=>'pilot','_guide_v2'=>true,
        '_allow_guide'=>true,'_decision_channel'=>'native','_decision_version'=>18,'_ppt_client'=>true];
    CreativeDelivery::capture($prefs,$brief);
    S::table('run')->where('id',$id)->update(['preferences'=>S::encode($prefs)]);
    $start=count(Fake::$submits);
    $assetCount=static fn()=>Db::name('aigc_ppt_asset')->where(['tenant_id'=>1,'user_id'=>1])->count();
    $before=$assetCount();
    $observed=[];
    try {
        Fake::$library=true;
        Model::$decision=static function(array $run,array $params,?array $active,int $n)use($stages,$copies,&$observed): array {
            $stage=count(Q::state($run)['completed']??[])+($active?2:1);
            if (!empty($observed[$stage])) return ['content'=>'已备妥。','finish_reason'=>'stop'];
            $observed[$stage]=true;
            $files=Q::outputs($run);
            if (!$active) {
                $fn='draft_aigc_image';
                $args=['title'=>'品牌 Logo','parameters'=>['prompt'=>'蓝色咖啡杯 Logo'],'summary'=>'以杯子勾勒标志，随后完成海报、文档、视频和演示文稿。','then'=>$stages,'writing'=>$copies];
            } elseif ($active['tool_code']==='document') {
                $fn='create_document';
                $args=['payload'=>['title'=>'招商说明','content'=>'受众是社区邻居。活动当天提供限定手冲产品。']];
            } else {
                $fn='plan_creation';
                $media=['prompt'=>$active['instruction']];
                if ($stage===2) check(!$files,'Independent poster inherited a logo');
                if ($stage===4) {
                    check(count($files)===1 && $files[0]['source_stage']===2,'Video inherited wrong image');
                    $media+=['duration'=>5,'reference_images'=>[$files[0]['file_id']]];
                }
                $args=['payload'=>['tool_code'=>$active['tool_code'],'title'=>$active['title'],'parameters'=>$media]];
            }
            return ['content'=>'','finish_reason'=>'tool_calls','tool_calls'=>[['type'=>'function','id'=>'task-'.$stage,
                'function'=>['name'=>$fn,'arguments'=>S::encode($args)]]]];
        };
        $prior='';
        foreach ([1,2,3,4] as $stage) {
            $plan=$work($id);
            $trace=S::encode([$stage,$plan['status'],$plan['error'],$plan['reply']]);
            if ($stage===3) {
                check($plan['status']==='queued' && $plan['sequence']['progress']['completed']===3,'Document '.$trace);
                continue;
            }
            check($plan['status']==='awaiting_confirmation' && $plan['sequence']['progress']['total']===5,'Expected review '.$trace);
            check($plan['task']['delivery']['writing']===$copies,'Independent copies missing before media');
            if ($prior) rejects(fn()=>E::confirm(1,1,$id,$prior));
            $prior=$plan['approval_hash'];
            E::confirm(1,1,$id,$prior);
            $work($id);
            $next=$work($id);
            check($next['status']==='queued' && $next['sequence']['progress']['completed']===$stage,'Did not advance '.$stage);
            if ($stage===1) rejects(fn()=>Q::bindInputs(S::run(1,1,$id),'aigc_image',['reference_images'=>['unselected']]));
            if ($stage===2) $poster=Q::outputs(S::run(1,1,$id))[0]['file_id'];
        }
        $view=$work($id);
        $current=S::run(1,1,$id);
        $opts=S::json($current['preferences'])['_ppt_options']??[];
        check($view['status']==='success' && ($view['sequence']['state']??'')==='studio'
            && ($view['presentation']['project_id']??-1)===0 && $view['presentation']['pages']===5
            && $view['task']['delivery']['phase']==='pending','Missing independent deck confirmation '.S::encode([$view['reply'],$view['error'],$view['task']['state'],$view['sequence']]));
        check($assetCount()===$before+3 && count($observed)===4 && count(Fake::$submits)===$start+3,'Duplicate model, creation or slide source');
        check(!isset(Fake::$submits[$start+1]['inputs']['reference_images']) && Fake::$submits[$start+2]['inputs']['reference_images']===[$poster],'Incorrect references');
        $sources=Sources::sequence($current);
        check(array_column($sources,'stage')===[3,2,1] && $sources[1]['file_id']===$poster,'Source order');
        Sources::verify(1,1,$opts,$sources);
        $pointers=Assets::owned(1,1,$opts['source_assets']);
        check(str_contains($pointers[$opts['source_assets'][0]]['data']['text'],'限定手冲'),'Source document missing');
        rejects(fn()=>Sources::verify(1,1,$opts,array_reverse($sources)));
        rejects(fn()=>AgentPresentation::options(1,1,['asset_ids'=>$opts['source_assets']]));
        rejects(fn()=>AgentPresentation::dispatch(1,1,['agent_run_id'=>$id,'pages'=>4],false));
        $after=E::detail(1,1,$id);
        check($after['presentation']===$view['presentation'] && $assetCount()===$before+3,'Replay changed presentation');
        Db::name('aigc_ppt_asset')->where('id',$opts['source_assets'][1])->update(['data'=>'{}']);
        rejects(fn()=>AgentPresentation::dispatch(1,1,['agent_run_id'=>$id],false));
        echo "PASS five-stage native workflow, independent poster, early writing, verified source order, DOCX, video reference, unsubmitted deck, stale quote protection\n";
    } finally {
        Fake::$library=false;
        Model::$decision=null;
    }
};
