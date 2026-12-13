<?php
declare(strict_types=1);

require dirname(__DIR__,2).'/vendor/autoload.php';
use app\common\service\app\aigc_ppt\PptConversation;

$check=static function(bool $test): void {
    if (!$test) throw new RuntimeException('Conversation isolation failed');
};
$project=['id'=>12,'source'=>'旧材料'];
$history=[['user'=>'旧记录'],['conversation_id'=>'a1','user'=>'新记录']];
$req=PptConversation::request($history,12,['conversation_id'=>'','documents'=>[['name'=>'指标.tsv','text'=>"项目\t成本"]]]);
$check(strlen($req['conversation_id'])===24);
[$local,$options]=PptConversation::context($project,['agent_turns'=>$history,'agent_request'=>$req],'agent_turns');
$check($local['source']==="指标.tsv\n项目\t成本\n\n旧材料" && !$options['agent_turns'] && $project['source']==='旧材料');
$check(PptConversation::turns($history,12,'12')===[$history[0]]);
$check(PptConversation::remove($history,12,'a1')===[$history[0]]);
$check(PptConversation::remove($history,12,'12')===[$history[1]]);
foreach ([['conversation_id'=>'x'],['documents'=>[['file_id'=>'outside']]],['documents'=>[['name'=>'x','text'=>str_repeat('1',30001)]]]] as $invalid) {
    try { PptConversation::request($history,12,$invalid); $check(false); } catch(InvalidArgumentException) {}
}
echo "Project and stage-scoped conversations passed\n";
