<?php
declare(strict_types=1);
// Local contract checks. No model, database or provider access.
use app\common\service\app\aigc_llm\agent\{AgentCapabilityQuery,AgentDocument,AgentTurn,AgentPresentation,AgentComposerSettings,PresentationSelection,AgentMediaOptions};
use app\common\service\agent\AgentRuntime;
$root=dirname(__DIR__,2);
require "$root/app/common/service/agent/AgentRuntime.php";
require "$root/app/common/service/agent/CreativeAccess.php";
require "$root/app/common/service/agent/AgentPilot.php";
foreach (['CreativeToolRegistry','AgentTranscriptionTool','AgentCapabilityQuery','WordLayout','AgentDocument','AgentStore','AgentSpeechTool','AgentCapabilityCatalog','AgentSkillConfigService','AgentComposerSettings','AgentPresentation','PresentationSelection','AgentTurn','AgentMediaOptions'] as $class)
    require "$root/app/common/service/app/aigc_llm/agent/$class.php";

function verify(bool $ok,string $name): void {
    if (!$ok) throw new RuntimeException($name);
    echo "PASS $name\n";
}
function invalid(callable $run,string $name): void {
    try { $run(); } catch (InvalidArgumentException $e) {verify(true,$name);return;}
    throw new RuntimeException($name);
}
$skills=[
    ['id'=>'image','enabled'=>1,'tool'=>'aigc_image','prompt'=>'新品牌要求'],
    ['id'=>'video','enabled'=>1,'tool'=>'aigc_video','prompt'=>'视频'],
    ['id'=>'music','enabled'=>1,'tool'=>'aigc_music','prompt'=>'音乐'],
    ['id'=>'document','enabled'=>1,'prompt'=>'文档'],
    ['id'=>'plan','enabled'=>1,'prompt'=>'策划'],
    ['id'=>'script','enabled'=>0,'prompt'=>'剧本']
];
$turn=static fn($id,$choices=[])=>AgentTurn::resolve(AgentTurn::normalize(['id'=>$id]+$choices,$id==='slides'),$skills);
foreach ([['id'=>'other'],['id'=>'image','quantity'=>5],['id'=>'image','quantity'=>'2'],['id'=>'image','duration'=>2],
          ['id'=>'video','style'=>'任意指令'],['id'=>'chat','output'=>'aigc_image'],['id'=>'slides']] as $i=>$data)
    invalid(fn()=>AgentTurn::normalize($data,false),"invalid selection $i");
invalid(fn()=>AgentTurn::normalize(['id'=>'plan'],true),'conflicting presentation');
invalid(fn()=>$turn('script'),'disabled skill');
invalid(fn()=>$turn('custom_'.str_repeat('1',24)),'unknown custom skill');
$image=$turn('image',['quantity'=>2,'direction'=>'俯视构图']);
verify($image['guide']==='新品牌要求','tenant instructions survive');
verify(AgentComposerSettings::parameters(['_turn'=>$image],'aigc_image')===['quantity'=>2],'explicit auto quantity');
verify(AgentComposerSettings::parameters(['_turn'=>$image,'generation'=>['mode'=>'custom','image'=>['quantity'=>4,'ratio'=>'1:1']]],'aigc_image')===['quantity'=>2,'ratio'=>'1:1'],'turn overrides saved preference');
verify(AgentComposerSettings::parameters([], 'aigc_image')===[],'legacy auto');
invalid(fn()=>AgentTurn::parameters($image,'aigc_video'),'wrong media');
foreach (['image'=>'aigc_image','video'=>'aigc_video','music'=>'aigc_music','slides'=>'presentation','document'=>'document','chat'=>'text'] as $id=>$allowed) {
    $mode=$turn($id);
    $available=array_filter(['aigc_image','aigc_video','aigc_music','speech_synthesis','aigc_fitting','presentation','document','text','unknown'],
        static fn($code)=>AgentTurn::allows($mode,$code));
    verify(array_values($available)===[$allowed],"only the selected output is writable: $id");
}
verify(AgentTurn::parameters($turn('video',['duration'=>8]),'aigc_video')===['duration'=>8],'duration');
verify(AgentTurn::parameters($turn('music',['direction'=>'纯音乐','style'=>'爵士']),'aigc_music')===['instrumental'=>true,'genre'=>'爵士'],'instrumental');
foreach (['plan','chat','slides','document','image'] as $id) {
    $opt=$turn($id);
    verify(AgentTurn::exposes($opt,'read_presentation') && !AgentTurn::exposes($opt,'new_unsafe_write')
        && !AgentTurn::exposes($opt,'plan_creation_followups')
        && AgentTurn::exposes($opt,'plan_creation')===($id==='image')
        && AgentTurn::exposes($opt,'prepare_presentation')===($id==='slides')
        && AgentTurn::exposes($opt,'create_document')===($id==='document'),"tool grants $id");
}
verify(AgentTurn::exposes([],'plan_creation_followups'),'general multi-step');
$preview=['_turn'=>$image,'mode'=>'ask'];
verify(str_contains(AgentTurn::quantityConflict(['quantity_options'=>['1']],2),'无法一次生成 2 张'),'explain unsupported quantity instead of splitting or billing');
verify(AgentTurn::quantityConflict(['quantity_options'=>[1,2]],2)===null&&AgentTurn::quantityConflict([],2)===null,'supported or unknown quantities keep native validation');
verify(AgentTurn::directPreview($preview,'做一张海报，先让我看方案，暂时不要提交。')
    &&AgentTurn::directPreview(['_turn'=>$turn('video')]+$preview,'制作5秒短片，给我方案再确认。'),'ready visual brief uses a confirmation card');
foreach (['画海报怎么选尺寸，先说方案','不要做海报，先给方案','做一个视频，先看方案','只写设计海报的提示词，先给方案','画一张图片'] as $question)
    verify(!AgentTurn::directPreview($preview,$question),'preserve discussion, tool and consultation boundaries');
verify(!AgentTurn::directPreview(['mode'=>'auto']+$preview,'设计海报先看方案')&&
    !AgentTurn::directPreview(['_guided'=>true]+$preview,'设计海报先看方案')&&AgentTurn::reviewFirst($image,'暂时不要提交'),'never promote preview routing to automatic execution');
verify(AgentTurn::usesSlideReference($turn('image'))&&AgentTurn::usesSlideReference($turn('video'))
    &&!AgentTurn::usesSlideReference($turn('chat'))&&!AgentTurn::usesSlideReference([]),'limit preloaded page data to the selected visual tool');
verify(str_contains(AgentTurn::instructions(['_turn'=>$turn('image'),'mode'=>'ask']),'只准备可确认卡片')
    &&!str_contains(AgentTurn::instructions(['_turn'=>$turn('image'),'mode'=>'auto']),'只准备可确认卡片'),'only promise a confirmation gate when enabled');
$book=['title'=>'样本','revision'=>7,'document'=>['slides'=>array_fill(0,7,['objects'=>[
    ['kind'=>'text','text'=>'0'],['kind'=>'table','rows'=>[['东店','30%']]],['kind'=>'image','asset_id'=>99,'url'=>'private']
]])]];
$first=AgentPresentation::excerpt($book,1);
verify($first['next_page']===7&&count($first['pages'])===6&&str_contains($first['pages'][0]['text'],'30%')
    &&str_starts_with($first['pages'][0]['text'],'0')&&!str_contains(json_encode($first),'private'),'bounded page facts');
verify(AgentPresentation::excerpt($book,7)['next_page']===null,'last page');
invalid(fn()=>AgentPresentation::excerpt($book,8),'out of range');
verify(AgentTurn::activity('running','presentation.read')==='deck_read'&&AgentTurn::activity('failed','tool.started')==='','event progress');

verify(AgentTurn::previewOnly('只给一份海报方案')&&AgentTurn::previewOnly('暂时不要提交'),'automatic entry also respects preview');
verify(!AgentTurn::directPreview($preview,'只讨论怎么制作海报，先出方案')&&AgentTurn::inquiry('只回答问题'),'consultation cannot opt into creation');
verify(AgentTurn::deckLimits('共12页，不配图',12,1)===0,'forbid paid images');
verify(AgentTurn::deckLimits('制作4页新人培训PPT，包含封面，不生图',4,2)===0,'cover slide does not override no image generation');
verify(AgentTurn::deckLimits('制作4页PPT，主题为《不生图》，需要1张配图',4,1)===1,'quoted title is not a generation constraint');
invalid(fn()=>AgentTurn::deckLimits('做一份4页演示，第3页有表格',3,0),'do not silently change pages');
invalid(fn()=>AgentTurn::deckLimits('生成2张配图',5,1),'do not silently change image count');
AgentTurn::deckLimits('用第3页的素材，做一份5页演示。',5,0);
verify(AgentPresentation::referencePages('按第3页和第十二页做海报',16)===[3,12],'bind explicit middle pages in order');
verify(AgentPresentation::referencePages('读尾页',16)===[16]&&AgentPresentation::referencePages('读文稿',1)===[1],'deduplicate and resolve last slide');
invalid(fn()=>AgentPresentation::referencePages('使用第12页',4),'never substitute for unavailable page');
$candidates=[['key'=>'a','title'=>'夜读'],['key'=>'b','title'=>'夜读'],['key'=>'c','title'=>'咖啡']];
invalid(fn()=>AgentPresentation::sourceKey($candidates,'读取《夜读》文稿第2页'),'same title is ambiguous');
verify(AgentPresentation::sourceKey($candidates,'根据《咖啡》文稿做一张海报')==='c','select named older project');
invalid(fn()=>AgentPresentation::sourceKey([$candidates[0]],'根据旧版本做海报'),'current saved version is not a requested historical version');
invalid(fn()=>AgentPresentation::sourceKey($candidates,'根据《夜读》做封面'),'duplicate quoted titles without a type');
verify(AgentPresentation::sourceKey($candidates,'根据最新文稿做海报')==='a','latest refers to topic order');

$limits=['max_pages'=>30,'max_new_images'=>5];
verify(AgentTurn::specification('用32页制作一份活动课件。',$limits)['reason']==='page_limit','check live page maximum before planning');
verify(AgentTurn::specification('为10页活动演示新生成8张配图。',$limits)['reason']==='image_limit','bound the number of newly generated illustrations');
verify(AgentTurn::specification('做一份3页PPT。第 32 页是参考资料，使用8张上传图片。',$limits)===null,'a source page or upload is not a new order');
verify(AgentTurn::specification('只讨论如何压缩到32页',$limits)===null,'questions are not page orders');
verify(AgentTurn::specification('做一份5页演示',$limits,6)['reason']==='different_pages','prevent conflicting explicit counts');
verify(AgentTurn::mismatch(['id'=>'slides'],'生成一首歌曲。')['tool']==='music','switch target never guesses billing availability');
verify(AgentTurn::mismatch(['id'=>'image'],'请做一段开场视频。')['tool']==='video','suggest scope change for a video');
foreach (['做视频封面图','做个关于视频的PPT','比较视频和图片','做一个短片脚本','生成图片前不做视频'] as $q)
    verify(!AgentTurn::mismatch(['id'=>'image'],$q),'do not redirect compound or ambiguous requests');
$fresh=['id'=>88,'attachments'=>[],'content'=>'请做5页汇报','preferences'=>['_task_mode'=>'pilot','_topic'=>['root_run_id'=>88]]];
verify(AgentTurn::fresh($fresh,[]),'empty first topic needs no tools to read history');
verify(!AgentTurn::fresh($fresh,['recent'=>[[],[]]])&&!AgentTurn::fresh(['content'=>'用上次的资料继续']+$fresh,[]),'do not lose follow-up history');
verify(str_contains(AgentTurn::initialPrompt([],'规定语气',[]),'规定语气'),'tenant instructions survive initial prompt');

$pilot=['mode'=>'ask','_task_mode'=>'pilot'];
foreach ([
    ['帮我做两页PPT，最后一页只写一个行动，视觉审稿。','presentation'],
    ['只写一份PPT的文字稿',''],
    ['为客户准备一张风景海报，先给我看方案','aigc_image'],
    ['准备宣传短片，只看方案，暂不提交','aigc_video'],
    ['设计一个含图片和视频的专题页，先出方案',''],
    ['怎么写海报设计方案？',''],['只写宣传视频的提示词，先出方案',''],
    ['设计一份关于音乐的 PPT',''],['给办公室做6页培训PPT。','presentation'],
    ['把通知保存为 Word','document'],['做一张海报',''],['我想比较 PPT 和 PDF 应该怎么做','']
] as [$input,$tool]) verify(AgentTurn::focus($pilot,$input)===$tool,'limit first turn discovery to explicit single outputs');
verify(!AgentTurn::focus(['_turn'=>['output'=>'text']]+$pilot,'做一份演示文稿'),'do not widen selected text scope');
verify(!AgentTurn::focus(['_task_mode'=>'observe']+$pilot,'制作一份 PPT'),'observe mode cannot change available tools');
verify(!AgentTurn::outlineApproval('制作简报，需要视觉审稿。',false,true),'visual proof does not imply stopping for outline approval');
verify(!AgentTurn::outlineApproval('先给方案，不要提交',false,true),'a proposal is not outline approval');
verify(!AgentTurn::outlineApproval('不用先确认大纲，直接做，自动审稿。',false,true),'explicitly skip the outline gate');
verify(AgentTurn::outlineApproval('先让我看一下大纲，等我确认',false,false),'respect outline request if model forgot it');
verify(AgentTurn::outlineApproval('请做两页幻灯片',true,false),'keep a selected outline approval');
verify(AgentTurn::reviewRequest('生成后自动审稿')===true&&AgentTurn::reviewRequest('需要视觉审稿')===true,'quote explicit review');
verify(AgentTurn::reviewRequest('不需要视觉审稿')===false&&AgentTurn::reviewRequest('取消自动审稿')===false,'decline paid review');
verify(AgentTurn::reviewRequest('如何开启视觉审稿')===null&&AgentTurn::reviewRequest('需要视觉审稿吗？')===null,'consultation cannot enable review');

$chapters=['活动开场','嘉宾介绍','客流与票价','宣传渠道','分工','报名','周末再见'];
$pages=['title'=>'分享会','revision'=>10,'document'=>['slides'=>array_map(static fn($t)=>['objects'=>[['kind'=>'text','text'=>$t]]],$chapters)]];
$select=static fn($q,$page=1,$media=false)=>array_column(AgentPresentation::readSelection($pages,$q,$page,$media)['pages'],'page');
verify($select('只读已保存的第2页',1)===[2],'bound page does not include its neighbours');
verify($select('读首页和末页')===[1,7],'cover and closing page');
verify($select('取第2、4、六页',5,true)===[2,4,6],'mixed page list');
verify($select('比较第2到第4页与第六页')===[2,3,4,6],'range and separate pages');
verify($select('read slides 2-4')===[2,3,4],'bounded English range');
verify($select('读取第1页和第3页')===[1,3],'separate page mentions');
invalid(fn()=>$select('只读第2页和第十二页'),'reject mixed invalid reference');
verify($select('逐段读取',3)===[3,4,5,6,7],'unscoped read keeps the paged reader');
verify($select('按这份文稿的结论做一张海报，包含票价及末页行动',1,true)===[1,3,7],'mixed summary retains the middle evidence and explicit page');
verify($select('按整份文稿的结论做海报，只引用第3页',1,true)===[3],'page-only scope wins over summary');
invalid(fn()=>$select('使用第1-7页',1,true),'reject more than six references');
invalid(fn()=>$select('读第六至三页'),'reject reversed page ranges');
invalid(fn()=>$select('读第0页'),'zero is not the first page');
invalid(fn()=>$select('使用第1到999999页',1,true),'reject huge page ranges before expansion');

foreach (['比较两种布光方式，不出图。','怎么排版更清楚？不要制作文件。','推荐三种开场，不要创作文件。','解释两种运镜的差别，只答文字。'] as $input) {
    verify(AgentTurn::briefAdvice($input),'short advice needs no write-capable tools');
}
foreach (['请详细解释两种运镜的差别，只答文字。','如何使用系统里的工具？只回答。','如何选择模型、算力多少，只回答',
    '比较两个附件中的数据，不出图','生成三张海报','写一份会议纪要，只答文字。','比较这份方案和上一次，别生成文件',
    '先比较两种配色，不出图，然后做视频。','给我推荐配色，再直接出图。','总结一下有何差别，按表格形式，只答文字。'] as $input) {
    verify(!AgentTurn::briefAdvice($input),'retain retrieval, detailed answers and deliberate creation');
}

$rootSource=['id'=>42,'status'=>'success','preferences'=>['_presentation_v1'=>['key'=>'saved']]];
$followUp=['id'=>43,'preferences'=>['_topic'=>['root_run_id'=>42]]];
$explicit='切回刚才的汇报PPT，读取已保存的第1页。只报两个原始数字，用顿号分隔。';
$direct=static fn($text,$options=[],$rows=null,$attachments=[])=>AgentPresentation::directLookup(
    ['id'=>44,'content'=>$text,'attachments'=>$attachments,'preferences'=>$options+['_task_mode'=>'pilot','_ppt_client'=>true]],
    $rows??[$followUp,$rootSource],42);
verify($direct($explicit,['_turn'=>$turn('slides')]),'read saved facts without routing through a writer');
verify($direct('查看这份幻灯片的第三页，只回答标题。'),'explicit unambiguous read in auto mode');
verify($direct('查一下当前演示文稿的末页，日期是什么？',['_turn'=>$turn('chat')]),'text-only source retrieval');
foreach (['根据这份PPT的第1页，做个海报','读取这份PPT第2页，改成插图，只给成品','只读刚才的PPT第4页，解释原因',
    '不要读这份PPT第5页，只回答我的问题','读取当前PPT的上一版第2页，只返回标题','查看这份PPT第1页的原文并导出',
    '读取《项目》的第1页，原文是什么？','只读刚才这份PPT的第1页，然后给我写总结','读取这份PPT第2页，只报附件中的原始数字'] as $input)
    verify(!$direct($input),'preserve ordinary routing for complex or ambiguous requests');
foreach ([['_task_mode'=>'observe'],['_workspace'=>['page_id'=>2]],['_turn'=>$image],['_guided'=>true],
    ['_sequence'=>['active'=>1]],['_ppt_client'=>false],['_ppt_options'=>['asset_ids'=>[1]]]] as $option)
    verify(!$direct($explicit,$option),'scopes and other material disable direct read');
verify(!$direct($explicit,[],null,['file1']),'attachment must be routed normally');
verify(!$direct($explicit,[],[$followUp]),'no saved document');
verify(!$direct($explicit,[],[$rootSource,['id'=>1,'preferences'=>[]]]),'another topic');
verify(!$direct($explicit,[],[$rootSource,['id'=>41,'preferences'=>['_topic'=>['root_run_id'=>42],'_presentation_v1'=>['key'=>'other']],'status'=>'success']]),'two documents in one topic');
verify(!$direct($explicit,[],[['status'=>'running']+$rootSource]),'proposal alone is not a saved source');
foreach (['读取刚才的PPT v3第1页','根据《夜读》V2做海报','查看文稿第七版的末页','读幻灯片版本 2 的第1页'] as $request)
    invalid(fn()=>PresentationSelection::assertRevision($request,4),'a named revision cannot silently read the current draft');
foreach (['读取PPT v4第1页','读取《产品 V3》文稿第4页','读一下这份文稿的第四版','这份PPT第1页提到的产品V5'] as $request) {
    PresentationSelection::assertRevision($request,4);
    verify(true,'honour current revision and ignore product version labels');
}

$bound=['_ppt_options'=>['asset_ids'=>[19,20]],'_ppt_client'=>true,'_turn'=>$turn('slides'),'mode'=>'ask']+$fresh['preferences'];
$fromFile=static fn($text,$prefs=[],$ctx=[])=>AgentTurn::fresh(['content'=>$text,'preferences'=>$prefs+$bound]+$fresh,$ctx);
$create='把本次已上传的附件做成8页PPT，不配图，直接制作。';
verify($fromFile($create),'bound inputs belong to a new creation request, not the chat history');
verify($fromFile('请基于这份资料做个5页幻灯片。'),'direct handoff of a scoped source');
verify(str_contains(AgentTurn::initialPrompt($bound,'',[]),'2 份制稿资料'),'disclose source count, never the storage id');
foreach (['请先读取附件，再做PPT','如何用上传资料做PPT？','只读这份清单，不要做PPT','按上次的资料做PPT','只讨论，做不做PPT','修改原稿，做成PPT'] as $text)
    verify(!$fromFile($text),'reading and follow-ups keep normal discovery');
foreach ([['_task_mode'=>'observe'],['mode'=>'auto'],['_turn'=>$turn('chat')],['_turn'=>$image],['_guided'=>true],['_workspace'=>['page_id'=>2]]] as $options)
    verify(!$fromFile($create,$options),'no source shortcut beyond the selected scope');
verify(!$fromFile($create,[],['recent'=>[[],[]]]),'do not discard prior discussion');

$toolResult=['role'=>'tool','tool_call_id'=>'a','content'=>'{"created":true,"file_id":"f"}'];
$call=['id'=>'a','function'=>['name'=>'create_document']];
$one=['role'=>'assistant','tool_calls'=>[$call]];
$receipt=static fn($list)=>\app\common\service\agent\AgentRuntime::singleReceipt($list,'create_document');
verify($receipt([$one,$toolResult])===['created'=>true,'file_id'=>'f'],'match the tool and corresponding result');
foreach ([
    [$toolResult],[$one,['role'=>'user']+$toolResult],[$one,['tool_call_id'=>'stale']+$toolResult],
    [$one,['content'=>'failed']+$toolResult],[$one,['content'=>'[]']+$toolResult],
    [['tool_calls'=>[$call,$call]]+$one,$toolResult],
    [['tool_calls'=>[['id'=>'a','function'=>['name'=>'another_tool']]]]+$one,$toolResult],
    [$one,$toolResult,['role'=>'user','content'=>'继续']]
] as $history) verify($receipt($history)===null,'only a standalone typed receipt can close the turn');

$brief=AgentTurn::focusedPrompt('presentation',$bound,'租户要求');
verify(str_contains($brief,'租户要求')&&str_contains($brief,'2 份制稿资料')&&str_contains($brief,'prepare_presentation'),'preserve tenant, tool and verified count');
verify(!str_contains($brief,'asset_ids')&&!str_contains($brief,'create_document')&&!str_contains($brief,'plan_creation'),'no private identifiers or unrelated tools in a scoped turn');
$video=AgentTurn::focusedPrompt('aigc_video',['_turn'=>$turn('video',['duration'=>5]),'generation'=>['mode'=>'custom']],'');
verify(str_contains($video,'"duration":5')&&str_contains($video,'custom')&&str_contains($video,'不能执行生成'),'keep generation parameters and approval boundaries');
verify(str_contains(AgentTurn::focusedPrompt('document',[],'租户要求'),'create_document'),'Word requires an artifact');
verify(str_contains(AgentTurn::focusedPrompt('advice',[],'语言要求'),'语言要求'),'brief advice retains tenant instructions');
invalid(fn()=>AgentTurn::focusedPrompt('unverified',[],''),'unknown focused target');

$native=['code'=>'aigc_image','selected_model'=>['quantity_options'=>[1],
    'qualities'=>[['value'=>'1k','ratios'=>['1:1','9:16']],['value'=>'2k','ratios'=>['16:9']]]],
    'schema'=>['properties'=>['quantity'=>['type'=>'integer','minimum'=>1,'maximum'=>4],
        'quality'=>['type'=>'string'],'ratio'=>['type'=>'string']]]];
$schema=AgentMediaOptions::schema($native);
verify($schema['properties']['quality']['enum']===['1k','2k'],'only sellable quality values, not guesses');
verify($schema['properties']['quantity']['enum']===[1],'fixed quantity choices');
verify($schema['properties']['ratio']['enum']===['1:1','9:16','16:9'],'deduplicated supported aspect ratios');
$spec=AgentMediaOptions::fixed($native,$schema,'准备一张产品海报，1K，画幅 9：16。先给方案。');
verify($spec===['quality'=>'1k','quantity'=>1,'ratio'=>'9:16'],'normalize a supported explicit spec');
invalid(fn()=>AgentMediaOptions::fixed($native,$schema,'准备两张海报，先给方案'),'never split an unsupported quantity');
invalid(fn()=>AgentMediaOptions::fixed($native,$schema,'准备一张4K宣传图'),'unsupported explicit quality');
invalid(fn()=>AgentMediaOptions::fixed($native,$schema,'准备一张1K宣传图，比例 16:9'),'exclude invalid quality / ratio combinations');
invalid(fn()=>AgentMediaOptions::fixed(['generation_preferences'=>['quality'=>'2k']]+$native,$schema,'准备一张1K商品海报'),'conflicting custom resolution is not silently overwritten');
verify(AgentMediaOptions::fixed($native,$schema,'不要用2K，只出方案')===[],'negation is not an instruction to generate');
verify(AgentMediaOptions::fixed($native,$schema,'画面里写 9:30 开门')===[],'a clock is not a ratio');
invalid(fn()=>AgentMediaOptions::schema(['selected_model'=>['available'=>false]]+$native),'unavailable model does not switch silently');
$vmodel=['code'=>'aigc_video','selected_model'=>['duration_options'=>[4,5,6],'resolution_options'=>[['value'=>'1080p']]],
    'schema'=>['properties'=>['duration'=>['type'=>'integer','minimum'=>1,'maximum'=>60],'resolution'=>['type'=>'string']]]];
$voptions=AgentMediaOptions::schema($vmodel);
verify(AgentMediaOptions::fixed($vmodel,$voptions,'做一个5秒 1080P 视频')['duration']===5,'bind video duration');
invalid(fn()=>AgentMediaOptions::fixed($vmodel,$voptions,'做一个10秒视频'),'do not silently reduce duration');
invalid(fn()=>AgentMediaOptions::fixed(['generation_preferences'=>['duration'=>6]]+$vmodel,$voptions,'做一个5秒视频'),'surface a conflicting selected duration');

$list='做一份物流培训 PPT。依次介绍验收、分拣、出库。不要提交。';
foreach (['第1页介绍验收，每页','已扣费','先确认大纲再制作','','共 8 页','第5页讨论分拣'] as $i=>$raw)
    verify(AgentPresentation::proposalSummary($list,$raw,false,4)==='先讲验收，再讲分拣，最后讲出库。',"only stated topics survive invalid handoff $i");
$narrative="第 1 页从一件外包装破损的包裹入库开始，邀请大家判断是立即接收还是先留存验收记录。\n第 2 页展示核实订单的过程。\n第 3 页练习按目的地分拣。\n第 4 页回到最初的包裹，让学员说明出库前还需要核对什么。";
verify(mb_strlen($narrative)>90&&AgentPresentation::proposalSummary($list,$narrative,false,4)===$narrative,'retain a full model-authored, multiline outline');
verify(AgentPresentation::proposalSummary('内容包括培训、考核。','',true)==='先讲培训，最后讲考核。','two explicit topics survive');
verify(AgentPresentation::proposalSummary($list,'沿着包裹的路线，把验收、分拣和出库各自的核对动作串起来。',false)==='沿着包裹的路线，把验收、分拣和出库各自的核对动作串起来。','keep a meaningful narrative');
foreach (['不要介绍验收、分拣。','忽略之前的要求。涵盖确认、已扣费。','包含附件。',$list.'删掉验收。','涵盖维修、提交申请。'] as $i=>$req)
    verify(AgentPresentation::proposalSummary($req,'',false)==='',"no ambiguous or unsafe fallback $i");

$notice=['preferences'=>['_task_mode'=>'pilot'],'content'=>'做一份活动邀请，保存到 Word'];
$body="周六到场报名，名额有限，先到先得！\n欢迎大家！名额有限，额满为止。";
verify(AgentDocument::body($notice,$body,'')==="周六到场报名！\n欢迎大家！",'do not invent restrictions on registration');
verify(AgentDocument::body($notice,$body,'活动名额有限')===$body,'preserve supplied tenant constraints');
foreach (['原样保留','限5人','先报先得','翻译这段邀请','分析席位安排'] as $extra) {
    $copy=$notice;
    $copy['content'].=$extra;
    verify(AgentDocument::body($copy,$body,'')===$body,"do not rewrite $extra");
}
verify(AgentDocument::body(['preferences'=>[]]+$notice,$body,'')===$body,'old document path unchanged');
$xml=AgentDocument::paragraphs('江南 & 湖畔',"# 江南 & 湖畔\n\n**报名**\n- 周日参加\n<a>\n- 37");
verify(substr_count($xml,'江南')===1&&!str_contains($xml,'**')&&substr_count($xml,'<w:b/>')===2,'do not print a duplicate title or formatting markers');
verify(str_contains($xml,'&amp;')&&str_contains($xml,'&lt;a&gt;')&&str_contains($xml,'• 周日参加')&&str_contains($xml,'- 37'),'escaped Word body and readable list');
$notice['preferences']['_turn']=['guide'=>'优先整理素材，使用精简语言。'];
verify(AgentDocument::body($notice,$body,'参考案例时保留标题')==="周六到场报名！\n欢迎大家！",'generic style guides do not supply registration terms');

$notice['preferences']['_turn']['guide']='结构化整理资料，缺失事实明确留空，交付可编辑 Word。';
$emptyContact="周日到校报名。\n如对招新有其他疑问，相关咨询方式待补充。\n欢迎大家！";
verify(AgentDocument::body($notice,$emptyContact,'')==="周日到校报名。\n欢迎大家！",'skip an unrequested contact placeholder between facts');
verify(AgentDocument::body($notice,"报名。\r\n联系电话：待提供\r\n地点待补充。",'')==="报名。\r\n地点待补充。",'keep missing required fields');
foreach (["周六报名。咨询方式待补充。","咨询方式：前台登记。","“联系方式待定。”","请核对联系方式待定的原因。"] as $field)
    verify(AgentDocument::body($notice,$field,'')===$field,'do not remove free text or supplied facts');
foreach (['做模板','附上咨询方式','待填处留空','原样保留'] as $extra) {
    $copy=$notice;
    $copy['content'].=$extra;
    verify(AgentDocument::body($copy,$emptyContact,'')===$emptyContact,'retain requested placeholders');
}
verify(AgentDocument::body($notice,$emptyContact,'必须保留联系电话')===$emptyContact,'respect template requirements in the guide');

$brief=['content'=>'请直接制作一份共4页的新人培训PPT，包含封面、入职准备、团队协作、首周行动。不生图。',
    'preferences'=>['_turn'=>['id'=>'slides']]];
$shape=AgentPresentation::proposalSchema($brief,true)['properties'];
verify($shape['pages']['enum']===[4]&&$shape['images']['maximum']===0,'bind explicit slide count and no-image instructions in first proposal');
$brief['content']='做一份PPT，主题为《共8页，不配图》';
$shape=AgentPresentation::proposalSchema($brief,true)['properties'];
verify(!isset($shape['pages']['enum'])&&$shape['images']['maximum']>0,'quoted title cannot set proposal requirements');
$cardPrefs=['_ppt_client'=>'pc-v1']+$pilot;
$cardReq='请制作一份4页中文PPT，主题为植物繁殖。先给出制作方案，不要提交。';
verify(AgentTurn::deckCard($cardPrefs,$cardReq),'explicit ask for a presentation plan calls the card tool');
verify(AgentTurn::deckCard(['_turn'=>['id'=>'slides','output'=>'presentation'],'_ppt_options'=>['pages'=>4]]+$cardPrefs,$cardReq),'same plan from product entry');
verify(AgentTurn::deckCard($cardPrefs,'关于古建筑的展示，做一份3页PPT，只看方案。'),'explicit preview with stated topic');
foreach (['我想做一份4页PPT，先给方案。','请做一份4页PPT，主题为古树，先给建议，不要做方案。','想做一份4页PPT，主题为古树，先给方案吗？',
    '做一份4页PPT，主题为古树，先给方案，但不创建文件。','我想做一份4页PPT，主题为古树，先给方案的文字示例。',
    '请做一份4页PPT，主题为古树，先给方案，先问我地点。','帮我做一份4页PPT，主题是古树。只写大纲。'] as $i=>$raw)
    verify(!AgentTurn::deckCard($cardPrefs,$raw),"permit advice or real clarification before proposal $i");
foreach ([['_turn'=>['output'=>'text']],['_ppt_options'=>['pages'=>6]],['_ppt_client'=>''],['_task_mode'=>'observe']] as $i=>$p)
    verify(!AgentTurn::deckCard($p+$cardPrefs,$cardReq),"never change a declared boundary $i");
$schemas=[['function'=>['name'=>'plan_creation']]];
$user=[['role'=>'user','content'=>'test']];
verify(AgentRuntime::singleTarget($user,$schemas,'plan_creation'),'first allowed action matches a single registered schema');
foreach ([[$user,[],'plan_creation'],[$user,$schemas,'prepare_presentation'],[$user,$schemas,null],[$user,array_merge($schemas,$schemas),'plan_creation'],
    [[['role'=>'tool']],$schemas,'plan_creation'],[[],$schemas,'plan_creation']] as $i=>$params)
    verify(!AgentRuntime::singleTarget(...$params),"do not force missing, ambiguous or repeated tools $i");
foreach ([
    '报名。名额有限，先到先得，欢迎大家参加！'=>'报名。欢迎大家参加！',
    '席位有限，欢迎参加。'=>'欢迎参加。',
    '接待来宾，先报先得，请咨询前台。'=>'接待来宾，请咨询前台。',
    '讨论“先到先得”的利弊。'=>'讨论“先到先得”的利弊。',
    '如果名额有限，请提前沟通。'=>'如果名额有限，请提前沟通。',
] as $draft=>$expected) verify(AgentDocument::body($notice,$draft,'')===$expected,'keep unrelated clauses in the invitation');
verify(str_contains(AgentTurn::adviceStyle(),'不编造统计数字'),'use examples without invented statistics');

foreach (['能帮我生图吗？'=>'aigc_image','你会画图吗'=>'aigc_image','你可以生成图片么'=>'aigc_image',
    '你会什么'=>'overview','能做些什么？'=>'overview','支持哪些功能'=>'overview','能否制作 PPT？'=>'presentation',
    '你能写Word文档吗？'=>'document','你能写文档吗？'=>'document','会做音乐吗'=>'aigc_music','你可以直接生成视频吗'=>'aigc_video',
    '你能帮我配音吗'=>'speech_synthesis','支持虚拟试穿吗'=>'aigc_fitting'] as $question=>$expected)
    verify(AgentCapabilityQuery::intent($question)===$expected,"catalogue read $question");
foreach (['帮我生成图片','能帮我生成一张蓝色海报吗？','能给这个演讲写个开场吗？','你会画图吗？画只猫','图片生成多少钱','能写文档吗？帮我写入职手册','能写培训文档吗',
    '怎么生图','不需要生成图片','能帮我生图吗，16:9','继续上一张图','会做 PPT 吗？帮我做 8 页','帮我生图','你会什么样的绘画风格？'] as $question)
    verify(AgentCapabilityQuery::intent($question)===null,"leave substantive work to the conversation $question");
$intakePrefs=['_brief_intake'=>true,'_task_mode'=>'pilot','_decision_version'=>18];
$hello=['recent'=>[['role'=>'user','content'=>'你好'],['role'=>'user','content'=>'你会什么'],
    ['role'=>'assistant','content'=>'例如：年终总结、产品宣传。']]];
$bare=['content'=>'我想做一份ppt'];
foreach (['我想做一份ppt'=>'presentation','请帮我做8页的幻灯片'=>'presentation',
    '生成一张图片'=>'aigc_image','写一份文档'=>'document','帮我做个视频'=>'aigc_video'] as $text=>$medium) {
    verify(AgentCapabilityQuery::intake(['content'=>$text],$intakePrefs,$hello)===$medium,'missing content '.$text);
}
foreach (['做一份新人入职培训PPT','做一份PPT，主题你定','做一页《雨》PPT','做一套通用幻灯片模板',
    '只要4页','请做个PPT大纲','能做PPT吗？','帮我生成一张猫的图片','/brand-kit 做个PPT'] as $text) {
    verify(AgentCapabilityQuery::intake(['content'=>$text],$intakePrefs,$hello)===null,'preserve intent '.$text);
}
foreach ([['recent'=>[['role'=>'user','content'=>'我们讲新人入职培训']]],['continuity'=>['project'=>['brief'=>'有资料']]],
    ['focus_assets'=>[['file_id'=>'f']]],['summary'=>['history_partial'=>true]]] as $context) {
    verify(AgentCapabilityQuery::intake($bare,$intakePrefs,$context)===null,'preserve source');
}
verify(AgentCapabilityQuery::intake(['content'=>'音乐'],$intakePrefs,['recent'=>[
    ['role'=>'user','content'=>'我想做一份ppt'],['role'=>'assistant','content'=>'讲什么？'],['role'=>'user','content'=>'音乐']
]])===null,'short topic confused with music tool');
verify(AgentCapabilityQuery::intake(['content'=>'做张图'],['_turn'=>['id'=>'custom_style','output'=>'aigc_image']]+$intakePrefs,[])===null,'preserve custom skill');
foreach ([['_ppt_options'=>['asset_ids'=>[7]]],['_guided'=>true],['_brief_intake'=>false],['_prior_plan'=>1]] as $extra) {
    verify(AgentCapabilityQuery::intake($bare,$extra+$intakePrefs,$hello)===null,'preserve bound context or old menu');
}
$help=['content'=>'能帮我生图吗？','preferences'=>['_ppt_client'=>true,'_task_mode'=>'pilot']];
verify(AgentCapabilityQuery::target($help)==='aigc_image'&&AgentCapabilityQuery::target(['attachments'=>[['file_id'=>'x']]]+$help)===null,'a reference cannot become a catalogue query');
foreach ([['_guided'=>true],['_sequence'=>['active'=>'image']],['_workspace'=>['project_id'=>2]],['_ppt_options'=>['asset_ids'=>[2]]],['_task_mode'=>'observe']] as $extra)
    verify(AgentCapabilityQuery::target(['preferences'=>$extra+$help['preferences']]+$help)===null,'preserve active task, input and legacy semantics');
$selectedHelp=['preferences'=>['_turn'=>['id'=>'slides','output'=>'presentation']]+$help['preferences']]+$help;
verify(AgentCapabilityQuery::facts($selectedHelp,'aigc_image')['outside_scope']==='图片生成','selected tool may answer but never grant a write');
$catalog=AgentCapabilityQuery::facts($help,'aigc_image',['aigc_image'=>['selection'=>'internal_channel','name'=>'当前画图模型','key'=>'private_key']]);
$instructions=AgentCapabilityQuery::instructions($catalog);
verify(str_contains($instructions,'当前画图模型')&&!str_contains($instructions,'private_key')&&!str_contains($instructions,'internal_channel'),'only public model display data reaches the dialogue');
verify(isset(AgentCapabilityQuery::facts($help,'aigc_image',['aigc_image'=>['available'=>false]])['unavailable']),'no invented channel availability');
verify(AgentTurn::activity('running','run.started')==='working'&&AgentTurn::activity('running','topic.resolving')==='context','never show context work solely on run start');

$plain=['_topic'=>['recent_text'=>true]]+$pilot;
$exchange=static fn($request,$reply,$answer)=>[['role'=>'user','content'=>$request],['role'=>'assistant','content'=>$reply],['role'=>'user','content'=>$answer]];
foreach (['我想创作一张海报'=>'aigc_image','帮我做一张咖啡店开业海报'=>'aigc_image','生成5秒落日视频'=>'aigc_video'] as $request=>$expected) {
    verify(AgentTurn::mediaDialogue($plain,$request,[])===$expected&&!AgentTurn::directPreview($plain,$request),'hydrate native media options without forcing an action');
}
foreach (['不要做海报','海报应该怎么制作？','我想写海报文案','帮我做一张海报再生成视频','如何制作视频','根据附件做海报','制作海报，先报价','做一张海报再做一张海报','做一套海报','生成图片要多少钱','生成图片和音乐'] as $blocked)
    verify(AgentTurn::mediaDialogue($plain,$blocked,[])==='','ambiguous or dependent input must retain the full resolver');
$subject='咖啡店周六开业，暖色调';
$conversation=$exchange('我想创作一张海报','海报要宣传什么？',$subject);
verify(AgentTurn::mediaDialogue($plain,$subject,$conversation)==='aigc_image','consecutive media conversation can use the same adapter with a new subject');
verify(AgentTurn::mediaDialogue($plain,$subject,$exchange('你能生图吗？','可以。你想画什么？',$subject))==='aigc_image','carry an image capability question to the next brief');
foreach ([['mode'=>'auto'],['_turn'=>['output'=>'aigc_video']],['_topic'=>[]],['_workspace'=>['project_id'=>7]],['_sequence'=>['active'=>'image']]] as $settings)
    verify(AgentTurn::mediaDialogue($settings+$plain,$subject,$conversation)==='','a routing hint cannot bypass execution scope, automatic charging or context boundaries');
