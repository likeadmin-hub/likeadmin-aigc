<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\AgentPilot;
use InvalidArgumentException;
use think\facade\Db;

/** Human judgement is an annotation on a specific delivery. It cannot change
 * production status, rewrite a task receipt, approve an order or authorize a tool. */
final class CreativeSkillReview
{
    public static function view(array $prefs,array $out): ?array
    {
        $skill=$prefs['_creative_skill']??null;
        if (!$skill || !AgentPilot::orchestrated($prefs)) return null;
        $task=$out['task']??[];
        $delivery=$task['delivery']??[];
        $steps=array_filter($out['steps'],static fn($row)=>empty($row['removed'])&&empty($row['superseded']));
        $used=array_column($steps,'tool_code');
        if (!empty($out['presentation'])) $used[]='presentation';
        if (!empty($delivery['artifact_ids']) && !$steps && empty($out['presentation'])) $used[]='document';
        foreach ($delivery['items']??[] as $item) if ($item['received']) $used[]=$item['tool'];
        if (($task['state']??'')==='answered') $used[]='text';
        $row=array_intersect_key($skill,array_flip(['id','name','version','owner','via','inputs','steps','tools','checks']));
        $row['used']=array_values(array_unique($used));
        $row['checked']=[];
        $row['evidence']=[
            'files'=>count(array_unique($delivery['artifact_ids']??[])),
            'slides'=>($task['state']??'')==='delivered' && !empty($task['verified_revision'])?(int)$task['verified_revision']:0,
            'writing'=>count($delivery['writing']??[]),'unverified'=>count($delivery['unverified']??[]),
        ];
        if ($out['status']!=='success' || !in_array($task['state']??'',['answered','delivered'],true)
            || !empty($task['charges']['pending']) || ($delivery && $delivery['phase']!=='ready')
            || !empty($out['suggested_tool']) || (trim($out['reply'])==='' && !$delivery && !$row['evidence']['slides'])) return $row;
        $key=hash('sha256',AgentStore::encode([(int)$out['id'],$skill['version'],$task['plan_version']??1,
            $task['verified_revision']??null,$task['artifact_id']??null,$out['reply'],$delivery['artifact_ids']??[],
            $delivery['writing']??[],array_column($steps,'artifact_ids')]));
        $record=$prefs['_creative_review']??[];
        if (($record['source']??null)===$key) $row['checked']=$record['checked'];
        $row['source']=$key;
        $row['revision']=(int)($record['revision']??0);
        return $row;
    }

    public static function save(int $t,int $u,mixed $data): array
    {
        if (AgentWorkspaceScope::app()!=='aigc_llm'||!is_array($data)
            || array_diff(array_keys($data),['run_id','source','revision','checked'])
            || !is_int($id=$data['run_id']??null)||$id<=0||!is_string($data['source']??null)
            || !is_int($data['revision']??null) || !is_array($checks=$data['checked']??null)
            || !array_is_list($checks) || count($checks)>8 || array_filter($checks,static fn($i)=>!is_int($i)||$i<0)
            || count($checks)!==count(array_unique($checks))) throw new InvalidArgumentException('请检查验收项。');
        AgentStore::access($t,$u);
        AgentWorkspaceScope::assertRun($t,$u,$id);
        sort($checks);
        return Db::transaction(static function() use($t,$u,$id,$checks,$data) {
            $run=AgentStore::owner('run',$t,$u)->where('id',$id)->lock(true)->find();
            $row=AgentExecutionService::detail($t,$u,$id)['skill']??[];
            if (!$run || empty($row['source']) || !hash_equals($row['source'],$data['source'])
                || array_diff($checks,array_keys($row['checks']))) throw new InvalidArgumentException('作品或验收项已变化，请刷新后再核对。');
            if ($row['checked']===$checks) return ['skill'=>$row];
            if ($row['revision']!==$data['revision']) throw new InvalidArgumentException('验收记录已更新，请先刷新。');
            $prefs=AgentStore::json($run['preferences']);
            $row['checked']=$checks;
            ++$row['revision'];
            $prefs['_creative_review']=array_intersect_key($row,array_flip(['source','checked','revision']));
            AgentStore::update($run,['preferences'=>AgentStore::encode($prefs)]);
            AgentStore::event($run,'skill.reviewed',['version'=>$row['version'],'revision'=>$row['revision'],'checked'=>$checks]);
            return ['skill'=>$row];
        });
    }
}
