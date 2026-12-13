<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** First-render compatibility for queued work across server code revisions. */
final class PptDraftReview
{
    public static function pending(array $project,array $options): bool
    {
        return isset($options['draft_review_attempt'])
            && $options['draft_review_attempt']===(int)$project['attempt']
            && $project['stage']==='render' && $project['status']==='success' && $project['phase']===''
            && !empty($project['source']) && empty($options['agent_turns']) && empty($options['edit_receipts']);
    }

    public static function apply(array $slides,string $source,array $options): array
    {
        $instructions=$options['instructions'] ?? '';
        $format=$options['page_format'] ?? '';
        if ($format===PptCatalogSlide::FORMAT) {
            if (!PptSourceExhibits::requested($instructions)) return $slides;
            foreach ($slides as &$page) {
                if (empty($page['presenton_layout']) || !empty($page['object_edits'])) continue;
                $page['presenton_layout']=PptSourceExhibits::standard($page['presenton_layout'],$source,$instructions);
            }
        } elseif ($format===PptSmartHtml::FORMAT) {
            $evidence=trim($source."\n".$instructions);
            foreach ($slides as $i=>&$page) {
                if (empty($page['html'])) continue;
                try {
                    $checked=PptSmartHtml::slide($page['html'],$i,$options,$evidence);
                    $page['html']=$checked['html'];
                    $page['title']=$checked['title'];
                } catch (PptSmartValidation) {
                    // A newer validator must never make an existing result unreadable.
                    continue;
                }
            }
        }
        return $slides;
    }
}
