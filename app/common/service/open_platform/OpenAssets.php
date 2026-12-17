<?php
namespace app\common\service\open_platform;
use app\common\service\UploadService;
use app\common\enum\FileEnum;
use app\common\model\file\TenantFile;
use app\common\service\FileService;
use app\common\service\WorkspaceAssetService;
use app\common\service\storage\ManagedStorageReader;
final class OpenAssets
{
    public static function ownedCosReceipt(int $tenant, int $user, string $url): ?array
    {
        $parts = parse_url($url);
        $host = $parts['host'] ?? '';
        if ($tenant <= 0 || $user <= 0 || !preg_match('/^[a-z0-9-]+\.cos\.[a-z0-9-]+\.myqcloud\.com$/iD', $host)) return null;
        $key = ltrim(rawurldecode($parts['path'] ?? ''), '/');
        if (!str_starts_with($key, 'uploads/') || !ManagedStorageReader::hasOnlyCosSigningParameters($url)) return null;

        $row = OpenStore::owner('file', $tenant, $user)->where(['uri' => $key, 'storage_engine' => 'qcloud'])->find();
        return $row && WorkspaceAssetService::isFileVisible($tenant, $user, $row)
            && ManagedStorageReader::isNativeCosUrl($row, $tenant, $url) ? $row : null;
    }

    /** Register an authorized existing object without downloading, copying or uploading bytes. */
    public static function referenceWorkspaceMedia(int $tenantId,int $userId,string $assetId): array
    {
        $asset=\app\common\service\WorkspaceMediaPickerService::resolve($tenantId,$userId,$assetId);
        if (!empty($asset['file_id'])) return self::detail($tenantId,$userId,$asset['file_id']);
        return self::registerReference($tenantId,$userId,$assetId,$asset);
    }

    /** The caller has already resolved and authorized the storage receipt. */
    public static function registerReference(int $tenantId,int $userId,string $assetId,array $asset): array
    {
        $storage=array_intersect_key($asset,array_flip(['storage_scope','storage_engine','storage_domain']));
        $mime=self::storedMime((string)($asset['mime'] ?? ''),$asset['uri']);
        if ($mime==='' || $mime==='application/octet-stream') $mime=in_array($asset['type'],['image','video','audio'],true) ? $asset['type'].'/*' : 'application/octet-stream';
        $id='of_'.substr(hash('sha256',OpenStore::encode([$tenantId,$userId,'workspace_media',$assetId,$asset['uri'],$storage])),0,32);
        $row=['tenant_id'=>$tenantId,'user_id'=>$userId,'file_id'=>$id,'uri'=>$asset['uri'],'name'=>($asset['name'] ?? '') ?: basename((string)(parse_url($asset['uri'],PHP_URL_PATH) ?: $asset['uri'])),'mime'=>$mime,'size'=>max(0,(int)($asset['size'] ?? 0))]+$storage+OpenStore::timestamp();
        // Resolve authorization before every retry, including already registered references.
        $existing=OpenStore::table('file')->where('file_id',$id)->find();
        if (!$existing) {
            try { OpenStore::table('file')->insert($row); }
            catch (\Throwable $error) { if (!OpenStore::owner('file',$tenantId,$userId)->where('file_id',$id)->find()) throw $error; }
        }
        foreach (['tenant_id','user_id','uri','storage_scope','storage_engine','storage_domain'] as $field) {
            $existing ??=OpenStore::table('file')->where('file_id',$id)->find();
            if (!$existing || (string)($existing[$field] ?? '') !== (string)($row[$field] ?? '')) throw new OpenException('asset_identity_conflict','素材归属或存储信息冲突',500);
        }
        return self::detail($tenantId,$userId,$id);
    }
    public static function upload(int $tenantId,int $userId,string $type): array
    {
        // Local storage moves the PHP upload. Read its facts while the
        // temporary file still exists, before delegating to the native uploader.
        $file=request()->file('file');$mime=$file?$file->getMime():'';$size=$file?$file->getSize():0;
        $data=match($type){'image'=>UploadService::image(0,$userId,FileEnum::SOURCE_USER),'video'=>UploadService::video(0,$userId,FileEnum::SOURCE_USER),'file','audio'=>UploadService::file(0,$userId,FileEnum::SOURCE_USER),default=>throw new OpenException('invalid_asset_type','素材类型无效')};
        $native=TenantFile::where(['tenant_id'=>$tenantId,'source_id'=>$userId,'id'=>$data['id']])->findOrEmpty();if($native->isEmpty())throw new OpenException('asset_unavailable','上传归属信息无效',502);
        $id='of_'.bin2hex(random_bytes(16));$row=['tenant_id'=>$tenantId,'user_id'=>$userId,'file_id'=>$id,'uri'=>$native['uri'],'name'=>$native['name'],'mime'=>$mime,'size'=>$size,'storage_scope'=>$native['storage_scope']??'','storage_engine'=>$native['storage_engine']??'','storage_domain'=>$native['storage_domain']??'']+OpenStore::timestamp();OpenStore::table('file')->insert($row);return self::detail($tenantId,$userId,$id);
    }
    /** Materialize owned, already stored native outputs for subsequent tool API calls. */
    public static function registerResult(int $tenantId,int $userId,string $app,array $result): ?string
    {
        OpenToolRegistry::get($app);if($tenantId<1||$userId<1||($result['stored']??true)===false)return null;
        foreach(['tenant_id'=>$tenantId,'user_id'=>$userId] as $field=>$owner)if(isset($result[$field])&&(int)$result[$field]!==$owner)throw new OpenException('not_found','结果不属于当前用户',404);
        $uri='';foreach(['image_uri','video_uri','audio_uri','file_uri'] as $field)if(!empty($result[$field])){$uri=(string)$result[$field];break;}
        if($uri===''||empty($result['storage_scope'])||empty($result['storage_engine']))return null;
        $storage=['storage_scope'=>$result['storage_scope'],'storage_engine'=>$result['storage_engine'],'storage_domain'=>(string)($result['storage_domain']??'')];
        $id='of_'.substr(hash('sha256',OpenStore::encode([$tenantId,$userId,$app,$uri,$storage])),0,32);
        $row=['tenant_id'=>$tenantId,'user_id'=>$userId,'file_id'=>$id,'uri'=>$uri,'name'=>basename((string)(parse_url($uri,PHP_URL_PATH)?:$uri)),'mime'=>self::storedMime((string)(($result['mime']??'')?:($result['mime_type']??'')),$uri),'size'=>max(0,(int)($result['size']??$result['file_size']??0))]+$storage+OpenStore::timestamp();
        // The deterministic ID and unique file_id index make polling/recovery idempotent.
        $existing=OpenStore::table('file')->where('file_id',$id)->find();
        if(!$existing){
            try{OpenStore::table('file')->insert($row);}
            catch(\Throwable $error){
                $code=0;if($error instanceof \PDOException)$code=(int)($error->errorInfo[1]??0);
                elseif($error instanceof \think\db\exception\DbException)$code=(int)($error->getData()['PDO Error Info']['Driver Error Code']??0);
                if($code!==1062)throw $error;
            }
            $existing=OpenStore::table('file')->where('file_id',$id)->find();
        }
        foreach(['tenant_id','user_id','uri','storage_scope','storage_engine','storage_domain'] as $field)
            if(!$existing||(string)$existing[$field]!==(string)$row[$field])throw new OpenException('asset_identity_conflict','结果素材归属或存储信息冲突',500);
        return $id;
    }
    public static function detail(int $tenantId,int $userId,string $id): array
    {
        $row=OpenStore::owner('file',$tenantId,$userId)->where('file_id',$id)->find();if(!$row || !\app\common\service\WorkspaceAssetService::isFileVisible($tenantId,$userId,$row))throw new OpenException('not_found','素材不存在',404);return self::present($row);
    }

    /** Display reads only. Missing, unowned and removed IDs are omitted.
     * Execution continues to recheck individual originals at admission. */
    public static function visibleDetails(int $tenant,int $user,array $ids): array
    {
        $result=[];
        $ids=array_values(array_unique(array_filter($ids,static fn($id)=>is_string($id) && $id!=='')));
        foreach (array_chunk($ids,256) as $chunk) {
            $rows=OpenStore::owner('file',$tenant,$user)->whereIn('file_id',$chunk)->select()->toArray();
            foreach (WorkspaceAssetService::visibleUploadReceipts($tenant,$user,$rows) as $row) {
                $result[$row['file_id']]=self::present($row);
            }
        }
        return $result;
    }

    private static function present(array $row): array
    {
        return ['file_id'=>$row['file_id'],'name'=>$row['name'],'mime'=>self::storedMime((string)($row['mime']??''),(string)$row['uri']),'size'=>$row['size'],'url'=>FileService::getFileUrlByStorage($row['uri'],$row['storage_scope'],$row['storage_engine'],$row['storage_domain'])];
    }
    /** Legacy native results omitted MIME. Use the owned stored path, not a
     * client filename or provider URL; this is a routing hint, not byte validation. */
    private static function storedMime(string $mime,string $uri): string
    {
        if($mime!==''&&$mime!=='application/octet-stream')return $mime;
        $path=(string)(parse_url($uri,PHP_URL_PATH)?:$uri);
        return match(strtolower(pathinfo($path,PATHINFO_EXTENSION))){
            'jpg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp','gif'=>'image/gif',
            'mp4','m4v'=>'video/mp4','mov'=>'video/quicktime','webm'=>'video/webm',
            'mp3'=>'audio/mpeg','wav'=>'audio/wav','m4a'=>'audio/mp4','ogg'=>'audio/ogg',
            default=>$mime,
        };
    }
}
