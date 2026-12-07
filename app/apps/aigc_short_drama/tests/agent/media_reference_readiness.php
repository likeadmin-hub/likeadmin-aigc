<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';

use app\common\service\app\aigc_short_drama\ShortDramaCanvasService as Canvas;
use app\common\service\app\aigc_short_drama\AigcShortDramaService as Drama;
use app\common\service\app\aigc_short_drama\canvas_agent\GenerationIntentService as Intent;
use app\common\service\app\aigc_short_drama\canvas_agent\GraphService as Graph;
use think\facade\Db;

Db::startTrans();
try {
    $tenant=91081;
    $user=92081;
    foreach (['image','audio','video'] as $type) {
        $canvas=Canvas::create($tenant,$user,[])['id'];
        $node=['id'=>'1','type'=>$type,'title'=>'source','metadata'=>['prompt'=>'original']];
        $edge=['from'=>'1','to'=>'2','kind'=>'reference','role'=>$type==='image'?'first_frame':'reference'];
        Canvas::save($tenant,$user,['id'=>$canvas,'expected_revision'=>0,'nodes'=>[$node,['id'=>'2','type'=>'video','metadata'=>[]]],'edges'=>[$edge]]);
        $intent=Intent::reserve($tenant,$user,$canvas,'regression','1',$type,['prompt'=>'original']);
        $run=(int)$intent['canvas_run_id'];
        $doc=Db::name(Graph::TABLE)->where('id',$canvas)->find();
        $nodes=json_decode($doc['nodes_json'],true);
        $uri="uploads/fixture/$run.$type";
        $mediaField=['image'=>'image','audio'=>'audio_url','video'=>'video_url'][$type];
        $nodes[0]['metadata']=array_replace($nodes[0]['metadata'],[
            'uri'=>$uri,'url'=>$uri,$mediaField=>$uri,'pending'=>false,'taskTrace'=>['id'=>$run],
            'mediaPreviewRatioActive'=>true,'content_revision'=>12,'status'=>'running',
        ]);
        $project=static fn($items)=>Canvas::agentAutoDependencyState(Graph::referenceNodes($doc,$items),[$edge],'2');
        agentCheck($project($nodes)['state']==='waiting',"$type preview alone still waits");

        $scope=['tenant_id'=>$tenant,'user_id'=>$user,'canvas_id'=>$canvas];
        $asset=Db::name('aigc_short_drama_asset')->insertGetId($scope+['status'=>'ready','asset_type'=>'canvas_'.$type,
            'task_id'=>'canvas_run_'.$run,'uri'=>$uri,'meta_json'=>'{}','storage_scope'=>'tenant','storage_engine'=>'local']);
        Db::name(Intent::TABLE)->where('id',$intent['id'])->update(['state'=>'accepted']);
        Db::name('aigc_short_drama_canvas_run')->where('id',$run)->update(['status'=>'success',
            'result_json'=>json_encode(['results'=>[['url'=>$uri,'uri'=>$uri]]])]);
        $state=$project($nodes);
        agentCheck($state['state']==='ready' && $state['references'][0]['asset_id']===$asset && $state['references'][0]['role']===$edge['role'],
            "$type stale graph reads the exact run asset and preserves its role");
        if ($type!=='video') {
            $snapshot=json_decode($intent['snapshot_json'],true);
            unset($snapshot['target_signature_version']);
            $snapshot['target_signature']=hash('sha256',json_encode(['metadata'=>[
                'content_revision'=>$snapshot['content_revision'],'prompt'=>'original'],'title'=>'source','type'=>$type]));
            Db::name(Intent::TABLE)->where('id',$intent['id'])->update(['snapshot_json'=>json_encode($snapshot)]);
            $nodes[0]['metadata']['generationRequestKey']='client-retry';
            agentCheck($project($nodes)['state']==='ready',"$type legacy signature survives preview autosave");
        }
        $changed=$nodes;
        $changed[0]['metadata']['prompt']='different prompt';
        agentCheck($project($changed)['state']==='waiting',"$type changed inputs do not borrow an old generation");
        $changed=$nodes;
        $changed[0]['id']='3';
        agentCheck(empty(Graph::referenceNodes($doc,$changed)[0]['metadata']['asset_id']),"$type result cannot be borrowed by another node");
        if ($type==='image') {
            $newUri="uploads/fixture/edited-$run.png";
            $replacement=Drama::registerAsset($tenant,$user,['canvas_id'=>$canvas,'node_id'=>'1','node_type'=>'image',
                'uri'=>$newUri,'storage_scope'=>'tenant','storage_engine'=>'local']);
            $changed=$nodes;
            $changed[0]['metadata']=array_replace($changed[0]['metadata'],['mediaSource'=>'edited_image','uri'=>$newUri,'image'=>$newUri]);
            unset($changed[0]['metadata']['canvasRunId']);
            $bound=Graph::sanitizeManualNodes($doc,$changed)[0]['metadata'];
            agentCheck($bound['asset_id']===$replacement['id'] && empty($bound['active_generation_id']) && empty($bound['canvasRunId']),
                'registered image edit detaches the finished source run');
            $changed[0]['metadata']['uri']='uploads/unregistered.png';
            $bound=Graph::sanitizeManualNodes($doc,$changed)[0]['metadata'];
            agentCheck((int)$bound['canvasRunId']===$run,'unregistered replacement cannot detach the active run');
        }
        Db::name('aigc_short_drama_canvas_run')->where('id',$run)->update(['status'=>'canceled']);
        agentCheck($project($nodes)['state']==='blocked',"$type canceled run blocks even with a preview");
        // A pre-intent graph might only have the result URL. Require the latest
        // run on this very node and an exact match with that run's stored output.
        Db::name(Intent::TABLE)->where('id',$intent['id'])->delete();
        Db::name('aigc_short_drama_canvas_run')->where('id',$run)->update(['status'=>'success']);
        $legacy=$nodes;
        unset($legacy[0]['metadata']['canvasRunId'],$legacy[0]['metadata']['active_generation_id']);
        agentCheck($project($legacy)['state']==='ready',"$type legacy node without a run ID recovers from its matching output");
        $legacy[0]['metadata']['uri']='uploads/fixture/different';
        agentCheck($project($legacy)['state']==='waiting',"$type mismatched legacy preview never borrows the latest run");
    }
} finally {
    Db::rollback();
}
