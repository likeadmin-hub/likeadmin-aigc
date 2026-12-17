<?php
declare(strict_types=1);
use app\common\service\app\aigc_llm\agent\{AgentMediaTemplate,AgentTurn};

require dirname(__DIR__,2).'/vendor/autoload.php';
function checkTemplate(bool $ok): void { if (!$ok) throw new RuntimeException('Unexpected media template binding'); }
$first='of_'.str_repeat('a',32);
$last='of_'.str_repeat('b',32);
$slots=[['index'=>1,'file_id'=>$last],['index'=>0,'file_id'=>$first]];
$selection=['id'=>17,'revision'=>5,'slots'=>$slots];
checkTemplate(AgentTurn::normalize(['id'=>'video','template'=>$selection],false)['template']===$selection);
$recipe=['model_id'=>'film','duration'=>5,'market_sku_id'=>71,'generation_method'=>'start_end','advanced_params'=>['seed'=>13],
    'reference_assets'=>[['uri'=>'old-first.png','type'=>'image','role'=>'first_frame_image'],['uri'=>'old-last.png','role'=>'last_frame_image']]];
$assets=[['file_id'=>$first,'mime'=>'image/png','name'=>'替换后的首帧'],['file_id'=>$last,'mime'=>'image/jpeg','name'=>'尾帧']];
$snapshot=AgentMediaTemplate::snapshot('video',$recipe,$slots,$assets);
$p=AgentMediaTemplate::parameters($snapshot,'film',['duration'=>5]);
checkTemplate($p['market_sku_id']===71 && $p['advanced_params']['seed']===13 && $p['generation_method']==='start_end');
checkTemplate(array_column($p['reference_assets'],'uri')===[$first,$last]);
checkTemplate(array_column($p['reference_assets'],'role')===['first_frame_image','last_frame_image']);
checkTemplate(!isset(AgentMediaTemplate::parameters($snapshot,'film',['duration'=>10])['market_sku_id']));
checkTemplate(!isset(AgentMediaTemplate::parameters($snapshot,'new-model',['duration'=>10])['advanced_params']));
foreach ([
    fn()=>AgentMediaTemplate::snapshot('video',$recipe,$slots,[$assets[0]]),
    fn()=>AgentMediaTemplate::snapshot('video',$recipe,$slots,[array_replace($assets[0],['mime'=>'audio/mp3']),$assets[1]]),
    fn()=>AgentTurn::normalize(['id'=>'slides','template'=>$selection],true),
    fn()=>AgentMediaTemplate::selection(array_replace($selection,['slots'=>[$slots[0],$slots[0]]]),'video')
] as $invalid) {
    try { $invalid(); throw new RuntimeException('Invalid template accepted'); } catch (InvalidArgumentException) {}
}
echo "Agent media template binding passed\n";
