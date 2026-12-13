<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;
use think\facade\Db;
use app\common\service\FileService;
use app\common\service\storage\ManagedStorageReader;
use app\common\service\open_platform\{OpenAssets,OpenSafeHttp};
use InvalidArgumentException;

final class Assets
{
    public static function upload(int $t,int $u,$file,string $kind): array
    {
        if (!in_array($kind,['image','document','brand','reference'],true)) throw new InvalidArgumentException('素材用途无效');
        if ($kind==='image') {
            $f=PptInput::uploadImage($t,$u,$file);
            return self::add($t,$u,$kind,$f['name'],['file_id'=>$f['file_id']]);
        }
        $f=PptInput::upload($t,$u,$file);
        return self::add($t,$u,$kind,$f['name'],['text'=>$f['text']]);
    }

    public static function references(int $t,int $u): array
    {
        return Db::name('aigc_ppt_asset')->where(Projects::owner($t,$u))->whereIn('kind',['brand','reference'])
            ->field('id,kind,name')->order('id desc')->limit(60)->select()->toArray();
    }

    public static function add(int $t,int $u,string $kind,string $name,array $data): array
    {
        $id=Db::name('aigc_ppt_asset')->insertGetId(['tenant_id'=>$t,'user_id'=>$u,'kind'=>$kind,
            'name'=>mb_substr($name,0,180),'data'=>Deck::encode($data),'create_time'=>time()]);
        return ['id'=>(int)$id,'kind'=>$kind,'name'=>$name];
    }

    public static function owned(int $t,int $u,array $ids): array
    {
        $ids=array_unique(array_map('intval',$ids));
        if (!$ids) return [];
        if (count($ids)>500) throw new InvalidArgumentException('素材过多');
        $rows=Db::name('aigc_ppt_asset')->where(['tenant_id'=>$t,'user_id'=>$u])->whereIn('id',$ids)->column('*','id');
        if (count($rows)!==count($ids)) throw new InvalidArgumentException('素材不存在或无权访问');
        foreach ($rows as &$row) $row['data']=json_decode($row['data'],true,64,JSON_THROW_ON_ERROR);
        return $rows;
    }

    public static function imageIds(int $t,int $u,array $doc): array
    {
        $ids=[];
        foreach ($doc['slides']??[] as $page) foreach ($page['objects']??[] as $o) if (isset($o['asset_id'])) $ids[]=$o['asset_id'];
        $rows=self::owned($t,$u,$ids);
        foreach ($rows as $row) if ($row['kind']!=='image') throw new InvalidArgumentException('图片素材类型无效');
        return array_keys($rows);
    }

    public static function image(int $t,int $u,int $id,bool $url=false): string
    {
        $row=self::owned($t,$u,[$id])[$id];
        if ($row['kind']!=='image') throw new InvalidArgumentException('请选择图片素材');
        $r=$row['data'];
        if (isset($r['file_id'])) $r=PptInput::imageReceipt($t,$u,$r['file_id']);
        if ($url) return FileService::getFileUrlByStorage($r['uri'],$r['storage_scope'],$r['storage_engine'],$r['storage_domain'],$t);
        $limit=12582912;
        if (preg_match('#^https?://#i',$r['uri'])) $raw=OpenSafeHttp::get($r['uri'],$limit,15)['body'];
        elseif ($r['storage_engine']==='local') {
            $root=realpath(public_path().'uploads');
            $path=realpath(public_path().ltrim($r['uri'],'/'));
            if (!$root||!$path||!str_starts_with($path,$root.DIRECTORY_SEPARATOR)||filesize($path)>$limit) throw new InvalidArgumentException('图片不可用');
            $raw=file_get_contents($path);
        } else $raw=ManagedStorageReader::readCloud($r,$t,$limit,20);
        $size=@getimagesizefromstring($raw);
        if (!$size || $size[0]*$size[1]>20000000 || !in_array($size['mime'],['image/png','image/jpeg','image/webp'],true)) throw new InvalidArgumentException('图片格式无效');
        return $raw;
    }
}
