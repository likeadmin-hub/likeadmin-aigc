<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,GoalLedger};
use InvalidArgumentException;
use think\facade\Db;

/**
 * An explicit, user-owned PC project. Store the editable brief and bounded
 * source pointers separately from model preferences. Re-open the actual
 * messages on each read, so deleting a conversation also removes its evidence.
 */
final class CreativeProjects
{
    private const PREFIX='creative:';
    private const LIMIT=30;
    private const WORK_LIMIT=6;

    public static function enabled(int $tenant): bool
    {
        return (CreativeSkillBook::enabled($tenant) || CreativeSkills::catalogue($tenant)!==[])
            && isset(AgentWorkspaceScope::filter('aigc_llm_agent_preference')['workspace_key']);
    }

    private static function key(mixed $id): string
    {
        if (!is_string($id)||!preg_match('/^[a-f0-9]{24}$/D',$id)) throw new InvalidArgumentException('项目标识无效');
        return self::PREFIX.$id;
    }

    public static function assertReadable(int $tenant, int $user, mixed $id, bool $lock = false): void
    {
        $key = self::key($id);
        if (!self::enabled($tenant) || !AgentStore::owner('preference', $tenant, $user)->where('workspace_key', $key)->lock($lock)->value('id')) {
            throw new InvalidArgumentException('项目不存在或已移除');
        }
    }

    public static function forgetSession(int $tenant, int $user, string $id, int $session): void
    {
        $project = self::row($tenant, $user, $id, true);
        if (!$project) return;
        foreach (['facts','latest','works','pins'] as $key) {
            if (isset($project[$key])) $project[$key] = array_filter($project[$key], static fn($ref) => (int)$ref['session'] !== $session);
        }
        if (($project['pinned']['session'] ?? 0) == $session) unset($project['pinned']);
        ++$project['version'];
        self::save($tenant, $user, $project);
    }

    private static function row(int $t,int $u,string $id,bool $lock=false): array
    {
        $query=AgentStore::owner('preference',$t,$u)->where('workspace_key',self::key($id));
        if ($lock) $query->lock(true);
        return AgentStore::json($query->value('preferences')??'');
    }

    private static function save(int $t,int $u,array $project): void
    {
        AgentStore::owner('preference',$t,$u)->where('workspace_key',self::key($project['id']))
            ->update(['preferences'=>AgentStore::encode($project),'update_time'=>time()]);
    }

    public static function catalogue(int $t,int $u): array
    {
        $rows=AgentStore::owner('preference',$t,$u)->whereLike('workspace_key',self::PREFIX.'%')
            ->order('update_time','desc')->order('id','desc')->limit(self::LIMIT)->column('preferences');
        return array_map(static fn($p)=>array_intersect_key(AgentStore::json($p),array_flip(['id','name','version'])),$rows);
    }

    public static function manage(int $t,int $u,mixed $input): array
    {
        if (!self::enabled($t)||!is_array($input)) throw new InvalidArgumentException('当前无法使用创作项目');
        $action=$input['action']??'';
        if ($action === 'move_chat') return CreativeProjectSessions::move($t, $u, $input);
        if (!in_array($action,['create','view','edit','forget','remove','pin','unpin','resolve','add_file','save_reply','remove_source'],true)) throw new InvalidArgumentException('项目操作无效');
        $extended=CreativeSkillBook::enabled($t);
        if ($action==='resolve') {
            if (!$extended || !is_int($input['version']??null)) throw new InvalidArgumentException('请重新选择项目作品。');
            self::key($input['id']??null);
            $ids=CreativeProjectHistory::ids($input['artifact_ids']??null);
            $selection=Db::transaction(static function()use($t,$u,$input,$ids){
                $project=self::row($t,$u,$input['id'],true);
                if (!$project || $project['version']!==$input['version']) throw new InvalidArgumentException('项目已更新，请重新打开');
                return self::resolve($t,$u,$project,$ids,true,true);
            });
            return ['creative_projects'=>self::catalogue($t,$u),'selection'=>$selection];
        }
        $before=$input['before']??0;
        if (!is_int($before)||$before<0||($before&&(!$extended||$action!=='view'))) throw new InvalidArgumentException('作品列表位置无效。');
        if (!$extended&&array_intersect(['brand','role','label'],array_keys($input))) throw new InvalidArgumentException('当前项目不支持版本管理。');
        $project=Db::transaction(static function()use($t,$u,$input,$action,$extended){
            if ($action==='create') {
                // Serialize only project creation for this owner.
                Db::name('user')->where(['id'=>$u,'tenant_id'=>$t])->lock(true)->value('id');
                if (count(self::catalogue($t,$u))>=self::LIMIT) throw new InvalidArgumentException('创作项目已达上限');
                $project=['id'=>bin2hex(random_bytes(12)),'version'=>1,'facts'=>[],'latest'=>[]];
            } else {
                $id=$input['id']??'';
                self::key($id);
                $project=self::row($t,$u,$id,true);
                if (!$project) throw new InvalidArgumentException('项目不存在或已移除');
                if ($action==='view') return $project;
                if (!in_array($input['version']??null,[$project['version'],(string)$project['version']],true)) throw new InvalidArgumentException('项目已更新，请重新打开');
                ++$project['version'];
            }
            if ($action==='remove') {
                $delete = $input['delete_chats'] ?? false;
                if (!is_bool($delete) && !in_array($delete, [0,1,'0','1'], true)) throw new InvalidArgumentException('项目操作无效');
                CreativeProjectSessions::remove($t, $u, $project['id'], (bool)$delete);
                AgentStore::owner('preference',$t,$u)->where('workspace_key',self::key($project['id']))->delete();
                return [];
            }
            if (in_array($action, ['add_file','save_reply','remove_source'], true)) {
                CreativeProjectSources::edit($t, $u, $project, $input);
            } elseif ($action==='forget') {
                $project['facts']=$project['latest']=$project['works']=[];
                unset($project['pinned'],$project['pins'],$project['brand_history']);
            } elseif ($extended && in_array($action,['pin','unpin'],true)) {
                $work=$input['artifact_id']??null;
                $ref=null;
                if ($action==='pin' && is_int($work)) {
                    $ref=CreativeProjectHistory::pins($project)[$work]??$project['works'][$work]??null;
                    if ($ref && !self::only($t,$u,[$work=>$ref],true)) $ref=null;
                }
                CreativeProjectHistory::pin($project,$input,$ref);
            } elseif ($action==='unpin') {
                unset($project['pins'][$project['pinned']['artifact']??0],$project['pinned']);
            } elseif ($action==='pin') {
                $work=$input['artifact_id']??null;
                if (!is_int($work) || !isset($project['works'][$work])
                    || !in_array($work,array_column(self::display($t,$u,$project)['works'],'id'),true)) {
                    throw new InvalidArgumentException('作品已不可用，请重新选择');
                }
                // A rollback client may replace its preferred version, but
                // cannot silently remove other editions saved on a newer PC.
                if (isset($project['pins'])&&count($project['pins'])>=CreativeProjectHistory::PAGE&&!isset($project['pins'][$work])) {
                    throw new InvalidArgumentException('已保留 8 个指定版本，请先取消其他版本。');
                }
                $project['pinned']=$project['pins'][$work]??$project['works'][$work];
            } else {
                if (array_key_exists('brand',$input)) CreativeProjectHistory::editBrand($project,$input['brand']);
                foreach (['name'=>48,'brief'=>1200] as $key=>$limit) {
                    $value=$input[$key]??'';
                    if (!is_string($value)||mb_strlen($value)>$limit||($key==='name'&&trim($value)===''))
                        throw new InvalidArgumentException('请检查项目名称和说明');
                    $project[$key]=trim($value);
                }
            }
            if ($action==='create') {
                AgentStore::table('preference')->insert(['tenant_id'=>$t,'user_id'=>$u,'workspace_key'=>self::key($project['id']),
                    'preferences'=>AgentStore::encode($project),'create_time'=>time(),'update_time'=>time()]);
            } else self::save($t,$u,$project);
            return $project;
        });
        return ['creative_projects'=>self::catalogue($t,$u),'project'=>$project?self::display($t,$u,$project,0,$extended,$before):null];
    }

    /** Called after locking the session. Never move its history into another project. */
    public static function bind(int $t,int $u,int $session,?string $id,array &$prefs,?int $expected=null): void
    {
        if ($expected!==null && (!AgentPilot::orchestrated($prefs)||!$id)) throw new InvalidArgumentException('请先选择创作项目。');
        if (!AgentPilot::creative($prefs)) {
            if ($id!==null) throw new InvalidArgumentException('当前会话不支持创作项目');
            return;
        }
        if ($session) {
            $bound=self::enabled($t) ? (CreativeProjectSessions::current($t,$u,$session) ?: null) : null;
            if ($id!==null && $bound!==$id) throw new InvalidArgumentException('请新建对话后切换创作项目');
            $id=$bound;
        }
        if ($id===null) return;
        $project=self::enabled($t)?self::row($t,$u,$id,true):[];
        if ($expected!==null && ($project['version']??0)!==$expected) throw new InvalidArgumentException('项目已更新，请重新打开');
        if (!$project) {
            if (!$session) throw new InvalidArgumentException('项目不存在或已移除');
            return;
        }
        $prefs['_creative_project']=['id'=>$id,'version'=>$project['version']];
        if (AgentPilot::orchestrated($prefs)) $prefs['_creative_project']['brand_version']=$project['brand_version']??0;
    }

    /** Resolve one explicitly selected, still visible version. A project
     * name, a matching title or an old file id is never a grant. */
    public static function selectedImage(int $t,int $u,array $prefs,int $id,bool $lock=true): array
    {
        $work=self::selectedWorks($t,$u,$prefs,[$id],false,$lock)[0];
        if ($work['kind']!=='image') throw new InvalidArgumentException('项目图片已变更或不可用，请重新选择。');
        return $work;
    }

    private static function only(int $t,int $u,array $refs,bool $extended): array
    {
        $data=['works'=>$refs,'facts'=>[],'latest'=>[]];
        return self::display($t,$u,$data,0,$extended)['works'];
    }

    /** Resolve at admission, after request replay and session binding. The
     * normal project-source path rechecks ownership at quote and purchase. */
    public static function namedPresentation(int $t,int $u,array &$prefs,string $request): void
    {
        $link=$prefs['_creative_project']??null;
        $options=$prefs['_ppt_options']??[];
        if (!$link || !AgentPilot::orchestrated($prefs) || empty($prefs['_ppt_client'])
            || isset($prefs['_pilot_limit']) || !empty($options['asset_ids']) || isset($options['project_work_id'])
            || isset($options['project_work_ids']) || (!empty($prefs['_turn']) && !AgentTurn::allows($prefs['_turn'],'presentation'))) return;
        $choice=CreativeProjectChoice::request($request);
        if (!$choice) return;
        $project=self::row($t,$u,$link['id'],true);
        if (!$project || $project['version']!==$link['version']) throw new InvalidArgumentException('项目已更新，请重新打开');
        $id=CreativeProjectChoice::select($choice,CreativeProjectHistory::pins($project),$project['brand_version']??0);
        $prefs['_ppt_options']??=AgentPresentation::options($t,$u,[]);
        $prefs['_ppt_options']['project_work_ids']=[$id];
    }

    public static function selectedWorks(int $t,int $u,array $prefs,array $ids,bool $multiple=true,bool $lock=true): array
    {
        $link=$prefs['_creative_project']??null;
        $error=new InvalidArgumentException($multiple?'项目作品已变更或不可用，请重新选择。':'项目图片已变更或不可用，请重新选择。');
        $extended=AgentPilot::orchestrated($prefs);
        if (!$link || !AgentPilot::creative($prefs) || ($multiple&&!$extended) || !self::enabled($t)) throw $error;
        $project=self::row($t,$u,$link['id'],$lock);
        if (!$project || $project['version']!==$link['version']) throw $error;
        return self::resolve($t,$u,$project,$ids,$extended,$multiple);
    }

    private static function resolve(int $t,int $u,array $project,array $ids,bool $extended,bool $multiple): array
    {
        $error=new InvalidArgumentException($multiple?'项目作品已变更或不可用，请重新选择。':'项目图片已变更或不可用，请重新选择。');
        $pins=$extended?CreativeProjectHistory::pins($project):[];
        if ($old=$project['pinned']['artifact']??0) $pins[$old]=$project['pinned'];
        $refs=[];
        foreach (CreativeProjectHistory::ids($ids) as $id) {
            $ref=$pins[$id]??$project['works'][$id]??null;
            if (!$ref) throw $error;
            $refs[$id]=$ref;
        }
        $works=self::only($t,$u,$refs,$extended);
        if (array_column($works,'id')!==$ids) throw $error;
        // only() preserves the requested order by reading an unpinned
        // subset. Rejoin pin state by identity without moving it to the top.
        if ($extended) {
            foreach ($works as $index=>$work) $works[$index]['pinned']=isset($pins[$work['id']]);
        }
        return $works;
    }

    /** A studio proposal may carry only the owner-edited brief. Re-read
     * the version on quote and creation, without copying private history. */
    public static function studioBrief(array $run): array
    {
        $prefs=AgentStore::json($run['preferences']);
        $link=$prefs['_creative_project']??null;
        if (!$link||!AgentPilot::orchestrated($prefs)) return [];
        $project=self::row((int)$run['tenant_id'],(int)$run['user_id'],$link['id'],true);
        if (!$project||$project['version']!==$link['version']) throw new InvalidArgumentException('项目已更新，请重新确认演示资料。');
        return array_filter(array_intersect_key($project,array_flip(['brief','brand'])),static fn($v)=>$v!==''&&$v!==[]);
    }

    public static function context(array $run): array
    {
        $prefs=AgentStore::json($run['preferences']);
        $link=$prefs['_creative_project']??null;
        if (!$link||!AgentPilot::creative($prefs)) return [];
        $t=(int)$run['tenant_id'];$u=(int)$run['user_id'];
        $project=self::row($t,$u,$link['id']);
        if (!$project||$project['version']!==$link['version']) return [];
        $data=self::display($t,$u,$project,(int)$run['session_id'],AgentPilot::orchestrated($prefs));
        $data['sources']=CreativeProjectSources::context($data['sources'] ?? []);
        unset($data['before'],$data['brand_history']);
        foreach (['facts','recent'] as $part) {
            foreach ($data[$part] as &$item) unset($item['source_run'],$item['source_session']);
            unset($item);
        }
        unset($data['version'],$data['id']);
        // The model gets a catalogue, never a file capability or an implicit attachment.
        $data['works']=array_map(static fn($work)=>array_intersect_key($work,
            array_flip(['title','kind','create_time','pinned','label','role','brand_version','project_version'])),$data['works']);
        return $data;
    }

    /** A later failure must not discard an earlier, independently delivered
     * work. Only index receipts owned by this run; reopening the actual file
     * still requires a visible, live asset and the user's explicit choice. */
    private static function completedWorks(int $t,int $u,array $source,bool $finished,int $limit): array
    {
        $receipts=[];
        $steps=AgentStore::owner('step',$t,$u)->where(['run_id'=>$source['run'],'status'=>'success'])
            ->where('task_id','>',0)->field('id,prepared,result')->select()->toArray();
        foreach ($steps as $step) {
            $prepared=AgentStore::json($step['prepared']);
            $result=AgentStore::json($step['result']);
            if (!empty($prepared['_superseded_by']) || !empty($prepared['_removed'])
                || !empty($result['_agent_collection_pending']) || !empty($result['_agent_delivery_issue'])
                || ($result['status']??'')!=='success') continue;
            foreach ($result['_agent_artifact_ids']??[] as $artifact) $receipts[(int)$artifact]=(int)$step['id'];
        }
        $rows=AgentStore::owner('artifact',$t,$u)->where(['run_id'=>$source['run'],'session_id'=>$source['session']])
            ->field('id,kind,step_id')->order('id','desc')->select()->toArray();
        $works=[];
        foreach ($rows as $row) {
            $step=(int)$row['step_id'];
            // Documents and older inline results have no generation step.
            if ($step===0 ? (!$finished && $row['kind']!=='document') : ($receipts[$row['id']]??null)!==$step) continue;
            $works[]=(int)$row['id'];
            if (count($works)>=$limit) break;
        }
        return $works;
    }

    /** A partially completed run contributes work pointers only. Do not
     * propagate an unfinished answer, goals or a previous authorization. */
    public static function remember(array $run): void
    {
        $prefs=AgentStore::json($run['preferences']);
        if (!AgentPilot::creative($prefs)||empty($prefs['_creative_project'])) return;
        $t=(int)$run['tenant_id'];$u=(int)$run['user_id'];$id=(int)$run['id'];
        $live=AgentStore::run($t,$u,$id);
        $prefs=AgentStore::json($live['preferences']);
        if (!AgentPilot::creative($prefs) || empty($prefs['_creative_project'])
            || !in_array($live['status'],['success','partial_success'],true)
            || ($prefs['_topic']['decision']??'')==='clarify') return;
        $finished=$live['status']==='success' && ($prefs['_sequence']['state']??'completed')==='completed';
        $events=$finished?AgentStore::owner('event',$t,$u)->where(['run_id'=>$id,'event_type'=>'goal.delta'])
            ->order('id')->column('payload'):[];
        $source=['run'=>$id,'session'=>(int)$live['session_id'],'answer'=>(int)$live['message_id']];
        $link=$prefs['_creative_project'];
        $extended=AgentPilot::orchestrated($prefs);
        $limit=$extended?CreativeProjectHistory::KEEP:self::WORK_LIMIT;
        $works=self::completedWorks($t,$u,$source,$finished,$limit);
        if (!$finished && !$works) return;
        Db::transaction(static function()use($t,$u,$id,$source,$events,$link,$live,$works,$finished,$limit,$extended,$prefs){
            $p=self::row($t,$u,$link['id'],true);
            if (!$p||$p['version']!==$link['version']) return;
            foreach ($events as $payload) {
                $delta=AgentStore::json($payload);
                foreach ($delta['patch']??[] as $key=>$range) {
                    if (($p['facts'][$key]['run']??0)>$id) continue;
                    $p['facts'][$key]=$source+['range'=>$range,'digest'=>$delta['digest'],'bytes'=>$delta['bytes']];
                }
            }
            // A direct "记住…" statement is also usable when a plain text
            // completion omitted goal metadata. Never infer this from an answer.
            if ($finished && !$events && preg_match('/^(?:请)?记住[：:，, ]?(.{1,200})$/uD',$live['content'],$match)) {
                $delta=GoalLedger::cite(['set'=>['项目备注'=>$match[1]]],$live['content']);
                if ($delta) $p['facts']['note:'.$id]=$source+['range'=>$delta['patch']['项目备注'],'digest'=>$delta['digest'],'bytes'=>$delta['bytes']];
            }
            uasort($p['facts'],static fn($a,$b)=>$b['run']<=>$a['run']);
            $p['facts']=array_slice($p['facts'],0,16,true);
            if ($finished) $p['latest'][$id]=$source;
            krsort($p['latest'],SORT_NUMERIC);
            $p['latest']=array_slice($p['latest'],0,3,true);
            // Keep exact source versions. Chat-only turns cannot evict a finished work.
            foreach ($works as $artifact) {
                $p['works'][$artifact]=$extended?CreativeProjectHistory::indexes($prefs,$source,(int)$artifact):$source+['artifact'=>(int)$artifact];
            }
            if ($works) {
                krsort($p['works'],SORT_NUMERIC);
                $p['works']=array_slice($p['works'],0,$limit,true);
            }
            self::save($t,$u,$p);
        });
    }

    private static function display(int $t,int $u,array $project,int $excludeSession=0,bool $extended=false,int $before=0): array
    {
        $view=array_intersect_key($project,array_flip(['id','name','brief','version']))+['facts'=>[],'recent'=>[],'works'=>[]];
        if (!empty($project['sources'])) $view['sources']=CreativeProjectSources::visible($t,$u,$project['sources']);
        $pinned=$project['pinned']['artifact']??0;
        $works=($pinned?[$pinned=>$project['pinned']]:[])+($project['works']??[]);
        if ($extended) {
            $view+=array_intersect_key($project,array_flip(['brand','brand_version','brand_history']));
            $pins=CreativeProjectHistory::pins($project);
            $available=array_diff_key($project['works']??[],$pins);
            if ($before) $available=array_filter($available,static fn($id)=>$id<$before,ARRAY_FILTER_USE_KEY);
            $page=array_slice($available,0,CreativeProjectHistory::PAGE,true);
            if (count($available)>count($page)) $view['before']=array_key_last($page);
            $works=($before?[]:$pins)+$page;
        }
        $refs=array_merge(array_values($project['facts']),array_values($project['latest']),array_values($works));
        if (!$refs) return $view;
        $owner=['tenant_id'=>$t,'user_id'=>$u,'delete_time'=>0];
        $sessions=Db::name('aigc_llm_session')->where($owner+['workspace_key'=>'home'])
            ->whereIn('id',array_unique(array_column($refs,'session')))->column('id');
        if (!$sessions) return $view;
        $messages=static fn()=>Db::name('aigc_llm_message')->where($owner+['status'=>'done'])->whereIn('session_id',$sessions);
        $answers=$messages()->where('role','assistant')->whereIn('id',array_unique(array_column($refs,'answer')))
            ->field('id,session_id,parent_user_message_id,content')->select()->toArray();
        if (!$answers) return $view;
        $parents=$messages()->where('role','user')->whereIn('id',array_column($answers,'parent_user_message_id'))
            ->field('id,session_id,content')->select()->toArray();
        $answers=array_column($answers,null,'id');$parents=array_column($parents,null,'id');
        $read=static function(array $ref)use($answers,$parents){
            $a=$answers[$ref['answer']]??null;
            $q=$parents[$a['parent_user_message_id']??0]??null;
            if (!$a||!$q||(int)$a['session_id']!==$ref['session']||(int)$q['session_id']!==$ref['session']) return null;
            return [$q['content'],$a['content']];
        };
        $works=array_filter($works,static fn($ref)=>$read($ref)!==null);
        if ($works) {
            $rows=AgentStore::owner('artifact',$t,$u)->whereIn('id',array_keys($works))->select()->toArray();
            $rows=array_column($rows,null,'id');
            foreach ($works as $key=>$ref) {
                $row=$rows[$key]??null;
                if (!$row || (int)$row['session_id']!==$ref['session'] || (int)$row['run_id']!==$ref['run']) continue;
                $work=AgentArtifactService::projectWork($row);
                if (!$work) continue;
                if ($extended) $work+=['pinned'=>isset($pins[$key])]+CreativeProjectHistory::metadata($ref);
                $view['works'][]=$work+['pinned'=>$pinned===(int)$key];
            }
        }
        foreach ($project['facts'] as $key=>$ref) {
            if (!$ref['range']||!($pair=$read($ref))) continue;
            if (hash('sha256',substr($pair[0],0,$ref['bytes']))!==$ref['digest']) continue;
            $view['facts'][]=['name'=>str_starts_with($key,'note:')?'项目备注':$key,'text'=>substr($pair[0],...$ref['range'])]+($extended?CreativeProjectHistory::metadata($ref):[]);
        }
        foreach ($project['latest'] as $ref) {
            if ($ref['session']===$excludeSession||!($pair=$read($ref))) continue;
            $view['recent'][]=['request'=>mb_substr($pair[0],0,120),'reply'=>mb_substr($pair[1],0,260)]+($extended?CreativeProjectHistory::metadata($ref):[]);
        }
        return $view;
    }
}
