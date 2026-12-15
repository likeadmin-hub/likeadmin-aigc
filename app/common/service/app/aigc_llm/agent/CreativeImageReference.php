<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,CreativeAccess,CreativeOrder};
use InvalidArgumentException;

/**
 * Binding a selected original to the renderer and interpreting pixels are
 * different operations. Never send a file to the text planner on this path.
 * This class grants neither a tool permission nor permission to charge.
 */
final class CreativeImageReference
{
    public static function intent(array $prefs,string $content): string
    {
        if (!AgentPilot::orchestrated($prefs) || !AgentDialogueDecision::supports($prefs)
            || !empty($prefs['_pilot_limit']) || !empty($prefs['_guided'])
            || !empty($prefs['_topic']['reader']) || !empty($prefs['_creative_skill'])
            || !empty($prefs['_prior_plan']) || !empty($prefs['_subject_ids'])
            || (!empty($prefs['_turn']) && ($prefs['_turn']['output']??'')!=='aigc_image'
                && ($prefs['_turn']['id']??'')!=='chat')) return '';
        $text=CreativeAccess::unquoted($content);
        if (preg_match('/[?？]|(?:怎么|如何|如果|假设|是否|示例|例如|教程|为什么|能否|幻灯片|演示文稿|文档|脚本|画布)|\b(?:pptx?|slides?|how to|example|if|explain|why|can i)\b/iu',$text)) return '';
        if (preg_match('/(?:只|仅|单独)(?:想|要|需|需要)?(?:把|将)?[^，,。；;\n]{0,28}(?:改|更换|换|替换|修改|调整)(?:一下)?(?:这张|那张|刚才那张|上一张)?(?:(?:海报|图片|图)上?的?)?(?:标题|主标题|副标题|文字|(?:活动|开业|海报)?日期|活动时间)|(?:只|仅)(?:把|将)[^，,。；;\n]{0,24}(?:标题|文字|日期|活动时间)(?:改|换|替换|修改)|\bonly (?:change|replace|edit) (?:the )?(?:title|headline|text|(?:event )?date)\b/iu',$text)
            && !preg_match('/(?:不要|不用|别|不能|不想|不必|无需)(?:只|仅|改|修改)|(?:允许|可以|接受|同意).{0,6}(?:重绘|重画|重新生成)|(?:只|仅)(?:要|给|写|想看)(?:纯)?文[字案]|[写拟]个?标题/iu',$text)) {
            return 'exact';
        }
        $targets=$prefs['_deliverables']??[];
        if (count($targets)!==1 || ($targets[0]['tool']??'')!=='aigc_image' || ($targets[0]['count']??0)!==1) return '';
        $text=preg_replace('/(?:不必|不用|无需|不要)(?:再|先)?(?:解读|识别|分析|看图|读取|描述)/u','',$text);
        if (preg_match('/(?:分析|读图|看图|识别|写出|解读|描[述绘]|提取|还原|看一下|总结|比较|找出|一模一样|原样复制|一字不差|像素级)|(?:不|别|禁止|无需|忽略|不要)(?:用(?:作)?参考|使用|参考|引用|沿用|保留原图|再用|把这张|作为参考)|(?:忽略|不用|不要用).{0,12}(?:标志|参考|图片|原图|照片|logo)|\b(?:analyze|describe|read|compare|extract|ignore|without|do not|don.t)\b/iu',$text)) return '';
        if (CreativeOrder::reframe($text)) return 'reference';
        return preg_match('/(?:仅|只|就)?(?:用作|当作|作为|作)(?:制图|生图|创作|设计|风格|视觉)?参考(?:图|素材)?|(?:用|根据|基于|拿|沿用|参考)(?:这|那|刚才|上[一传]|选定|该|上面).{0,20}(?:标志|图|照片|logo).{0,12}(?:做|画|设计|制作|生成)|\b(?:as (?:a |the )?(?:visual )?reference|using (?:this|that|the previous) (?:image|logo|picture))\b/iu',$text)
            ? 'reference' : '';
    }

    /** A missing selection is not permission to substitute another original. */
    public static function resolve(array $run,array $prefs,array $context): array
    {
        $intent=self::intent($prefs,(string)$run['content']);
        if ($intent==='' || !empty($context['page_assets'])) return [];
        $assets=$context['focus_assets']??[];
        $focus=$context['focus']??[];
        $uploads=AgentStore::json($run['attachments']??[]);
        $images=array_values(array_filter($assets,static fn($a)=>str_starts_with($a['mime']??'','image/')));
        if ($intent==='exact') {
            if (count($images)!==1 || count($assets)!==1) return [];
            return ['reason'=>'flat_artwork','reply'=>'这张图的文字已和画面合成，无法单独替换文字并保证其他像素完全不变。可以在有文字图层的原稿中修改对应文字，或同意以原图为参考重新出图。重绘可能改变细节，也会产生制图费用。本次没有提交制图。'];
        }
        $file=$images[0]['file_id']??'';
        $current=($focus['source']??'')==='current_attachments';
        if (count($images)!==1 || count($assets)!==1 || !$file || ($focus['file_ids']??[])!==[$file]
            || ($current ? (count($uploads)!==1 || ($uploads[0]['file_id']??'')!==$file)
                : ($uploads || ($focus['source']??'')!=='generated_artifact'))) {
            return ['reason'=>'select_original','reply'=>'请从作品里选中要使用的那一张原图，或直接上传这张图片。确定原图后再继续制作。'];
        }
        $source=['file_id'=>$file,'source'=>$focus['source']];
        if (!$current) $source['artifact_id']=AgentContextService::originalImage($run,$file);
        return ['input'=>$source];
    }

    public static function recheck(array $run,array $prefs): void
    {
        $source=$prefs['_image_input']??null;
        if (!$source) return;
        $file=$source['file_id'];
        if (!AgentPilot::orchestrated($prefs) || !empty($prefs['_sequence'])) throw new InvalidArgumentException('参考图范围已改变，请重新选择。');
        if (($source['source']??'')==='generated_artifact') {
            if (empty(AgentStore::json($run['attachments'])) && AgentContextService::originalImage($run,$file)===($source['artifact_id']??0)) return;
        } elseif (($source['source']??'')==='current_attachments') {
            $uploads=AgentStore::json($run['attachments']);
            if (count($uploads)===1 && ($uploads[0]['file_id']??'')===$file
                && str_starts_with(AgentContextService::authorizedAsset($run,$file)['mime']??'','image/')) return;
        }
        throw new InvalidArgumentException('原图已变更或不可用，请重新选择。');
    }

    public static function bind(array $run,string $code,array $params): array
    {
        $prefs=AgentStore::json($run['preferences']??[]);
        $source=$prefs['_image_input']??null;
        if (!$source) return $params;
        if ($code!=='aigc_image' || !AgentPilot::orchestrated($prefs)
            || (isset($params['reference_images']) && $params['reference_images']!==[$source['file_id']])) {
            throw new InvalidArgumentException('参考图与本轮所选原图不一致，请重新选择。');
        }
        $params['reference_images']=[$source['file_id']];
        return $params;
    }
}
