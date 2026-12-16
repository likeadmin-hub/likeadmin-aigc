<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\CreativeAccess;
use InvalidArgumentException;

/**
 * A direct, named reference in the current message can select one pinned
 * project source. Never search by generated title, file name or recency.
 * This selects a source for a proposal, never permission to create a deck.
 */
final class CreativeProjectChoice
{
    private const SELECT='无法唯一确认这个项目版本，请从项目作品中选择原件。';

    public static function request(string $text): ?array
    {
        $text=trim($text);
        if (mb_strlen($text)>800) return null;
        $plain=CreativeAccess::unquoted($text);
        if (AgentTurn::inquiry($plain)
            || preg_match('/[?？]|假如|如果|比如|举例|例如|只想|只问|讨论|能否|能不能|怎么|如何|是否|暂停|\b(?:if|example|how|why)\b/iu',$plain)) return null;
        // Keep a named version only in its own explicit project reference.
        // A quoted title or example cannot supply the verb or the version.
        $plain=preg_replace_callback('/(?:项目版本|專案版本)?\h*(?:“[^”]*”|「[^」]*」|『[^』]*』|"[^"]*"|‘[^’]*’|《[^》]*》|\x60[^\x60]*\x60)/u',
            static fn($m)=>preg_match('/^(?:项目版本|專案版本)/u',$m[0])?$m[0]:' ',$text);
        $positive=[];
        foreach (preg_split('/[，,。;；!！\r\n]+/u',$plain,-1,PREG_SPLIT_NO_EMPTY) as $part) {
            $part=trim($part);
            if (preg_match('/^(?:请|但|也|先|并|其他|其它|其余|这次|再)*(?:不要只|别只)/u',$part)) continue;
            if (preg_match('/^(?:请|但|也|先|并|其他|其它|其余|这次|再)*(?:取消|忽略|不|别|禁止|无需|不用|do not\b|never\b|avoid\b|ignore\b|without\b)/iu',$part)) {
                if (preg_match('/(?:版|原图|原件|沿用|引用|使用|复用|[a-z]\h*方向|version)/iu',$part)) return null;
                continue;
            }
            $positive[]=$part;
        }
        $plain=implode('，',$positive);
        if (!preg_match('/(?:做|制作|创建|生成|设计|寫|製作|設計|創建|写|出一|整理).{0,48}(?:pptx?|演示文稿|幻灯片|簡報)|\b(?:make|prepare|create|draft|design)\b.{0,48}\b(?:pptx?|slide deck|presentation)\b/iu',$plain)) return null;
        if (preg_match('/(?:沿用|引用|使用|复用|用)\h*(?:不存在|已删除|失效|找不到)的?.{0,16}版/u',$plain)) throw new InvalidArgumentException(self::SELECT);
        $matches=[];
        foreach ($positive as $part) {
            if (!preg_match('/^(?:
                (?:请|請|帮我|幫我|这次|這次|再|并|就|\h)*(?:沿用|引用|使用|复用|複用|用)\h*
                (?<day>昨天|昨日|前天|今天|今日|上次|之前|刚才|剛才)?\h*
                (?:(?:选定|選定|选中|選中|保存|指定|选|選)(?:过|過|好|了)?)?的?\h*
                (?:(?:项目版本|專案版本)\h*[“「](?<name>[^”」\r\n]{1,32})[”」]
                    |(?:(?:方案|方向|版本)\h*)?(?<code>[a-z][a-z0-9_-]{0,11})\h*(?:版(?:本)?)?)
                |(?:please\h+)?(?:use|reuse)\h+(?:project\h+)?version\h+(?<en>[a-z][a-z0-9_-]{0,11})
            )\h*(?=$|[.]|或|和|以及|、|帮我|再|制作|做|生成|创建|设计|製作|整理|写|to\h+(?:make|create|prepare|draft))/ixuD',$part,$match,PREG_UNMATCHED_AS_NULL)) continue;
            if ($match['code']!==null && !preg_match('/版|方向|方案|[选選]|指定|保存/u',$match[0])
                && (strlen($match['code'])!==1 || !str_contains($match[0],'沿用'))) continue;
            $matches[]=$match;
        }
        if (!$matches) return null;
        $match=$matches[0];
        $rest=str_replace($match[0],'',$plain);
        if (count($matches)>1 || preg_match('/沿用|引用|复用|複用|或[者是]?|二选一|(?:和|以及|还有|、|改用)\h*[a-z]\h*版|\b(?:or|reuse|version)\b/iu',$rest)) throw new InvalidArgumentException(self::SELECT);
        return ['label'=>trim($match['name']??$match['code']??$match['en']),'day'=>match ($match['day']) {
            '昨天','昨日'=>1,'前天'=>2,'今天','今日'=>0,default=>null,
        }];
    }

    private static function key(string $label): string
    {
        return preg_match('/^(?:(?:版本|方案|方向|version)\h*)?([a-z][a-z0-9_-]{0,11})\h*(?:版(?:本)?)?$/iuD',$label,$m)
            ? strtolower($m[1]) : $label;
    }

    public static function select(array $request,array $pins,int $brandVersion): int
    {
        $key=self::key($request['label']);
        $matches=array_filter($pins,static fn($pin)=>$key!=='' && self::key($pin['label']??'')===$key);
        if (count($matches)!==1) throw new InvalidArgumentException(self::SELECT);
        $pin=reset($matches);
        if (($pin['brand_version']??0)!==$brandVersion) {
            throw new InvalidArgumentException('品牌资料已更新，请核对并手动选择要沿用的原件。');
        }
        // pinned_at is an ordering revision, not a timestamp. Older pins
        // without a date are still valid when referenced by name alone.
        if ($request['day']!==null && (empty($pin['selected_at'])
            || date('Y-m-d',$pin['selected_at'])!==date('Y-m-d',strtotime('-'.$request['day'].' days')))) {
            throw new InvalidArgumentException('选定日期与项目记录不符，请从项目作品中选择原件。');
        }
        return $pin['artifact'];
    }
}
