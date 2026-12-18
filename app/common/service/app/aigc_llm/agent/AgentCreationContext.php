<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

/** Small, authoritative context; never expose the whole marketplace to the planner. */
final class AgentCreationContext
{
    /** Failed/deleted replies can leave adjacent user turns in persisted history. */
    public static function dialogue(array $rows): array
    {
        $out=[];
        foreach($rows as $row){
            $role=$row['role'];
            if(!in_array($role,['user','assistant'],true)||(!$out&&$role!=='user'))continue;
            $last=array_key_last($out);
            if($last!==null&&$out[$last]['role']===$role)$out[$last]['content'].="\n\n".$row['content'];
            else $out[]=['role'=>$role,'content'=>$row['content']];
        }
        return $out;
    }
    public static function selectedModel(array $options,string $selection): array
    {
        foreach ($selection===''?[]:($options['channels']??$options['models']??[]) as $model) {
            if (!in_array($selection,array_map('strval',[$model['id']??'', $model['value']??'', $model['code']??'']),true)) continue;
            return ['selection'=>$selection,'qualities'=>array_map(static fn($quality)=>array_intersect_key($quality,array_flip(['value','label','resolution','duration']))+['ratios'=>array_values(array_unique(array_map(static fn($ratio)=>(string)($ratio['value']??$ratio['ratio']??''),$quality['ratios']??[])))],$model['qualities']??[])]+array_intersect_key($model,array_flip([
                'name','description','duration_options','resolution_options','ratio_options',
                'default_duration','default_resolution','generation_modes','max_reference_images','quantity_options',
            ]));
        }
        return ['selection'=>$selection,'available'=>false,'instruction'=>'所选模型不可用，不要猜测名称或替换模型。'];
    }

    public static function unsupportedPlanClaim(string $reply): bool
    {
        return (bool)preg_match('/(?:已.{0,10}(?:规划|規劃|保存|提交|安排|创建|創建|准备好|準備好).{0,12}(?:方案|任务|任務|生成)|(?:回复|回覆|输入|輸入|点击|點擊).{0,12}(?:确认|確認)|(?:查看|点击|點擊|看到).{0,10}(?:方案卡片|[「“"\'《]?(?:确认|確認)[」”"\'》]?(?:生成)?(?:按钮|按鈕))|(?:方案|任务|任務).{0,8}已.{0,6}(?:保存|提交|创建|創建|准备好|準備好)|(?:无法|無法|不能|暂不支持|暫不支持).{0,8}(?:实际提交|實際提交|提交生成|生成队列|生成佇列)|(?:plan|task).{0,15}(?:saved|submitted)|(?:reply|click).{0,15}confirm)/iu',$reply);
    }
}
