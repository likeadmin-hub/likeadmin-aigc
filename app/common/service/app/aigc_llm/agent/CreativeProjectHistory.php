<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\AgentPilot;
use InvalidArgumentException;

/** Owner-edited information and version pointers. Nothing in this index
 * grants access to a file, submits a job or reuses an earlier approval. */
final class CreativeProjectHistory
{
    public const KEEP=48;
    public const PAGE=8;
    private const BRAND=['name'=>64,'palette'=>120,'tone'=>160,'direction'=>400];
    private const ROLES=['visual','logo','product','source'];

    public static function editBrand(array &$project,mixed $input): void
    {
        if (!is_array($input) || array_diff_key($input,self::BRAND)) {
            throw new InvalidArgumentException('请检查品牌资料。');
        }
        $brand=[];
        foreach (self::BRAND as $key=>$limit) {
            $value=$input[$key]??'';
            if (!is_string($value) || mb_strlen($value)>$limit) throw new InvalidArgumentException('品牌字段过长或格式不正确。');
            if (trim($value)!=='') $brand[$key]=trim($value);
        }
        $current=$project['brand']??[];
        ksort($brand);
        ksort($current);
        if ($brand===$current) return;
        if ($current) {
            $project['brand_history'][$project['brand_version']]=$current;
            krsort($project['brand_history'],SORT_NUMERIC);
            $project['brand_history']=array_slice($project['brand_history'],0,self::PAGE,true);
        }
        $project['brand']=$brand;
        $project['brand_version']=$project['version'];
    }

    public static function pins(array $p): array
    {
        $id=$p['pinned']['artifact']??0;
        $pins=$p['pins']??[];
        if ($id) $pins=[$id=>$p['pinned']]+$pins;
        uasort($pins,static fn($a,$b)=>($b['pinned_at']??0)<=>($a['pinned_at']??0));
        return $pins;
    }

    public static function pin(array &$p,array $input,?array $ref): void
    {
        $pins=self::pins($p);
        $id=$input['artifact_id']??($p['pinned']['artifact']??0);
        if (!is_int($id)||$id<1) throw new InvalidArgumentException('请选择具体的作品版本。');
        if ($input['action']==='unpin') {
            if (!isset($pins[$id])) throw new InvalidArgumentException('所选版本已取消。');
            unset($pins[$id]);
        } else {
            if (!$ref) throw new InvalidArgumentException('作品已不可用，请重新选择');
            $label=$input['label']??'';
            $role=$input['role']??'source';
            if (!is_string($label)||mb_strlen($label)>32||!in_array($role,self::ROLES,true)) {
                throw new InvalidArgumentException('请检查版本名称和用途。');
            }
            $pins[$id]=['label'=>trim($label),'role'=>$role,'pinned_at'=>$p['version'],'selected_at'=>time()]+$ref;
            if (count($pins)>self::PAGE) throw new InvalidArgumentException('最多保留 8 个指定版本，请先取消其他版本。');
        }
        $p['pins']=$pins;
        unset($p['pinned']);
        // Older clients can display one preferred version.
        if ($pins) $p['pinned']=array_values(self::pins($p))[0];
    }

    public static function indexes(array $prefs,array $source,int $artifact): array
    {
        $stage=0;
        $state=$prefs['_sequence']??[];
        foreach ($state['receipts']??[] as $n=>$ids) {
            if (in_array($artifact,$ids,true)) { $stage=(int)$n; break; }
        }
        $parents=isset($prefs['_image_input']['artifact_id'])?[$prefs['_image_input']['artifact_id']]:[];
        if ($stage>1) {
            $steps=$state['completed']??[];
            if (!empty($state['active'])) $steps[]=$state['active'];
            foreach ($steps[$stage-2]['requires']??[$stage-1] as $parent) {
                array_push($parents,...($state['receipts'][$parent]??[]));
            }
        }
        return $source+[
            'artifact'=>$artifact,'project_version'=>$prefs['_creative_project']['version'],
            'brand_version'=>$prefs['_creative_project']['brand_version']??0,'stage'=>$stage,
            'skill'=>array_intersect_key($prefs['_creative_skill']??[],array_flip(['id','name','version','owner'])),
            'parents'=>array_values(array_unique([...$parents,...array_column($prefs['_project_inputs']??[],'id')])),
        ];
    }

    public static function metadata(array $ref): array
    {
        return ['source_session'=>$ref['session'],'source_run'=>$ref['run']]
            +array_intersect_key($ref,array_flip(['project_version','brand_version','stage','skill','parents','role','label']));
    }

    public static function publicInfo(array $work): array
    {
        return array_intersect_key($work,array_flip(['id','title','kind','create_time','source_session','source_run',
            'project_version','brand_version','role','label','stage']));
    }

    public static function ids(mixed $ids,int $space=8): array
    {
        if (!is_array($ids)||!array_is_list($ids)||!$ids||count($ids)>$space) throw new InvalidArgumentException('请选择有效的项目作品，资料合计最多 8 份。');
        $seen=[];
        foreach ($ids as $id) {
            if (!is_int($id)||$id<1||isset($seen[$id])) throw new InvalidArgumentException('请选择不同的项目作品。');
            $seen[$id]=true;
        }
        return $ids;
    }

    /** Ordinary chat uses the existing attachment transport. Match the
     * declared versions to the uploaded file ids before trusting the label. */
    public static function bindInputs(int $t,int $u,array &$prefs,array $ids,array $assets): void
    {
        if (!$ids) return;
        if (!AgentPilot::orchestrated($prefs)||isset($prefs['_pilot_limit'])||isset($prefs['_ppt_options'])) {
            throw new InvalidArgumentException('当前请求不支持项目作品。');
        }
        $works=CreativeProjects::selectedWorks($t,$u,$prefs,$ids);
        $files=array_column($assets,'file_id');
        foreach ($works as $work) {
            if (!in_array($work['file_id'],$files,true)) throw new InvalidArgumentException('所选作品和附件不一致，请重新选择。');
            $prefs['_project_inputs'][]=self::publicInfo($work)+['file_id'=>$work['file_id']];
        }
    }

    /** Validate prior to a fresh read / approval / dispatch. Do not block
     * reconciliation, polling or the refund of a previously submitted job. */
    public static function recheck(array $run): void
    {
        $prefs=AgentStore::json($run['preferences']);
        CreativeImageReference::recheck($run,$prefs);
        AgentPresentation::recheckProjectInputs($run,$prefs);
        $original=$prefs['_project_inputs']??[];
        if (!$original) return;
        $assets=AgentStore::json($run['attachments']);
        unset($prefs['_project_inputs']);
        self::bindInputs((int)$run['tenant_id'],(int)$run['user_id'],$prefs,array_column($original,'id'),$assets);
        foreach ($original as $i=>$old) {
            $new=$prefs['_project_inputs'][$i];
            ksort($old);
            ksort($new);
            if ($old!==$new) throw new InvalidArgumentException('项目引用已变更，请重新选择。');
        }
    }
}
