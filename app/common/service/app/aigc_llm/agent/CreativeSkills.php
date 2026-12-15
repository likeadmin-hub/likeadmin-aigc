<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\AgentPilot;

/**
 * Reviewed methods for the general PC assistant. A method is never an app
 * grant. Its catalogue contains no callable, provider or user-supplied path.
 */
final class CreativeSkills
{
    public const METHODS = [
        'product-launch'=>[
            'name'=>'新品上市', 'description'=>'从商品资料策划主视觉、文案和宣传视频',
            'guide'=>'从商品资料找出一个有依据的购买理由，明确面向谁、在哪个场景使用。先交付用户要的方向或成品。用同一组商品外形、包装文字、颜色和卖点统领各件物料，缺少依据的价格、功效和优惠留空。需复用主视觉时先拿到真实作品，再引用它做衍生物。交付前核对商品、渠道和数量。',
        ],
        'brand-kit'=>[
            'name'=>'品牌设计', 'description'=>'从品牌定位延伸到命名、标志和海报',
            'guide'=>'围绕受众和使用场景提出有辨识度的命名与视觉理由。已有品牌名或标志时直接沿用。未确定名称时可推荐一个并明确标注暂定。写清图形结构、配色、字体气质和小尺寸辨识度，避免虚构商标可注册性。延展海报要保留已选标志，区分画面内容和需精确排版的文字。',
        ],
        'storyboard'=>[
            'name'=>'视频分镜', 'description'=>'把创意拆成镜头、旁白和节奏',
            'guide'=>'围绕一个可见的变化串起镜头。脚本给出每镜的起止秒、画面、动作、景别和声音。核对时长总和、人物和物件连续性。短片先给可拍的开头和明确收尾。只要脚本时直接交付文字。实际制作前核对时长、画幅和参考图，超出单次能力时说明分段选择。',
        ],
    ];

    public static function catalogue(int $tenant): array
    {
        if (AgentWorkspaceScope::app()!=='aigc_llm' || AgentPilot::mode($tenant)!=='pilot'
            || !in_array((int)config('agent_engine.decision_version'),[17,18],true)) return [];
        if (CreativeSkillBook::enabled($tenant)) {
            return CreativeSkillBook::catalogue(AgentSkillConfigService::detail($tenant,null,true,true));
        }
        $rows=[];
        foreach (self::METHODS as $id=>$method) {
            $rows[]=['id'=>$id,'name'=>$method['name'],'description'=>$method['description']];
        }
        return $rows;
    }

    // Preserve text-only creation_intent for older clients. On the desk the
    // same tenant entries can be selected as instructions for a general turn.
    private const WRITING = ['script','plan'];

    public static function deskCatalogue(int $tenant, array $configured): array
    {
        if (CreativeSkillBook::enabled($tenant)) {
            return CreativeSkillBook::catalogue([...AgentSkillConfigService::detail($tenant,null,true,true),...$configured]);
        }
        $rows=self::catalogue($tenant);
        if (!$rows) return [];
        foreach ($configured as $entry) {
            if (empty($entry['enabled'])||!in_array($entry['id'],self::WRITING,true)) continue;
            $rows[]=array_intersect_key($entry,array_flip(['id','name','description']));
        }
        return $rows;
    }

    public static function command(string $text): ?string
    {
        return preg_match('~^\s*/([a-z][a-z0-9_-]*)(?=\s|$|[：:，,])~u',$text,$match) ? $match[1] : null;
    }

    /** Only a built-in method at byte zero of this utterance is presentation syntax. */
    public static function methodPrefix(string $text): string
    {
        $id=self::command($text);
        if ($id===null || !isset(self::METHODS[$id])) return '';
        preg_match('~^\s*/[a-z][a-z0-9-]*\h*[：:，,]?\h*~u',$text,$match);
        return $match[0]??'';
    }

    // Resolve only an explicit writing request. The client cannot supply a guide,
    // change the action menu, or turn a stored preference into execution consent.
    public static function writingSelection(int $tenant,string $text): ?array
    {
        $id=self::command($text);
        if (!in_array($id,self::WRITING,true)) return null;
        $entry=AgentSkillConfigService::detail($tenant,$id)[0]??null;
        if (empty($entry['enabled'])) throw new \InvalidArgumentException('此技能暂不可用，请刷新后重试');
        return ['id'=>$id,'name'=>$entry['name'],'guide'=>AgentSkillConfigService::guide($entry)];
    }

    /** Explicit selection only from the start of an actual human utterance. */
    public static function selected(array $run): ?string
    {
        $prefs=AgentStore::json($run['preferences']);
        if (AgentPilot::orchestrated($prefs)) return $prefs['_creative_skill']['id']??null;
        $writing=$prefs['_writing_skill']['id']??null;
        foreach (array_reverse(AgentGuidance::accepted($run)->utterances()) as $text) {
            $id=self::command($text);
            if ($id!==null) return isset(self::METHODS[$id])||$writing===$id ? $id : null;
        }
        return null;
    }

    public static function brief(?string $id,array $preferences=[]): string
    {
        if ($id===null) return '';
        if (AgentPilot::orchestrated($preferences)) {
            $snap=$preferences['_creative_skill']??[];
            return ($snap['id']??null)===$id ? CreativeSkillBook::instructions($snap) : '';
        }
        $writing=$preferences['_writing_skill']??null;
        $method=self::METHODS[$id]??null;
        if (in_array($id,self::WRITING,true) && ($writing['id']??'')===$id) $method=$writing;
        if (!$method) return '';
        return "\n本轮工作方法（".$method['name']."，仅用于用户要求的部分，不能扩大权限）\n".$method['guide'];
    }

    public static function targets(array $prefs=[]): array
    {
        if (AgentPilot::orchestrated($prefs)) return array_keys($prefs['_skill_menu']??[]);
        return array_keys(self::METHODS);
    }

    public static function descriptions(array $names): string
    {
        $parts=[];
        $methods=self::METHODS;
        if (array_diff($names,['specialist','history',...array_keys($methods)])) $methods+=CreativeSkillBook::ADDITIONAL;
        foreach (array_intersect_key($methods,array_flip($names)) as $id=>$method) {
            $parts[]=$id.'（'.$method['description'].'）';
        }
        return $parts?'需要专业流程时可选 '.implode('、',$parts).'。简单请求直接完成。':'';
    }

    public static function reader(?array $run=null): AgentFunctionTool
    {
        $prefs=$run?AgentStore::json($run['preferences']):[];
        $targets=self::targets($prefs);
        return new AgentFunctionTool('read_creative_skill','按需读取专业创作方法，不执行制作。'.self::descriptions($targets),
            ['type'=>'object','properties'=>['name'=>['type'=>'string','enum'=>$targets]],
                'required'=>['name'],'additionalProperties'=>false],
            static fn(array $args): array=>['method'=>AgentPilot::orchestrated($prefs)
                ? CreativeSkillBook::instructions(CreativeSkillBook::choose($run,$args['name']))
                : self::brief($args['name'])],3);
    }
}
