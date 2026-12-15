<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\TurnInput;
use InvalidArgumentException;

/** Project the selected channel's actual options onto a single, reviewable proposal. */
final class AgentMediaOptions
{
    private const LABELS=['quality'=>'分辨率','resolution'=>'分辨率','ratio'=>'比例','quantity'=>'数量','duration'=>'时长（秒）'];

    private static function values(array $items,bool $numbers=false): array
    {
        $out=[];
        foreach ($items as $item) {
            $value=is_array($item)?($item['value']??null):$item;
            if (!is_scalar($value)||is_bool($value)||trim((string)$value)==='') continue;
            if ($numbers&&(!ctype_digit((string)$value)||(int)$value<1)) continue;
            $out[]=$numbers?(int)$value:(string)$value;
        }
        return array_values(array_unique($out));
    }

    public static function schema(array $native): array
    {
        $schema=$native['schema'];
        $model=$native['selected_model'];
        if (($model['available']??true)===false) throw new InvalidArgumentException('所选模型暂不可用，请更换模型后再试。');
        $ratios=self::values($model['ratio_options']??[]);
        $qualities=$model['qualities']??[];
        if (!$ratios) {
            foreach ($qualities as $q) $ratios=array_merge($ratios,self::values($q['ratios']??[]));
        }
        $choices=['quality'=>self::values($qualities),'ratio'=>array_values(array_unique($ratios)),
            'resolution'=>self::values($model['resolution_options']??[]),
            'quantity'=>self::values($model['quantity_options']??[],true),
            'duration'=>self::values($model['duration_options']??[],true)];
        foreach ($choices as $key=>$options) {
            if (!$options||!isset($schema['properties'][$key])) continue;
            $prop=$schema['properties'][$key];
            if (($prop['type']??'')==='integer') {
                $options=array_values(array_filter($options,static fn($v)=>$v>=($prop['minimum']??1)&&$v<=($prop['maximum']??PHP_INT_MAX)));
                if (!$options) throw new InvalidArgumentException('当前模型不支持此工具的'.self::LABELS[$key].'范围。');
            }
            $schema['properties'][$key]['enum']=$options;
        }
        return $schema;
    }

    /** Only pin an unambiguous output spec. Multi-step and reference-based prompts use normal planning. */
    public static function fixed(array $native,array $schema,string|TurnInput $input): array
    {
        $fixed=$native['generation_preferences']??[];
        // An amendment overrides only settings it supplies. Check the
        // effective request against channel limits, never an obsolete draft.
        $requested=[];
        foreach ($input instanceof TurnInput ? $input->utterances() : [$input] as $text) {
            $requested=self::requested($native['code'],$text)+$requested;
        }
        // Validate the requested combination separately from the permission
        // to use it. An unsupported format and a saved choice have different
        // remedies. Neither case can silently change the quote.
        $effective=self::validate($native,$schema,$requested+$fixed);
        $conflicts=[];
        foreach (array_intersect_key($requested,$fixed) as $key=>$value) {
            if (strcasecmp((string)$value,(string)$fixed[$key])!==0) {
                $conflicts[]=self::LABELS[$key].'要求为 '.$value.'，当前选的是 '.$fixed[$key];
            }
        }
        if ($conflicts) throw new InvalidArgumentException(implode('。',$conflicts).'。请调整生成设置后继续，或告诉我沿用当前设置。');
        return $effective;
    }

    /** A model default cannot silently override a concrete downstream spec. */
    public static function matchesRequest(string $code,string $clause,array $params): bool
    {
        if (!in_array($code,['aigc_image','aigc_video'],true)) return true;
        foreach (self::requested($code,$clause) as $key=>$value) {
            if (strcasecmp((string)$value,(string)($params[$key]??($key==='quantity'?1:'')))!==0) return false;
        }
        return true;
    }

    private static function requested(string $code,string $text): array
    {
        $requested=[];
        $image=$code==='aigc_image';
        $patterns=$image?['quality'=>'/(?<![\d.])(\d{1,2}k)(?![a-z0-9])/iu','quantity'=>'/(\d+|[一二两三四五六七八九十])\s*张/u']
            :['resolution'=>'/(?<![\d.])(\d{3,4}p)(?![a-z0-9])/iu','duration'=>'/(?<![\d.])(\d+)\s*秒/u'];
        // A clock time or an alternative in a brief is not an output constraint.
        // Accept a named format, a portrait/landscape cue, or a standalone edit.
        $ratio='(?<![\d:：])\d{1,3}\s*[:：]\s*\d{1,3}(?![\d:：])';
        $orientation='(?:横|竖)(?:屏|版|图|向|构图)';
        $change='(?:改成|改为|换成|换为|调整为|切换到|设为)';
        $named=preg_match('/(?:比例|画幅|尺寸|'.$orientation.')\s*(?:为|是|用|'.$change.'|[:：])?\s*'.$ratio.'/u',$text)
            || preg_match('/'.$ratio.'\s*的?\s*'.$orientation.'/u',$text);
        $edit=preg_match('/^(?:请|帮我)?'.$change.'(?:1:1|2:3|3:2|3:4|4:3|4:5|5:4|9:16|16:9|21:9|9:21)(?:[，,。！!]|$)/u',
            str_replace(['：',' '],[':',''],trim($text)));
        if (($named||$edit)&&!preg_match('/(?:不要|别|并非|不是|取消|不想要).{0,12}'.$ratio.'/u',$text))
            $patterns['ratio']='/([0-9]{1,3}\s*[:：]\s*[0-9]{1,3})/u';
        if (!preg_match('/参考图|底图|原图|素材|已有|分别|或者|任选|不要用|不用|不需要|不想|避免|不要\s*[一二两三四五六七八九十\d]|[一二三四五六七八九十]十|十[一二三四五六七八九]|不要.{0,6}秒|[0-9]\s*[-~至到]\s*[0-9]/u',$text)) {
            foreach ($patterns as $key=>$pattern) {
                if (preg_match_all($pattern,$text,$values)!==1) continue;
                $v=$values[1][0];
                if ($key==='ratio') $v=str_replace('：',':',preg_replace('/\s/u','',$v));
                if (in_array($key,['quantity','duration'],true))
                    $v=(int)strtr($v,['一'=>'1','二'=>'2','两'=>'2','三'=>'3','四'=>'4','五'=>'5','六'=>'6','七'=>'7','八'=>'8','九'=>'9','十'=>'10']);
                $requested[$key]=$v;
            }
        }
        return $requested;
    }

    /** Do not silently price one format while describing another. */
    public static function reconcile(array $fixed,array $proposed): array
    {
        foreach (array_intersect_key($fixed,$proposed,self::LABELS) as $key=>$value) {
            if (!is_scalar($proposed[$key])) throw new InvalidArgumentException('请检查所选'.self::LABELS[$key].'。');
            if (strcasecmp((string)$value,(string)$proposed[$key])!==0) {
                throw new InvalidArgumentException('当前'.self::LABELS[$key].'设置为 '.$value.'，方案需要 '.$proposed[$key].'。请调整设置或告诉我按当前设置继续。');
            }
        }
        return $fixed+$proposed;
    }

    public static function validate(array $native,array $schema,array $values): array
    {
        foreach (self::LABELS as $field=>$label) {
            if (!isset($values[$field])) continue;
            $v=$values[$field]; $rule=$schema['properties'][$field]??[];
            $options=$rule['enum']??[];
            if ($options) {
                foreach ($options as $option) {
                    if (is_scalar($v)&&strcasecmp((string)$v,(string)$option)===0) {
                        $values[$field]=$option;
                        continue 2;
                    }
                }
                throw new InvalidArgumentException("当前模型支持的{$label}为 ".implode('、',$options).'，请调整后再试。');
            }
            if (isset($rule['maximum'])&&($v>$rule['maximum']||$v<($rule['minimum']??1)))
                throw new InvalidArgumentException("指定的{$label}超出工具范围，请调整后再试。");
        }
        if (!empty($values['quality'])&&!empty($values['ratio'])) {
            foreach ($native['selected_model']['qualities']??[] as $q) {
                if (($q['value']??'')!==$values['quality']) continue;
                $ratios=self::values($q['ratios']??[]);
                if ($ratios&&!in_array($values['ratio'],$ratios,true))
                    throw new InvalidArgumentException('该分辨率仅支持 '.implode('、',$ratios).' 比例，请调整后再试。');
            }
        }
        return $values;
    }
}
