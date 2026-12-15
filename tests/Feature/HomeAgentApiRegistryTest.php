<?php
declare(strict_types=1);

use think\facade\Db;

// Session-local tables only. Exercise the installer payload and repair without reinstalling the app.
$root=dirname(__DIR__,2);
require $root.'/vendor/autoload.php';
(new think\App())->initialize();
set_exception_handler(static function(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);});
function check(bool $value,string $message): void {if(!$value)throw new RuntimeException($message);}
$db=config('database.connections.mysql');
check(PHP_SAPI==='cli'&&$db['hostname']==='127.0.0.1'&&in_array($db['database'],['x_cn','z_cn'],true),'Local fixtures only');
$schema=json_decode(file_get_contents($root.'/app/apps/aigc_llm/api_schema.json'),true,512,JSON_THROW_ON_ERROR);
$manifest=json_decode(file_get_contents($root.'/app/apps/aigc_llm/manifest.json'),true,512,JSON_THROW_ON_ERROR);
$install=file_get_contents($root.'/public/install/db/like.sql');
$upgrade='/upgrade/20261215_home_agent_api_registry.sql';
$repair=file_get_contents($root.$upgrade);
check($repair===file_get_contents($root.'/public'.$upgrade),'Upgrade paths diverged');
$expected=[];
foreach($schema['apis'] as $api){
    // Descriptions are API documentation, not columns in app_api.
    unset($api['description']);
    if(str_starts_with($api['api_path'],'app.aigc_llm.agent/'))$expected[$api['api_path']]=$api;
}
check(str_contains($install,"UPDATE `la_app` SET current_version='".$manifest['version']."',description='".$manifest['description']."' WHERE code='aigc_llm'"),'Stale Agent install version');
check(str_contains($install,json_encode($manifest,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)),'Stale Agent install manifest');
$start=strpos($repair,'INSERT IGNORE INTO `la_app_api`');
check($start!==false,'Missing repair SQL');
$statement=trim(substr($repair,$start));
check(substr_count($statement,';')===1 && substr_count($install,$statement)===1,'Install and repair must use the same insert');
$connection=Db::connect();
$connection->query('SELECT 1');
$pdo=$connection->getPdo();
$table='agent_api_fixture_'.bin2hex(random_bytes(6));
$pdo->exec("CREATE TEMPORARY TABLE `$table` LIKE `".$db['prefix']."app_api`");
$sql=str_replace('`la_app_api`',"`$table`",$statement);
$read=static fn()=>$pdo->query("SELECT * FROM `$table` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$pdo->exec($sql);
$rows=$read();
check(count($rows)===count($expected),'Wrong number of Agent routes');
foreach($rows as $row){
    $path=$row['api_path'];
    check(isset($expected[$path])&&$row['app_code']==='aigc_llm'&&(int)$row['status']===1,'Unexpected action '.$path);
    check(!array_diff_assoc($expected[$path],$row),'Wrong settings for '.$path);
    unset($expected[$path]);
}
check(!$expected,'Missing Agent routes');
$pdo->exec("UPDATE `$table` SET status=0 WHERE api_path='app.aigc_llm.agent/guide'");
$before=$read();
$pdo->exec($sql);
check($read()===$before,'Repeated repair changed an existing action or its status');
echo "PASS Agent installer and mirrored upgrade, ".count($rows)." actions, preserved existing status\n";
