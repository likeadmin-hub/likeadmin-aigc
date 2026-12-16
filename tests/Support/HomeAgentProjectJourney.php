<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\{
    AgentArtifactService as Artifacts,AgentCapabilityCatalog as Fake,AgentExecutionService as Engine,
    AgentPresentation as Deck,AgentSequenceService as Sequence,AgentStore as Store,
    CreativeDelivery,CreativeProjects as Projects
};
use app\common\service\power\MarketTextModelRuntimeService as Model;
use think\facade\{Config,Db};

// Run only inside the isolated, rollback-only sequence harness. The studio
// may return a quote but no book, provider or payment is ever started here.
return static function(Closure $fixture,Closure $work): void {
    Config::set(['pilot'=>'1','decision_version'=>18],'agent_engine');
    $base=['_task_mode'=>'pilot','_decision_channel'=>'native','_decision_version'=>18,'_ppt_client'=>true];
    $project=Projects::manage(1,1,['action'=>'create','name'=>'书房开业','brand'=>['name'=>'栗子书房']])['project']['id'];
    $seed=$fixture('ask',null,'保存书房主视觉');
    $source=Store::run(1,1,$seed);
    $p=$base+Store::json($source['preferences']);
    Projects::bind(1,1,0,$project,$p,1);
    Store::table('run')->where('id',$seed)->update(['preferences'=>Store::encode($p),'status'=>'success']);
    $source=Store::run(1,1,$seed);
    $version=Artifacts::collect($source,['id'=>0,'tool_code'=>'aigc_image','title'=>'书房主视觉'],['results'=>[[
        'image_uri'=>'uploads/offline-edition-'.$seed.'.png','mime'=>'image/png',
        'storage_scope'=>'platform','storage_engine'=>'local','storage_domain'=>'',
    ]]])[0];
    Db::name('aigc_llm_session')->where('id',$source['session_id'])->update(['status'=>'idle','workspace_key'=>'home']);
    Db::name('aigc_llm_message')->where('id',$source['message_id'])->update(['content'=>'已保存。','status'=>'done']);
    Projects::remember($source);
    Projects::manage(1,1,['id'=>$project,'action'=>'pin','artifact_id'=>$version,'version'=>1,'role'=>'visual','label'=>'B']);

    $brief='沿用 B 版，做海报、宣传视频和 4 页招商 PPT。';
    $id=$fixture('ask',null,$brief);
    $prefs=$base+Store::json(Store::run(1,1,$id)['preferences']);
    CreativeDelivery::capture($prefs,$brief);
    Projects::bind(1,1,0,$project,$prefs,2);
    Projects::namedPresentation(1,1,$prefs,$brief);
    Deck::bindProjectImage(1,1,$prefs,$brief);
    check($prefs['_ppt_options']['project_work_ids']===[$version],'No B edition at admission');
    Store::table('run')->where('id',$id)->update(['preferences'=>Store::encode($prefs)]);
    $before=count(Fake::$submits);
    try {
        Fake::$library=true;
        Model::$decision=static function(array $run,array $params,?array $active,int $n): array {
            if ($n) return ['content'=>'方案已整理。','finish_reason'=>'stop'];
            $names=array_column(array_column($params['tools'],'function'),'name');
            if (!$active) {
                check(in_array('draft_aigc_image',$names,true) && !in_array('prepare_presentation',$names,true),'Mixed brief lost the general planner');
                $name='draft_aigc_image';
                $args=['title'=>'开业海报','parameters'=>['prompt'=>'书房开业海报'],'summary'=>'先制作海报，再用海报制作视频并整理成演示文稿。',
                    'then'=>[
                        ['tool_code'=>'aigc_video','title'=>'宣传视频','instruction'=>'用海报制作宣传视频','requires'=>[1]],
                        ['tool_code'=>'presentation','title'=>'招商演示','instruction'=>'采用项目主视觉及开业海报','requires'=>[1]],
                    ]];
            } else {
                $name='plan_creation';
                $args=['payload'=>['tool_code'=>'aigc_video','title'=>'宣传视频','parameters'=>['duration'=>5,
                    'prompt'=>'演绎开业海报','reference_images'=>[Sequence::outputs($run)[0]['file_id']]]]];
            }
            return ['content'=>'','finish_reason'=>'tool_calls','tool_calls'=>[['type'=>'function','id'=>'project-'.($active?'video':'poster'),
                'function'=>['name'=>$name,'arguments'=>Store::encode($args)]]]];
        };
        foreach ([1,2] as $stage) {
            $plan=$work($id);
            check($plan['status']==='awaiting_confirmation' && $plan['sequence']['progress']['total']===3,
                'Unexpected project plan '.Store::encode([$plan['status'],$plan['error'],$plan['reply']]));
            Engine::confirm(1,1,$id,$plan['approval_hash']);
            $work($id);
            check($work($id)['status']==='queued','Missing next stage');
        }
        $view=$work($id);
        $run=Store::run(1,1,$id);
        $p=Store::json($run['preferences']);
        $card=$view['presentation']??[];
        $poster=$p['_sequence']['receipts'][1][0];
        $images=$card['project_sources']??[];
        check(($card['pages']??0)===4 && empty($card['sources_unavailable']) && !$card['project_id']
            && array_column($images,'id')===[$version,$poster] && $images[0]['label']==='B'
            && !empty($images[0]['preview']) && !str_contains(Store::encode($images),'file_id'),
            'Expected project and generated image in order '.Store::encode([$view['error'],$view['reply'],array_column($images,'id')]));
        $quote=static fn()=>Deck::dispatch(1,1,['agent_run_id'=>$id],false);
        $offer=$quote();
        check(!empty($offer['quote_id']) && $offer['images']===0 && $offer['pages']===4,'Mixed sources or duplicate artwork on quote');
        $swapped=$p;
        $swapped['_ppt_options']['project_sources']=array_reverse($p['_ppt_options']['project_sources']);
        Store::table('run')->where('id',$id)->update(['preferences'=>Store::encode($swapped)]);
        rejects($quote);
        Store::table('run')->where('id',$id)->update(['preferences'=>Store::encode($p)]);
        Projects::manage(1,1,['id'=>$project,'action'=>'unpin','artifact_id'=>$version,'version'=>2]);
        rejects($quote);
        $stale=Engine::detail(1,1,$id)['presentation'];
        check(!empty($stale['sources_unavailable']) && empty($stale['project_sources'][0]['preview'])
            && count(Fake::$submits)===$before+2,'Stale project, double-submit or stale preview');
        echo "PASS B edition and new poster together, video, four-slide studio quote, swapped inputs and revoked edition\n";
    } finally {
        Fake::$library=false;
        Model::$decision=null;
    }
};
