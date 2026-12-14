<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Plan user-visible work from the outline, the committed cursor and actual outstanding checks. */
final class WorkPlan
{
    public static function fromPage(array $r): int
    {
        $c=$r['context']??[];
        if (!empty($r['policy']['collaboration'])||isset($c['reconcile'])) return 0;
        if (in_array($r['state']??'',['queued','brief','plan','direct'],true)) return 1;
        if (($r['state']??'')!=='compose') return 0;
        $n=($c['cursor']??0)+1;
        while (isset($c['agenda']['held'][$n])||((!empty($c['working'])||isset($c['correction']))&&$n===PptPlanner::page($c))) ++$n;
        return $n<=count($c['plan']??[])?$n:0;
    }

    public static function guides(array $book,array $r): array
    {
        $mail=$book['brief']['guidance']??[];
        return $mail&&$mail['run']==($r['id']??null)?$mail['entries']:($r['context']['guides']??[]);
    }

    public static function guide(array &$book,array $r,array $input): void
    {
        $from=self::fromPage($r);
        if (!$from||$from!==(int)($input['from_page']??0)) throw new InvalidArgumentException('可调整的页面已变化，请核对进度后重试');
        $entries=self::guides($book,$r);
        if (count($entries)>=6) throw new InvalidArgumentException('本轮排版要求已满，请暂停后继续');
        $note=trim(Deck::text($input['instruction']??null,500,true));
        if (preg_match('/(?:暂停|暫停|终止|停止|取消|删[除掉]?|重写|重寫|增[加删]|新[增建]|改[为成]\s*\d+\s*[页頁]|[替更修]改?(?:数据|文案|[数數]字)|不要(?:[配图圖]|再)|\b(?:cancel|pause|delete|rewrite|stop|remove)\b)/iu',$note)) {
            throw new InvalidArgumentException('涉及内容或任务范围，请使用暂停调整');
        }
        $c=$r['context'];
        $except=array_keys($c['agenda']['held']??[]);
        if ((!empty($c['working'])||isset($c['correction']))&&PptPlanner::page($c)>$from) $except[]=PptPlanner::page($c);
        $entries[]=['from'=>$from,'instruction'=>$note]+($except?['except'=>$except]:[]);
        $book['brief']['guidance']=['run'=>(int)$r['id'],'entries'=>$entries];
    }

    /** A single, explicit replacement of pending body copy. No added work, images or change in scope. */
    public static function replacement(string $instruction,int $pages): ?array
    {
        if (!preg_match('/^(?:请|把)?\h*(?:(?:末页|最后一页)|第\h*(\d{1,2})\h*页)\h*(?:正文)?\h*(?:只(?:保留|留|写)(?:一条|一句)|正文改为|正文换成)\h*[,，:：]\h*([^\r\n]{1,180})$/u',trim($instruction),$m)) return null;
        $copy=trim($m[2]);$page=$m[1]===''?$pages:(int)$m[1];
        if ($page<1||$page>$pages||$copy===''||preg_match('/^[-*•]|[。！？!?；;].+|第\s*\d+\s*页|暂停|停止|取消|配图|生成图片|新建|删除页面/u',$copy)) return null;
        return compact('copy','page');
    }

    public static function replace(array &$book,array $r,array $input): int
    {
        $c=$r['context'];$plan=$c['plan']??[];
        $from=self::fromPage($r);
        $change=self::replacement($input['instruction'],count($plan));
        $target=$change['page']??0;
        // The worker can claim a different page after the card is displayed without
        // committing a new revision. A named replacement still refers to the same
        // unstarted page. Range-based layout guidance must continue using an exact cursor.
        $seen=(int)($input['from_page']??0);
        $justClaimed=$seen===(int)($c['cursor']??0)+1&&$seen<$from&&
            (!empty($c['working'])||isset($c['correction']))&&PptPlanner::page($c)===$seen;
        if ($r['state']!=='compose'||!$from||($from!==$seen&&!$justClaimed)||$target<$from||
            isset($c['agenda']['held'][$target])||!empty($c['design']['scenes'][$target])||
            !empty($plan[$target-1]['rows'])||!empty($plan[$target-1]['missing'])||!empty($c['redesign'])||!empty($c['instruction'])||!empty($c['reconcile'])||!empty($c['receipt'])||
            (!empty($c['working'])||isset($c['correction']))&&$target===PptPlanner::page($c)) {
            throw new InvalidArgumentException('该页已进入排版、含数据或素材，或内容要求不明确。请刷新进度，必要时暂停调整。');
        }
        $entries=self::guides($book,$r);
        if (count($entries)>=6) throw new InvalidArgumentException('本轮补充要求已满，请暂停后继续');
        $entries[]=$change+['from'=>$target,'instruction'=>$input['instruction'],'command'=>$input['command_id']];
        $book['brief']['guidance']=['run'=>(int)$r['id'],'entries'=>$entries];
        return $target;
    }

    /** Resolve repeated edits in receipt order before the first layout request for this page. */
    public static function applyReplacement(array &$c,int $page): void
    {
        $latest=null;
        foreach ($c['guides']??[] as $entry) {
            if (isset($entry['copy'])&&$entry['page']===$page) $latest=$entry;
        }
        if (!$latest||isset($c['applied_copy'][$latest['command']])) return;
        $i=$page-1;
        $p=$c['plan'][$i]??[];
        if (!$p||!empty($p['rows'])||isset($c['agenda']['held'][$page])||$page<=($c['cursor']??0)||
            !empty($c['design']['scenes'][$page])||!empty($c['correction']))
            throw new InvalidArgumentException('页面已发生变化，请暂停后核对补充要求');
        // Preserve the heading and its evidence, never reuse previous notes to contradict the user.
        $p['summary']=$latest['copy'];
        $p['blocks']=[];$p['notes']='';$p['evidence']='';$p['visual']='';
        unset($p['verified_differences']);
        $c['plan'][$i]=$p;
        $c['page_tasks'][$i]=['page'=>$page,'intent'=>'statement'];
        $c['director'][$page]='statement';
        $c['facts']=($c['facts']??'')."\n".$latest['copy'];
        $c['applied_copy'][$latest['command']]=$page;
    }

    /** Explicit final copy is content, never a command to rewrite it or to change budgets. */
    public static function supplied(string $text,int $count): ?array
    {
        $lines=preg_split('/\R/u',trim($text));
        if (!in_array(trim(array_shift($lines)),['按逐页定稿排版','按逐頁定稿排版','Layout approved slides'],true)) return null;
        $plan=[];
        foreach ($lines as $line) {
            if (trim($line)==='') continue;
            $parts=array_map('trim',preg_split('/[|｜]/u',$line));
            if (count($parts)<2||count($parts)>8||in_array('',$parts,true)) {
                throw new \InvalidArgumentException('请每页写一行，用竖线分隔标题、摘要和最多六个要点');
            }
            $plan[]=['title'=>array_shift($parts),'summary'=>array_shift($parts),'blocks'=>$parts];
        }
        if (count($plan)!==$count) throw new \InvalidArgumentException('逐页定稿行数与指定页数不一致');
        return $plan;
    }

    public static function tasks(array $plan,array $raw=[]): array
    {
        $tasks=[];
        foreach ($plan as $i=>$p) {
            $kind=$raw[$i]['intent']??'';
            if (!empty($p['rows'])) $kind='evidence';
            elseif (!in_array($kind,['opening','comparison','sequence','action','statement'],true)) {
                $kind=$i===0?'opening':($i===count($plan)-1?'action':'statement');
            }
            $tasks[]=['page'=>$i+1,'intent'=>$kind];
        }
        return $tasks;
    }

    private static function pageNumber(string $value): int
    {
        if (ctype_digit($value)) return (int)$value;
        $digits=array_flip(mb_str_split('零一二三四五六七八九'));
        $digits['两']=$digits['兩']=2;
        if (!str_contains($value,'十')) return $digits[$value]??0;
        [$tens,$ones]=explode('十',$value,2);
        return ($digits[$tens]??1)*10+($digits[$ones]??0);
    }

    /** Only layout choices are revisable here. Copy, data, page counts and paid capabilities stay fixed. */
    public static function task(array $c,int $page): array
    {
        $task=$c['page_tasks'][$page-1]??['page'=>$page,'intent'=>'statement'];
        $notes=[];
        foreach ($c['guides']??[] as $entry) {
            if (isset($entry['copy'])||$entry['from']>$page||in_array($page,$entry['except']??[],true)) continue;
            $note=$entry['instruction'];
            $applicable=[];
            $applies=true;
            foreach (preg_split('/[，,；;。\n]/u',$note) as $clause) {
                $clause=trim($clause);
                if ($clause==='') continue;
                // Carry scope through a list of instructions until another explicit target.
                if (preg_match('/末[页頁]|最后一页|最後一頁|结尾|結尾|last slide/iu',$clause)) {
                    $applies=$page===count($c['plan']??[]);
                } elseif (preg_match('/第\s*(\d+|[一二两兩三四五六七八九]?十[一二三四五六七八九]?|[一二两兩三四五六七八九])\s*[页頁]|\bslide\s*(\d+)/iu',$clause,$n)) {
                    $applies=self::pageNumber($n[2]??$n[1])===$page;
                } elseif (preg_match('/后[续面]|後[續面]|所有[页頁]|每[页頁]|整[稿套]|接下[来來]|all slides|remaining/iu',$clause)) {
                    $applies=true;
                }
                if (!$applies) continue;
                $applicable[]=$clause;
                if ($task['intent']==='evidence'||preg_match('/不要|禁止|避免|[别別]|不用|without|avoid/iu',$clause)) continue;
                if (preg_match('/[对對]比|[对對]照|compare|comparison/iu',$clause)) $task['intent']='comparison';
                elseif (preg_match('/步[骤驟]|流程|[时時][间間][轴軸]|sequence|timeline/iu',$clause)) $task['intent']='sequence';
                elseif (preg_match('/行动清单|行動清單|行动项|checklist/iu',$clause)) $task['intent']='action';
                elseif (preg_match('/大字|结论先行|結論先行|headline/iu',$clause)) $task['intent']='statement';
            }
            if ($applicable) $notes[]=implode('，',$applicable);
        }
        if ($notes) $task['layout_updates']=$notes;
        return $task;
    }

    public static function view(array $book,array $r): array
    {
        if (!$r) return [];
        $c=$r['context'];$state=$r['state'];
        $c['guides']=self::guides($book,$r);
        $items=[];
        $add=static function($key,$status,$page=0,$intent='')use(&$items){
            $items[]=compact('key','status','page','intent');
        };
        $running=in_array($state,Projects::ACTIVE,true);
        if (!empty($r['policy']['collaboration'])) {
            $observed=!empty($c['observations']);
            $add('inspect',$observed||$state==='done'||$state==='proposal'?'done':($running?'active':'stopped'));
            if (!empty($c['kernel']['rejections'])) $add('rethink',$running?'active':($state==='done'||$state==='proposal'?'done':'stopped'));
            $add(!empty($c['scope'])?'draft':'answer',$running?($observed?'active':'next'):(in_array($state,['done','proposal'],true)?'done':'stopped'));
            return $items;
        }
        if (!empty($c['instruction'])&&empty($c['generated'])) {
            $add(!empty($c['redesign'])?'reflow':($state==='review'?'proof':'draft'),$running?'active':(in_array($state,['done','proposal'],true)?'done':'stopped'));
            return $items;
        }
        $planned=count($c['plan']??[]);
        $done=count($c['generated']??[]);
        $end=$state==='done';
        $add('outline',$planned?'done':($running?'active':'stopped'));
        if (!$planned&&$end) return [];
        $add('direction',isset($c['design'])?'done':($state==='direct'?'active':'next'));
        foreach ($c['plan']??[] as $i=>$p) {
            $task=self::task($c,$i+1);
            $now=$state==='compose'&&$i+1===PptPlanner::page($c);
            $add($now&&isset($c['correction'])?'repair':'compose',($i<$done||isset($c['agenda']['held'][$i+1]))?'done':($now?'active':'next'),$i+1,$task['intent']);
        }
        if (!empty($c['slots'])) $add('illustrate',$state==='illustrate'?'active':'next');
        if (!empty($r['policy']['auto_review'])) {
            $add('proof',$state==='proof'?'active':(!empty($c['audits'])?'done':($end?'stopped':'next')));
            if ($state==='verify') $add('verify','active');
            $ids=array_flip(array_column($book['document']['slides'],'slide_id'));
            foreach ($c['agenda']['review_queue']??[] as $pending) $add('reflow',$end?'stopped':'next',$pending['page']);
            foreach ($c['reflow']??[] as $j=>$id) if (isset($ids[$id])) {
                $add($j===0&&$state==='jury'?'jury':'reflow',$j===0&&in_array($state,['reflow','jury'],true)?'active':'next',$ids[$id]+1);
            }
        }
        $add('check',isset($c['quality'])?'done':($running?'next':'stopped'));
        if (in_array($state,['paused','failed','canceled'],true)) {
            foreach ($items as &$item) if ($item['status']!=='done') $item['status']='stopped';
        }
        return $items;
    }
}
