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
        if (!in_array($action,['create','view','edit','forget','remove','pin','unpin'],true)) throw new InvalidArgumentException('项目操作无效');
        $project=Db::transaction(static function()use($t,$u,$input,$action){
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
                AgentStore::owner('preference',$t,$u)->where('workspace_key',self::key($project['id']))->delete();
                return [];
            }
            if ($action==='forget') {
                $project['facts']=$project['latest']=$project['works']=[];
                unset($project['pinned']);
            } elseif ($action==='unpin') {
                unset($project['pinned']);
            } elseif ($action==='pin') {
                $work=$input['artifact_id']??null;
                if (!is_int($work) || !isset($project['works'][$work])
                    || !in_array($work,array_column(self::display($t,$u,$project)['works'],'id'),true)) {
                    throw new InvalidArgumentException('作品已不可用，请重新选择');
                }
                $project['pinned']=$project['works'][$work];
            } else {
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
        return ['creative_projects'=>self::catalogue($t,$u),'project'=>$project?self::display($t,$u,$project):null];
    }

    /** Called after locking the session. Never move its history into another project. */
    public static function bind(int $t,int $u,int $session,?string $id,array &$prefs): void
    {
        if (!AgentPilot::creative($prefs)) {
            if ($id!==null) throw new InvalidArgumentException('当前会话不支持创作项目');
            return;
        }
        if ($session) {
            $prior=AgentStore::owner('run',$t,$u)->where('session_id',$session)->order('id','desc')->value('preferences');
            $bound=AgentStore::json($prior??'')['_creative_project']['id']??null;
            if ($id!==null && $bound!==$id) throw new InvalidArgumentException('请新建对话后切换创作项目');
            $id=$bound;
        }
        if ($id===null) return;
        $project=self::enabled($t)?self::row($t,$u,$id):[];
        if (!$project) {
            if (!$session) throw new InvalidArgumentException('项目不存在或已移除');
            return;
        }
        $prefs['_creative_project']=['id'=>$id,'version'=>$project['version']];
    }

    /** Resolve one explicitly selected, still visible version. A project
     * name, a matching title or an old file id is never a grant. */
    public static function selectedImage(int $t,int $u,array $prefs,int $id): array
    {
        $link=$prefs['_creative_project']??null;
        $error=new InvalidArgumentException('项目图片已变更或不可用，请重新选择。');
        if (!$link || !AgentPilot::creative($prefs) || $id<1 || !self::enabled($t)) throw $error;
        $project=self::row($t,$u,$link['id'],true);
        if (!$project || $project['version']!==$link['version']) throw $error;
        $ref=$project['works'][$id]??null;
        if (($project['pinned']['artifact']??null)===$id) $ref=$project['pinned'];
        if (!$ref) throw $error;
        $project['works']=[$id=>$ref];
        unset($project['pinned']);
        $project['facts']=$project['latest']=[];
        $work=self::display($t,$u,$project)['works'][0]??null;
        if (($work['id']??0)!==$id || $work['kind']!=='image') throw $error;
        return $work;
    }

    public static function context(array $run): array
    {
        $prefs=AgentStore::json($run['preferences']);
        $link=$prefs['_creative_project']??null;
        if (!$link||!AgentPilot::creative($prefs)) return [];
        $t=(int)$run['tenant_id'];$u=(int)$run['user_id'];
        $project=self::row($t,$u,$link['id']);
        if (!$project||$project['version']!==$link['version']) return [];
        $data=self::display($t,$u,$project,(int)$run['session_id']);
        unset($data['version'],$data['id']);
        // The model gets a catalogue, never a file capability or an implicit attachment.
        $data['works']=array_map(static fn($work)=>array_intersect_key($work,
            array_flip(['title','kind','create_time','pinned'])),$data['works']);
        return $data;
    }

    /** A later failure must not discard an earlier, independently delivered
     * work. Only index receipts owned by this run; reopening the actual file
     * still requires a visible, live asset and the user's explicit choice. */
    private static function completedWorks(int $t,int $u,array $source,bool $finished): array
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
            if (count($works)>=self::WORK_LIMIT) break;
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
        $works=self::completedWorks($t,$u,$source,$finished);
        if (!$finished && !$works) return;
        Db::transaction(static function()use($t,$u,$id,$source,$events,$link,$live,$works,$finished){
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
            foreach ($works as $artifact) $p['works'][$artifact]=$source+['artifact'=>(int)$artifact];
            if ($works) {
                krsort($p['works'],SORT_NUMERIC);
                $p['works']=array_slice($p['works'],0,self::WORK_LIMIT,true);
            }
            self::save($t,$u,$p);
        });
    }

    private static function display(int $t,int $u,array $project,int $excludeSession=0): array
    {
        $view=array_intersect_key($project,array_flip(['id','name','brief','version']))+['facts'=>[],'recent'=>[],'works'=>[]];
        $pinned=$project['pinned']['artifact']??0;
        $works=($pinned?[$pinned=>$project['pinned']]:[])+($project['works']??[]);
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
                if ($work) $view['works'][]=$work+['pinned'=>$pinned===(int)$key];
            }
        }
        foreach ($project['facts'] as $key=>$ref) {
            if (!$ref['range']||!($pair=$read($ref))) continue;
            if (hash('sha256',substr($pair[0],0,$ref['bytes']))!==$ref['digest']) continue;
            $view['facts'][]=['name'=>str_starts_with($key,'note:')?'项目备注':$key,'text'=>substr($pair[0],...$ref['range'])];
        }
        foreach ($project['latest'] as $ref) {
            if ($ref['session']===$excludeSession||!($pair=$read($ref))) continue;
            $view['recent'][]=['request'=>mb_substr($pair[0],0,120),'reply'=>mb_substr($pair[1],0,260)];
        }
        return $view;
    }
}
