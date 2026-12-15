<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,CreativeAccess,TurnInput};

/** A model proposes the order. Only a matching live user request can extend
 * automatic execution to later media steps. No prompt, quote or file ID is carried. */
final class CreativeFlow
{
    public const PLAN='先从最终交付倒推所需工具。多项交付拆成首件和最多三个后续阶段，一次排完。给每步写清产物、规格和继承要求。requires 为所需前序作品序号（首件为 1），默认仅依赖前一步。比如海报、据海报写 Word、再用海报做视频，两个后续步骤均填 [1]。不重复生成已有素材，不为普通文字强加文档或媒体。';
    private const TARGETS=[
        'aigc_image'=>'海报|主视觉|宣传图|产品图|商品图|配图|插画|图片|封面|图像|poster|image',
        'aigc_video'=>'宣传片|短片|视频|video',
        'aigc_music'=>'音乐|配乐|歌曲|music|song',
        'document'=>'文档|word|docx',
    ];

    public static function dependencySchema(): array
    {
        return ['type'=>'array','minItems'=>1,'maxItems'=>3,'items'=>['type'=>'integer','enum'=>[1,2,3]],
            'description'=>'依赖的前序作品号，从 1 起。省略表示上一步。不可填素材标识。'];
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
            ||preg_match('/不|别|勿|禁|仅|只想|了解|咨询|问问|讨论|文案建议|分镜|草案|能否|可以吗|能不能|待定|除非|等我|确认|预览|草稿|方案|建议|报价|预算|假如|假设|若|需要时|视情况|或者|可选|示例|解释|脚本|提示词|[?？]|(?:\b(?:or|draft|after approval|example|not|no|only|maybe)\b)/iu',$text)) return [];
        $requested=[$first,...array_column($prefs['_sequence']['original'],'tool_code')];
        if (count($requested)!==count(array_unique($requested))) return [];
        $clauses=preg_split('/[\r\n。！？；，,;!?]+/u',$text,-1,PREG_SPLIT_NO_EMPTY);
        $matches=[];
        foreach ($clauses as $clause) {
            $part=trim($clause);
            $tool=$requested[count($matches)]??'';
            if (!isset(self::TARGETS[$tool])) break;
            $target=self::TARGETS[$tool];
            $action='生成|制作|创作|导出|保存|写一份|做成|做个|做一|转成|制成|generate\b|create\b|render\b|make\b|export\b';
            if (!preg_match('/^(?:请|帮我|给我|直接|立即|现在|先|再|然后|并且|并|最后|同时|接着|继续|please\s+|then\s+|and\s+|\h)*(?:(?:用|基于|根据|把|为|将|按).{1,30}?)?(?:'.$action.').{0,50}?(?:'.$target.')(?!脚本|文案|分镜|方案|描述|创意|提示词)/iu',$part)) continue;
            $matches[]=$part;
        }
        return count($matches)===count($requested)?$matches:[];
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
        if (empty($s['scope'])||($s['state']??'')!=='continuing'||empty($s['input_ids'])||empty($s['active'])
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
        return ['roadmap'=>$roadmap];
    }
}
