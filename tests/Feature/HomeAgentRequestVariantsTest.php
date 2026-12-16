<?php
declare(strict_types=1);

use app\common\service\agent\{CreativeAccess,CreativeOrder,TurnInput};
use app\common\service\app\aigc_llm\agent\{CreativeProjectChoice as Choice,CreativeDelivery,AgentTurn};

require dirname(__DIR__,2).'/vendor/autoload.php';
$prefs=['_task_mode'=>'pilot','_decision_version'=>18,'mode'=>'auto','_ppt_client'=>true];
$errors=[];
foreach ([
    '帮我做一张开业海报。'=>'poster',
    '帮我做一张开业海报，再写两条小红书文案。'=>'poster copy2',
    '请做一张开业海报、一条 15 秒视频和两条小红书文案。'=>'poster video copy2',
    '帮我做一张海报，标题是“咖啡节”。'=>'poster',
    '帮我做一张海报，标题是“周末去哪里？”'=>'poster',
    '帮我做一张海报，标题是“装修方案”。'=>'poster',
    '帮我做一张海报，标题是“今天会下雨吗？”'=>'poster',
    '做 2 张竖版海报和 3 条小红书文案。'=>'poster2 copy3',
    '做两张海报，再发我三篇小红书笔记。'=>'poster2 copy3',
    '帮我做一张海报和两条朋友圈推广语。'=>'poster copy2',
    '请做 2 枚不同的 Logo，并分别配一句口号。'=>'logo2 copy2',
    '帮我做一张海报，用来宣传这个品牌，再写两段宣传文案。'=>'poster copy2',
    '先做一个 Logo，然后根据它做海报，再用海报制作 15 秒视频，最后写两条小红书文案。'=>'logo poster video copy2',
    '给我一个品牌名，再设计一个 Logo，用它做一张海报。'=>'name logo poster',
    '根据文字做一份 10 页 PPT，包含目标、方向和执行计划。'=>'slides',
    '把下面这段文字整理成 Word 文档和一份 8 页 PPT。'=>'document slides',
    '把主营业务整理成 PPT 和 Word。'=>'slides document',
    '做一张带标题的开业海报。'=>'poster',
    '帮我做三张产品主图，尺寸 1:1。'=>'image3',
    '做一份招商 PPT，配 3 张插画。'=>'slides',
    '先给我两个发布方向，不制作，后续再做海报和 15 秒视频。'=>'',
    '只写两条小红书文案，不要生成图片。'=>'',
    '不要只给建议，我要一张海报和一条视频。'=>'poster video',
    '先生成一张竖版海报，再用同一张海报做一条 15 秒视频。'=>'poster video',
    '做一张新店开业海报，不要视频。'=>'poster',
    '做一张新店开业海报，不要生成视频。'=>'poster',
    '做一张新店开业海报，别生成视频。'=>'poster',
    '要一张开业海报，配两句文案就行。'=>'poster copy2',
    '帮我做一份季度总结PPT和一个配套的演讲稿。'=>'slides script',
    '做三张图，分别是封面、海报和产品图。'=>'image3',
    '请生成一张海报和一条视频，海报和视频用同一个产品主视觉。'=>'poster video',
    '制作一张活动海报和一个短视频脚本，别真的做视频。'=>'poster script',
    '给我设计一套 VI，含标志、名片和一张竖版海报。'=>'logo business_card poster',
    '画两张产品插画，风格参考最近的海报，但不要改动原图。'=>'image2',
    '请帮忙设计一张开店海报。'=>'poster',
    '能帮我出一张开店海报吗？'=>'',
    '做一张海报和一份 Word 文档。'=>'poster document',
    '做一份 Word 再出一套 PPT，另做一张开业海报。'=>'document slides poster',
    '做一张海报，其他内容不变，只换掉店名。'=>'poster',
    '来一张竖版开业海报，再来两条朋友圈文案。'=>'poster copy2',
] as $text=>$expected) {
    CreativeDelivery::capture($prefs,$text);
    $actual=implode(' ',array_map(static fn($item)=>$item['kind'].($item['count']>1?$item['count']:''),$prefs['_deliverables']));
    $delivery=CreativeDelivery::review(['status'=>'success','content'=>$text],$prefs,null,[],[],[]);
    if ($expected!==$actual || $prefs['_requires_receipt']!==($expected!=='')
        || ($delivery['phase']??'')!==($expected===''?'':'incomplete')) {
        $errors[]=$text.' expected '.$expected.' got '.$actual.' '.($delivery['phase']??'no check');
    }
}
foreach ([
    '只做一张开业海报，PPT 以后再做。'=>['poster'],
    '做一张海报，宣传片下次再拍。'=>['poster'],
    '只做海报，PPT 和视频下次再做。'=>['poster'],
    '只做一张海报，下次再做 PPT。'=>['poster'],
    '先写两条文案，海报下次再做。'=>['copy'],
    'PPT 以后再做。'=>[],
] as $text=>$kinds) {
    CreativeDelivery::capture($prefs,$text);
    $guard=CreativeAccess::policy(TurnInput::fromEvents($text,null,''),true,false,'',false,targets:$prefs['_deliverables'],extended:true);
    $poster=in_array('poster',$kinds,true);
    if (array_column($prefs['_deliverables'],'kind')!==$kinds || $prefs['_requires_receipt']!==$poster
        || $guard->offers('presentation') || $guard->offers('aigc_video') || $guard->offers('aigc_image')!==$poster)
        $errors[]='deferred stage '.$text;
}
foreach (['先做一张海报，之后再做一份 PPT。','做完海报以后再做一份 PPT。'] as $text) {
    CreativeDelivery::capture($prefs,$text);
    if (array_column($prefs['_deliverables'],'kind')!==['poster','slides']) $errors[]='ordered stages '.$text;
}
foreach ([
    '沿用 B 版，做海报、宣传视频和 4 页招商 PPT，整单最多 10 算力。'=>['poster'=>1,'video'=>1,'slides'=>1],
    '沿用 B 版做一张开业海报和一份招商 PPT，暂时不要视频。'=>['poster'=>1,'slides'=>1],
    '只做一张标题为“明天天气？”的海报。'=>['poster'=>1],
    '做两张题为《选 C。再做 PPT》的开业海报。'=>['poster'=>2],
    '做一张海报，文案为“PPT 以后再做”，再做 1 份 PPT。'=>['poster'=>1,'slides'=>1],
    '宣传视频先不做，先给我一张海报和小红书文案。'=>['poster'=>1,'copy'=>1],
    '沿用 B 版，做一张开业海报和 2 条文案，最后做一份招商 PPT，不要新增配图。'=>['poster'=>1,'copy'=>2,'slides'=>1],
] as $text=>$items) {
    CreativeDelivery::capture($prefs,$text);
    if (array_column($prefs['_deliverables'],'count','kind')!==$items || !$prefs['_requires_receipt']) $errors[]='mixed scope '.$text;
}
// Document topics, source references and printed titles cannot turn a
// request for a file into an unverified successful text reply.
foreach ([
    '给我做一张开业海报，标题写“开业方案”。'=>'poster',
    '做一张海报，再给一个运营方案。'=>'poster',
    '做一张海报，标题为《预算与报价》'=>'poster',
    '帮我做一张海报，标题为：开业方案。'=>'poster',
    '做一张海报，标题是促销方案。'=>'poster',
    '做一份门店经营方案 PPT。'=>'slides',
    '做一份招商方案的PPT，四页。'=>'slides',
    '做一张海报，不要再给我方案了。'=>'poster',
    '直接出图，不要方案，给我一张开业海报。'=>'poster',
    '写一份品牌方案，导出 Word。'=>'document',
    '给我生成一份报价单 PPT。'=>'slides',
    '帮我做一份4页品牌方案演示文稿'=>'slides',
    '给我一份活动方案Word文档。'=>'document',
    '制作一张标题为“只看方案”的宣传海报。'=>'poster',
    '做一张海报，再把活动方案做成 PPT。'=>'poster slides',
    '把方案保存成 Word。'=>'document',
    '请制作一份以“广告预算”为题的四页 PPT'=>'slides',
    '根据这份门店活动方案，做一个 4 页的 PPT。'=>'slides',
    '请继续按原方案做一张海报。'=>'poster',
    '按之前的方案生成一张海报。'=>'poster',
    '请做一张标题写着“活动方案”的海报。'=>'poster',
] as $text=>$order) {
    CreativeDelivery::capture($prefs,$text);
    $kinds=array_column($prefs['_deliverables'],'kind');
    $review=CreativeDelivery::review(['status'=>'success','content'=>$text],$prefs,null,[],[],[]);
    if (!$prefs['_requires_receipt'] || $kinds!==explode(' ',$order) || ($review['phase']??'')!=='incomplete')
        $errors[]='file subject '.$text.' '.implode(' ',$kinds).' '.($review['phase']??'no receipt');
}
foreach ([
    '先看报价，给我做三张海报。',
    '做一张海报，先看方案。',
    '先给我方案，等确认后再做海报。',
    '只出方案，暂时不要交付文件。',
    '按原方案生成一张海报，先看报价。',
    '做一份招商方案 PPT，先给我看大纲。',
    '做一份活动方案 Word，只给我看提纲。',
    '请做一张海报，标题是开业方案，先给我看方案。',
    '只看 PPT 制作方案，等我确认后再做。',
    '做一份招商方案 PPT，先看方案。',
    '用旧方案做一张海报，不要提交任何任务。',
    '先给我看品牌方案，之后再决定要不要 PPT。',
] as $text) {
    CreativeDelivery::capture($prefs,$text);
    $input=TurnInput::fromEvents($text,null,'');
    $policy=CreativeAccess::policy($input,true,false,'',false,targets:$prefs['_deliverables'],extended:true);
    if ($prefs['_requires_receipt']) $errors[]='incorrect preview '.$text;
    foreach (CreativeAccess::clauses($text) as $clause) {
        if ($policy->authorized($clause)) $errors[]='preview granted execution '.$text;
    }
}
if (CreativeOrder::order('做一份门店经营方案 PPT。') || CreativeOrder::order('请做一张标题写着“活动方案”的海报。'))
    $errors[]='file metadata changed the execution grammar';
foreach (['先看海报方案，不要制作。','请设计一张海报，先看报价。','只想咨询如何生成海报？','做一张海报，只要大纲。'] as $text) {
    CreativeDelivery::capture($prefs,$text);
    if ($prefs['_requires_receipt']) $errors[]=$text.' preview marked as production';
}
if (CreativeOrder::order('沿用 B 版做一张海报') || CreativeOrder::order('先给我一张海报') || CreativeOrder::order('三张产品主图') || CreativeOrder::order('两句小红书文案')) $errors[]='display language broadened approval';
foreach ([
    '请保留已有成果，只补齐文案 × 2 / 视频 × 1。先给我看方案，不要提交生成任务。',
    '請保留已有成果，只補齊文案 × 2 / 影片 × 1。先讓我看方案，不要提交生成任務。',
    'Keep the existing work and add only Copy × 2 / Video × 1. Show me the plan first. Do not start generation.',
] as $text) {
    CreativeDelivery::capture($prefs,$text);
    $guard=CreativeAccess::policy(TurnInput::fromEvents($text,null,''),true,false,'',false,targets:$prefs['_deliverables'],extended:true);
    if (array_column($prefs['_deliverables'],'count','kind')!==['copy'=>2,'video'=>1]
        || $prefs['_requires_receipt'] || !$guard->draftOnly || $guard->canSubmit()) $errors[]='missing-only incorrect scope or authorization '.$text;
}
foreach (['视频 × 0','视频 × 2 / 未知 × 2','海报 × -1','幻灯片 × 2 / 内容'] as $bad) {
    if (CreativeOrder::requested('请保留已有成果，只补齐'.$bad.'。先给我看方案，不要提交生成任务。',true)) $errors[]='invalid missing list '.$bad;
}
$pin=['artifact'=>10194,'label'=>'B 版','selected_at'=>time(),'brand_version'=>3];
foreach ([
    '沿用 B 版，做一份招商 PPT。',
    '用 B 版做招商 PPT。',
    '沿用 B 版，做一份招商 PPT，不要新增配图。',
    '帮我做一份招商 PPT，沿用 B 版。',
    '沿用 B 版，做一份招商 PPT，其他不要改。',
    '使用 B 版，做一份招商 PPT。',
    '沿用 B 版，做一份招商 PPT，标题叫“为什么选我们？”',
    '沿用 B 版，做一份招商 PPT，先看方案。',
    '沿用 B 版，做一份招商 PPT，不要视频。',
    '请沿用 B 版，做一份招商 PPT。',
    '用上次的 B 版，做一份招商 PPT。',
    '沿用B版做一份招商PPT。',
] as $text) {
    $choice=Choice::request($text);
    if (!$choice || Choice::select($choice,[$pin],3)!==10194) $errors[]=$text.' missing version';
}
foreach (['沿用 B 版或 A 版，做一份招商 PPT。','用不存在的 A 版做招商 PPT。','沿用 A 版，做一份招商 PPT。',
    '沿用昨天选的 B，做一份招商 PPT。','做一份 PPT，沿用 B 版，沿用 A 版。'] as $text) {
    try {
        $choice=Choice::request($text);
        if ($choice) Choice::select($choice,[$pin],3);
        $errors[]=$text.' not returned for confirmation';
    } catch (InvalidArgumentException) {}
}
foreach (['做一份 PPT，不用 B 版。','不要沿用 B 版，制作 PPT。','如果沿用 B 版，做 PPT 好吗？',
    '做一份 PPT，标题为“沿用 B 版”。','沿用 B 版，不要做 PPT。','用 AI 做 PPT。','“沿用 B 版做 PPT”是个例子'] as $text) {
    if (Choice::request($text)!==null) $errors[]=$text.' unintended source';
}
if (AgentTurn::deckLimits('沿用 B 版，做一份招商 PPT，不要新增配图。',4,2)!==0
    || AgentTurn::counts('做一份招商 PPT，配 3 张插画。')[1]!==3) $errors[]='studio illustration count';
if ($errors) {
    echo implode("\n",$errors),"\n";
    exit(1);
}
echo "PASS 40 output requests, 21 file subjects and 12 preview controls, six postponements, two ordered requests, four previews, missing-only drafts in three locales, 12 named references, unavailable and negated versions, no extra artwork\n";
