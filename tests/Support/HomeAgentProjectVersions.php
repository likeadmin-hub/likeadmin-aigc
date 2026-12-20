<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\{
    AgentExecutionService as Engine,AgentArtifactService as Artifacts,AgentPresentation,AgentStore as Store,
    CreativeProjects,CreativeProjectHistory,CreativePresentationSources,CreativeProjectChoice as Choice
};
use app\common\service\app\aigc_ppt\Assets;
use app\common\service\open_platform\OpenAssets;
use think\facade\{Config,Db};

/** Run with isolated text transport in HomeAgentCreativeProjectsTest's rollback transaction. */
return static function(Closure $manage,Closure $session,array $settings): void {
    Config::set(['pilot'=>'1','observe'=>'','native_protocols'=>'openai_chat openai_responses anthropic_messages','decision_version'=>18],'agent_engine');
    $brand=['name'=>'栗子书房','tone'=>'轻松','palette'=>'琥珀色','direction'=>'B 版，阅读角'];
    denyProject(fn()=>$manage(['action'=>'create','name'=>'无效字段','brand'=>['budget'=>5000]]));
    $p=$manage(['action'=>'create','name'=>'书房','brand'=>$brand]);
    $id=$p['id'];
    $view=static fn(array $extra=[])=>$manage(['action'=>'view','id'=>$id]+$extra);
    $src=$session('请记住，招牌是木头的。',$id);
    $live=Store::run(1,1,(int)$src['id']);
    $storage=['storage_scope'=>'platform','storage_engine'=>'local','storage_domain'=>''];
    $ids=Artifacts::collect($live,['id'=>0,'tool_code'=>'aigc_image','title'=>'同名封面'],[
        'results'=>array_map(static fn($n)=>['image_uri'=>'uploads/offline-cover-'.$live['id'].'-'.$n.'.png','mime'=>'image/png']+$storage,range(1,11))]);
    $dir=public_path().'uploads/agent-v18-'.bin2hex(random_bytes(12));
    if (!mkdir($dir,0700,true)) throw new RuntimeException('Missing local test folder');
    $file=$dir.'/store.txt';
    $text='书房在下个月开业，提供二十个阅览位。';
    try {
        file_put_contents($file,$text);
        $fid=OpenAssets::registerResult(1,1,'aigc_llm',['file_uri'=>substr($file,strlen(public_path())),
            'mime'=>'text/plain','size'=>strlen($text)]+$storage);
        $doc=(new ReflectionMethod(Artifacts::class,'save'))->invoke(null,$live,0,'门店说明','document',$fid,$storage,['content'=>$text]);
        CreativeProjects::remember($live);
        $first=$view();
        $second=$view(['before'=>$first['before']]);
        $all=[...$first['works'],...$second['works']];
        projectCheck(count($first['works'])===8&&count(array_unique(array_column($all,'id')))===12,'unstable project pagination');
        projectCheck($first['facts'][0]['source_session']===$src['session_id']&&$first['works'][0]['source_run']===$src['id'],'source trace');
        $a=$manage(['id'=>$id,'action'=>'pin','artifact_id'=>$ids[0],'version'=>1,'role'=>'logo','label'=>'A']);
        $b=$manage(['id'=>$id,'action'=>'pin','artifact_id'=>$ids[1],'version'=>2,'role'=>'visual','label'=>'B']);
        projectCheck(array_slice(array_column($b['works'],'label'),0,2)===['B','A'] && $b['brand_version']===1,'lost chosen versions');
        $prev=Choice::request('沿用昨天选的 B，做一份招商 PPT');
        $pin=['artifact'=>$ids[1],'label'=>'B 版','selected_at'=>strtotime('yesterday noon'),'brand_version'=>1];
        projectCheck(Choice::select($prev,[$pin],1)===$ids[1],'named edition and selection day');
        denyProject(fn()=>Choice::select($prev,[$pin,$pin],1));
        denyProject(fn()=>Choice::select($prev,[['selected_at'=>time()]+$pin],1));
        denyProject(fn()=>Choice::select($prev,[['selected_at'=>0]+$pin],1));
        denyProject(fn()=>Choice::select($prev,[$pin],2));
        denyProject(fn()=>Choice::request('沿用 A 版或 B 版，做一份招商 PPT'));
        foreach (['不要沿用 B 版，生成四页 PPT','比较 A 和 B 哪一版适合做幻灯片？','“沿用 B 版，做招商 PPT”是个例子',
            '沿用 B 版，做一张海报','使用 AI 做一份 PPT','使用 PPT 制作招商 PPT','帮我做一份招商 PPT','沿用 B 版，怎么做 PPT？'] as $q) {
            projectCheck(Choice::request($q)===null,'attached by topic: '.$q);
        }
        foreach (['使用项目版本“B”，制作招商幻灯片','Reuse version B to prepare a presentation','沿用 B 版做一份招商 PPT'] as $q) {
            projectCheck(Choice::select(Choice::request($q),[$pin],1)===$ids[1],'explicit reference: '.$q);
        }
        $named=static fn()=>['request_id'=>'pin-v18-'.bin2hex(random_bytes(10)),'session_id'=>0,
            'task_client'=>'pc-v2','presentation_client'=>'pc-v1','creative_project_id'=>$id,
            'preferences'=>$settings,'content'=>'沿用 B 版，做一份四页招商 PPT，先给我方案。'];
        denyProject(fn()=>Engine::submit(1,1,['content'=>'沿用 C 版，做一份招商 PPT']+$named()));
        $input=$named();
        $next=Engine::submit(1,1,$input);
        $runId=(int)$next['id'];
        projectCheck(Engine::submit(1,1,$input)['id']===$next['id'] && Engine::tick(1,$runId)===1,'named admission or replay');
        $continued=Engine::detail(1,1,$runId);
        $bound=$continued['presentation']['project_sources']??[];
        projectCheck($continued['status']==='success'&&!$continued['steps'] && empty($continued['presentation']['project_id'])
            && array_column($bound,'id')===[$ids[1]] && $bound[0]['source_session']===$src['session_id']
            && $bound[0]['label']==='B' && !str_contains(Store::encode($bound),'file_id')
            && !$continued['task']['charges']['calls'],'named source missing or exposed: '.Store::encode([$continued['error'],$continued['reply'],$bound]));
        projectCheck(!empty(AgentPresentation::dispatch(1,1,['agent_run_id'=>$runId],false)['quote_id']),'named source quote');
        projectCheck(str_contains($bound[0]['preview']??'','/offline-cover-'.$live['id'].'-2.png')
            && !str_contains(Store::run(1,1,$runId)['preferences'],'offline-cover-')
            && !str_contains(Store::encode($continued['task']),'offline-cover-'),'preview has wrong identity or escaped the response card');
        echo "PASS named cross-session presentation, exact label, selected day, duplicate, negation, admission, quote and replay\n";
        $rev=$manage(['id'=>$id,'action'=>'edit','version'=>3,'name'=>'新店','brand'=>['palette'=>'暖黄']+$brand]);
        projectCheck($rev['brand_version']===4&&$rev['brand_history'][1]['palette']===$brand['palette'],'brand versions');
        denyProject(fn()=>Engine::submit(1,1,$named()));
        denyProject(fn()=>AgentPresentation::dispatch(1,1,['agent_run_id'=>$runId],false));
        $oldCard=Engine::detail(1,1,$runId)['presentation'];
        projectCheck(!empty($oldCard['sources_unavailable']) && !isset($oldCard['project_sources'][0]['preview']),'stale project source remained visible');
        $other=$session('沿用刚才的方向，简述风格',$id);
        $ctx=CreativeProjects::context(Store::run(1,1,(int)$other['id']));
        projectCheck($ctx['brand']['palette']==='暖黄'&&$ctx['works'][0]['label']==='B'&&!array_intersect(
            ['source_run','source_session','brand_history','file_id','preview','parents'],array_keys($ctx+$ctx['works'][0]+$ctx['facts'][0])),'model authority');
        $request=static fn()=>['request_id'=>'project-v18-'.bin2hex(random_bytes(10)),'session_id'=>0,
            'task_client'=>'pc-v2','presentation_client'=>'pc-v1','creative_project_id'=>$id,'creative_project_version'=>4,
            'preferences'=>$settings,'content'=>'根据这份资料做一份四页招商 PPT，先给我方案。'];
        $chosen=[$ids[1],$doc,$ids[0]];
        $resolve=static fn(array $ids,int $version=4)=>Store::preferences(1,1,['creative_project'=>[
            'action'=>'resolve','id'=>$id,'version'=>$version,'artifact_ids'=>$ids]])['selection'];
        $interleaved=$resolve([$ids[2],$ids[0],$doc,$ids[1]]);
        projectCheck(array_column($interleaved,'id')===[$ids[2],$ids[0],$doc,$ids[1]]
            && array_column($interleaved,'pinned')===[false,true,false,true]
            && $interleaved[1]['role']==='logo' && $interleaved[3]['label']==='B','selection across pages changed pin states or order');
        denyProject(fn()=>$resolve($chosen,3));
        denyProject(fn()=>$resolve([$ids[2],$ids[2]]));
        denyProject(fn()=>$resolve([$doc,999999999]));
        $deck=['creation_intent'=>['id'=>'slides'],'presentation_options'=>['project_work_ids'=>$chosen,'pages'=>4]]+$request();
        foreach ([['project_work_ids'=>[]],['project_work_ids'=>[$doc,$doc]],['project_work_ids'=>[(string)$doc]],
            ['project_work_ids'=>[$doc],'project_work_id'=>$ids[0]],['project_work_ids'=>[999999999]],['project_work_ids'=>range(1,9)]] as $option) {
            denyProject(fn()=>Engine::submit(1,1,['presentation_options'=>$option]+$deck));
        }
        denyProject(fn()=>Engine::submit(1,1,['creative_project_version'=>3]+$deck));
        $prepare=static function(array $input): array {
            $result=Engine::submit(1,1,$input);
            $run=(int)$result['id'];
            projectCheck((int)Engine::submit(1,1,$input)['id']===$run,'project replay');
            projectCheck(Engine::tick(1,$run)===1,'proposal not claimed');
            $d=Engine::detail(1,1,$run);
            projectCheck($d['status']==='success' && !$d['steps']&&!empty($d['presentation'])&&empty($d['presentation']['project_id'])
                && !$d['task']['charges']['calls'],'missing proposal '.Store::encode([$d['status'],$d['error'],$d['reply']]));
            projectCheck(!str_contains(Store::encode($d['presentation']),'file_id'),'file id in public proposal');
            return $d;
        };
        $draft=$prepare($deck);
        $options=Store::json(Store::run(1,1,(int)$draft['id'])['preferences'])['_ppt_options'];
        $pointers=Assets::owned(1,1,$options['source_assets']);
        projectCheck(($pointers[$options['source_assets'][2]]['data']['agent_logo']??'')==='original'
            &&!isset($pointers[$options['source_assets'][0]]['data']['agent_logo']),'lost role or used name instead of identity');
        $source=$draft['presentation']['project_sources'];
        projectCheck(array_column($source,'id')===$chosen && $source[0]['label']==='B'&&$source[0]['brand_version']===1
            &&$draft['brand_version']===4 &&$pointers[$options['source_assets'][1]]['data']['text']===$text,'wrong input order / text');
        projectCheck(!empty($source[0]['preview'])&&!isset($source[1]['preview'])&&!empty($source[2]['preview'])
            && $source[0]['preview']!==$source[2]['preview'],'mixed sources lost image ordering');
        $quote=static fn($d)=>AgentPresentation::dispatch(1,1,['agent_run_id'=>$d['id']],false);
        projectCheck(!empty($quote($draft)['quote_id']),'missing project quote');
        echo "PASS project pagination, same-title A/B selection, two brand versions, three ordered PPT inputs and repeat submit\n";
        $upload=['attachments'=>[$fid]]+$request();
        $chat=$prepare($upload);
        projectCheck($chat['presentation']['project_sources'][0]['attachment_order']===1&&!empty($quote($chat)['quote_id']),'chat attachment');
        $linked=$prepare(['attachments'=>[$fid],'creative_work_ids'=>[$doc]]+$request());
        projectCheck($linked['project_inputs'][0]['id']===$doc&&!isset($linked['project_inputs'][0]['file_id']),'explicit live project attachment');
        denyProject(fn()=>Engine::submit(1,1,['attachments'=>[$fid],'creative_work_ids'=>[$ids[0]]]+$request()));
        $snapshot=Store::run(1,1,$chat['id']);
        projectCheck(!CreativePresentationSources::allowsUploads(['content'=>'不要使用附件做 PPT']+$snapshot),'ignored exclusion');
        file_put_contents($file,'换掉的内容');
        denyProject(fn()=>$quote($chat));
        file_put_contents($file,$text);
        $original=$interleaved[1]['file_id'];
        $testReference=static function(array $payload,string $original): array {
            OfflineProjectNetwork::$expected=OpenAssets::detail(1,1,$original)['url'];
            $id=(int)Engine::submit(1,1,$payload)['id'];
            projectCheck(Engine::tick(1,$id)===1,'image reference not claimed');
            $d=Engine::detail(1,1,$id);
            $row=Store::run(1,1,$id);
            $input=Store::json($row['preferences'])['_image_input']??[];
            $step=Store::owner('step',1,1)->where('run_id',$id)->find();
            projectCheck($d['status']==='awaiting_confirmation' && count($d['steps'])===1 && !$step['task_id']
                && ($input['file_id']??null)===$original
                && (Store::json($step['prepared'])['inputs']['reference_images']??[])===[$original],
                'wrong reference '.Store::encode([$d['status'],$d['reply'],$d['error'],$input]));
            CreativeProjectHistory::recheck($row);
            return $row;
        };
        $poster=$testReference(['content'=>'我需要一张开业海报。选定的标志仅作参考图，无需解读，等我确认再生成。',
            'attachments'=>[$original],'creative_work_ids'=>[$ids[0]]]+$request(),$original);
        $single=$session('纸船标志设计说明。',$id);
        $previous=Store::run(1,1,(int)$single['id']);
        $receipt=Artifacts::collect($previous,['id'=>0,'tool_code'=>'aigc_image','title'=>'纸船标志'],[
            'results'=>[['image_uri'=>'uploads/offline-cover-'.$previous['id'].'-1.png','mime'=>'image/png']+$storage]])[0];
        $row=Store::owner('artifact',1,1)->where('id',$receipt)->find();
        $fileId=Store::json($row['data'])['file_id'];
        $portrait=$testReference(['session_id'=>$single['session_id'],'content'=>'把刚才那张图改成竖版，先给制作方案，等我确认后再生成。']+$request(),$fileId);
        projectCheck(Store::json($portrait['preferences'])['_image_input']['artifact_id']===$receipt,'follow-up used the wrong previous file');
        denyProject(fn()=>CreativeProjectHistory::recheck(['session_id'=>$src['session_id']]+$portrait));
        echo "PASS selected and same-topic references, immutable originals, no vision/asset IDs in planner calls\n";
        $exact=(int)Engine::submit(1,1,['content'=>'其他都不变，只修改标题','attachments'=>[$original],
            'creative_work_ids'=>[$ids[0]]]+$request())['id'];
        $calls=count(OfflineProjectTransport::$messages);
        projectCheck(Engine::tick(1,$exact)===1,'flat edit not claimed');
        $response=Engine::detail(1,1,$exact);
        projectCheck($response['status']==='success' && !$response['steps'] && str_contains($response['reply'],'图层')
            && $calls===count(OfflineProjectTransport::$messages),'silent redraw or unnecessary model call');
        $sourceSession=Db::name('aigc_llm_session')->where(['tenant_id'=>1,'user_id'=>1,'id'=>$src['session_id']]);
        $sourceSession->update(['delete_time'=>time()]);
        denyProject(fn()=>CreativeProjectHistory::recheck($poster));
        denyProject(fn()=>$quote($draft));
        denyProject(fn()=>$quote($linked));
        denyProject(fn()=>$resolve($chosen));
        $sourceSession->update(['delete_time'=>0]);
        $unpin=$manage(['id'=>$id,'action'=>'unpin','artifact_id'=>$ids[1],'version'=>4]);
        projectCheck($unpin['works'][0]['id']===$ids[0]&&$unpin['works'][0]['pinned'],'unpin damaged sibling');
        denyProject(fn()=>$quote($draft));
        CreativeProjects::manage(1,1,['action'=>'move_chat','id'=>'','from'=>$id,'session_id'=>(int)$src['session_id']]);
        $moved=$view();
        foreach (['facts','works','brand_history'] as $field) {
            projectCheck($moved[$field]===$unpin[$field],'moving chat changed project '.$field);
        }
        projectCheck(!in_array($src['session_id'],array_column($moved['recent'],'source_session'),true),'moved chat remained in recent excerpts');
        echo "PASS moving a chat preserves project notes and chosen work versions\n";
        $forget=$manage(['id'=>$id,'action'=>'forget','version'=>$moved['version']]);
        CreativeProjects::remember($live);
        projectCheck(!$view()['works']&&!$forget['facts']&&empty($forget['brand_history'])&&$forget['brand']['tone']==='轻松','forget resurrected private history');
        echo "PASS regular chat + document to PPT, explicit source, exclusion, replacement, revocation, forget, no jobs charged\n";
    } finally {
        if (is_file($file)) unlink($file);
        rmdir($dir);
    }
};
