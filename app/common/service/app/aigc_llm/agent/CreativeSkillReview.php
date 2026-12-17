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
    /** Re-evaluate each published check against its own evidence. A new
     * image invalidates image checks, not an unchanged piece of copy. */
    private static function checks(array $skill,array $out,array $steps,array $delivery,string $source): array
    {
        $standard=CreativeSkillBook::workflow($skill['id'],$skill['app_code']??'aigc_llm')['checks'];
        $images=$videos=[];
        $original=false;
        foreach ($steps as $step) {
            if ($step['status']!=='success' || !empty($step['delivery_issue'])) continue;
            $ids=array_intersect($step['artifact_ids']??[],$delivery['artifact_ids']??[]);
            if (!$ids) continue;
            if (in_array($step['tool_code'],['aigc_image','aigc_fitting'],true)) array_push($images,...$ids);
            if ($step['tool_code']==='aigc_video') array_push($videos,...$ids);
            if (!empty($step['params']['reference_images'])) $original=true;
        }
        $visuals=array_values(array_unique([...$images,...$videos]));
        $draft=($out['task']['state']??'')==='answered';
        $text=$delivery['writing']??[];
        $facts=$text?:($draft?$out['reply']:$visuals);
        $list=$keys=[];
        $append=static function(string $label,mixed $proof)use(&$list,&$keys,$skill,$out){
            $list[]=$label;
            $keys[]=hash('sha256',AgentStore::encode([(int)$out['id'],$skill['version'],$label,$proof]));
        };
        foreach ($skill['checks'] as $label) {
            $index=array_search($label,$standard,true);
            // Tenant-authored checks are never reinterpreted by position.
            if ($index===false) { $append($label,$source); continue; }
            switch ($skill['id']) {
                case 'product-launch':
                    if ($index===0) {
                        if ($draft) $append('创意方向符合目标人群和发布渠道',$out['reply']);
                        if ($visuals) $append($original?$label:'画面主体和标题符合选定方向',$visuals);
                    } elseif ($index===1 && $facts) $append($label,$facts);
                    elseif ($index===2 && count($visuals)>1) $append($label,$visuals);
                    break;
                case 'brand-kit':
                    if ($index===0) $append($label,$facts?:$source);
                    elseif ($images) $append($label,$images);
                    break;
                case 'storyboard':
                    if ($index!==1 || $visuals || in_array('script',array_column($text,'kind'),true)) {
                        $append($label,$index===1?($visuals?:$text):$source);
                    }
                    break;
                default:
                    $append($label,$source);
            }
        }
        return [$list,$keys];
    }

    public static function view(array $prefs,array $out,?array &$keys=null): ?array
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
        $row=array_intersect_key($skill,array_flip(['id','name','version','owner','via','source_run','direction','inputs','steps','tools','checks']));
        $row['used']=array_values(array_unique($used));
        $row['checked']=[];
        $row['evidence']=[
            'files'=>count(array_unique($delivery['artifact_ids']??[])),
            'slides'=>($task['state']??'')==='delivered' && !empty($task['verified_revision'])?(int)$task['verified_revision']:0,
            'writing'=>count($delivery['writing']??[]),'unverified'=>count($delivery['unverified']??[]),
        ];
        $key=hash('sha256',AgentStore::encode([(int)$out['id'],$skill['version'],$task['plan_version']??1,
            $task['verified_revision']??null,$task['artifact_id']??null,$out['reply'],$delivery['artifact_ids']??[],
            $delivery['writing']??[],array_column($steps,'artifact_ids')]));
        [$row['checks'],$keys]=self::checks($skill,$out,$steps,$delivery,$key);
        $row['stage']=($task['state']??'')==='answered'?'planning':'delivery';
        if ($row['stage']==='planning') $row['directions']=CreativeSkillBook::directions($out['reply']);
        if (!$keys) return $row;
        if ($out['status']!=='success' || !in_array($task['state']??'',['answered','delivered'],true)
            || !empty($task['charges']['pending']) || ($delivery && $delivery['phase']!=='ready')
            || !empty($out['suggested_tool']) || (trim($out['reply'])==='' && !$delivery && !$row['evidence']['slides'])) return $row;
        $record=$prefs['_creative_review']??[];
        $row['source']=hash('sha256',$key.AgentStore::encode($keys));
        if (isset($record['evidence'])) {
            foreach ($keys as $i=>$digest) {
                if (in_array($digest,$record['evidence'],true)) $row['checked'][]=$i;
            }
        } elseif (($record['source']??null)===$key && $row['checks']===$skill['checks']) {
            $row['checked']=$record['checked'];
        }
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
            $out=AgentExecutionService::detail($t,$u,$id);
            $prefs=AgentStore::json($run['preferences']??'');
            $row=self::view($prefs,$out,$keys)??[];
            if (!$run || empty($row['source']) || !hash_equals($row['source'],$data['source'])
                || array_diff($checks,array_keys($row['checks']))) throw new InvalidArgumentException('作品或验收项已变化，请刷新后再核对。');
            if ($row['checked']===$checks) return ['skill'=>$row];
            if ($row['revision']!==$data['revision']) throw new InvalidArgumentException('验收记录已更新，请先刷新。');
            $row['checked']=$checks;
            ++$row['revision'];
            $prefs['_creative_review']=array_intersect_key($row,array_flip(['source','checked','revision']));
            $prefs['_creative_review']['evidence']=array_map(static fn($index)=>$keys[$index],$checks);
            AgentStore::update($run,['preferences'=>AgentStore::encode($prefs)]);
            AgentStore::event($run,'skill.reviewed',['version'=>$row['version'],'revision'=>$row['revision'],'checked'=>$checks]);
            return ['skill'=>$row];
        });
    }
}
