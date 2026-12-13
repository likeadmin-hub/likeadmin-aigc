<?php

declare(strict_types=1);

require dirname(__DIR__,2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\PptOutlineAgent;

function expectOutline(bool $ok,string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$pages=[
    ['title'=>'年度安排','summary'=>'项目进展','layout'=>'cover'],
    ['title'=>'培训','summary'=>'安排培训','layout'=>'list'],
    ['title'=>'归档','summary'=>'整理资料','layout'=>'list'],
];
$run=static function(string $text,array $actions,array $extra=[],int $limit=5,array $response=[]) use ($pages) {
    $options=$extra+['agent_request'=>['page'=>1,'page_limit'=>$limit,'message'=>$text],'language'=>'Chinese','include_title'=>true];
    $project=['id'=>76,'tenant_id'=>7,'user_id'=>8,'model'=>'fixture','source'=>"安排培训\n整理资料\n检查记录\n清点物资"];
    $calls=0;
    $result=PptOutlineAgent::run($project,$options,$pages,static function(array $p) use ($actions,$response,&$calls) {
        ++$calls;
        expectOutline($p['action_code']==='ppt_edit_agent' && $p['business_id']===76 && $p['model_selection']==='fixture'
            && $p['_disable_transient_retry'] && $p['_disable_model_fallback'],'Use one existing edit receipt and the selected model.');
        $tools=[];
        foreach ($actions as $id=>[$name,$index,$content]) {
            $arguments=compact('index');
            if ($content!==null) $arguments['content']=$content;
            $tools[]=['id'=>'test-'.$id,'type'=>'function','function'=>['name'=>$name,'arguments'=>json_encode($arguments)]];
        }
        return $response+['tool_calls'=>$tools,'content'=>'已完成'];
    });
    expectOutline($calls===1,'Do not issue a second assistant request.');
    return $result;
};
$add=['addOutline',null,"## 清点\n清点物资"];
$update=['updateOutline',1,"## 检查\n检查记录"];
$delete=['deleteOutline',1,null];
$reply=$run('新增一页清点',[$add]);
expectOutline(array_column($reply['outline'],'title')===['年度安排','培训','归档','清点'] && $reply['tools']===['addOutline'],'Append at null.');
$reply=$run('在第2页前插入一页，并将第2页改为检查',[
    ['addOutline',1,"## 清点\n清点物资"],['updateOutline',2,"## 检查\n检查记录"],
]);
expectOutline(array_column($reply['outline'],'title')===['年度安排','清点','检查','归档'],'Preserve scope across insertions.');
$reply=$run('删除第2页和第3页',[$delete,$delete]);
expectOutline($reply['outline']===[$pages[0]],'Deletion must track original indices.');
$reply=$run('修改第2页和第3页',[$update,['updateOutline',2,"## 清点\n清点物资"]]);
expectOutline($reply['outline'][0]===$pages[0] && $reply['outline'][1]['summary']==='检查记录'
    && $reply['outline'][2]['summary']==='清点物资','Target multiple requested outline items.');
$reply=$run('精简大纲',[]);
expectOutline($reply['outline']===$pages && $reply['message']==='本轮未修改大纲。','Do not report success without a tool.');
foreach ([
    ['不要删除第2页',[$delete]],
    ['删除第2页的图表',[$delete]],
    ['删除第2页',[$delete,$delete]],
    ['删除第2页',[$delete,$update]],
    ['只修改第2页',[$update,['updateOutline',2,"## 清点\n清点物资"]]],
    ['修改本页',[['updateOutline',1,"## 培训\n参加人数达到789人。"]]],
    ['新增一页',[$add],[],3],
    ['新增一页',[$add],['requested_toc_total'=>4],4],
    ['修改本页',[$update],[],5,['billing'=>['billing_status'=>'settlement_pending']]],
    ['修改本页',[$update],[],5,['finish_reason'=>'length']],
] as $bad) {
    try {
        $run(...$bad);
        throw new RuntimeException('Expected outline rollback for '.$bad[0]);
    } catch (InvalidArgumentException) {}
}
$project=['id'=>76,'tenant_id'=>7,'user_id'=>8,'model'=>'fixture','source'=>"整理资料\n检查记录\n清点物资"];
$options=['agent_request'=>['page'=>1,'page_limit'=>5,'message'=>'修改第2页和第3页']];
$step=0;
$multi=PptOutlineAgent::run($project,$options,$pages,static function($p) use (&$step) {
    $history=$p['messages'];
    if ($step>0) expectOutline(end($history)['role']==='tool','Pass the prior result to the next model turn.');
    if ($step===2) return ['content'=>'修改完成','finish_reason'=>'stop'];
    ++$step;
    return ['finish_reason'=>'tool_calls','tool_calls'=>[['id'=>'call-'.$step,'type'=>'function','function'=>[
        'name'=>'updateOutline','arguments'=>json_encode(['index'=>$step,'content'=>$step===1 ? "## 检查\n检查记录" : "## 清点\n清点物资"])]]],
        'usage'=>['provider_reported'=>true,'token_fields'=>['valid'=>true,'output'=>true],'completion_tokens'=>31]];
});
expectOutline(array_column($multi['outline'],'title')===['年度安排','检查','清点'] && $multi['usage']['completion_tokens']===62,
    'Multi-round edits and usage must include each settled tool result once.');
$legacy=PptOutlineAgent::run($project,$options,$pages,static function($p) {
    expectOutline(!isset($p['tools']) && $p['response_format']['type']==='json_object','JSON transport leaked tool arguments.');
    return ['content'=>json_encode(['actions'=>[
        ['name'=>'updateOutline','arguments'=>['index'=>1,'content'=>"## 检查\n检查记录"]],
        ['name'=>'updateOutline','arguments'=>['index'=>2,'content'=>"## 清点\n清点物资"]],
    ]])];
},false);
expectOutline($legacy['outline']===$multi['outline'],'Both transports should produce identical validated edits.');
echo "Outline tool scope, page limits, numbering, settlement and atomic changes passed.\n";
