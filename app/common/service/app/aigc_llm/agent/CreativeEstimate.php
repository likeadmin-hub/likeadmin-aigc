<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,CreativeAccess,TurnInput};

/**
 * Non-binding examples for discussing alternatives before an order exists.
 * No execution parameters, native quote IDs, material refs or supplier prices
 * cross this boundary. An actual order is always priced again by its adapter.
 */
final class CreativeEstimate
{
    public static function samples(string $content): array
    {
        $text=CreativeAccess::unquoted($content);
        $policy=CreativeAccess::policy(TurnInput::fromEvents($content,null,''),false,false,'',false,extended:true);
        if ($policy->noTools || preg_match('/(?:不必|不需要|不要|无需|不问|不用|别)(?:再|给|提供|计算|展示|考虑|列出|估算)?(?:费用|价格|成本|报价|估价|预算)|\bno (?:estimates?|pricing)\b/iu',$text)) return [];
        $cost=preg_match('/(?:预估|估计|估算|大概|大约|预计|预算|算一下|比较).{0,8}(?:费用|制作费|价格|成本|算力)|(?:算力|费用|成本).{0,8}(?:如何|多少|估算|预估|对比|区间)|(?:报价|估价)|\b(?:estimate|cost|price|pricing)\b/iu',$text);
        $compare=preg_match('/(?:两个|两种|两套|两份|[2两]个?|不同|多个|A\s*(?:和|或|、|\/)\s*B).{0,10}(?:方向|方案)|\btwo (?:concepts|directions|options)\b/iu',$text);
        if (!$cost && !($compare && ($policy->draftOnly || $policy->readOnly))) return [];
        $out=[];
        if (preg_match('/海报|主视觉|图片|生图|标志|\b(?:image|poster|logo|key visual)s?\b/iu',$text)) {
            $out['aigc_image']=['quantity'=>1];
        }
        if (preg_match('/视频|宣传片|短片|\b(?:video|clip)s?\b/iu',$text)
            && preg_match_all('/(?<![.\d到至~\-])([1-9]\d?)\s*(?:秒|s(?:econds?)?\b)/iu',$text,$matches)
            && count(array_unique($matches[1]))===1 && (int)$matches[1][0]<=60
            && !preg_match('/\d\s*(?:秒|s)?\s*[-–~至到]\s*\d/iu',$text)) {
            $out['aigc_video']=['duration'=>(int)$matches[1][0]];
        }
        return $out;
    }

    /** Called once on admission, outside the run transaction. */
    public static function capture(int $tenant,int $user,array &$prefs,string $content): void
    {
        if (!AgentPilot::orchestrated($prefs) || !empty($prefs['_turn']) || !empty($prefs['_ppt_options'])) return;
        foreach (self::samples($content) as $code=>$sample) {
            $image=$code==='aigc_image';
            $type=$image?'image':'video';
            $settings=AgentComposerSettings::parameters($prefs,$code);
            $preview=$prefs;
            // Price one example, not the saved batch size. Requiring a
            // concrete duration also rejects silent adapter normalization.
            $preview['generation']=['mode'=>'custom',$type=>$sample+$settings];
            $run=['tenant_id'=>$tenant,'user_id'=>$user,'id'=>0,'preferences'=>AgentStore::encode($preview)];
            try {
                $prepared=AgentCapabilityCatalog::prepare($run,$code,['prompt'=>'产品展示']+$sample);
                $points=$prepared['quote']['user']??null;
                if (!is_numeric($points)||!is_finite((float)$points)||$points<0) continue;
                try {
                    CreativeBudget::fixed($prepared);
                    $fixed=true;
                } catch (\InvalidArgumentException) {
                    $fixed=false;
                }
                $prefs['_sample_prices'][]=['tool'=>$code,'points'=>(float)$points,'fixed'=>$fixed]+$sample;
            } catch (\Exception) {
                // A missing, unshelved or incompatible option has no public
                // estimate. Never silently switch to a more convenient SKU.
                continue;
            }
        }
    }

    public static function guidance(array $prefs): string
    {
        if (empty($prefs['_sample_prices'])||!empty($prefs['_sequence'])||!empty($prefs['_guided'])) return '';
        return "\n当前模型的单项制作费示例（算力，视频 duration 单位为秒）".AgentStore::encode($prefs['_sample_prices'])
            .'。系统会另列明细。对话本身可能已经产生费用。你看不到最终扣款，不能声称“没有扣费”或整轮免费，只能说明未提交媒体制作。比较方向时说明分别需要多少张图、多少条视频，复用主视觉还是另做。只按示例估算，未列出的项目费用未知，文字费用另计。fixed=false 表示无法承诺最高费用。示例不能授权或触发生产，正式报价以制作方案为准。';
    }
}
