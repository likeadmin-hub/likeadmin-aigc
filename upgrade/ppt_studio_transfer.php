<?php
declare(strict_types=1);
/** Offline upgrade only. No network requests, model calls or deletion of archives.
 * Default: read-only inventory. --apply requires a reviewed, current inventory digest.
 * A conversion needing manual reconciliation exits non-zero before any writes.
 */
use app\common\service\app\aigc_ppt\{Deck,Projects,Assets};
use think\facade\Db;
if (PHP_SAPI!=='cli') exit;
require dirname(__DIR__).'/runtime-loader.php';
(new AigcRuntimeApp(dirname(__DIR__)))->initialize();
require __DIR__.'/PptArchiveReader.php';
$args=getopt('',['apply:','reviewed:','drafts:']);
$drafts=[]; $converted=0;
if (isset($args['drafts'])) {
    $dir=realpath(dirname($args['drafts']));
    if (!$dir||str_starts_with($dir,realpath(dirname(__DIR__).'/public'))||file_exists($args['drafts'])) throw new RuntimeException('请选择非公开目录中未使用的草稿文件名');
}
$prefix=Db::connect()->getConfig('prefix');
$exists=static fn($name)=>Db::query('SELECT TABLE_NAME FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',[$prefix.$name]);
$reviewed=isset($args['reviewed'])?json_decode(file_get_contents($args['reviewed']),true,64,JSON_THROW_ON_ERROR):[];
$entries=[];$blocked=0;$fingerprints=[];
$workflow=$exists('aigc_ppt_workflow')?Db::name('aigc_ppt_workflow')->column('*','project_id'):[];
if ($exists('ai_task_job')&&Db::name('ai_task_job')->where('job_type','native_ppt_studio')->whereNotIn('status',['success','canceled','dead'])->count()) throw new RuntimeException('旧队列尚未排空');
foreach (['aigc_ppt_template','aigc_ppt_project'] as $table) {
    if (!$exists($table)) continue;
    foreach (Db::name($table)->order('id')->cursor() as $row) {
        $key=$table.'_'.$row['id'];
        $history=$table==='aigc_ppt_project'?($workflow[$row['id']]??[]):[];
        $hash=hash('sha256',Deck::encode([$row,$history]));
        $fingerprints[$key]=$hash;
        if (!empty($row['delete_time'])) continue;
        try {
            if ($table==='aigc_ppt_template') {
                $entries[]=[$key,$row,null];continue;
            }
            if (in_array($row['status'],['running','queued','pending','processing'],true)) throw new RuntimeException('在途任务，请先排空');
            $slides=json_decode($row['slides'],true)?:json_decode($row['outline'],true)?:[];
            $reader=new PptArchiveReader();
            $doc=$reader->draft($row,$slides);
            $converted++;
            if (isset($args['drafts'])) $drafts[$key]=['hash'=>$hash,'approved'=>false,'document'=>$doc,'review'=>$reader->review,'assets'=>$reader->assets];
            if (isset($reviewed[$key])&&$reviewed[$key]['hash']===$hash&&($reviewed[$key]['approved']??false)===true) {
                $doc=$reviewed[$key]['document'];
                $objects=[];
                foreach ($doc['slides'] as $page) foreach ($page['objects'] as $o) $objects[$o['object_id']]=$o;
                foreach ($reader->assets as $slot=>$unused) if (empty($objects[$slot]['asset_id'])) throw new RuntimeException('原始配图尚未核对');
            } elseif ($reader->review) throw new RuntimeException(implode('、',array_unique(array_merge(...array_map('array_keys',array_values($reader->review))))));
            if (!$doc['slides']||count($doc['slides'])!==max(1,count($slides))) throw new RuntimeException('请核对页数和未完成的文稿');
            $doc=Deck::check($doc,50,Assets::imageIds($row['tenant_id'],$row['user_id'],$doc));
            $entries[]=[$key,$row,$doc];
        } catch (Throwable $e) {
            $blocked++;
            echo "$key $hash ".$e->getMessage()."\n";
        }
    }
}
if (isset($args['drafts'])) {
    umask(0077);
    $out=fopen($args['drafts'],'xb');
    if (!$out) throw new RuntimeException('无法写入核对文件');
    fwrite($out,Deck::encode($drafts));fclose($out);
}
$digest=hash('sha256',Deck::encode([$fingerprints,$reviewed]));
echo Deck::encode(['rows'=>count($fingerprints),'drafts'=>$converted,'ready'=>count($entries),'blocked'=>$blocked,'digest'=>$digest])."\n";
if ($blocked) exit(2);
if (!isset($args['apply'])) exit;
if (!hash_equals($digest,$args['apply'])) exit(3);
Db::transaction(static function() use($entries,$fingerprints){
    foreach ($entries as [$key,$row,$doc]) {
        $t=$row['tenant_id'];$u=$row['user_id'];
        if (!$doc) {
            $name='历史模板 '.$row['id'].' '.substr($fingerprints[$key],0,16);
            if (!Db::name('aigc_ppt_asset')->where(Projects::owner($t,$u)+['kind'=>'reference','name'=>$name])->find())
                Assets::add($t,$u,'reference',$name,['text'=>$row['definition']]);
            continue;
        }
        $request='migrated_'.substr(hash('sha256',$key.$fingerprints[$key]),0,48);
        Projects::create($t,$u,['request_key'=>$request,'prompt'=>$row['title'],'document'=>$doc]);
    }
});
