<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,CreativeAccess,CreativeOrder,PlanRevision,TaskRequirements,TurnInput};

/** A user-owned checklist, separate from the model's proposed roadmap.
 * Contains known nouns and counts only, never permission or source material. */
final class CreativeDelivery
{
    public static function targets(string $content,bool $extended=false): array
    {
        $id=CreativeSkills::command($content);
        if ($extended && $id && CreativeSkillBook::supports($id)) {
            $content=preg_replace('~^\s*/[a-z][a-z0-9_-]*\h*[：:，,]?\h*~u','',$content);
        } else {
            $content=substr($content,strlen(CreativeSkills::methodPrefix($content)));
        }
        return CreativeOrder::requested($content,$extended);
    }

    /** An inherited goal can supply a verified target. The current turn owns
     * confirmation mode, spending authority and the required delivery receipt. */
    public static function capture(array &$prefs,string $content,?array $targets=null): void
    {
        if (!AgentPilot::creative($prefs)) return;
        $extended=AgentPilot::orchestrated($prefs);
        $order=!empty($prefs['_work_contract'])?AgentWorkRequest::orderText($content):$content;
        $prefs['_deliverables']=$targets??self::targets($order,$extended);
        if ($extended) {
            if ($targets!==null && !isset($prefs['_requirements_version'])) return;
            TaskRequirements::identify($prefs);
            $plain=CreativeOrder::receiptWording($content);
            $policy=CreativeAccess::policy(TurnInput::fromEvents($plain,null,''),false,false,'',false,extended:true);
            // A title is data. A restriction on video does not waive proof
            // for a requested poster. Only whole-order previews suppress it.
            $prefs['_requires_receipt']=!$policy->readOnly && !$policy->draftOnly
                && !preg_match('/方案|报价|估价|大纲|提纲|先看|先聊|确认后|选定后|(?:不要|不必|别|暂不|先不)(?:再|直接)?(?:生成|制作)(?:任何)?(?:成品|文件|作品)?(?:[，,；;。！\s]|$)|\b(?:price|draft|outline|advice|before approval)\b/iu',$plain)
                && (bool)array_filter($prefs['_deliverables'],static fn($item)=>$item['tool']!=='text');
            // A scoped entrance can answer or suggest switching tools. That
            // reply has no outstanding file receipt outside the selected scope.
            if (!empty($prefs['_turn']) && !array_filter($prefs['_deliverables'],
                static fn($item)=>$item['tool']!=='text' && AgentTurn::allows($prefs['_turn'],$item['tool']))) {
                $prefs['_requires_receipt']=false;
            }
        }
    }

    public static function resumePlan(array &$prefs,string $content,array $remaining): void
    {
        if (isset($prefs['_requirements_version'])) $prefs['mode']='ask';
        self::capture($prefs,$content,$remaining);
    }

    /** Only an explicit continuation can carry a prior user's checklist past
     * a clarification. Never copy a model instruction, file ID, price, quote
     * or authorization. A changed scope always wins. */
    public static function remaining(array $prefs,string $content,array $work,array $previous): array
    {
        if (!AgentPilot::orchestrated($prefs) || !empty($prefs['_turn']) || !empty($prefs['_guided'])
            || ($work['state']??'')!=='needs_input' || empty($work['later']) || !$previous) return [];
        $text=CreativeAccess::unquoted($content);
        if (CreativeOrder::restricted($text)
            || preg_match('/别做|不要|取消|去掉|删掉|不做|不再|不用|只做|先不|暂时不|仅做|改为|改成|只讨论|只回答|[?？]|\b(?:only|skip|cancel|instead|without|do not)\b/iu',$text)
            || !preg_match('/(?:后面|后续|其余|其他|剩下)(?:的)?(?:步骤|安排|部分|计划|任务|流程)?(?:照旧|不变|按原计划|继续)|(?:继续|接着)(?:按|执行|做)?(?:原|之前的|刚才的|上次的)(?:计划|流程|安排)|\b(?:keep the rest (?:unchanged|as planned)|continue (?:the )?(?:original|previous) plan)\b/iu',$text)) return [];
        $current=$prefs['_deliverables']??[];
        $next=$work['next']['tool_code']??'';
        $pending=[$next,...array_column($work['later'],'tool_code')];
        if (count($current)>1 || ($current && ($current[0]['tool']!==$next || $current[0]['count']!==1))) return [];
        // Match unambiguous single outputs. A model-invented stage or a
        // repeated kind cannot enlarge the user's previous order.
        $remaining=[];
        foreach ($pending as $code) {
            $items=array_values(array_filter($previous,static fn($item)=>$item['tool']===$code));
            if (count($items)!==1 || $items[0]['count']!==1 || isset($remaining[$code])) return [];
            $remaining[$code]=$items[0];
        }
        if ($current && $current[0]['kind']!==$remaining[$next]['kind']) return [];
        return array_values($remaining);
    }

    /** Apply accepted edits only. A specification-only edit keeps the
     * checklist. Explicit scope changes replace the relevant open targets. */
    public static function amend(array &$prefs,string $content,string $edit): void
    {
        unset($prefs['_presentation_needs_input'],$prefs['_work_request']);
        if (!AgentPilot::creative($prefs)) return;
        if (AgentPilot::orchestrated($prefs)) {
            $prefs['_deliverables']??=self::targets($content,true);
            $state=$prefs['_sequence']??[];
            if (!empty($state['active']) && !empty($state['extended']) && PlanRevision::stopsAll($edit,$state)) {
                $next=PlanRevision::stop($state,$edit);
                self::revise($prefs,$state,$next);
                $prefs['_sequence']=$next;
                return;
            }
            if ($kind=TaskRequirements::removal($edit)) {
                if (!TaskRequirements::remove($prefs,$kind) && !empty($state['active'])) {
                    $prefs['_sequence']['state']='needs_input';
                    $prefs['_sequence']['ambiguous_edit']=true;
                    unset($prefs['_sequence']['scope']);
                }
                return;
            }
            // Model-proposed replacements retire an old target only when
            // the matching stage change is accepted under the lease.
            $changes=self::targets($edit,true);
            $append=preg_match('/(?:另|新增|增加|追加|再做|再加|补上|加上)/u',CreativeAccess::unquoted($edit));
            foreach ($changes as $item) {
                $prior=array_column($prefs['_deliverables'],'kind');
                $index=array_search($item['kind'],$prior,true);
                if ($index===false || $append) {
                    $prefs['_deliverables'][]=$item;
                } elseif (count(array_keys($prior,$item['kind'],true))===1
                    && preg_match('/[0-9一二两三四五六七八九十]+\h*[条张支个份幅句]/u',$edit)) {
                    $prefs['_deliverables'][$index]['count']=$item['count'];
                }
            }
            return;
        }
        $prior=$prefs['_deliverables']??self::targets($content);
        $changes=self::targets($edit,AgentPilot::orchestrated($prefs));
        $remaining=[];
        foreach ($prior as $item) {
            $label=preg_quote($item['label'],'/');
            if (preg_match('/(?:取消|不再做|不要|不做|去掉|删掉|不用做)(?:制作|生成)?(?:这张|这条|这个|后续的)?'.$label.'|'.$label.'(?:不做了|取消|不要了)/u',$edit)) continue;
            $remaining[]=$item;
        }
        if ($changes && preg_match('/(?:只要|只做|仅做|全部改为|改成只|换成只)/u',$edit)) $remaining=[];
        if ($changes && !preg_match('/(?:另|新增|增加|追加|再做|再加|补上|加上)/u',$edit)) {
            $kinds=array_column($changes,'kind');
            $remaining=array_filter($remaining,static fn($item)=>!in_array($item['kind'],$kinds,true));
        }
        $prefs['_deliverables']=[...$remaining,...$changes];
    }

    /** Only a user-cited replacement of an active stage can retire it. */
    public static function revise(array &$prefs,array $old,array $next): void
    {
        if (!isset($prefs['_deliverables'])) return;
        $keep=[];
        foreach ([$old['first'],...array_column($old['completed'],'tool_code')] as $tool) {
            $keep[$tool]=($keep[$tool]??0)+1;
        }
        $replaced=false;
        $targets=[];
        foreach ($prefs['_deliverables'] as $item) {
            $tool=$item['tool'];
            if (($keep[$tool]??0)>0) --$keep[$tool];
            elseif ($next['state']==='stopped' && $tool!=='text') continue;
            elseif (!$replaced && $tool===($old['active']['tool_code']??'') && $tool!==($next['active']['tool_code']??'')) {
                $replaced=true;
                if (!empty($old['extended']) && ($replacement=PlanRevision::replacement($next['active']['instruction']??''))) {
                    $targets[]=$replacement;
                }
                continue;
            }
            $targets[]=$item;
        }
        $prefs['_deliverables']=$targets;
        if (!empty($old['extended']) && isset($prefs['_requirements_version'])) TaskRequirements::identify($prefs);
    }

    /** Independent text is an output of the existing inference. It can
     * survive a later media failure. It can never grant an extra effect. */
    public static function record(array $run,array $rows): void
    {
        if (!$rows) return;
        \think\facade\Db::transaction(static function()use($run,$rows){
            $current=AgentStore::owner('run',(int)$run['tenant_id'],(int)$run['user_id'])
                ->where(['id'=>$run['id'],'session_id'=>$run['session_id']])->lock(true)->find();
            $prefs=AgentStore::json($current['preferences']??'');
            if (!AgentPilot::creative($prefs) || $current['status']!=='running' || $current['phase']!=='chat'
                || empty($run['lease_token']) || $run['lease_token']!==$current['lease_token']
                || $current['cancel_requested'] || (int)$current['lease_until']<=time()
                || $current['content']!==$run['content'] || !empty($prefs['_sequence']['active'])) {
                throw new \InvalidArgumentException('创作要求已变化，未保存旧文案。');
            }
            $rows=CreativeOrder::writing($prefs['_deliverables']??self::targets($current['content']),$rows);
            if (isset($prefs['_delivered_writing'])) {
                if ($prefs['_delivered_writing']!==$rows) throw new \InvalidArgumentException('当前文字已保存，请在下一轮修改。');
                return;
            }
            $prefs['_delivered_writing']=$rows;
            AgentStore::update($current,['preferences'=>AgentStore::encode($prefs)]);
            AgentStore::event($current,'writing.saved',['count'=>count($rows)]);
        });
    }

    /** Only scoped, registered results can fulfill a file request. Do not
     * count a model promise, an earlier project asset or a retry twice. */
    public static function review(array $run,array $prefs,?array $delivery,array $documents,array $views,array $steps,?array $studio=null,bool $needsOriginal=false): ?array
    {
        if (!AgentPilot::creative($prefs)) return $delivery;
        $sequence=$prefs['_sequence']??[];
        $waiting=$needsOriginal || ($sequence['state']??'')==='needs_input' || (!$studio && (!empty($prefs['_presentation_needs_input']) || !empty($prefs['_work_request']['needs_input'])));
        $writing=$prefs['_delivered_writing']??[];
        $extended=AgentPilot::orchestrated($prefs);
        if (!$delivery && !$waiting && !$writing && !$studio
            && (!$extended || empty($prefs['_requires_receipt']) || $run['status']!=='success')) return null;
        $delivery??=['total'=>0,'completed'=>0,'artifact_ids'=>[],'phase'=>'pending'];
        $items=$prefs['_deliverables']??(empty($prefs['_guided'])?self::targets($run['content']):[]);
        $imageKinds=array_unique(array_column(array_filter($items,static fn($item)=>$item['tool']==='aigc_image'),'kind'));
        $evidence=$seen=$unknown=[];
        $studioDone=false;
        if ($studio) {
            $studioDone=($studio['state']??'')==='delivered' && !empty($studio['revision'])
                && $studio['revision']===($studio['verified_revision']??null);
            ++$delivery['total'];
            if ($studioDone) {
                ++$delivery['completed'];
                $evidence['presentation'][]=1;
            }
            $delivery['phase']=$delivery['completed']===$delivery['total']?'ready':'pending';
            if (!in_array('presentation',array_column($items,'tool'),true)) {
                $items[]=['kind'=>'slides','count'=>1]+CreativeOrder::describe('slides');
            }
        }
        foreach ($documents as $id) {
            if ($id>0 && !isset($seen[$id])) {
                $evidence['document'][]=1;
                $seen[$id]=true;
            }
        }
        foreach ($views as $i=>$step) {
            if (!empty($step['superseded']) || !empty($step['removed']) || $step['status']!=='success'
                || empty($step['task_id']) || !empty($step['delivery_issue'])) continue;
            $ids=array_filter($step['artifact_ids'],static fn($id)=>$id>0 && !isset($seen[$id]));
            if (!$ids) continue;
            $code=$step['tool_code'];
            if ($code==='aigc_image' && count($imageKinds)===1
                && CreativeOrder::conflictsWithImage(reset($imageKinds),(string)($step['title']??''))) continue;
            $seen+=array_fill_keys($ids,true);
            $codeKey=$code;
            if ($code==='aigc_image' && count($imageKinds)>1) {
                $codeKey.=':'.CreativeOrder::imageKind((string)($step['title']??''));
            }
            $evidence[$codeKey][]=count(array_unique($ids));
            $result=AgentStore::json($steps[$i]['result']??'');
            $rows=(array)($result['results']??[]);
            if ($extended) {
                foreach (CreativeMediaEvidence::project((int)$step['id'],$code,$rows,count($ids)) as $measurement) {
                    $delivery['measurements'][]=$measurement;
                }
            }
            $checks=AgentMediaOptions::unverified($code,$step['params'],$rows,count($ids));
            if ($checks) $unknown[]=['step_id'=>(int)$step['id'],'fields'=>$checks];
        }
        if ($unknown) $delivery['unverified']=$unknown;
        if ($writing) $delivery['writing']=$writing;
        $copies=array_count_values(array_column($writing,'kind'));
        $missing=false;
        foreach ($items as $item) {
            $tool=$item['tool'];
            if ($tool==='text') {
                $kind=$item['kind'];
                $received=min($item['count'],$copies[$kind]??0);
                $copies[$kind]=($copies[$kind]??0)-$received;
            } else {
                // Two variations of a poster in one job are not proof that
                // a second, independent cover job has also been delivered.
                if ($tool==='aigc_image' && count($imageKinds)>1) $tool.=':'.$item['kind'];
                $received=0;
                do {
                    if (empty($evidence[$tool])) break;
                    $received+=min($item['count']-$received,array_shift($evidence[$tool]));
                } while ($extended && $received<$item['count']);
            }
            $delivery['items'][]=$item+['received'=>$received];
            if ($received<$item['count']) {
                $missing=true;
                if ($extended) $delivery['missing'][]=array_replace($item,['count'=>$item['count']-$received]);
            }
        }
        if ($waiting) $delivery['phase']='needs_input';
        elseif ($studio && !$studioDone) $delivery['phase']='pending';
        elseif ($missing && in_array($run['status'],['success','partial_success'],true)) $delivery['phase']='incomplete';
        elseif (($missing || in_array($sequence['state']??'',['planned','continuing'],true)) && $delivery['phase']==='ready') $delivery['phase']='pending';
        return $delivery;
    }
}
