<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\{AgentStore as S,AgentExecutionService as E,AgentCapabilityCatalog as Fake};
use app\common\service\power\MarketTextModelRuntimeService as Model;

/** Runs only inside HomeAgentSequenceTest's rollback transaction. Intentionally
 * return plausible but WRONG tool choices and incomplete plans. A provider
 * returning a valid schema must not be able to self-authorize or self-certify. */
return static function (Closure $fixture, Closure $work,int $edition): void {
    $failures=[];
    $expect=static function(bool $ok,string $case) use (&$failures): void {
        echo ($ok?'PASS ':'FAIL ').$case.PHP_EOL;
        if (!$ok) $failures[]=$case;
    };
    $plan=static function(string $text, string $pick, string $channel='native', bool $video=false,
        string $mode='auto', array $parameters=[],array $writing=[],string $title='新品展示') use ($fixture,$work,$edition): array {
        $id=$fixture($mode,null,$text);
        $prefs=S::json(S::run(1,1,$id)['preferences'])+['_task_mode'=>'pilot','_guide_v2'=>true,
            '_allow_guide'=>true,'_decision_channel'=>$channel,'_decision_version'=>$edition];
        if ($edition===18) \app\common\service\app\aigc_llm\agent\CreativeDelivery::capture($prefs,$text);
        S::table('run')->where('id',$id)->update(['preferences'=>S::encode($prefs)]);
        Model::$decision=static function(array $run,array $request,?array $active,int $round) use ($pick,$video,$parameters,$writing,$title) {
            $clauses=explode('，',$run['content']);
            if ($active) {
                if (Model::$missing || $round) return null;
                $files=\app\common\service\app\aigc_llm\agent\AgentSequenceService::outputs($run);
                $args=['tool_code'=>'aigc_video','title'=>'展示视频',
                    'parameters'=>['prompt'=>'白色包装','duration'=>5,'reference_images'=>[$files[0]['file_id']]]];
                if (S::json($run['preferences'])['mode']==='auto') $args['authorization']=$clauses[1];
                return ['content'=>'','tool_calls'=>[['id'=>'continuation','function'=>['name'=>'plan_creation',
                    'arguments'=>S::encode(['payload'=>$args])]]]];
            }
            $args=['title'=>$title,'parameters'=>$parameters+['prompt'=>'白色包装']];
            if ($writing) $args['writing']=$writing;
            if ($video) $args['then']=[['requires'=>[1]]+Model::$followups[0]];
            if (isset($request['response_format'])) {
                return ['content'=>S::encode(['action'=>'create','authorization'=>$clauses[0],'tool'=>$pick]+$args)];
            }
            $names=array_column(array_column($request['tools']??[],'function'),'name');
            $tool='create_'.$pick;
            if (in_array($tool,$names,true)) $args['authorization']=$clauses[0];
            else $tool='draft_'.$pick;
            if (!in_array($tool,$names,true)) return ['finish_reason'=>'stop','content'=>'仅提供文字建议。'];
            return ['finish_reason'=>'tool_calls','content'=>'','tool_calls'=>[['id'=>'first','type'=>'function',
                'function'=>['name'=>$tool,'arguments'=>S::encode($args)]]]];
        };
        $before=count(Fake::$submits);
        $view=$work($id);
        check(count(Fake::$submits)===$before,'Planning dispatched a paid operation');
        return [$id,$view];
    };
    $finish=static function(int $id,array $view) use ($work): array {
        for ($i=0;$i<10 && in_array($view['status'],['queued','waiting_tasks'],true);++$i) $view=$work($id);
        check(!in_array($view['status'],['queued','waiting_tasks'],true),'Plan did not settle');
        $fresh=E::detail(1,1,$id);
        check($fresh['task']['state']===$view['task']['state'],'Reload changed task state');
        return $fresh;
    };
    try {
        foreach (['native','json'] as $channel) {
            foreach (['新品 Logo'=>'awaiting_confirmation','开业海报'=>'queued'] as $title=>$status) {
                [, $view]=$plan('请生成一张开业海报','aigc_image',$channel,false,'auto',[],[],$title);
                $expect($view['status']===$status,$channel.' / poster vs '.$title.' / '.$view['status']);
            }
            foreach ([
                ['请生成一张产品海报','aigc_video',false],
                ['请生成一张产品海报用于社媒','aigc_video',false],
                ['请生成一份新品推广建议','aigc_image',false],
                ['请制作一套新品上市物料','aigc_video',false],
                ['请生成一张产品海报用于社媒','aigc_image',true],
            ] as [$text,$code,$allow]) {
                [, $view]=$plan($text,$code,$channel);
                $expected=$allow?'queued':'awaiting_confirmation';
                $expect($view['status']===$expected && ($view['steps'][0]['tool_code']??null)===$code,
                    "$channel / $code / $text / ".$view['status']);
            }
        }
        $brief='请生成一张产品海报，再用海报制作5秒展示视频';
        foreach ([
            ['missed-video',$brief,false,false,1,'attention'],
            ['complete',$brief,true,false,2,'delivered'],
            ['missed-text',$brief.'，另写两条社交文案',true,false,2,'attention'],
            ['clarification',str_replace('5秒','',$brief),true,true,1,'waiting'],
        ] as [$key,$text,$include,$missing,$count,$state]) {
            Model::$missing=$missing;
            $before=count(Fake::$submits);
            [$id,$view]=$plan($text,'aigc_image','native',$include);
            if ($edition===18 && str_starts_with($key,'missed-')) {
                // The incomplete plan must stop before spending. Explicitly
                // approve each listed step, then verify the original shortfall
                // is still reported on completion and after reloading.
                $label=$key==='missed-video'?'视频':'文案 × 2';
                check(str_contains($view['reply'],'当前方案还缺'.$label),'Missing plan notice '.$key.' '.$view['reply']);
                for ($i=0;$i<$count;$i++) {
                    check($view['status']==='awaiting_confirmation' && $view['task']['state']==='confirmation'
                        && count(Fake::$submits)===$before+$i,'Incomplete plan skipped confirmation '.S::encode([$key,$i,$view['status'],$view['task']['state'],$view['reply'],$view['error'],count(Fake::$submits)-$before]));
                    $view=$finish($id,E::confirm(1,1,$id,$view['approval_hash']));
                }
                $expect(true,$key.' / gaps visible before submission, every listed step reviewed');
            } else {
                $view=$finish($id,$view);
            }
            $task=$view['task'];
            $delivery=$task['delivery'];
            $expect(count(Fake::$submits)===$before+$count && count($delivery['artifact_ids'])===$count &&
                $task['state']===$state && ($delivery['phase']==='ready')===($state==='delivered') &&
                (!$missing || ($view['sequence']['state']==='needs_input' && str_contains($view['reply'],'请补充视频时长'))),
                "$key / ".$task['state'].' / '.$delivery['phase']);
        }
        Model::$missing=false;
        $writing=[['kind'=>'copy','text'=>'这杯手冲，留给周六路过的你。'],['kind'=>'copy','text'=>'街角开了一家新店，来听咖啡滴落的声音。']];
        foreach (['native','json'] as $channel) {
            $before=count(Fake::$submits);
            $job=$plan($brief.'，另写两条社交文案','aigc_image',$channel,true,'auto',[],$writing);
            $expect(($job[1]['task']['delivery']['writing']??[])===$writing && $job[1]['status']==='queued',
                $channel.' / both copies are readable before media dispatch');
            $view=$finish(...$job);
            $check=$view['task']['delivery']??[];
            $expect($view['task']['state']==='delivered' && array_column($check['items']??[],'received')===[1,1,2]
                && ($check['writing']??[])===$writing && count(Fake::$submits)===$before+2
                && !str_contains(S::encode(array_slice(Fake::$submits,$before)),'这杯手冲'),
                $channel.' / all four outputs delivered and copy excluded from provider arguments');
        }
    } finally {
        Model::$decision=null;
        Model::$missing=false;
    }
    check(!$failures,'Failed acceptance cases: '.implode(', ',$failures));
};
