<?php
/** Pure signing regression: no database, HTTP fetch, credentials or cloud writes. */
namespace app\common\service\storage {
    final class StorageConfigService {
        public static int $calls=0;
        public static function getStoredFileConfig(?int $tenant, string $scope, string $engine): array {
            self::$calls++;
            if ($engine === 'qcloud') {
                return ['engine' => ['qcloud' => [
                    'private_access' => $tenant === 88,
                    'access_key' => 'local-fixture-key',
                    'secret_key' => 'local-fixture-secret',
                    'domain' => 'https://owned-cdn.example.com/media',
                    'bucket' => 'local-fixture-1234567890',
                    'region' => 'ap-guangzhou',
                ]]];
            }
            return ['engine' => [$engine => [
                'private_access' => $tenant === 88,
                'access_key' => 'local-fixture-key',
                'secret_key' => 'local-fixture-secret',
                'domain' => $engine === 'aliyun' ? 'https://oss-preview.example.test' : 'https://owned-assets.example.com',
                'bucket' => 'fixture-bucket',
            ]]];
        }
    }
}
namespace {
 require dirname(__DIR__).'/vendor/autoload.php';
 use app\common\service\app\aigc_product_video\ProductVideoBuiltinCatalog as C;
 use app\common\service\storage\{StorageSignedUrlService as Signed,StorageConfigService as Config};
 $dir=sys_get_temp_dir().'/pv_signing_'.bin2hex(random_bytes(8));mkdir($dir,0700);
 try{C::withDirectory($dir,static function(){
   $domain='https://owned-assets.example.com';$uri='shared/product.png';
   C::write(['schema_version'=>1,'key'=>'builtin-'.str_repeat('a',24),'version'=>1,'title'=>'Shared signing fixture','status'=>1,'model_identity'=>['source_code'=>'fixture','upstream_resource_key'=>'video:fixture'],'configuration'=>['images'=>[['uri'=>$uri,'storage_engine'=>'qiniu','storage_domain'=>$domain]],'prompt'=>'展示商品','video_selection'=>['model_id'=>'','quality'=>'720P','ratio'=>'9:16','duration'=>8]],'media'=>['uri'=>'shared/preview.mp4','storage_engine'=>'qiniu','storage_domain'=>$domain]]);
   if(Signed::resolve($uri,'platform','qiniu',$domain,88)!==$domain.'/'.$uri||Config::$calls!==0)throw new RuntimeException('Approved public coordinate must not touch another installation credentials');
   foreach([[$uri,'tenant'],['private/own.png','platform']] as [$key,$scope]){
     $url=Signed::resolve($key,$scope,'qiniu',$domain,88);
     if(!str_starts_with($url,$domain.'/'.$key.'?e=')||!str_contains($url,'&token='))throw new RuntimeException('Existing private signing must remain scoped and signed');
   }
   if(Config::$calls!==2)throw new RuntimeException('Only registered platform references bypass private credentials');
   $rejected=false;try{Signed::resolve('../private.png','tenant','qiniu',$domain,88);}catch(RuntimeException $e){$rejected=$e->getMessage()==='PRIVATE_MEDIA_URL_INVALID';}
   if(!$rejected)throw new RuntimeException('Private path traversal guard changed');
   if(Signed::resolve('uploads/local.png','platform','local','',88)!==null)throw new RuntimeException('Local engine path changed');
 });echo "PASS registered shared URL isolation, normal tenant/platform private signing and unsafe-key regression\n";
 }finally{foreach(glob($dir.'/*') as $file)unlink($file);rmdir($dir);}

 $cosHost = 'local-fixture-1234567890.cos.ap-guangzhou.myqcloud.com';
 $cosObject = 'uploads/clip.mp4';
 $cosDomain = 'https://owned-cdn.example.com/media';
 foreach ([
     $cosObject => '/' . $cosObject,
     'http://' . $cosHost . '/' . $cosObject . '?sign=q-signature%3Dexpired&' => '/' . $cosObject,
     $cosDomain . '/uploads/%E7%B4%A0%E6%9D%90.mp4?q-signature=expired' => '/uploads/素材.mp4',
 ] as $input => $expectedPath) {
     $url = Signed::resolve($input, 'tenant', 'qcloud', $cosDomain, 88);
     $parts = parse_url($url);
     parse_str($parts['query'] ?? '', $query);
     parse_str($query['sign'] ?? '', $authorization);
     if (($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== $cosHost
         || rawurldecode($parts['path'] ?? '') !== $expectedPath || empty($authorization['q-signature']) || $authorization['q-signature'] === 'expired') {
         throw new RuntimeException('Private COS previews must use HTTPS and sign only the original object key');
     }
 }
 foreach (['https://other.example.com/' . $cosObject, 'https://owned-cdn.example.com/media-other/' . $cosObject,
     $cosDomain . '/uploads/%2e%2e/secret.mp4', $cosDomain . '/' . $cosObject . '?ci-process=snapshot'] as $input) {
     try {
         Signed::resolve($input, 'tenant', 'qcloud', $cosDomain, 88);
         throw new LogicException('Unapproved COS URL was signed');
     } catch (RuntimeException $error) {
         if ($error->getMessage() !== 'PRIVATE_MEDIA_URL_UNAVAILABLE') throw $error;
     }
 }
 if (Signed::resolve($cosObject, 'tenant', 'qcloud', $cosDomain, 89) !== null) {
     throw new RuntimeException('Public COS delivery must remain a direct URL');
 }
 echo "PASS HTTPS private COS previews, legacy signed URLs and exact origin checks\n";

 foreach ([
     'qiniu' => ['https://owned-assets.example.com', 'e=1&token=expired', 'token'],
     'aliyun' => ['https://oss-preview.example.test', 'Expires=1&OSSAccessKeyId=fixture&Signature=expired', 'Signature'],
 ] as $engine => [$domain, $oldQuery, $signature]) {
     $object = 'uploads/clip.mp4';
     $legacyUrl = $domain . '/' . $object . '?' . $oldQuery;
     foreach ([$object, $legacyUrl] as $input) {
         $url = Signed::resolve($input, 'tenant', $engine, $domain, 88);
         $parts = parse_url($url);
         parse_str($parts['query'] ?? '', $query);
         if (($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== parse_url($domain, PHP_URL_HOST)
             || ($parts['path'] ?? '') !== '/' . $object || empty($query[$signature]) || $query[$signature] === 'expired') {
             throw new RuntimeException($engine . ' did not sign the stored object path');
         }
     }
     foreach (['https://other.example.test/' . $object, $legacyUrl . '&image-process=resize',
         $domain . '/uploads/%2e%2e/secret.mp4'] as $input) {
         try {
             Signed::resolve($input, 'tenant', $engine, $domain, 88);
             throw new LogicException('Unapproved storage URL was signed');
         } catch (RuntimeException $error) {
             if ($error->getMessage() !== 'PRIVATE_MEDIA_URL_UNAVAILABLE') throw $error;
         }
     }
     if (Signed::resolve($legacyUrl, 'tenant', $engine, $domain, 89) !== null) {
         throw new RuntimeException($engine . ' public delivery must remain a direct URL');
     }
 }
 echo "PASS private OSS and Qiniu legacy previews, public URLs and exact origin checks\n";
}
