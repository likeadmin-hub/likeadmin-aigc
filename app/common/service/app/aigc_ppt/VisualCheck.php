<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

final class VisualCheck
{
    public const BATCH=3;
    public const CHECK=<<<'TEXT'
你是演示设计审稿人。查看所附的实际排版预览，顺序和 pages 一致。预览字体与图表刻度可能有差异。objects 从底层到顶层排列，后一个图层在上。结合像素与几何检查再判断遮挡，不将底层色块误判为遮挡。先按 user_style 中用户的明确要求核对颜色、画面重心和图表形式，再判断听众能否第一眼找到结论，指出影响理解的具体对象。design_checks 是结构线索，不能代替实际画面。对照全稿方向和前后文，检查焦点、阅读路径、对比度、间距、裁切、重复构图、内容遮挡与整体节奏。只针对真实可见的问题修改。若图意不符等问题无法通过样式修正，请在 note 报告。禁止改文案、数据、对象顺序和图片。使用原 object_id，按 1280×720 像素给出绝对坐标。可同时移动多个元素，但不可引入覆盖或越界。允许字段为 box、fontSize、color、fill、bold、align、radius。无需改善时 changes 为空。当整体构图平庸、等分卡片堆砌、单调重复、缺乏明确焦点或空间关系需要推翻时，将对应 numbers 的实际页码加入 rebuild，指出应重新构思的内容关系，不对这些页做零碎修补。其余页面可选用 changes 微调。只输出 JSON {"rebuild":[],"note":"简短具体的问题与修改建议，语气用建议，不声称已执行","changes":[{"object_id":"...","set":{"box":[x,y,w,h]}}]}。用指定语言，不说已经执行了修改。
TEXT;
    public const VERIFY=<<<'TEXT'
对照 user_style 中的用户要求，只复核 numbers 列出的页面和本轮修改。未附上的页面可能正在单独重设计，不能因此拒绝本批。查看重新渲染的每张预览，与前次意见及变更核对。检查对比度、裁切、重叠、文字层级、图像配合和全稿一致性。只有整批修改解决了目标问题且没有引入新的可见问题才允许写回。只输出 JSON {"accept":true或false,"note":"用指定语言简述复核发现"}。不确定时拒绝，保留原稿。
TEXT;

    /** A lock is permission to inspect existing content, never to edit it. Preserve the
     * existing opt-out for user-written fields added during the original generation. */
    public static function access(array $slide): string
    {
        $readOnly=false;
        foreach ($slide['objects'] as $o) {
            if (array_diff((array)($o['manual_fields']??[]),['locked'])) return 'skip';
            if (!empty($o['locked'])||!empty($o['manual_fields'])) $readOnly=true;
        }
        return $readOnly?'read':'revise';
    }

    /** The old cursor could pass an invalid opinion without a corresponding proof.
     * Preserve successfully reviewed pages and give just the gaps one read-only pass. */
    public static function reopen(array &$c): void
    {
        $order=$c['agenda']['checks']??[];
        $offset=(int)($c['proof_offset']??0);
        if (!$order||$offset<1||$offset>count($order)) return;
        $reviewed=[];
        foreach ($c['audits']??[] as $audit)
            if (($audit['stage']??'')==='proof') foreach ($audit['pages']??[] as $n) $reviewed[$n]=true;
        $missing=$kept=[];
        foreach (array_slice($order,0,$offset) as $n) {
            if (isset($reviewed[$n])||isset($c['proof_retry'][$n])) $kept[]=$n;
            else {
                $missing[]=$n;
                $c['proof_retry'][$n]=true;
            }
        }
        if (!$missing) return;
        $c['agenda']['checks']=array_merge($kept,array_slice($order,$offset),$missing);
        $c['proof_offset']=count($kept);
        $c['agenda']['version']=1+($c['agenda']['version']??0);
    }

    /** An invalid paid response may be retried once. That pass consumes the verification
     * slot. Never add a third call, expand a budget or treat a bad receipt as an audit. */
    public static function retryOpinion(array &$c,array $pages,int $offset,int $round): bool
    {
        if (!$pages||$round!==1||!empty($c['reflow'])) return false;
        foreach ($pages as $page) if (isset($c['proof_retry'][$page])) return false;
        foreach ($pages as $page) $c['proof_retry'][$page]=true;
        $c['proof_offset']=$offset;
        return true;
    }

    /** Proof of the original and verification of a proposed change are
     * independent. A missing verdict never approves a candidate. */
    public static function pending(array &$c,array $numbers): void
    {
        foreach ($numbers as $n) if (is_int($n)&&$n>0&&isset($c['generated'][$n-1])) {
            $c['pending_verification'][$n]=$n;
        }
    }

    public static function interrupt(array &$c): void
    {
        self::pending($c,$c['draft_review']['numbers']??[]);
        $pages=$c['agenda']['deferred']??[];
        foreach (array_merge($c['reflow']??[],array_keys($c['agenda']['review_queue']??[])) as $id) {
            $index=array_search($id,$c['generated']??[],true);
            if ($index!==false) $pages[]=$index+1;
        }
        if (isset($c['agenda'])) {
            $c['agenda']['deferred']=array_values(array_unique($pages));
            $c['agenda']['review_queue']=[];
        } else {
            // Older jobs may have an outstanding comparison without a planner agenda.
            self::pending($c,$pages);
        }
        unset($c['draft_review'],$c['reflow'],$c['candidates'],$c['accepted'],$c['art_feedback']);
    }

    public static function revise(array $slides,array $changes): array
    {
        $eligible=[];
        foreach ($slides as $s) foreach ($s['objects'] as $o) {
            if (empty($o['locked'])&&empty($o['manual_fields'])) $eligible[$o['object_id']]=$o;
        }
        $safe=[];
        foreach (array_slice($changes,0,50) as $patch) {
            $id=$patch['object_id']??null;
            if (!is_string($id)||!isset($eligible[$id])) continue;
            $kind=$eligible[$id]['kind'];
            $set=[];
            foreach ((array)($patch['set']??[]) as $field=>$value) {
                $ok=match($field) {
                    'box'=>is_array($value)&&array_is_list($value)&&count($value)===4&&count(array_filter($value,'is_numeric'))===4
                        &&min($value)>=0&&$value[2]>=1&&$value[3]>=1&&$value[0]+$value[2]<=1280&&$value[1]+$value[3]<=720,
                    'color'=>$kind==='text'&&Deck::color($value,'')!=='',
                    'fill'=>$kind==='shape'&&Deck::color($value,'')!=='',
                    'fontSize'=>$kind==='text'&&is_numeric($value)&&$value>=14&&$value<=240,
                    'bold'=>$kind==='text'&&is_bool($value),
                    'align'=>$kind==='text'&&in_array($value,['left','center','right'],true),
                    'radius'=>$kind==='shape'&&is_numeric($value)&&$value>=0&&$value<=640,
                    default=>false
                };
                if ($ok&&(!isset($eligible[$id][$field])||$eligible[$id][$field]!=$value)) $set[$field]=$value;
            }
            if ($set) $safe[]=['object_id'=>$id,'set'=>$set];
        }
        if (!$safe) return [];
        $doc=Deck::EMPTY;$doc['slides']=$slides;
        $ids=[];
        foreach ($slides as $s) $ids=array_merge($ids,array_column($s['objects'],'asset_id'));
        $result=Deck::propose($doc,$safe,array_column($slides,'slide_id'),[],$ids);
        $next=$result['document']['slides'];
        foreach ($next as $i=>$s) {
            if (array_diff(ArtDirection::inspect($s),ArtDirection::inspect($slides[$i]))) return [];
        }
        return $result['operations']?['slides'=>$next,'changes'=>$result['operations']]:[];
    }

    public static function pages(array $slides): array
    {
        return array_map(static function($s) {
            return ['background'=>$s['background'],'warnings'=>array_merge(ArtDirection::inspect($s),Composition::signals($s)),
                'objects'=>array_map(static fn($o)=>array_diff_key($o,array_flip(['asset_id','manual_fields','source','crop'])),$s['objects'])];
        },$slides);
    }
}
