<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** The quote and the worker must agree on which calls a checkpoint can still make. */
final class TaskModelPolicy
{
    private const GENERATING=['queued','brief','plan','direct','compose'];
    private const CHANGED='模型或计费配置已变化，请重新试算';

    public static function stage(string $action,array $previous): string
    {
        if ($action==='retry') {
            $c=$previous['context']??[];
            $stage=$c['resume']??(isset($c['plan'])?'compose':'queued');
            if (($previous['state']??'')==='paused') {
                $stage=match($stage) { 'jury'=>'reflow','verify'=>'proof',default=>$stage };
            }
            return match($stage) { 'await_answer'=>'brief','await_plan'=>'plan',default=>$stage };
        }
        return match($action) {
            'create','outline'=>'queued',
            'assist','collaborate','ask_live'=>'assist',
            'redesign'=>'reflow','review'=>'review','edit_image','insert_image'=>'illustrate',
            default=>throw new InvalidArgumentException('试算操作无效')
        };
    }

    public static function preparedStage(array $p,array $brief,array $c,?array &$copy=null): string
    {
        if (!empty($c['replan'])) return 'plan';
        if (!empty($c['active_update'])) return 'brief';
        if (empty($p['auto_pages'])&&($copy=WorkPlan::supplied($brief['prompt'],(int)$p['pages']))!==null) {
            return 'direct';
        }
        if (!empty($p['brief_confirmed'])) return 'plan';
        return CreativeDirection::direct($brief,$p)?'plan':'brief';
    }

    /** Once the art direction is known, price only outstanding slots and unlaid pages needing new art. */
    private static function imageCounts(array $p,string $stage,array $c): ?array
    {
        if (!empty($p['no_art'])||!empty($c['skip_images'])) return [];
        if ($stage!=='compose'&&$stage!=='illustrate') return null;
        $counts=array_count_values(array_column($c['slots']??[],'role'));
        if ($stage==='compose') {
            if (!isset($c['design']['scenes'])) return null; // Legacy planner.
            foreach ($c['design']['scenes'] as $page=>$scene) {
                if ($page<=($c['cursor']??0)||!empty($scene['asset'])) continue;
                $role=$page==1&&isset($p['models']['cover'])?'cover':'image';
                $counts[$role]=1+($counts[$role]??0);
            }
        }
        if (array_diff(array_keys($counts),ModelPolicy::IMAGES)||array_sum($counts)>$p['images']
            || (isset($counts['edit'])&&($stage!=='illustrate'||array_sum($counts)!==1))) {
            throw new InvalidArgumentException('页数或生图数量超出限制');
        }
        return $counts;
    }

    /** $c and $stage are server-owned. Never route a retry by a role or count supplied by the caller. */
    public static function scope(array $p,string $stage,array $brief,array $c): array
    {
        if (empty($p['status'])) throw new InvalidArgumentException('当前不可继续生成，已保留完成的页面');
        $scoped=isset($p['task_stage']);
        $p['task_stage']=$stage;
        unset($p['image_counts']);
        $roles=[];
        if ($stage==='queued') {
            if (!empty($p['read_images'])&&isset($p['models']['document'])) $roles[]='document';
            $stage=self::preparedStage($p,$brief,$c);
        }
        $generating=in_array($stage,self::GENERATING,true);
        if ($generating) {
            if ($p['pages']>$p['max_pages']) throw new InvalidArgumentException('页数或生图数量超出限制');
            if ($stage==='brief') $roles[]='agent';
            if ($stage==='brief'||$stage==='plan') $roles[]='writing';
            $roles[]='layout';
        } elseif ($stage==='assist') {
            $roles[]=!empty($p['aside'])&&!empty($p['design_advice'])?'layout':'agent';
        } elseif ($stage==='review') {
            $roles[]='vision';
        } elseif (!in_array($stage,['illustrate','proof','verify','reflow','jury'],true)) {
            throw new InvalidArgumentException('请使用新指令继续编辑');
        }
        if (!empty($p['auto_review'])||!empty($p['compare_visual'])) $roles[]='vision';
        if (!empty($p['redesign'])||!empty($p['allow_reflow'])) {
            $roles[]='layout';
            if (!empty($p['creative_retry'])) $roles[]='agent';
        }
        if (!$generating && $stage!=='illustrate') {
            // Keep the original budget for command validation, but never quote completed artwork.
            $p['image_counts']=[];
        } else {
            $counts=self::imageCounts($p,$stage,$c);
            if ($counts!==null) $p['image_counts']=$counts;
            $images=$counts===null?$p['images']:array_sum($counts);
            if ($images>0) {
                // Editing still requires an enabled image service and an authorized image budget.
                if ((!$scoped&&!isset($p['models']['image']))||$images>$p['max_new_images']) {
                    throw new InvalidArgumentException('页数或生图数量超出限制');
                }
                if ($counts!==null) array_push($roles,...array_keys($counts));
                else {
                    $roles[]='image';
                    if (isset($p['models']['cover'])) $roles[]='cover';
                }
            }
        }
        foreach ($roles as $role) {
            if (isset($p['models'][$role])) continue;
            throw new InvalidArgumentException(match($role) {
                'vision'=>'未启用视觉审稿','edit'=>'改图不可用',default=>'该环节未配置模型'
            });
        }
        $p['models']=array_intersect_key($p['models'],array_flip($roles));
        return $p;
    }

    /** Late retries never pay a new estimate for a completed plan, first layout or uploaded source. */
    public static function estimate(array $p): array
    {
        $stage=$p['task_stage'];
        $action=match($stage) {
            'assist','review'=>$stage,
            'proof','verify','jury','reflow'=>'resume_review',
            'illustrate'=>isset($p['models']['edit'])?'edit_image':'resume_review',
            default=>'create'
        };
        $estimate=ModelPolicy::estimate($p,$p['pages'],$p['images'],$action);
        if ($stage==='illustrate'&&$action==='resume_review'&&!empty($p['image_counts'])) {
            $p['models']=array_intersect_key($p['models'],$p['image_counts']);
            $art=ModelPolicy::estimate($p,$p['pages'],$p['images']);
            foreach (['total_user_price','total_tenant_cost'] as $key) $estimate[$key]+=$art[$key];
        }
        return array_intersect_key($estimate,['total_user_price'=>true,'total_tenant_cost'=>true]);
    }

    /** Names, inheritance source and config revisions do not change a market selection or its price. */
    private static function identity(array $model,bool $legacy): array
    {
        $keys=['id','model_code','input','output','sku'];
        if (!$legacy) $keys[]='protocol';
        $selection=array_intersect_key($model,array_flip($keys));
        unset($selection['sku']['label']);
        if (!empty($model['backup'])) $selection['backup']=self::identity($model['backup'],$legacy);
        return $selection;
    }

    public static function snapshot(array $p,bool $legacy=false): array
    {
        $out=['status'=>$p['status'],'max_user_points'=>$p['max_user_points'],'models'=>[]];
        $out+=array_intersect_key($p,array_flip(['task_stage','auto_review','compare_visual','allow_reflow','creative_retry',
            'brief_confirmed','auto_pages','page_batches','no_art','image_counts','redesign','collaboration','aside','design_advice','agent_allowance']));
        if (in_array($p['task_stage'],self::GENERATING,true)) $out['max_pages']=$p['max_pages'];
        if (array_intersect(ModelPolicy::IMAGES,array_keys($p['models']))) $out['max_new_images']=$p['max_new_images'];
        if (!empty($p['auto_review'])) {
            $out['review_rounds']=min(ModelPolicy::MAX_REVIEW_ROUNDS,$p['review_rounds']??1);
            $out['review_seconds']=$p['review_seconds']??300;
        } elseif (!empty($p['compare_visual'])) $out['compare_visual']=($p['review_rounds']??1)>0;
        foreach ($p['models'] as $role=>$model) $out['models'][$role]=self::identity($model,$legacy);
        return $out;
    }

    /** The run keeps its authorized models. An unrelated save cannot add calls or force a restart. */
    public static function assertCurrent(array $saved,array $now,string $stage,array $brief,array $c): void
    {
        $legacy=!isset($saved['task_stage']);
        $remaining=self::scope($saved,$stage,$brief,$c);
        $effective=$remaining;
        foreach (['status','max_user_points','max_pages','max_new_images','review_rounds','review_seconds'] as $key) {
            $effective[$key]=$now[$key];
        }
        if (isset($saved['agent_allowance'])) {
            $effective['max_user_points']=min($effective['max_user_points'],$saved['agent_allowance']);
        }
        if (!empty($saved['review_ceiling'])) {
            $effective['review_rounds']=min($effective['review_rounds'],$saved['review_ceiling']);
        }
        $effective['models']=array_intersect_key($now['models'],$remaining['models']);
        if (array_intersect(ModelPolicy::IMAGES,array_keys($remaining['models']))&&!isset($now['models']['image'])) {
            throw new InvalidArgumentException(self::CHANGED);
        }
        if (self::snapshot($remaining,$legacy)!=self::snapshot($effective,$legacy)) throw new InvalidArgumentException(self::CHANGED);
    }
}
