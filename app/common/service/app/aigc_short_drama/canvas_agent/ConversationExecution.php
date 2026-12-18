<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_short_drama\canvas_agent;

use RuntimeException;
use think\facade\Db;

/** Durable execution boundary; no Provider dependency and no automatic retry.
 * A production dispatcher must claim BEFORE provider I/O and pass only a
 * validated assistant reply here. Tool execution is not part of this class.
 */
final class ConversationExecution
{
    public static function claim(int $tenant,int $user,int $runId,int $seconds=180): ?array
    {
        return Db::transaction(function () use ($tenant,$user,$runId,$seconds): ?array {
            [$run,$thread,$outbox]=self::locked($tenant,$user,$runId);
            FeatureGate::assertEnabled($tenant);
            if ($run['status']!=='queued' || $outbox['state']!=='pending' || (int)$outbox['available_at']>time()) return null;
            if ((int)$thread['active_run_id']!==$runId) throw new RuntimeException('RUN_SUPERSEDED');
            $claim=['token'=>bin2hex(random_bytes(24)),'fence'=>(int)$outbox['fencing_version']+1,'lease_until'=>time()+max(1,min(3600,$seconds))];
            Db::name(ConversationStore::PREFIX.'outbox')->where('id',$outbox['id'])->update(['state'=>'processing','lease_token'=>$claim['token'],'fencing_version'=>$claim['fence'],'lease_until'=>$claim['lease_until'],'attempts'=>(int)$outbox['attempts']+1,'update_time'=>time()]);
            self::state($run,'running');if ((int)$outbox['attempts']===0) self::event($run,'run.running',['status'=>'running']);
            return $claim+['run_id'=>$runId,'thread_id'=>(int)$thread['id'],'canvas_id'=>(int)$run['canvas_id'],'context'=>json_decode($run['context_snapshot'],true,512,JSON_THROW_ON_ERROR),'settings'=>json_decode($run['settings_snapshot'],true,512,JSON_THROW_ON_ERROR),'skill'=>json_decode($run['skill_snapshot'],true,512,JSON_THROW_ON_ERROR)];
        });
    }

    /** Return false when a valid but late reply is retained for reconciliation. */
    /**
     * Complete a reply and its bounded graph proposal atomically.  The action
     * is a server-validated proposal, not an arbitrary provider tool call.
     */
    public static function complete(int $tenant,int $user,int $runId,string $token,int $fence,string $text,array $proposals=[],array $intentDecision=[],array $intakeDraft=[],array $workflowTurn=[],array $agentDecision=[]): bool
    {
        if (trim($text)==='' || mb_strlen($text)>100000) throw new RuntimeException('INVALID_ASSISTANT_REPLY');
        return Db::transaction(function () use ($tenant,$user,$runId,$token,$fence,$text,$proposals,$intentDecision,$intakeDraft,$workflowTurn,$agentDecision): bool {
            [$run,$thread,$outbox,$document]=self::locked($tenant,$user,$runId);
            self::identity($outbox,$token,$fence);
            $hash=hash('sha256',$text.($agentDecision?self::json($agentDecision):''));
            if ($run['status']==='success') {
                $success=Db::name(ConversationStore::PREFIX.'event')->where(['run_id'=>$runId,'kind'=>'run.succeeded'])->lock(true)->value('payload_json');
                $successPayload=(array)json_decode((string)$success,true);
                $priorHash=(string)($successPayload['reply_hash']??'');
                if ($priorHash!=='' && $priorHash!==$hash) throw new RuntimeException('REPLY_CONFLICT');
                if ($priorHash==='') {
                    $prior=Db::name(ConversationStore::PREFIX.'message')->where(['run_id'=>$runId,'role'=>'assistant'])->lock(true)->value('content_json');
                    $priorContent=(array)json_decode((string)$prior,true);
                    if (($priorContent['text']??'')!==$text) throw new RuntimeException('REPLY_CONFLICT');
                }
                return true;
            }
            if (!in_array($run['status'],['running','needs_reconciliation'],true)) throw new RuntimeException('INVALID_RUN_STATE');
            $savedContext=json_decode((string)$run['context_snapshot'],true)?:[];
            if ($run['status']==='running' && $outbox['state']==='processing' && (int)$outbox['lease_until']<=time()
                && ConversationSeries::enabled((array)($savedContext['workflow']??[]))
                && ($savedContext['workflow']['stage_state']['key']??'')!=='intake') {
                self::state($run,'queued');
                Db::name(ConversationStore::PREFIX.'outbox')->where('id',$outbox['id'])->update(['state'=>'pending','available_at'=>time(),'lease_until'=>0,'update_time'=>time()]);
                return false; // Replay only the local projection, never the paid core task.
            }
            if ($run['status']==='needs_reconciliation' || (int)$outbox['lease_until']<=time()) {
                $prior=Db::name(ConversationStore::PREFIX.'event')->where(['run_id'=>$runId,'kind'=>'run.late_reply'])->lock(true)->find();
                if ($prior) {
                    if ((json_decode($prior['payload_json'],true)['reply_hash']??'')!==$hash) throw new RuntimeException('REPLY_CONFLICT');
                } else {
                    // Evidence is retained; no successful message or billing
                    // settlement is fabricated for an expired worker.
                    self::event($run,'run.late_reply',['reply_hash'=>$hash,'text'=>$text]);
                }
                self::uncertain($run,$outbox,'LATE_REPLY_RETAINED');
                return false;
            }
            if ((int)$thread['active_run_id']!==$runId) throw new RuntimeException('RUN_SUPERSEDED');
            $effects=[];
            $context=json_decode($run['context_snapshot'],true,512,JSON_THROW_ON_ERROR);
            if (ConversationAgentDecision::enabled($context)) {
                $canonical=ConversationAgentDecision::parse(self::json($agentDecision),$context);
                $expected=json_decode($canonical['legacy'],true);
                $actual=$intentDecision ?: array_intersect_key($workflowTurn,array_flip(array_keys($expected)));
                if ($expected!=$actual || $proposals) throw new RuntimeException('INVALID_AGENT_INTENT');
            } elseif ($agentDecision) throw new RuntimeException('INVALID_AGENT_INTENT');
            $intakeSources=ConversationIntakeDraft::availableSources($context);
            $settings=json_decode($run['settings_snapshot'],true,512,JSON_THROW_ON_ERROR);
            $workflow=(array)($context['workflow']??[]);
            $currentThreadSettings=(array)json_decode((string)$thread['settings_json'],true,512,JSON_THROW_ON_ERROR);
            $activatedWorkflow=[];
            $workflowContinued=false;
            if (!$proposals && !empty($currentThreadSettings['workflow_state']['revision_request']['binding']['task_id'])) {
                $bound=ConversationProductionRevision::task($tenant,$user,$currentThreadSettings['workflow_state']['revision_request']['binding']['task_id']);
                $dialogue=ConversationProductionRevision::dialogueState($currentThreadSettings['workflow_state'],$bound,$text,$runId);
                if ($dialogue!==null) {
                    $currentThreadSettings['workflow_state']=$dialogue;
                    $workflow=[];
                    $workflowContinued=true;
                }
            }
            if ($workflowTurn) {
                $routing=(array)($context['intent_routing']??[]);
                if ($workflow || $intentDecision || ($routing['kind']??'')!=='active_workflow') throw new RuntimeException('INVALID_AGENT_INTENT');
                $decision=ConversationWorkflowTurn::parse(self::json(array_intersect_key($workflowTurn,array_flip(['intent','confidence','skill_key','reply_markdown','workflow_output','speech_act','deliverable','scope']))),$routing,$intakeSources);
                if ($decision['text']!==$text || $decision['nodes']!==$proposals || $decision['intake']!==$intakeDraft) throw new RuntimeException('INVALID_AGENT_INTENT');
                $candidate=(array)($routing['workflow_candidate']??[]);
                $persisted=(array)($currentThreadSettings['workflow_state']??[]);
                if (($persisted['workflow_snapshot']['key']??'')!==ConversationWorkflow::KEY
                    || (int)($persisted['state_revision']??-1)!==(int)($routing['base_workflow_revision']??-2)
                    || !in_array((int)($candidate['state_revision']??-2)-(int)($persisted['state_revision']??-1),[0,1],true)
                    || ($persisted['stage_state']['key']??'')!==($candidate['stage_state']['key']??'')) throw new RuntimeException('WORKFLOW_VERSION_CONFLICT');
                if (array_key_exists('execution_paused',$decision)) {
                    $currentThreadSettings['workflow_state']['execution_paused']=$decision['execution_paused'];
                    $currentThreadSettings['workflow_state']['state_revision']++;
                    $workflowContinued=true;
                } elseif ($decision['continue']) {
                    $workflow=$candidate;
                    $context['workflow']=$candidate;
                    $currentThreadSettings['workflow_state']=$candidate;
                    $workflowContinued=true;
                } elseif (isset($decision['revision_stage'])) {
                    $request=(string)($context['messages'][count($context['messages'])-1]['content']??'');
                    $currentThreadSettings['workflow_state']=ConversationCreativePolicy::enabled($persisted)
                        ? ConversationProductionRevision::reopen($persisted,(string)$decision['revision_stage'],$request,(array)($routing['production_revision'][$decision['revision_stage']]??[]))
                        : ConversationWorkflow::reopenStage($persisted,(string)$decision['revision_stage'],$request);
                    $workflowContinued=true;
                }
            }
            if ($intentDecision) {
                $routing=(array)($context['intent_routing']??[]);
                if (!$routing || $workflow || $proposals) throw new RuntimeException('INVALID_AGENT_INTENT');
                $decision=ConversationIntentRouter::parse(self::json($intentDecision),$routing,$intakeSources);
                if (ConversationIntentRouter::shouldActivateWorkflow($decision,$routing)) {
                    $candidate=(array)($routing['workflow_candidate']??[]);
                    if (($candidate['workflow_snapshot']['key']??'')!==ConversationWorkflow::KEY
                        || ($candidate['stage_state']['key']??'')!=='intake'
                        || !empty($currentThreadSettings['workflow_state'])) throw new RuntimeException('INVALID_AGENT_INTENT');
                    $candidate['creative_brief']=ConversationCreativePlan::brief((array)($context['messages']??[]));
                    $activatedWorkflow=isset($decision['intake'])
                        ? ConversationWorkflow::withIntakeDraft($candidate,$decision['intake'],$intakeSources) : $candidate;
                    $activatedWorkflow['intake_anchor_run_id']=ConversationCreativePlan::canShowIntake($activatedWorkflow) ? $runId : 0;
                    // The eight intake slots describe production settings, not the
                    // story itself. Keep the initiating brief across compact stage
                    // handoffs so later Skills cannot replace its plot or title.
                    $brief=$candidate['creative_brief'];
                    $activatedWorkflow['creative_brief']=ConversationWorkflow::preservesInput($activatedWorkflow) ? $brief : mb_substr($brief,0,4000);
                }
            }
            if ($intakeDraft && ($intentDecision || $proposals)) throw new RuntimeException('INVALID_AGENT_INTAKE');
            if ($workflow && empty($workflow['creative_brief'])) {
                $workflow['creative_brief']=ConversationTextContext::creativeBrief($workflow,(array)($context['messages']??[]));
                if ($workflow['creative_brief']!=='') $currentThreadSettings['workflow_state']['creative_brief']=$workflow['creative_brief'];
            }
            $proposals=ConversationWorkflow::materializeTextReferences($workflow,$proposals);
            ConversationWorkflow::assertStoryAnchor($workflow,$proposals);
            $planSettings=ConversationWorkflow::freezeImagePlanLocked($tenant,$workflow,$settings,$context,$proposals,$runId,$currentThreadSettings,$document);
            $stagePlanSettings=$planSettings===null
                ? ConversationWorkflow::freezeStagePlanLocked($workflow,$context,$proposals,$runId,$currentThreadSettings)
                : null;
            $intakeSettings=$intakeDraft
                ? ConversationWorkflow::applyIntakeDraftLocked($workflow,$currentThreadSettings,$intakeDraft,$intakeSources,(string)($context['messages'][count($context['messages'])-1]['content']??'')) : null;
            if ($intakeSettings!==null && ConversationCreativePlan::canShowIntake($intakeSettings['workflow_state'])
                && !ConversationCreativePlan::canShowIntake($workflow)) {
                $intakeSettings['workflow_state']['intake_anchor_run_id']=$runId;
            }
            if ($intakeSettings!==null && ConversationCreativePlan::canShowIntake($intakeSettings['workflow_state'])
                && empty($intakeSettings['workflow_state']['intake_anchor_run_id'])) {
                $intakeSettings['workflow_state']['intake_anchor_run_id']=ConversationWorkflow::intakeAnchorRun($tenant,$user,(int)$run['canvas_id'],(int)$run['thread_id'],$intakeSettings['workflow_state']) ?: $runId;
            }
            if ($planSettings!==null) {
                // The model's image proposal is now durable but intentionally
                // absent from the graph. A confirmation API is the only path
                // that can publish these priced, auto-submittable nodes.
                $proposals=[];
            } elseif ($stagePlanSettings!==null) {
                // Text-stage artifacts are likewise visible in the durable
                // conversation first. The owner must explicitly approve the
                // exact server-validated plan before a canvas writer runs.
                $proposals=[];
            } elseif ($proposals) {
                $sourceIds=[];
                foreach ((array)($context['selected_nodes']??[]) as $node) if (is_array($node) && is_scalar($node['id']??null)) $sourceIds[]=(string)$node['id'];
                $auto=($settings['generation_mode']??'manual')==='auto' && ($workflow===[] || ConversationWorkflow::mayAutoSubmit($workflow));
                $effects=GraphService::appendAgentNodesLocked($document,$proposals,$sourceIds,$auto,$settings,$runId,$workflow);
                $effects['mode']=$auto?'auto':'manual';
            }
            $sequence=(int)$thread['next_message_sequence'];
            // Keep narration concise; deliverable bodies are stored separately
            // for safe frontend presentation and durable conversation history.
            $displayText=ConversationStageReply::present($workflow,$text,$proposals ?: (array)($planSettings['workflow_state']['image_plan']['nodes'] ?? $stagePlanSettings['workflow_state']['stage_plan']['nodes'] ?? []),!empty($effects['nodes']));
            $content=['text'=>$displayText];
            // Confirmation clears stage_plan. Retain each deliverable with its
            // immutable conversation turn, including superseded revisions.
            if ($stagePlanSettings!==null || $planSettings!==null) {
                $content['stage_artifacts']=array_map(static fn(array $node): array=>[
                    'stage'=>(string)($workflow['stage_state']['key']??''),'artifact'=>(string)($node['artifact']??''),'key'=>(string)($node['key']??''),
                    'title'=>(string)($node['title']??''),'content'=>(string)($node['prompt']??''),
                ],(array)($stagePlanSettings['workflow_state']['stage_plan']['nodes']??$planSettings['workflow_state']['image_plan']['nodes']??[]));
            }
            if ($planSettings!==null) $content['image_plan']=ConversationWorkflow::publicImagePlan($planSettings['workflow_state']['image_plan']);
            if (($workflow['stage_state']['key']??'')==='video_nodes' && $effects) $content['video_nodes']=array_map(static fn(array $node): array=>array_intersect_key($node,array_flip(['key','title','prompt'])), $proposals);
            if ($effects) $content['canvas_actions']=$effects;
            $timeline=ConversationWorkflow::timeline($workflow,$proposals,$effects);
            if ($timeline) $content['workflow_timeline']=$timeline;
            Db::name(ConversationStore::PREFIX.'message')->insert(self::scope($run)+['thread_id'=>$run['thread_id'],'run_id'=>$runId,'sequence'=>$sequence,'role'=>'assistant','content_json'=>self::json($content),'attachments_json'=>'[]','create_time'=>time()]);
            $threadUpdate=['active_run_id'=>0,'next_message_sequence'=>$sequence+1,'update_time'=>time()];
            if ($planSettings!==null) $threadUpdate['settings_json']=json_encode($planSettings,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            elseif ($stagePlanSettings!==null) $threadUpdate['settings_json']=json_encode($stagePlanSettings,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            elseif ($intakeSettings!==null) $threadUpdate['settings_json']=self::json($intakeSettings);
            elseif ($nextSettings=ConversationWorkflow::advanceAfterReplyLocked($thread,$workflow,$currentThreadSettings,$text,$proposals,$effects)) $threadUpdate['settings_json']=json_encode($nextSettings,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            elseif ($workflowContinued) $threadUpdate['settings_json']=self::json($currentThreadSettings);
            if ($activatedWorkflow) {
                $currentThreadSettings['workflow_state']=$activatedWorkflow;
                $threadUpdate['settings_json']=self::json($currentThreadSettings);
            }
            if ($agentDecision) {
                $updated=isset($threadUpdate['settings_json']) ? json_decode($threadUpdate['settings_json'],true) : $currentThreadSettings;
                $threadUpdate['settings_json']=self::json(ConversationAgentDecision::commit($updated,$agentDecision,$runId));
                self::event($run,'agent.decision',['engine'=>$context['intent_routing']['dialogue_engine']??ConversationAgentDecision::ENGINE,
                    'action'=>$agentDecision['action']['name'],'remembered_keys'=>array_column($agentDecision['remember'],'key')]);
            }
            Db::name(ConversationStore::PREFIX.'thread')->where('id',$thread['id'])->update($threadUpdate);
            Db::name(ConversationStore::PREFIX.'outbox')->where('id',$outbox['id'])->update(['state'=>'done','lease_until'=>0,'update_time'=>time()]);
            self::state($run,'success');self::event($run,'run.succeeded',['status'=>'success','message_sequence'=>$sequence,'reply_hash'=>$hash]+($effects?['canvas_actions'=>$effects]:[]));
            return true;
        });
    }

    /** The production engine owns the paid work and its recovery. This is only an observer. */
    public static function deferProduction(int $tenant,int $user,int $runId,string $token,int $fence): void
    {
        Db::transaction(function()use($tenant,$user,$runId,$token,$fence):void {
            [$run,$thread,$outbox]=self::locked($tenant,$user,$runId);self::identity($outbox,$token,$fence);
            if ($run['status']!=='running' || $outbox['state']!=='processing' || (int)$thread['active_run_id']!==$runId) throw new RuntimeException('STALE_WORKER');
            self::state($run,'queued');
            Db::name(ConversationStore::PREFIX.'outbox')->where('id',$outbox['id'])->update(['state'=>'pending','available_at'=>time()+5,'lease_until'=>0,'update_time'=>time()]);
        });
    }
    public static function failProduction(int $tenant,int $user,int $runId,string $token,int $fence): string
    {
        return Db::transaction(function()use($tenant,$user,$runId,$token,$fence):string {
            [$run,$thread,$outbox]=self::locked($tenant,$user,$runId);self::identity($outbox,$token,$fence);
            if ($run['status']!=='running' || $outbox['state']!=='processing') throw new RuntimeException('STALE_WORKER');
            self::state($run,'failed','PRODUCTION_FAILED');
            self::event($run,'run.failed',['status'=>'failed','code'=>'PRODUCTION_FAILED']);
            Db::name(ConversationStore::PREFIX.'outbox')->where('id',$outbox['id'])->update(['state'=>'failed','lease_until'=>0,'update_time'=>time()]);
            Db::name(ConversationStore::PREFIX.'thread')->where('id',$thread['id'])->update(self::terminalThreadUpdate($thread,$run));
            return 'failed';
        });
    }

    /** Only a server-owned no-cost preflight may use this before generate(). */
    public static function rejectBeforeSubmit(int $tenant,int $user,int $runId,string $token,int $fence,string $reason='PRECHECK_FAILED'): string
    {
        $reason=in_array($reason,['AGENT_SERVICE_UNAVAILABLE','VISION_MODEL_UNAVAILABLE','WORKFLOW_VERSION_CONFLICT','WORKFLOW_REVISION_TARGET_REQUIRED','WORKFLOW_PLAN_SOURCE_CHANGED','CONTEXT_TOO_LARGE'],true)?$reason:'PRECHECK_FAILED';
        return Db::transaction(function () use ($tenant,$user,$runId,$token,$fence,$reason): string {
            [$run,$thread,$outbox]=self::locked($tenant,$user,$runId);self::identity($outbox,$token,$fence);
            if ($run['status']==='canceled') return 'canceled';
            if ($run['status']==='failed' && $run['error_code']==='PRECHECK_FAILED') return 'failed';
            if ($run['status']==='needs_reconciliation') return 'needs_reconciliation';
            if ($run['status']!=='running' || $outbox['state']!=='processing') throw new RuntimeException('STALE_WORKER');
            if ((int)$outbox['lease_until']<=time()) {
                self::uncertain($run,$outbox,'WORKER_LEASE_EXPIRED');return 'needs_reconciliation';
            }
            if ((int)$thread['active_run_id']!==$runId) throw new RuntimeException('RUN_SUPERSEDED');
            self::state($run,'failed',$reason);
            self::event($run,'run.failed',['status'=>'failed','code'=>$reason]);
            Db::name(ConversationStore::PREFIX.'outbox')->where('id',$outbox['id'])->update(['state'=>'failed','lease_until'=>0,'update_time'=>time()]);
            Db::name(ConversationStore::PREFIX.'thread')->where('id',$thread['id'])->update(self::terminalThreadUpdate($thread,$run));
            return 'failed';
        });
    }

    /** The Provider request may already exist, but output was withheld before
     * publication. The Provider adapter releases any still-reserved usage
     * before this terminal conversation transition. */
    public static function rejectAfterSubmit(int $tenant,int $user,int $runId,string $token,int $fence): string
    {
        return Db::transaction(function () use ($tenant,$user,$runId,$token,$fence): string {
            [$run,$thread,$outbox]=self::locked($tenant,$user,$runId);self::identity($outbox,$token,$fence);
            if ($run['status']==='failed' && $run['error_code']==='SAFETY_OUTPUT_BLOCKED') return 'failed';
            if ($run['status']==='needs_reconciliation') return 'needs_reconciliation';
            if ($run['status']!=='running' || $outbox['state']!=='submitting') throw new RuntimeException('STALE_WORKER');
            if ((int)$outbox['lease_until']<=time()) { self::uncertain($run,$outbox,'WORKER_LEASE_EXPIRED');return 'needs_reconciliation'; }
            self::state($run,'failed','SAFETY_OUTPUT_BLOCKED');
            self::event($run,'run.failed',['status'=>'failed','code'=>'SAFETY_OUTPUT_BLOCKED']);
            Db::name(ConversationStore::PREFIX.'outbox')->where('id',$outbox['id'])->update(['state'=>'failed','lease_until'=>0,'update_time'=>time()]);
            if ((int)$thread['active_run_id']===$runId) Db::name(ConversationStore::PREFIX.'thread')->where('id',$thread['id'])->update(self::terminalThreadUpdate($thread,$run));
            return 'failed';
        });
    }

    /** A response was received, but it violates the P2 text-only contract.
     * This is a known terminal result, unlike a transport timeout: retain no
     * reply and never retry it. Billing adapters remain responsible for their
     * own already-settled ledger records. */
    public static function rejectInvalidResponse(int $tenant,int $user,int $runId,string $token,int $fence,string $diagnosticCode='UNSUPPORTED_MODEL_RESPONSE',string $diagnosticDetail=''): string
    {
        // Preserve a safe internal failure category without storing the
        // Provider reply, prompt, or exception trace in a user-facing event.
        if (!in_array($diagnosticCode,['UNSUPPORTED_MODEL_RESPONSE','INVALID_AGENT_ACTION','INVALID_AGENT_INTENT','INVALID_AGENT_INTAKE'],true)) $diagnosticCode='UNSUPPORTED_MODEL_RESPONSE';
        if (!in_array($diagnosticDetail,['incomplete_final_response','intent_not_json','intent_shape','intent_value','intent_confidence','intent_axes','intent_intake','intent_skill','intent_unexpected_output','intent_noncontinue','intent_continue_reply','intent_continue_output','intent_stage_keys','intent_stage_nodes','intent_stage_node_count','intent_stage_node_fields','intent_stage_node_values','intent_stage_node_type','intent_stage_node_artifact','intent_stage_node_key','intent_stage_node_length','intent_stage_duplicate_key','intent_stage_node_links','intent_stage_contract','intent_consistency','post_settlement_projection','action_not_json','action_envelope','action_nodes','action_count','action_node_fields','action_node_values','action_node_length','action_node_type','action_node_artifact','action_node_key','action_node_key_format','action_node_key_duplicate','action_node_dependencies','action_dependency_missing_key','action_dependency_shape','action_dependency_count','action_node_dependency_order','action_node_references','action_node_reference_format','action_three_view_dependency','action_storyboard_dependency','action_script_artifacts','action_generation_prompt_reference','action_generation_prompt_length','action_storyboard_reference_overflow','action_storyboard_shot_title','action_storyboard_shot_coverage','action_contract'],true)) $diagnosticDetail='';
        return Db::transaction(function () use ($tenant,$user,$runId,$token,$fence,$diagnosticCode,$diagnosticDetail): string {
            [$run,$thread,$outbox]=self::locked($tenant,$user,$runId);self::identity($outbox,$token,$fence);
            if ($run['status']==='failed' && $run['error_code']==='UNSUPPORTED_MODEL_RESPONSE') return 'failed';
            if ($run['status']==='needs_reconciliation') return 'needs_reconciliation';
            if ($run['status']!=='running' || $outbox['state']!=='submitting') throw new RuntimeException('STALE_WORKER');
            if ((int)$outbox['lease_until']<=time()) { self::uncertain($run,$outbox,'WORKER_LEASE_EXPIRED');return 'needs_reconciliation'; }
            self::state($run,'failed','UNSUPPORTED_MODEL_RESPONSE');
            self::event($run,'run.failed',['status'=>'failed','code'=>'UNSUPPORTED_MODEL_RESPONSE','diagnostic_code'=>$diagnosticCode]+($diagnosticDetail!==''?['diagnostic_detail'=>$diagnosticDetail]:[]));
            Db::name(ConversationStore::PREFIX.'outbox')->where('id',$outbox['id'])->update(['state'=>'failed','lease_until'=>0,'update_time'=>time()]);
            if ((int)$thread['active_run_id']===$runId) Db::name(ConversationStore::PREFIX.'thread')->where('id',$thread['id'])->update(self::terminalThreadUpdate($thread,$run));
            return 'failed';
        });
    }

    /** Definite upstream provider rejection (already refunded or never sent).
     * Releases the thread lock and surfaces the sanitized provider reason so the
     * user can switch models instead of being stuck on reconciliation. */
    public static function rejectProviderError(int $tenant,int $user,int $runId,string $token,int $fence,string $message,string $protocolCode=''): string
    {
        $safeMessage=mb_substr(trim($message),0,240,'UTF-8');
        $safeCode=preg_match('/^[a-zA-Z0-9_.-]{1,64}$/',$protocolCode) ? $protocolCode : '';
        return Db::transaction(function () use ($tenant,$user,$runId,$token,$fence,$safeMessage,$safeCode): string {
            [$run,$thread,$outbox]=self::locked($tenant,$user,$runId);self::identity($outbox,$token,$fence);
            if ($run['status']==='failed' && $run['error_code']==='UPSTREAM_REJECTED') return 'failed';
            if ($run['status']==='needs_reconciliation') return 'needs_reconciliation';
            if ($run['status']!=='running' || $outbox['state']!=='submitting') throw new RuntimeException('STALE_WORKER');
            if ((int)$outbox['lease_until']<=time()) { self::uncertain($run,$outbox,'WORKER_LEASE_EXPIRED');return 'needs_reconciliation'; }
            self::state($run,'failed','UPSTREAM_REJECTED');
            $payload=['status'=>'failed','code'=>'UPSTREAM_REJECTED'];
            if ($safeMessage!=='') $payload['message']=$safeMessage;
            if ($safeCode!=='') $payload['reason']=$safeCode;
            self::event($run,'run.failed',$payload);
            Db::name(ConversationStore::PREFIX.'outbox')->where('id',$outbox['id'])->update(['state'=>'failed','lease_until'=>0,'update_time'=>time()]);
            if ((int)$thread['active_run_id']===$runId) Db::name(ConversationStore::PREFIX.'thread')->where('id',$thread['id'])->update(self::terminalThreadUpdate($thread,$run));
            return 'failed';
        });
    }

    /** Durable one-time handoff immediately before provider I/O. No locks are
     * retained during HTTP; disabling after this handoff cannot cancel an
     * already submitted request and must use reconciliation, never resubmit.
     */
    public static function authorizeSubmission(int $tenant,int $user,int $runId,string $token,int $fence,int $timeoutSeconds=120): string
    {
        if ($timeoutSeconds<1 || $timeoutSeconds>3600) throw new RuntimeException('INVALID_PROVIDER_TIMEOUT');
        return Db::transaction(function () use ($tenant,$user,$runId,$token,$fence,$timeoutSeconds): string {
            [$run,$thread,$outbox]=self::locked($tenant,$user,$runId);self::identity($outbox,$token,$fence);
            if ($run['status']==='needs_reconciliation') return 'needs_reconciliation';
            if ($run['status']!=='running' || $outbox['state']!=='processing') return 'not_claimed';
            if ((int)$thread['active_run_id']!==$runId) throw new RuntimeException('RUN_SUPERSEDED');
            if ((int)$outbox['lease_until']-time()<$timeoutSeconds+5) {
                self::uncertain($run,$outbox,'INSUFFICIENT_SUBMISSION_LEASE');return 'needs_reconciliation';
            }
            if (!FeatureGate::enabled($tenant)) {
                return self::rejectBeforeSubmit($tenant,$user,$runId,$token,$fence);
            }
            Db::name(ConversationStore::PREFIX.'outbox')->where('id',$outbox['id'])->update(['state'=>'submitting','update_time'=>time()]);
            self::event($run,'run.submitting',['status'=>'running']);
            return 'authorized';
        });
    }

    /** Unknown provider outcome is NOT a retryable failure and does not refund. */
    public static function unknown(int $tenant,int $user,int $runId,string $token,int $fence): void
    {
        Db::transaction(function () use ($tenant,$user,$runId,$token,$fence): void {
            [$run,,$outbox]=self::locked($tenant,$user,$runId);self::identity($outbox,$token,$fence);
            if ($run['status']==='needs_reconciliation') return;
            if ($run['status']!=='running') throw new RuntimeException('INVALID_RUN_STATE');
            self::uncertain($run,$outbox,'PROVIDER_OUTCOME_UNKNOWN');
        });
    }

    public static function expire(int $tenant,int $user,int $runId): bool
    {
        return Db::transaction(function () use ($tenant,$user,$runId): bool {
            [$run,,$outbox]=self::locked($tenant,$user,$runId);
            if ($run['status']!=='running' || !in_array($outbox['state'],['processing','submitting'],true) || (int)$outbox['lease_until']>time()) return false;
            $context=json_decode((string)$run['context_snapshot'],true)?:[];
            if ($outbox['state']==='processing' && ConversationSeries::enabled((array)($context['workflow']??[])) && ($context['workflow']['stage_state']['key']??'')!=='intake') {
                self::state($run,'queued');
                Db::name(ConversationStore::PREFIX.'outbox')->where('id',$outbox['id'])->update(['state'=>'pending','available_at'=>time(),'lease_until'=>0,'update_time'=>time()]);
                return true; // Local observer only; child task has its own provider fence.
            }
            self::uncertain($run,$outbox,'WORKER_LEASE_EXPIRED');return true;
        });
    }

    /** Stop is allowed even after the Agent feature is switched off. Identity
     * still comes from the authenticated actor, never from the request body.
     * The durable submitting boundary separates local cancellation from an
     * upstream outcome we cannot promise to cancel or refund.
     */
    public static function stop(int $tenant,int $user,int $canvas,int $threadId,int $runId): array
    {
        return Db::transaction(function () use ($tenant,$user,$canvas,$threadId,$runId): array {
            [$run,$thread,$outbox]=self::locked($tenant,$user,$runId);
            if ((int)$run['canvas_id']!==$canvas || (int)$run['thread_id']!==$threadId) throw new RuntimeException('RUN_NOT_FOUND');
            $status=$run['status'];
            if (in_array($status,['success','failed','canceled'],true)) return ['run_id'=>$runId,'status'=>$status,'cancellation_confirmed'=>$status==='canceled'];
            if (($status==='queued' && $outbox['state']==='pending') || ($status==='running' && $outbox['state']==='processing')) {
                ConversationProduction::cancelBound($tenant,$user,$thread,$run);
                self::state($run,'canceled','USER_STOPPED_BEFORE_SUBMIT');
                self::event($run,'run.canceled',['status'=>'canceled','code'=>'USER_STOPPED_BEFORE_SUBMIT']);
                Db::name(ConversationStore::PREFIX.'outbox')->where('id',$outbox['id'])->update(['state'=>'canceled','lease_until'=>0,'update_time'=>time()]);
                if ((int)$thread['active_run_id']===$runId) Db::name(ConversationStore::PREFIX.'thread')->where('id',$threadId)->update(self::terminalThreadUpdate($thread,$run));
                return ['run_id'=>$runId,'status'=>'canceled','cancellation_confirmed'=>true];
            }
            if (($status==='running' && $outbox['state']==='submitting') || $status==='needs_reconciliation') {
                if (!Db::name(ConversationStore::PREFIX.'event')->where(['run_id'=>$runId,'kind'=>'run.stop_requested'])->lock(true)->find()) self::event($run,'run.stop_requested',['status'=>'needs_reconciliation','cancellation_confirmed'=>false]);
                self::uncertain($run,$outbox,'USER_STOP_REQUESTED');
                return ['run_id'=>$runId,'status'=>'needs_reconciliation','cancellation_confirmed'=>false];
            }
            throw new RuntimeException('INVALID_RUN_STATE');
        });
    }

    /** Progress is provisional, never a message, graph mutation or state transition. */
    public static function streamProgress(int $tenant,int $user,int $runId,string $token,int $fence,string $kind,array $payload): void
    {
        if ($kind==='reply.progress' && is_string($payload['text']??null)) $payload=['text'=>mb_substr($payload['text'],0,16000,'UTF-8')];
        elseif ($kind==='reasoning.progress' && is_string($payload['text']??null)) $payload=['text'=>mb_substr($payload['text'],0,12000,'UTF-8')];
        elseif ($kind==='provider.heartbeat' && is_int($payload['elapsed_ms']??null)) $payload=['elapsed_ms'=>max(0,$payload['elapsed_ms'])];
        else throw new RuntimeException('INVALID_STREAM_EVENT');
        Db::transaction(static function () use ($tenant,$user,$runId,$token,$fence,$kind,$payload): void {
            [$run,$thread,$outbox]=self::locked($tenant,$user,$runId);
            // Old leases and canceled/reconciled runs must not publish late
            // text, nor turn a best-effort progress frame into a paid retry.
            if (!hash_equals((string)$outbox['lease_token'],$token) || (int)$outbox['fencing_version']!==$fence
                || (int)$outbox['lease_until']<=time() || $run['status']!=='running' || (int)$thread['active_run_id']!==$runId) return;
            self::event($run,$kind,$payload);
        });
    }

    private static function terminalThreadUpdate(array $thread,array $run): array
    {
        $update=['active_run_id'=>0,'update_time'=>time()];
        $settings=json_decode((string)$thread['settings_json'],true,512,JSON_THROW_ON_ERROR);
        $context=json_decode((string)$run['context_snapshot'],true,512,JSON_THROW_ON_ERROR);
        $recovered=ConversationWorkflow::recoverTerminalStageFailure((array)$settings,(array)$context);
        if ($recovered!==null) $update['settings_json']=self::json($recovered);
        return $update;
    }

    private static function locked(int $tenant,int $user,int $runId): array
    {
        $identity=Db::name(ConversationStore::PREFIX.'run')->where(['id'=>$runId,'tenant_id'=>$tenant,'user_id'=>$user,'delete_time'=>0])->find();
        if (!$identity) throw new RuntimeException('RUN_NOT_FOUND');
        $canvas=Db::name(GraphService::TABLE)->where(['id'=>$identity['canvas_id'],'tenant_id'=>$tenant,'user_id'=>$user,'delete_time'=>0])->lock(true)->find();
        if (!$canvas) throw new RuntimeException('CANVAS_NOT_FOUND');
        $thread=Db::name(ConversationStore::PREFIX.'thread')->where(self::scope($identity)+['id'=>$identity['thread_id'],'delete_time'=>0])->lock(true)->find();
        if (!$thread) throw new RuntimeException('THREAD_NOT_FOUND');
        $run=Db::name(ConversationStore::PREFIX.'run')->where('id',$runId)->lock(true)->find();
        $outbox=Db::name(ConversationStore::PREFIX.'outbox')->where(self::scope($identity)+['run_id'=>$runId])->lock(true)->find();
        if (!$outbox) throw new RuntimeException('OUTBOX_NOT_FOUND');
        return [$run,$thread,$outbox,$canvas];
    }
    private static function identity(array $outbox,string $token,int $fence): void {
        if ($token==='' || !hash_equals($outbox['lease_token'],$token) || (int)$outbox['fencing_version']!==$fence) throw new RuntimeException('STALE_WORKER');
    }
    private static function uncertain(array $run,array $outbox,string $code): void {
        if ($run['status']!=='needs_reconciliation') {
            self::state($run,'needs_reconciliation',$code);
            self::event($run,'run.needs_reconciliation',['status'=>'needs_reconciliation','code'=>$code]);
        }
        Db::name(ConversationStore::PREFIX.'outbox')->where('id',$outbox['id'])->update(['state'=>'needs_reconciliation','lease_until'=>0,'update_time'=>time()]);
    }
    private static function state(array $run,string $status,string $error=''): void {
        Db::name(ConversationStore::PREFIX.'run')->where('id',$run['id'])->update(['status'=>$status,'version'=>(int)$run['version']+1,'error_code'=>$error,'update_time'=>time()]);
    }
    private static function event(array $run,string $kind,array $payload): void {
        // The identity lookup can establish an older REPEATABLE READ snapshot
        // before we wait for the canvas lock. Use a current read under the run
        // lock, not a snapshot MAX(), to include the preceding owner's events.
        $last=Db::name(ConversationStore::PREFIX.'event')->where('run_id',$run['id'])->order('sequence','desc')->lock(true)->find();
        $sequence=(int)($last['sequence']??0)+1;
        Db::name(ConversationStore::PREFIX.'event')->insert(self::scope($run)+['thread_id'=>$run['thread_id'],'run_id'=>$run['id'],'sequence'=>$sequence,'kind'=>$kind,'payload_json'=>self::json($payload),'create_time'=>time()]);
    }
    private static function scope(array $run): array {return ['tenant_id'=>$run['tenant_id'],'user_id'=>$run['user_id'],'canvas_id'=>$run['canvas_id']];}
    private static function json(array $value): string {return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
}
