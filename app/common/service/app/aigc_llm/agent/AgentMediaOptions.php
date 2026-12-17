<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{CreativeAccess,CreativeOrder,TurnInput};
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
        // Compare only. Never write inferred settings back to user preferences.
        $ratio=str_replace('：',':',(string)($params['ratio']??''));
        $clause=str_replace('：',':',$clause);
        if (preg_match_all('/(?<!\d)(\d{1,3})\h*:\h*(\d{1,3})(?!\d)/u',$clause,$ratios,PREG_SET_ORDER)) {
            foreach ($ratios as [, $x,$y]) {
                $pair=$x.':'.$y;
                if (in_array($pair,['1:1','2:3','3:2','3:4','4:3','4:5','5:4','9:16','16:9','21:9','9:21'],true)
                    && $ratio!==$pair) return false;
            }
        }
        foreach (['竖屏|竖版|纵向'=>-1,'横屏|横版|横向'=>1,'方形画幅|正方形'=>0] as $pattern=>$direction) {
            if (!preg_match('/(?:'.$pattern.')/u',$clause)) continue;
            if (!preg_match('/^([1-9]\d*):([1-9]\d*)$/D',$ratio,$xy) || ((int)$xy[1]<=>(int)$xy[2])!==$direction) return false;
        }
        $video=$code==='aigc_video';
        $quality=$video?'resolution':'quality';
        if (preg_match_all($video?'/(?<![\d.])(\d{3,4}p)\b/i':'/(?<![\d.])(\d{1,2}k)\b/i',$clause,$values)) {
            foreach ($values[1] as $v) if (strcasecmp($v,(string)($params[$quality]??''))!==0) return false;
        }
        $units=$video?'秒|[sS](?![a-zA-Z])':'张|幅|款';
        $number='[\d零一二两三四五六七八九十百]+';
        if (preg_match('/'.$number.'\h*[-~至到.]\h*'.$number.'\h*(?:'.$units.')/u',$clause)) return false;
        if (preg_match_all('/('.$number.')\h*(?:'.$units.')/u',$clause,$values)) {
            foreach ($values[1] as $word) {
                $value=CreativeOrder::number($word);
                if ($value<1 || ($video?(int)($params['duration']??0):(int)($params['quantity']??1))!==$value) return false;
            }
        }
        // A model default or a previous turn may request a batch. There
        // must be evidence for that quantity in this stage's output, not
        // merely in a reference such as "用三张原图生成海报".
        $quantity=(int)($params['quantity']??1);
        if ($quantity<1 || ($video && $quantity!==1)) return false;
        if (!$video) {
            $counts=[];
            foreach (CreativeAccess::clauses($clause) as $part) {
                $order=CreativeOrder::order($part);
                if (($order['tool']??null)===$code) $counts[]=$order['count'];
            }
            if (($quantity>1 || $counts) && $counts!==[$quantity]) return false;
        }
        foreach (self::requested($code,$clause) as $key=>$value) {
            if (strcasecmp((string)$value,(string)($params[$key]??($key==='quantity'?1:'')))!==0) return false;
        }
        return true;
    }

    /** Compare registered output metadata only. A task's requested quality,
     * prompt or target duration is not a measurement of the resulting file. */
    public static function deliveryIssue(string $code,array $params,array $rows,int $files): string
    {
        if ($files<(int)($params['quantity']??1)) return '作品数量不足，已保留收到的作品。';
        if (!in_array($code,['aigc_image','aigc_video'],true)) return '';
        $video=$code==='aigc_video';
        foreach ($rows as $row) {
            if (!is_array($row)||($row['stored']??true)===false) continue;
            if (empty($row[$video?'video_uri':'image_uri'])) return '返回的作品类型与方案不符，已保留原文件。';
            $seconds=$row['duration_seconds']??null;
            if ($video && is_numeric($seconds) && $seconds>0 && !empty($params['duration'])
                && abs((float)$seconds-(float)$params['duration'])>0.5) return '视频时长与方案不符，已保留原视频。';
            $w=(int)($row['width']??0);
            $h=(int)($row['height']??0);
            if ($w<1||$h<1) continue;
            if (!$video && preg_match('/^([1-9]\d{1,4})\h*[x×]\h*([1-9]\d{1,4})$/iuD',(string)($params['size']??$params['quality']??''),$size)
                && ($w!==(int)$size[1] || $h!==(int)$size[2])) return '图片尺寸与方案不符，已保留原图。';
            // Encoders and image models may round dimensions to block boundaries.
            if (preg_match('/^([1-9]\d*)[:：]([1-9]\d*)$/uD',(string)($params['ratio']??''),$ratio)
                && abs(($w/$h)/($ratio[1]/$ratio[2])-1)>0.03) return '作品比例与方案不符，已保留原文件。';
            if ($video && preg_match('/^(\d{3,4})p$/iD',(string)($params['resolution']??''),$resolution)
                && min($w,$h)<(int)$resolution[1]*0.97) return '视频分辨率低于方案要求，已保留原视频。';
        }
        return '';
    }

    /** A registered file with no measurements is not a mismatch or
     * permission to retry. Report exactly which checks are outstanding. */
    public static function unverified(string $code,array $params,array $rows,int $files): array
    {
        if (!in_array($code,['aigc_image','aigc_video'],true)) return [];
        $video=$code==='aigc_video';
        $duration=$ratio=0;
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['stored']??true)===false || empty($row[$video?'video_uri':'image_uri'])) continue;
            if (is_numeric($row['duration_seconds']??null) && $row['duration_seconds']>0) ++$duration;
            if ((int)($row['width']??0)>0 && (int)($row['height']??0)>0) ++$ratio;
        }
        $missing=[];
        if ($video && !empty($params['duration']) && $duration<$files) $missing[]='duration';
        if (preg_match('/^[1-9]\d*[:：][1-9]\d*$/uD',(string)($params['ratio']??'')) && $ratio<$files) $missing[]='ratio';
        if ($video && preg_match('/^\d{3,4}p$/iD',(string)($params['resolution']??'')) && $ratio<$files) $missing[]='resolution';
        if (!$video && preg_match('/^[1-9]\d{1,4}\h*[x×]\h*[1-9]\d{1,4}$/iuD',(string)($params['size']??$params['quality']??'')) && $ratio<$files) $missing[]='dimensions';
        if (in_array(false,array_column($rows,'_agent_readable'),true)) $missing[]='readability';
        return $missing;
    }

    private static function requested(string $code,string $text): array
    {
        $requested=[];
        $image=$code==='aigc_image';
        $patterns=$image?['quality'=>'/(?<![\d.])(\d{1,2}k)(?![a-z0-9])/iu','quantity'=>'/(\d+|[一二两三四五六七八九十])\s*张/u']
            :['resolution'=>'/(?<![\d.])(\d{3,4}p)(?![a-z0-9])/iu','duration'=>'/(?<![\d.])(\d+)\s*秒/u'];
        // "9:30" may be a time. Only bind explicitly named aspect ratios.
        if (preg_match('/(?:比例|画幅)\s*(?:为|是|用|设为|[:：])?\s*\d+\s*[:：]\s*\d+/u',$text))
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
