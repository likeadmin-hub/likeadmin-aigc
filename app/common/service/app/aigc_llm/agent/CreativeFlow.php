<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,CreativeAccess,CreativeOrder,TaskPlanner,TurnInput};

/** A model proposes the order. Only a matching live user request can extend
 * automatic execution to later media steps. No prompt, quote or file ID is carried. */
final class CreativeFlow
{
    public const PLAN='从用户最终要拿到的成品倒推步骤，核对受众、用途、数量和规格。优先复用已有作品，统一各步的主体、卖点和风格。用户只给目标且明确要整套成品时，按受众和渠道列出最少必要的交付项，说明默认范围和依赖，先准备首件供确认。推断的收费项不得直接提交。只咨询策划时直接给建议。只缺非关键细节时给出合理默认值。缺必需素材时只问阻塞当前一步的问题。多项交付拆成首件和最多三个后续阶段，一次排完。给每步写清产物、规格和继承要求。requires 为所需前序作品序号（首件为 1），默认仅依赖前一步。比如海报、据海报写 Word、再用海报做视频，两个后续步骤均填 [1]。不重复生成已有素材，不为普通文字强加文档或媒体。任务完成以实际作品为准，已有的保留，只说明缺项和下一步。';
    public const REVISE='调整后续时保留已完成的编号。current_number 是本步编号，then 中的 requires 引用 roadmap 中前序作品编号，不能用文件标识。更换步骤后核对后续引用。';

    public static function instructions(bool $extended): string
    {
        if (!$extended) return self::PLAN;
        return str_replace('最多三个后续阶段','最多七个后续阶段',self::PLAN)
            .'不依赖前序作品时明确填 requires: []。多个环节共用一张图时分别引用同一步。'
            .'演示文稿可作为最后一步 presentation，引用要放进文稿的图片和文档编号，另有报价和用户确认。视频不能作为图片。';
    }

    public static function dependencySchema(bool $extended=false): array
    {
        if ($extended) return ['type'=>'array','maxItems'=>\app\common\service\agent\TaskPlanner::MAX_STAGES-1,
            'items'=>['type'=>'integer','minimum'=>1,'maximum'=>\app\common\service\agent\TaskPlanner::MAX_STAGES-1],
            'description'=>'依赖的前序作品编号，从 1 起。无依赖用空数组，省略表示上一步。'];
        return ['type'=>'array','minItems'=>1,'maxItems'=>3,'items'=>['type'=>'integer','enum'=>[1,2,3]],
            'description'=>'依赖的前序作品号，从 1 起。省略表示上一步。不可填素材标识。'];
    }

    /**
     * The user's explicit poster-to-video dependency overrides an omitted
     * or empty edge. Only bind within this plan. No asset id from the model
     * is trusted and an independent video keeps its empty dependency list.
     */
    public static function linkPoster(string $request,array $targets,string $first,array $stages): array
    {
        if ($first==='' || !in_array('aigc_video',array_column($stages,'tool_code'),true)) return $stages;
        $count=[];
        foreach ($targets as $item) $count[$item['kind']]=($count[$item['kind']]??0)+$item['count'];
        if (($count['poster']??0)!==1 || ($count['video']??0)!==1) return $stages;
        $text=CreativeAccess::unquoted($request);
        if (preg_match('/(?:不要|不用|别|独立|分别|避免|无需|禁止|仅供|不使用|上传|已有|之前的|原来的|上一轮|附件|参考图|取消|例如|假设|如果|或者|[?？])/u',$text)
            || !preg_match('/(?:用|根据|基于|将|把)(?:上一步的|这张|该|刚才生成的)?海报(?:来|再|去)?(?:制作|做|生成|转成|变成|生成一条).{0,22}(?:视频|短片|宣传片)|海报(?:和|与|、)(?:视频|宣传片|短片)(?:都|要|必须)?(?:使用|共用|共享|用|沿用)同一(?:个|张|套)?(?:产品)?主视觉/u',$text)) return $stages;

        $codes=[$first,...array_column($stages,'tool_code')];
        $images=array_keys($codes,'aigc_image',true);
        if (!$images || count(array_keys($codes,'aigc_video',true))!==1) return $stages;
        $posters=count($images)===1 ? $images : array_values(array_filter($images,static fn($n)=>
            $n>0 && CreativeOrder::imageKind($stages[$n-1]['title'])==='poster'));
        if (count($posters)!==1) return $stages;
        $video=array_search('aigc_video',$codes,true);
        $poster=$posters[0];
        if ($poster>=$video) throw new \InvalidArgumentException('请先完成本轮海报，再用这张海报制作视频。');
        $links=$stages[$video-1]['requires']??[$video];
        if (!in_array($poster+1,$links,true)) {
            // Preserve non-image prerequisites. A competing explicit image
            // cannot be replaced silently by a different stage.
            foreach ($links as $step) {
                if ($codes[$step-1]==='aigc_image') throw new \InvalidArgumentException('请核对视频要使用的海报版本。');
            }
            $stages[$video-1]['requires']=[...$links,$poster+1];
        }
        return $stages;
    }

    // This only narrows payment authority. The planner independently chooses
    // the tools. Ambiguous briefs remain useful as reviewable proposals.
    private static function evidence(array $run,array $prefs,string $first): array
    {
        $text=$run['content'];
        if (!AgentPilot::creative($prefs)||($prefs['mode']??'')!=='auto'||!empty($prefs['_turn'])
            ||isset($prefs['_pilot_limit'])||!empty($prefs['_guide_version'])||!empty($prefs['_prior_plan'])
            ||!empty($prefs['_sequence']['prepared_preview'])||!empty($run['cancel_requested'])
            ||!CreativeAccess::policy(TurnInput::fromEvents($text,null,''),true,false,'',false)->canSubmit()
            ||preg_match('/不|别|勿|禁|仅|只想|了解|咨询|问问|讨论|文案建议|分镜|草案|能否|可以吗|能不能|待定|除非|等我|确认|预览|草稿|方案|建议|报价|预算|假如|假设|若|需要时|视情况|或者|可选|示例|解释|脚本|提示词|[?？]|(?:\b(?:or|draft|after approval|example|not|no|only|maybe)\b)/iu',CreativeAccess::limits($text))) return [];
        $requested=[$first,...array_column($prefs['_sequence']['original'],'tool_code')];
        // A final studio proposal cannot spend and has a separate quote.
        if (AgentPilot::orchestrated($prefs) && end($requested)==='presentation') array_pop($requested);
        $counts=array_count_values($requested);
        foreach ($counts as $code=>$n) {
            if ($n>1 && $code!=='aigc_image') return [];
        }
        $images=[];
        $clauses=CreativeAccess::clauses(substr($text,strlen(CreativeSkills::methodPrefix($text))));
        $matches=[];
        foreach ($clauses as $clause) {
            $part=trim($clause);
            $tool=$requested[count($matches)]??'';
            if ($tool==='') break;
            if (!CreativeAccess::executionClause($part)) continue;
            if (!CreativeAccess::executionClause($part,$tool)) return [];
            // A logo and a poster are independent requests even when both
            // use the same renderer. A second generic image is ambiguous.
            if ($tool==='aigc_image' && $counts[$tool]>1) {
                $kind=CreativeOrder::order($part)['kind'];
                $index=count($matches);
                if (isset($images[$kind]) || ($index>0 &&
                    CreativeOrder::imageKind($prefs['_sequence']['original'][$index-1]['title']??'')!==$kind)) return [];
                $images[$kind]=true;
            }
            $matches[]=$part;
        }
        return count(array_unique($matches))===count($requested)?$matches:[];
    }

    /** Check specifications in the same stage, including trailing qualifiers.
     * If an automatic continuation cannot be proven, do not guess its boundaries. */
    public static function requirements(array $run,array $prefs,string $code,array $then): string
    {
        $state=$prefs['_sequence']??[];
        $text=$run['content'];
        if (!$state && !$then) return $text;
        $first=$state['first']??'';
        if ($first==='') $first=$code;
        $prefs['_sequence']['original']??=$then;
        $actions=self::evidence($run,$prefs,$first);
        $index=empty($state['active'])?0:count($state['completed'])+1;
        if (!$actions || !isset($actions[$index])) return $text;
        $start=$index?strpos($text,$actions[$index]):0;
        $end=isset($actions[$index+1])?strpos($text,$actions[$index+1]):strlen($text);
        return $end>$start?substr($text,$start,$end-$start):$text;
    }

    public static function matchesImage(array $run,array $prefs,string $requirements,string $title): bool
    {
        $items=$prefs['_deliverables']??CreativeDelivery::targets($run['content']);
        $images=array_filter($items,static fn($row)=>$row['tool']==='aigc_image');
        if (!$images) return true;
        if (count($images)===1) return !CreativeOrder::conflictsWithImage(reset($images)['kind'],$title);
        $stage=array_values(array_filter(CreativeDelivery::targets($requirements),static fn($row)=>$row['tool']==='aigc_image'));
        return count($stage)===1 && CreativeOrder::imageKind($title)===$stage[0]['kind'];
    }

    public static function seal(array $run,array &$prefs,string $first): void
    {
        if (!self::evidence($run,$prefs,$first)) return;
        $prefs['_sequence']['first']=$first;
        $prefs['_sequence']['scope']=self::fingerprint($run,$prefs);
    }

    private static function fingerprint(array $run,array $prefs): string
    {
        $s=$prefs['_sequence'];
        return hash('sha256',AgentStore::encode([(int)$run['tenant_id'],(int)$run['user_id'],(int)$run['id'],
            $run['content'],$s['first'],$s['original'],$prefs['models']??[],$prefs['generation']??[]]));
    }

    public static function clause(array $run,array $prefs): ?string
    {
        $s=$prefs['_sequence']??[];
        if (empty($s['scope'])||($s['state']??'')!=='continuing'||!TaskPlanner::started($s)||empty($s['active'])
            ||[...$s['completed'],$s['active'],...$s['pending']]!==$s['original']
            ||!hash_equals($s['scope'],self::fingerprint($run,$prefs))) return null;
        return self::evidence($run,$prefs,$s['first'])[count($s['completed'])+1]??null;
    }

    public static function view(array $run,array $state): array
    {
        $prefs=AgentStore::json($run['preferences']);
        if (!AgentPilot::creative($prefs)) return [];
        $stages=[['tool_code'=>$state['first']??'','title'=>''],...$state['completed']];
        if (!empty($state['active'])) $stages[]=$state['active'];
        array_push($stages,...$state['pending']);
        $roadmap=[];
        foreach ($stages as $i=>$stage) {
            $roadmap[]=['number'=>$i+1,'tool'=>$stage['tool_code'],'title'=>$stage['title'],
                'requires'=>$stage['requires']??($i?[$i]:[])];
        }
        if (AgentPilot::orchestrated($prefs)) {
            $progress=TaskPlanner::progress($state);
            foreach ($roadmap as $i=>&$node) {
                $number=$node['number'];
                $node['artifact_ids']=array_values($state['receipts'][$number]??[]);
                $node['state']=match (true) {
                    $number<=$progress['completed']=>'completed',
                    $number!==$progress['current']=>'waiting',
                    in_array($state['state'],['studio','needs_input'],true)=>$state['state'],
                    default=>$run['status']??'queued',
                };
            }
            unset($node);
        }
        return ['roadmap'=>$roadmap];
    }
}
