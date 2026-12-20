<?php
/** Included by the disposable MySQL runner after it verifies its database UUID. */
use app\common\service\app\aigc_word\{Templates,WordTurn};
use app\common\service\app\{AppAccessService,AppRegistryService,DefaultAppService};
use think\facade\Db;
use app\common\service\app\aigc_ppt\SlideTemplates;

foreach (['system_menu','system_role_menu','aigc_llm_agent_artifact'] as $table) {
    if (!preg_match('~^CREATE TABLE(?: IF NOT EXISTS)? `la_'.$table.'`\s*\(.*?^\)\s*ENGINE\s*=\s*InnoDB\b[^;]*;~msi',$schema,$match)) throw new RuntimeException('missing '.$table);
    $pdo->exec($match[0]);
}
// Upgraded sites can still have the retired per-user template archive.
$pdo->exec("CREATE TABLE la_aigc_ppt_template (id BIGINT PRIMARY KEY,tenant_id INT,user_id INT,definition TEXT)");
$pdo->exec("INSERT INTO la_aigc_ppt_template VALUES(1,9101,7,'archived')");
$upgrade = file_get_contents(root_path().'upgrade/20261218_aigc_word.sql');
$pdo->exec($upgrade);
$pdo->exec(file_get_contents(root_path().'upgrade/20261218_tenant_document_templates.sql'));
AppRegistryService::installFromLocal('aigc_word');
check(!Db::name('system_menu')->where('app_code','aigc_word')->count() && !Db::name('app_api')->where(['app_code'=>'aigc_word','scene'=>'platform_admin'])->count(),'tenant-only administration');
check(AppAccessService::tenantCanUse(9101,'aigc_word',false),'default access after update');
check(count(Templates::catalogue(9102))===2,'built-ins on independent tenant');
$source = base_path().'apps/aigc_word/templates/holiday-v1.docx';
$private = Templates::upload(9101,'公司专用',$source);
check(Templates::upload(9101,'公司专用',$source)['key']===$private['key'],'idempotent upload');
check(count(Templates::catalogue(9101))===3 && count(Templates::catalogue(9102))===2,'tenant catalogue isolation');
try {Templates::one(9102,$private['key']);check(false,'cross tenant template');} catch (InvalidArgumentException) {check(true,'scope enforced');}
$tmp = tempnam(sys_get_temp_dir(),'word-test-');
$xml = static function($file,$name) {$z=new ZipArchive();$z->open($file);try{return $z->getFromName($name);}finally{$z->close();}};
try {
    $a=WordTurn::fill($private+['values'=>[]],['通知正文'=>'请于 10 月 1 日放假','落款日期'=>'10 月 1 日','值班安排'=>"一组\n二组"],'放假安排');
    Templates::render(9101,$private['key'],$tmp,$a['values']);
    $v1=$xml($tmp,'word/document.xml');
    $b=WordTurn::fill($a,['落款日期'=>'10 月 2 日'],'放假安排');
    Templates::render(9101,$private['key'],$tmp,$b['values']);
    $v2=$xml($tmp,'word/document.xml');
    check(str_replace('>10 月 2 日<','>10 月 1 日<',$v2)===$v1 && $v1!==$v2,'only signature date changed');
    check(str_contains($v2,'<w:tbl>') && str_contains($v2,'<w:br/>') && !str_contains($v2,'{{'),'editable table and multiline field');
    check($xml($tmp,'word/header1.xml')===$xml($source,'word/header1.xml'),'unchanged header');
    copy($source,$tmp);
    $z=new ZipArchive();$z->open($tmp);
    $z->addFromString('word/document.xml',str_replace('{{落款日期}}','{{落款</w:t></w:r><w:r><w:t>日期}}',$z->getFromName('word/document.xml')));$z->close();
    $replacement=Templates::upload(9101,'公司专用',$tmp);
    check($replacement['revision']===2 && count(Templates::catalogue(9101))===3,'replace without duplicate published template');
    Templates::render(9101,$replacement['key'],$tmp,['落款日期'=>'跨文字段']);
    check(str_contains($xml($tmp,'word/document.xml'),'跨文字段'),'field split over runs');
    try{Templates::withdraw(9102,$replacement['key']);check(false,'other tenant withdrew');}catch(InvalidArgumentException){}
    Templates::withdraw(9101,$replacement['key']);
    check(count(Templates::catalogue(9101))===2,'withdraw private template');
    Templates::render(9101,$private['key'],$tmp,$a['values']);
    check($xml($tmp,'word/document.xml')===$v1,'historical template immutable');
    Templates::render(9102,'minutes-v1',$tmp,['会议决定'=>'通过年度计划']);
    check(str_contains($xml($tmp,'word/document.xml'),'通过年度计划'),'minutes delivered');
} finally {unlink($tmp);}
Db::name('tenant_app')->where(['tenant_id'=>9101,'app_code'=>'aigc_word'])->update(['shelf_status'=>'off']);
$pdo->exec($upgrade);
$pdo->exec(file_get_contents(root_path().'upgrade/20261218_tenant_document_templates.sql'));
AppRegistryService::installFromLocal('aigc_word');
check(!AppAccessService::tenantCanUse(9101,'aigc_word',false),'upgrade preserved shelf state');
check(AppAccessService::tenantCanUse(9102,'aigc_word',false),'neighbour tenant open');
check(count(Templates::catalogue(9101,true))===3 && Templates::one(9101,$private['key'],true)['revision']===1,'upgrade preserved catalogue and archived revisions');
$custom=Templates::save(9101,'holiday-v1','本站放假通知',null);
check(!$custom['builtin'] && Templates::one(9101,'holiday-v1')['name']==='本站放假通知','rename bundled Word in tenant');
$custom=Templates::save(9101,'holiday-v1','本站通知',base_path().'apps/aigc_word/templates/minutes-v1.docx');
check($custom['revision']===2 && count(Templates::catalogue(9101))===2 && in_array('会议决定',$custom['fields'],true),'replace bundled Word source without duplicates');
check(Templates::one(9102,'holiday-v1')['name']==='放假通知','neighbour has original Word');
Templates::status(9101,$custom['key'],'deleted');
check(count(Templates::catalogue(9101,true))===2 && Templates::one(9101,$custom['key'],true)['revision']===2,'delete Word only from tenant catalogue');
$pdo->exec(file_get_contents(root_path().'upgrade/20261218_tenant_document_templates.sql'));
check(count(Templates::catalogue(9101))===1,'upgrade does not resurrect deleted builtin');
check(Db::name('aigc_ppt_template')->where('id',1)->value('definition')==='archived','legacy private PPT archive preserved');
$slides=SlideTemplates::catalogue(9101);
check(count($slides)===4 && $slides[0]['key']==='profile@1','four PPT defaults');
SlideTemplates::change(9101,['id'=>'profile','revision'=>1,'name'=>'本公司介绍','style'=>'paper','fields'=>['0:1'=>'本公司的资料']]);
$slide=SlideTemplates::select(9101,'profile@2');
$draft=['slides'=>[['objects'=>[['kind'=>'shape'],['kind'=>'text','name'=>'slot:副标题','text'=>'以前']]]]];
check(SlideTemplates::apply($draft,$slide['fields'])['slides'][0]['objects'][1]['text']==='本公司的资料' && $slide['style']==='paper','PPT revision uses tenant design and fields');
check(SlideTemplates::select(9102,'profile@1')['name']==='公司介绍','PPT defaults isolated');
try { SlideTemplates::select(9101,'profile@1'); check(false,'stale PPT'); } catch (InvalidArgumentException) {check(true,'stale PPT blocked');}
SlideTemplates::change(9101,['name'=>'新模板','style'=>'moss']);
$extra=SlideTemplates::catalogue(9101)[4];
check(count(SlideTemplates::catalogue(9101,builtinOnly:true))===3,'guest catalogue excludes private and overridden slide content');
try {SlideTemplates::select(9102,$extra['key']);check(false,'cross tenant PPT');} catch (InvalidArgumentException) {check(true,'PPT private');}
SlideTemplates::change(9101,['id'=>$extra['id'],'revision'=>1,'state'=>'withdrawn'],true);
check(count(SlideTemplates::catalogue(9101))===4 && count(SlideTemplates::catalogue(9101,true))===5,'PPT withdraw');
SlideTemplates::change(9101,['id'=>$extra['id'],'revision'=>2,'state'=>'published'],true);
SlideTemplates::change(9101,['id'=>$extra['id'],'revision'=>3,'state'=>'deleted'],true);
check(count(SlideTemplates::catalogue(9101,true))===4,'PPT republish and delete');

Db::name('tenant')->insert(['id'=>9103,'name'=>'new','sn'=>'word_new','create_time'=>time()]);
DefaultAppService::syncTenantDefaults(9103);
check(AppAccessService::tenantCanUse(9103,'aigc_word',false) && count(Templates::catalogue(9103))===2,'new tenant defaults');
if ($failures) throw new RuntimeException(implode(', ',$failures));
echo "Word integration: $checks checks passed\n";
