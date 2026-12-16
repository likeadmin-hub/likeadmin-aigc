<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use think\facade\Db;
use app\common\service\agent\{AgentPilot,PlanRevision,TaskPlanner,TaskRequirements};
use app\common\service\open_platform\OpenAssets;

/** Bounded continuations inside one owned run; never submits or authorizes a paid task. */
final class AgentSequenceService
{
    public static function state(array $run): array
    {
        return (array)(AgentStore::json($run['preferences'])['_sequence'] ?? []);
    }

    /** A document is delivered without a media step. Count only a receipt
     * from this run when a later stage fails, never a referenced older file. */
    public static function hasPriorDelivery(array $run): bool
    {
        $state=self::state($run);
        if (empty($state['active'])) return false;
        $prior=$state['input_ids']??[];
        if (!$prior && TaskPlanner::started($state)) $prior=$state['receipts'][1];
        if (!$prior) return false;
        $rows=AgentStore::owner('artifact',(int)$run['tenant_id'],(int)$run['user_id'])
            ->where(['session_id'=>$run['session_id'],'run_id'=>$run['id']])
            ->whereIn('id',$prior)->column('data');
        foreach ($rows as $data) if (!empty(AgentStore::json($data)['file_id'])) return true;
        return false;
    }
    public static function configure(array $run,array $items,string $first='',bool $preparedPreview=false,bool $live=false): array
    {
        AgentTopicService::assertResolved($run);
        $prefs=AgentStore::json($run['preferences']);
        $extended=AgentPilot::orchestrated($prefs);
        $turn=$prefs['_turn']??[];
        if ($turn) throw new \InvalidArgumentException('请从通用对话发起多工具任务。');
        $allowed=$extended ? CreativeToolRegistry::followups($run)
            : [...array_keys(AgentCapabilityCatalog::all((int)$run['tenant_id'],(int)$run['user_id'])),'document'];
        if ($first!==''&&!in_array($first,$allowed,true)) throw new \InvalidArgumentException('当前工具不可用。');
        $creative=\app\common\service\agent\AgentPilot::creative(AgentStore::json($run['preferences']));
        $stages=TaskPlanner::continuations($items,$allowed,$creative,1,$extended);
        if ($extended && empty($prefs['_guide_version']) && empty($prefs['_prior_plan']) && !AgentStore::json($run['attachments']??[])) {
            $stages=CreativeFlow::linkPoster($run['content'],$prefs['_deliverables']??[],$first,$stages);
        }
        if ($extended && empty($prefs['_sequence'])) {
            $limits=AgentDialogueDecision::policy($run,$prefs,!empty($prefs['_prior_plan']))?->stageLimits();
            \app\common\service\agent\CreativeOrder::assertStages($limits,$first,$stages);
        }
        if ($extended && $first==='presentation') throw new \InvalidArgumentException('演示文稿须放在最后一步。');
        return Db::transaction(static function()use($run,$stages,$first,$preparedPreview,$live){
            $current=self::lock($run);$preferences=AgentStore::json($current['preferences']);$state=self::state($current);
            if($state){
                if(($state['original']??[])!==$stages)throw new \InvalidArgumentException('后续安排已保存，请完成当前步骤；调整目标请重新发起请求');
            }else{
                $preferences['_sequence']=['first'=>$first,'original'=>$stages,'pending'=>$stages,'active'=>null,'completed'=>[],'step_floor'=>0,'artifact_floor'=>0,'replies'=>[],'state'=>'planned'];
                // A later revision may need an earlier file even for an initially linear plan.
                if (\app\common\service\agent\AgentPilot::creative($preferences)) $preferences['_sequence']['receipts']=[];
                // Only the execution mode belongs in the plan. If the private
                // receipt disappears, the next stage still knows not to pay again.
                if (AgentPilot::orchestrated($preferences)) $preferences['_sequence']['extended']=true;
                if ($preparedPreview) $preferences['_sequence']['prepared_preview']=true;
                if ($live && !$preparedPreview) CreativeFlow::seal($current,$preferences,$first);
                AgentStore::update($run,['preferences'=>AgentStore::encode($preferences)]);
                AgentStore::event($run,'sequence.planned',['stages'=>array_column($stages,'title')]);
            }
            return ['scheduled'=>true,'instruction'=>'后续安排已保存。现在只为当前已具备素材的步骤调用 plan_creation；缺资料先询问。系统会在当前生成成功后恢复执行后续步骤，根据运行模式自动执行或通过方案按钮确认。后续尚未估价，不能声称费用已确认。'];
        });
    }
    private static function lock(array $run): array
    {
        $current=AgentStore::owner('run',(int)$run['tenant_id'],(int)$run['user_id'])->where('id',$run['id'])->lock(true)->find();
        if(!$current||empty($run['lease_token'])||$current['lease_token']!==$run['lease_token']||(int)$current['cancel_requested'])throw new \InvalidArgumentException('已停止后续执行');
        return $current;
    }
    /** The plan and its replayable decision commit together. A worker
     * cannot recover the new tool against the previous stage or vice versa. */
    public static function sealChoice(array $run,array $choice,array $menu): array
    {
        if (!isset($choice['replace'])) {
            AgentRecovery::mark($run,'choice',['choice'=>$choice]);
            return [$run,$choice];
        }
        return Db::transaction(static function()use($run,$choice,$menu){
            $allowed=$menu['then']??array_keys((array)$menu['drafts']);
            if (in_array('document',$menu['actions']??[],true)) $allowed[]='document';
            $current=self::reviseLocked($run,$choice,$allowed);
            unset($choice['then'],$choice['replace']);
            AgentRecovery::mark($current,'choice',['choice'=>$choice]);
            return [$current,$choice];
        });
    }

    /** Native tools still need the same authorisation as a typed draft.
     * Their transport owns subsequent receipts, not the dialogue decoder. */
    public static function reviseNative(array $run,array $choice): array
    {
        $tools=AgentCapabilityCatalog::all((int)$run['tenant_id'],(int)$run['user_id']);
        $allowed=AgentPilot::orchestrated(AgentStore::json($run['preferences']))?CreativeToolRegistry::followups($run)
            :array_values(array_filter(array_keys($tools),[AgentDialogueDecision::class,'isMedia']));
        return Db::transaction(static fn()=>self::reviseLocked($run,$choice,$allowed));
    }

    private static function reviseLocked(array $run,array $choice,array $allowed): array
    {
        $current=self::lock($run);
        $prefs=AgentStore::json($current['preferences']);
        $seen=AgentStore::json($run['preferences']);
        if (($prefs['_task_mode']??'')!=='pilot'||!empty($prefs['_workspace'])||empty($prefs['_sequence']['active'])
            ||empty($prefs['_guide_v2'])||empty($prefs['_guide_version'])||!empty($prefs['_turn'])
            ||$prefs['mode']!=='ask'||$current['content']!==$run['content']
            ||$prefs['_guide_version']!==($seen['_guide_version']??null)
            ||$prefs['_sequence']!==($seen['_sequence']??null)) {
            throw new \InvalidArgumentException('任务已更新，请查看最新安排。');
        }
        $state=$prefs['_sequence'];
        self::assertUncommitted($current,$state);
        if (($prefs['_decision_channel']??'')==='native'||AgentDialogueDecision::unified($prefs)) {
            $input=AgentGuidance::accepted($current);
            $changes=$input->changes(count($state['completed'])+2);
            if (!array_filter($changes,static fn($text)=>str_contains($text,trim($choice['replace'])))) {
                throw new \InvalidArgumentException('未找到本阶段的调整依据，已保留之前的作品。');
            }
        }
        $next=PlanRevision::apply($state,$current['content'],$choice,$allowed,$input??null);
        CreativeDelivery::revise($prefs,$state,$next);
        $prefs['_sequence']=$next;
        $current['preferences']=AgentStore::encode($prefs);
        AgentStore::update($current,['preferences'=>$current['preferences']]);
        AgentStore::event($current,'sequence.revised',['version'=>$prefs['_guide_version'],
            'from'=>$state['active']['tool_code'],'to'=>$next['active']['tool_code']??'','pending'=>count($next['pending'])]+TaskRequirements::journal($prefs));
        return $current;
    }

    public static function assertUncommitted(array $run,array $state): void
    {
        foreach (['step','artifact'] as $kind) {
            if (AgentStore::owner($kind,(int)$run['tenant_id'],(int)$run['user_id'])->where('run_id',$run['id'])
                ->where('id','>',(int)$state[$kind.'_floor'])->count()) {
                throw new \InvalidArgumentException('这一步已保存，请在下一条消息中调整。');
            }
        }
    }

    public static function assertTool(array $run,string $code): void
    {
        $prefs=AgentStore::json($run['preferences']);
        $turn=$prefs['_turn']??[];
        if ($turn&&!AgentTurn::allows($turn,$code)) throw new \InvalidArgumentException('此操作与本轮选定的创作方式不符');
        $state=self::state($run);
        if (($state['state']??'')==='needs_input') throw new \InvalidArgumentException('需要确认新的素材或安排后才能继续。');
        if (($state['state']??'')==='stopped') throw new \InvalidArgumentException('已停止后续执行');
        $active=$state['active']??null;
        if (!$active && AgentPilot::orchestrated($prefs)) {
            $allowed=AgentDialogueDecision::policy($run,$prefs,!empty($prefs['_prior_plan']))?->restrictedOutputs();
            if ($allowed!==null&&!isset($allowed[$code])) throw new \InvalidArgumentException('该操作超出本轮指定的创作范围。');
        }
        if (!$active && ($state['state']??'')==='planned' && !empty($state['extended']) && empty($state['first'])) {
            $limits=AgentDialogueDecision::policy($run,$prefs,!empty($prefs['_prior_plan']))?->stageLimits();
            \app\common\service\agent\CreativeOrder::assertStages($limits,$code,$state['original']);
        }
        if($active&&$active['tool_code']!==$code)throw new \InvalidArgumentException('当前后续步骤只允许执行'.$active['title'].'，不能新增其他收费工具');
    }
    /** Recheck live ownership at the point of use. A dependent generation
     * cannot silently degrade into an unrelated text-to-video request. */
    public static function bindInputs(array $run,string $code,array $params): array
    {
        $state=self::state($run);
        if (empty($state['active'])) return CreativeImageReference::bind($run,$code,$params);
        if (empty($state['input_ids'])) {
            if (TaskPlanner::started($state) && !empty($params['reference_images'])) {
                // Independent jobs may still reference the user's current attachments.
                $uploads=array_column(AgentStore::json($run['attachments']??[]),'file_id');
                if (!is_array($params['reference_images'])||array_diff($params['reference_images'],$uploads)) {
                    throw new \InvalidArgumentException('独立步骤不能引用未指定的前序作品。');
                }
            }
            return $params;
        }
        $outputs=self::outputs($run);
        if (array_diff($state['input_ids'],array_column($outputs,'artifact_id'))) {
            throw new \InvalidArgumentException('上一步的作品已不可用，请重新选择素材。');
        }
        if (!in_array($code,['aigc_image','aigc_video'],true)) return $params;
        $ids=array_column(array_filter($outputs,static fn($row)=>$row['kind']==='image'),'file_id');
        if (!$ids) return $params;
        if (empty($params['reference_images'])&&(count($ids)===1||(!empty($state['extended']) && count($ids)<=8))) {
            $params['reference_images']=$ids;
        }
        $refs=$params['reference_images']??[];
        if (!is_array($refs)||!$refs||array_filter($refs,static fn($id)=>!in_array($id,$ids,true))
            || (!empty($state['extended']) && (array_diff($ids,$refs) || count(array_unique($refs))!==count($refs)))) {
            throw new \InvalidArgumentException('后续创作需选择上一步实际生成的图片。');
        }
        return $params;
    }

    public static function prefix(array $run): string
    {
        $replies=self::state($run)['replies']??[];
        return $replies?implode("\n\n",$replies)."\n\n":'';
    }
    /** Only actual files collected for this run may become the next stage's inputs. */
    public static function outputs(array $run): array
    {
        $state=self::state($run);
        $inputs=!empty($state['active'])?($state['input_ids']??null):null;
        if ($inputs===[]) return [];
        $query=AgentStore::owner('artifact',(int)$run['tenant_id'],(int)$run['user_id'])->where(['run_id'=>$run['id'],'session_id'=>$run['session_id']]);
        if ($inputs) $query->whereIn('id',$inputs);
        $rows=$query->order('id','desc')->limit(16)->select()->toArray();$out=[];
        $steps=AgentStore::owner('step',(int)$run['tenant_id'],(int)$run['user_id'])->where('run_id',$run['id'])->where('status','success')->order('id','desc')->select()->toArray();
        $rows=array_merge(AgentArtifactService::forSteps($run,$steps),$rows);$seen=[];
        foreach($rows as $row){
            if ($inputs!==null&&!in_array((int)$row['id'],$inputs,true)) continue;
            if(isset($seen[$row['id']]))continue;$seen[$row['id']]=true;
            try{$asset=OpenAssets::detail((int)$run['tenant_id'],(int)$run['user_id'],(string)(AgentStore::json($row['data'])['file_id']??''));}
            catch(\app\common\service\open_platform\OpenException){continue;}
            $out[]=['artifact_id'=>(int)$row['id'],'step_id'=>(int)$row['step_id'],'title'=>$row['title'],'kind'=>$row['kind']]+array_intersect_key($asset,array_flip(['file_id','mime','url']));
        }
        if ($inputs && !empty($state['receipts'])) {
            $positions=array_flip($inputs);
            usort($out,static fn($a,$b)=>$positions[$a['artifact_id']]<=>$positions[$b['artifact_id']]);
            foreach ($out as &$asset) {
                foreach ($state['active']['requires']??[] as $n) {
                    if (in_array($asset['artifact_id'],$state['receipts'][$n]??[],true)) {
                        $asset['source_stage']=$n;
                        break;
                    }
                }
            }
            unset($asset);
        }
        return array_slice($out,0,16);
    }
    /** Called only after this stage's jobs have finished. Atomic with phase/lease advancement. */
    public static function advance(array $run): bool
    {
        return Db::transaction(static function()use($run){
            $current=self::lock($run);$preferences=AgentStore::json($current['preferences']);$state=self::state($current);
            if(!$state||in_array($state['state'],['stopped','completed'],true))return false;
            if (AgentPresentation::terminal($preferences) && AgentPresentation::prepared($current)) return false;
            $steps=AgentStore::owner('step',(int)$run['tenant_id'],(int)$run['user_id'])->where('run_id',$run['id'])->where('id','>',(int)$state['step_floor'])->select()->toArray();
            $steps=array_values(array_filter($steps,static fn($step)=>empty(AgentStore::json($step['prepared'])['_superseded_by'])&&empty(AgentStore::json($step['prepared'])['_removed'])));
            foreach($steps as $step)if($step['status']!=='success'||(AgentStore::json($step['result'])['status']??'')==='partial_success')return false;
            $artifacts=AgentStore::owner('artifact',(int)$run['tenant_id'],(int)$run['user_id'])->where('run_id',$run['id'])->where('id','>',(int)$state['artifact_floor'])->select()->toArray();
            // A clarification, a fictional plan or a completed job without output cannot trigger another charge.
            $document=($state['active']['tool_code']??$state['first']??'')==='document';
            if (!$steps&&empty($state['active'])&&empty($state['first'])) $document=true;
            $usable=$document?array_filter($artifacts,static fn($a)=>$a['kind']==='document'):AgentArtifactService::forSteps($current,$steps);
            if ($state['active']&&count($steps)===1&&!empty($preferences['_guided'])) {
                $state['active']['title']=$steps[0]['title'];
            }
            if (!empty($state['extended']) && !$state['active'] && !$state['first']) {
                $state['first']=$document?'document':($steps[0]['tool_code']??'');
            }
            $state=TaskPlanner::advance($state,array_column($usable,'id'));
            if ($state['state']!=='continuing') {
                $preferences['_sequence']=$state;
                AgentStore::update($run,['preferences'=>AgentStore::encode($preferences)]);
                return false;
            }
            $stageReply=trim(substr((string)$current['reply'],strlen(self::prefix($current))));
            if($stageReply!=='')$state['replies'][]=$stageReply;
            $state['step_floor']=max(array_merge([(int)$state['step_floor']],array_map('intval',array_column($steps,'id'))));
            $state['artifact_floor']=max(array_merge([(int)$state['artifact_floor']],array_map('intval',array_column($artifacts,'id'))));
            $preferences['_sequence']=$state;
            AgentStore::update($run,['preferences'=>AgentStore::encode($preferences),'phase'=>'chat','status'=>'queued','approval_hash'=>'','next_run_time'=>0,'lease_token'=>'','lease_until'=>0]);
            AgentStore::event($run,'sequence.continuing',['title'=>$state['active']['title']]);
            // A new stage has its own decision boundary. Previous receipts
            // remain immutable when the user changes this next request.
            if (!empty($preferences['_guide_v2'])) AgentStore::event($run,'guide.opened',[]);
            return true;
        });
    }
    public static function view(array $run): ?array
    {
        $state=self::state($run);if(!$state)return null;
        $active=$state['active']['title']??'';
        if ($active!==''&&!empty(AgentStore::json($run['preferences'])['_guided'])) {
            $saved=AgentStore::owner('step',(int)$run['tenant_id'],(int)$run['user_id'])->where('run_id',$run['id'])
                ->where('id','>',(int)$state['step_floor'])->order('id','desc')->value('title');
            if ($saved) $active=$saved;
        }
        $view=['state'=>$state['state'],'active'=>$active,'progress'=>TaskPlanner::progress($state),'pending'=>array_column($state['pending'],'title'),'completed'=>array_column($state['completed'],'title')];
        return $view+CreativeFlow::view($run,$state);
    }
}
