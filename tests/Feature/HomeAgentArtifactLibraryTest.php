<?php
// Local rollback fixtures only; no providers, billing or physical files.
require dirname(__DIR__,2).'/vendor/autoload.php';(new think\App())->initialize();
set_exception_handler(static function(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);});
use think\facade\Db;
use app\common\service\app\aigc_llm\agent\{AgentStore as S,AgentArtifactService as A};
use app\common\service\open_platform\OpenStore;
function check($ok,$message){if(!$ok)throw new RuntimeException($message);}
$db=config('database.connections.mysql');check(PHP_SAPI==='cli'&&$db['hostname']==='127.0.0.1'&&in_array($db['database'],['x_cn','z_cn'],true),'Local rollback only');
Db::startTrans();try{
 $tenant=1999999905;$user=$tenant;$file='of_'.bin2hex(random_bytes(16));$storage=['storage_scope'=>'platform','storage_engine'=>'local','storage_domain'=>''];
 OpenStore::table('file')->insert(['tenant_id'=>$tenant,'user_id'=>$user,'file_id'=>$file,'uri'=>'uploads/library-fixture.png','name'=>'fixture','mime'=>'image/png','size'=>1]+$storage+OpenStore::timestamp());
 for($i=0;$i<103;$i++)S::table('artifact')->insert(['tenant_id'=>$tenant,'user_id'=>$user,'session_id'=>$tenant+$i%3,'run_id'=>$tenant+$i,'step_id'=>0,'identity_hash'=>hash('sha256',$file.$i),'title'=>'fixture '.$i,'kind'=>$i%2?'video':'image','data'=>S::encode(['file_id'=>$file]),'favorite'=>0,'create_time'=>time()]+$storage);
 $first=A::lists($tenant,$user,0,0,true);check(count($first)===100,'Library page not bounded');
 $next=A::lists($tenant,$user,0,(int)end($first)['id'],true);check(count($next)===3,'Older works missing');check(!array_intersect(array_column($first,'id'),array_column($next,'id')),'Pagination duplicated works');
 check(count(A::lists($tenant,$user,$tenant))===35,'Session-scoped inline history changed');check(A::lists($tenant,$user,0)===[],'Legacy empty-session behavior changed');
 $videos=A::lists($tenant,$user,0,0,true,'video');check(count($videos)===51&&array_unique(array_column($videos,'kind'))===['video'],'Global kind filter incomplete');
 check(A::lists($tenant+1,$user,0,0,true)===[]&&A::lists($tenant,$user+1,0,0,true)===[],'Library crossed ownership boundary');
 $oldest=end($next);
 $title="旧方案_50% 'Alpha'";
 S::table('artifact')->where('id',$oldest['id'])->update(['title'=>$title]);
 $found=A::lists($tenant,$user,0,0,true,'all',"  方案_50% 'Alpha'  ");
 check(array_column($found,'id')===[$oldest['id']],'Search stopped at the first page or lost punctuation');
 foreach(['%','_'] as $literal)check(array_column(A::lists($tenant,$user,0,0,true,'',$literal),'id')===[$oldest['id']],'Wildcard matched unrelated titles');
 check(A::lists($tenant,$user,0,0,true,'video','旧方案')===[],'Search ignored kind');
 check(A::lists($tenant,$user,$tenant+1,0,false,'','旧方案')===[],'Search crossed sessions');
 check(A::lists($tenant,$user,0,(int)$oldest['id'],true,'','旧方案')===[],'Search ignored cursor');
 check(A::lists($tenant+1,$user,0,0,true,'','旧方案')===[]&&A::lists($tenant,$user+1,0,0,true,'','旧方案')===[],'Search crossed ownership');
 try{A::lists($tenant,$user,0,0,true,'',str_repeat('测',101));check(false,'Oversized query accepted');}catch(InvalidArgumentException $e){}
 echo "Home Agent artifact library passed: session scope, pagination, title search, type filter and ownership; rolled back\n";
}finally{Db::rollback();}
