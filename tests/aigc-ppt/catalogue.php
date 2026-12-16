<?php
declare(strict_types=1);

use app\common\service\app\TenantToolCatalogue;

require dirname(__DIR__,2).'/app/common/service/app/TenantToolCatalogue.php';
class SlideCatalogueFixture
{
    public static function where(array $scope): self { return new self(); }
    public function value(string $key): string
    {
        return json_encode(['revision'=>17,'categories'=>[
            ['id'=>'studio','label'=>'工作室','app_codes'=>['aigc_canvas','aigc_ppt','aigc_short_drama']]
        ],'recommended'=>['aigc_ppt','aigc_canvas']]);
    }
}
class_alias(SlideCatalogueFixture::class,'app\common\model\TenantConfig');
$codes=['aigc_canvas','aigc_ppt','aigc_short_drama'];
foreach ([0,1] as $tenant) {
    $data=TenantToolCatalogue::forAvailableApps($tenant,$codes);
    $group=array_values(array_filter($data['categories'],fn($c)=>$c['id']==='studio'))[0];
    if ($group['app_codes']!==['aigc_canvas','aigc_short_drama'] || $data['recommended']!==['aigc_canvas']
        || $data['revision']!==($tenant ? 17 : 0)) throw new RuntimeException('Unexpected PC toolbox items');
}
echo "PASS Agent slides excluded from default and published PC tool catalogues\n";
