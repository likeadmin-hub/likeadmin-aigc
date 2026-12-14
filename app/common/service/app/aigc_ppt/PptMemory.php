<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;
use think\facade\Db;

/** Only an explicit user command may store preferences. Project 0 is personal, within this tenant. */
final class PptMemory
{
    public const TABLE='aigc_ppt_memory';

    public static function read(array $book): array
    {
        $empty=['version'=>0,'note'=>''];
        $out=['personal'=>$empty,'project'=>$empty];
        $id=(int)($book['id']??0);
        if (!$id||empty($book['user_id'])) return $out;
        $records=Db::name(self::TABLE)->where(Projects::owner($book['tenant_id'],$book['user_id']))
            ->whereIn('project_id',[0,$id])->field('project_id,version,note')->select();
        foreach ($records as $row) {
            $out[$row['project_id']?'project':'personal']=['version'=>(int)$row['version'],'note'=>$row['note']];
        }
        return $out;
    }

    /** Version the empty note as well so an old tab cannot resurrect a forgotten preference. */
    public static function save(array $book,array $input): void
    {
        $scope=$input['scope']??null;
        if (!in_array($scope,['personal','project'],true)||!is_string($input['note']??null)) throw new InvalidArgumentException('记忆范围或内容无效');
        $key=Projects::owner($book['tenant_id'],$book['user_id'])+['project_id'=>$scope==='personal'?0:$book['id']];
        $version=(int)($input['memory_version']??-1);
        $values=['note'=>trim(Deck::text($input['note'],600)),'version'=>$version+1,'update_time'=>time()];
        $ok=$version===0?Db::name(self::TABLE)->extra('IGNORE')->insert($key+$values):
            Db::name(self::TABLE)->where($key+['version'=>$version])->update($values);
        if (!$ok) throw new InvalidArgumentException('记忆已更新，请刷新后重试');
    }

    public static function requested(string $text): bool
    {
        if (preg_match('/(?:不(?:用|要|再|沿用|参考|读取)|忽略|忘掉|取消|撤销|撤銷)[^，。；,]{0,12}(?:偏好|记忆|项目约定|专案约定)/u',$text)) return false;
        return (bool)preg_match('/(?:沿用|按照|参考|使用|保留|应用).{0,14}(?:偏好|记忆|项目约定|专案约定)/u',$text);
    }

    /** Project style takes precedence. Data belongs in the referenced work, not in persistent preferences. */
    public static function forReference(array $memory): array
    {
        $result=[];
        foreach (['project','personal'] as $scope) {
            $note=trim($memory[$scope]['note']??'');
            if ($note!=='') $result[$scope]=$note;
        }
        return $result;
    }

    public static function notes(array $book): array
    {
        $memory=self::read($book);
        return array_filter(['personal'=>$memory['personal']['note'],'project'=>$memory['project']['note']],static fn($s)=>$s!=='');
    }
}
