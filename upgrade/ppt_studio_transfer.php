<?php
declare(strict_types=1);
/** Offline upgrade only. No network requests, model calls or deletion of archives.
 * Default: read-only inventory. --apply requires a reviewed, current inventory digest.
 * A conversion needing manual reconciliation exits non-zero before any writes.
 */
use app\common\service\app\aigc_ppt\{Deck,Projects,Assets,ArtDirection};
use think\facade\Db;
if (PHP_SAPI!=='cli') exit;
require dirname(__DIR__).'/runtime-loader.php';
(new AigcRuntimeApp(dirname(__DIR__)))->initialize();
$args=getopt('',['apply:','reviewed:']);
$prefix=Db::connect()->getConfig('prefix');
$exists=static fn($name)=>Db::query('SELECT TABLE_NAME FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',[$prefix.$name]);
$reviewed=isset($args['reviewed'])?json_decode(file_get_contents($args['reviewed']),true,64,JSON_THROW_ON_ERROR):[];
$entries=[];$blocked=0;$fingerprints=[];
foreach (['aigc_ppt_template','aigc_ppt_project'] as $table) {
    if (!$exists($table)) continue;
    foreach (Db::name($table)->order('id')->cursor() as $row) {
        $key=$table.'_'.$row['id'];
        $hash=hash('sha256',Deck::encode($row));
        $fingerprints[$key]=$hash;
        if (!empty($row['delete_time'])) continue;
        try {
            if ($table==='aigc_ppt_template') {
                $entries[]=[$key,$row,null];continue;
            }
            if (in_array($row['status'],['running','queued','pending','processing'],true)) throw new RuntimeException('在途任务，请先排空');
            $slides=json_decode($row['slides'],true)?:json_decode($row['outline'],true)?:[];
            $doc=Deck::EMPTY;
            if (isset($reviewed[$key])&&$reviewed[$key]['hash']===$hash) {
                $doc=$reviewed[$key]['document'];
            } else {
                foreach ($slides as $i=>$s) {
                    if (array_filter(array_diff_key($s,array_flip(['title','subtitle','notes','points','summary','layout','id'])))) throw new RuntimeException('存在复杂对象，需离线转换并提交核对稿');
                    $summary=implode("\n",array_filter([$s['subtitle']??'',$s['summary']??'',...($s['points']??[])]));
                    $page=['title'=>$s['title'],'notes'=>$s['notes']??'','summary'=>$summary,'rows'=>[],'evidence'=>''];
                    $doc['slides'][]=ArtDirection::compose([],$page,$i,[],false)['slide'];
                }
            }
            if (!$doc['slides']||count($doc['slides'])!==count($slides)) throw new RuntimeException('请核对页数和未完成的文稿');
            $doc=Deck::check($doc,50,Assets::imageIds($row['tenant_id'],$row['user_id'],$doc));
            $entries[]=[$key,$row,$doc];
        } catch (Throwable $e) {
            $blocked++;
            echo "$key $hash ".$e->getMessage()."\n";
        }
    }
}
$digest=hash('sha256',Deck::encode($fingerprints));
echo Deck::encode(['rows'=>count($fingerprints),'ready'=>count($entries),'blocked'=>$blocked,'digest'=>$digest])."\n";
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
