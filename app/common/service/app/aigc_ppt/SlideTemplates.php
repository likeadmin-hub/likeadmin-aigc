<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;
use think\facade\Db;

final class SlideTemplates
{
    public const STYLES = ['profile'=>'公司介绍','paper'=>'极简白','ink'=>'深蓝提案','moss'=>'自然绿'];

    private static function rows(int $tenant): array
    {
        $items=[];
        foreach (self::STYLES as $style=>$name) {
            $items[$style]=['id'=>$style,'key'=>$style.'@1','name'=>$name,'style'=>$style,
                'revision'=>1,'builtin'=>true,'state'=>'published','fields'=>[]];
        }
        foreach (Db::name('aigc_ppt_studio_template')->where('tenant_id',$tenant)->order('id')->select() as $row) {
            $id=$row['template_id'];
            $items[$id]=['id'=>$id,'key'=>$id.'@'.$row['revision'],'name'=>$row['name'],'style'=>$row['style'],
                'revision'=>(int)$row['revision'],'builtin'=>false,'state'=>$row['state'],
                'fields'=>json_decode($row['fields'],true,flags:JSON_THROW_ON_ERROR)];
        }
        return $items;
    }

    public static function catalogue(int $tenant,bool $admin=false,bool $builtinOnly=false): array
    {
        return array_values(array_filter(self::rows($tenant),static fn($item)=>
            (!$builtinOnly || $item['builtin']) && ($item['state']==='published' || ($admin && $item['state']==='withdrawn'))));
    }

    public static function select(int $tenant,string $key): array
    {
        foreach (self::catalogue($tenant) as $item) if ($item['key']===$key) return $item;
        throw new InvalidArgumentException('模板已更新或下架，请重新选择');
    }

    public static function change(int $tenant,array $input,bool $statusOnly=false): void
    {
        Db::transaction(static function() use($tenant,$input,$statusOnly) {
            if ($tenant<1 || !Db::name('tenant')->where('id',$tenant)->lock(true)->find()) throw new InvalidArgumentException('租户不存在');
            $rows=self::rows($tenant);
            $id=$input['id']??'';
            if (!is_string($id)) throw new InvalidArgumentException('模板无效');
            $current=$rows[$id]??null;
            if (($statusOnly || $id!=='') && (!$current || $current['state']==='deleted' || $current['revision']!==(int)($input['revision']??0))) {
                throw new InvalidArgumentException('模板已更新，请刷新');
            }
            $name=$statusOnly ? $current['name'] : trim((string)($input['name']??''));
            $style=$statusOnly ? $current['style'] : (string)($input['style']??'');
            $fields=$statusOnly ? $current['fields'] : ($input['fields']??[]);
            $state=$statusOnly ? ($input['state']??'') : ($current['state']??'published');
            if ($name==='' || mb_strlen($name)>80 || !isset(self::STYLES[$style]) || !is_array($fields) || count($fields)>80
                || !in_array($state,['published','withdrawn','deleted'],true)) throw new InvalidArgumentException('模板配置无效');
            foreach ($fields as $slot=>$value) {
                if (!preg_match('/^[0-9]{1,2}:[0-9]{1,3}$/D',(string)$slot) || !is_string($value) || mb_strlen($value)>1000) throw new InvalidArgumentException('模板文字无效');
            }
            foreach ($rows as $other) {
                if (!$statusOnly && $id!==$other['id'] && $other['state']!=='deleted' && $other['name']===$name) throw new InvalidArgumentException('模板名称已被使用');
            }
            $encoded=json_encode($fields,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            if (strlen($encoded)>60000) throw new InvalidArgumentException('模板文字过长');
            $values=['name'=>$name,'style'=>$style,'fields'=>$encoded,
                'state'=>$state,'revision'=>1+($current['revision']??0)];
            Db::name('aigc_ppt_studio_template')->duplicate($values)->insert(['tenant_id'=>$tenant,'template_id'=>$id?:'custom-'.bin2hex(random_bytes(10))]+$values);
        });
    }

    public static function apply(array $doc,array $fields): array
    {
        foreach ($fields as $slot=>$text) {
            [$page,$object]=array_map('intval',explode(':',$slot));
            $item=$doc['slides'][$page]['objects'][$object]??[];
            if (($item['kind']??'')==='text' && str_starts_with($item['name']??'','slot:')) {
                $doc['slides'][$page]['objects'][$object]['text']=$text;
            }
        }
        return $doc;
    }
}
