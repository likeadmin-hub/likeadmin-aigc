<?php
declare(strict_types=1);
use think\facade\Db;
use app\common\service\ai\AiTaskJobService as Queue;
if (PHP_SAPI!=='cli'||!in_array('--local-temp-tables',$argv,true)) exit(2);
chdir(dirname(__DIR__,2));
require 'runtime-loader.php';
(new AigcRuntimeApp(getcwd()))->initialize();
if (!in_array(Db::connect()->getConfig('hostname'),['localhost','127.0.0.1','::1'],true)||Db::connect()->getConfig('prefix')!=='la_') exit(2);
foreach(['ai_task_job','ai_consumption_event','ai_app_task','ai_consumption_log'] as $name) {
    $ddl=Db::query("SHOW CREATE TABLE la_$name")[0]['Create Table'];
    if (!str_starts_with($ddl,'CREATE TABLE ')) throw new RuntimeException('cannot isolate local queue');
    Db::execute('CREATE TEMPORARY TABLE '.substr($ddl,13));
}
foreach ([1,2,3] as $id) Queue::enqueue(Queue::TYPE_PPT_STUDIO,0,0,['run_id'=>$id],0,false,'ppt:v2:'.$id.':0');
$first=Queue::claim('first',30,20,'aigc_ppt');
$second=Queue::claim('second',30,20);
if(count($first)!==1||count($second)!==1||$first[0]['id']===$second[0]['id']||Db::name('ai_task_job')->where('status','pending')->count()!==1) throw new RuntimeException('PPT leases monopolized');
echo "PASS concurrent workers can claim subsequent slides independently\n";
Queue::enqueueQueryResult(801,10000);
Queue::enqueueQueryResult(802,10000);
$batch=Queue::claim('standard',30,2);
if (count($batch)!==2||array_column($batch,'job_type')!==[Queue::TYPE_QUERY_RESULT,Queue::TYPE_QUERY_RESULT]) throw new RuntimeException('changed unrelated batch');
echo "PASS ordinary queue jobs retain batch behavior\n";

Queue::enqueueQueryResult(803,10000);
Queue::enqueue(Queue::TYPE_PPT_STUDIO,0,0,['run_id'=>4],1,false,'ppt:v2:4:0');
$live=Queue::claim('interactive',30,10,'aigc_ppt',0,true);
if (count($live)!==1||$live[0]['payload']['run_id']!==4||Queue::claim('second-live',30,1,'aigc_ppt',0,true)!==[]) throw new RuntimeException('wrong interactive lease');
echo "PASS dedicated question consumer skips busy, normal and unrelated jobs\n";
Queue::enqueue(Queue::TYPE_PPT_STUDIO,0,0,['run_id'=>5],1,false,'ppt:v2:5:0');
$backup=Queue::claim('general',30,1,'aigc_ppt');
if (count($backup)!==1||$backup[0]['payload']['run_id']!==5) throw new RuntimeException('lost general fallback');
echo "PASS general consumer can pick up a question with no dedicated worker\n";
