<?php
declare(strict_types=1);
use app\common\service\storage\{BuiltinMediaCatalog as Catalog, BuiltinMediaSource as Source, TenantBuiltinMedia as Copies};
require dirname(__DIR__, 2).'/vendor/autoload.php';
(new think\App(dirname(__DIR__, 2)))->initialize();

function check(bool $ok, string $name): void {
    if (!$ok) throw new RuntimeException($name);
}
$keys = \app\common\service\distribution\BuiltinPosterService::OBJECT_KEYS;
foreach ($keys as $name => $key) {
    $asset = Catalog::identify(Catalog::ORIGIN.'/'.$key);
    check($asset !== null, 'missing poster '.$name);
    [$file, $sha] = Source::file($asset);
    check($sha === hash_file('sha256', $file) && (str_contains($file, 'resource/distribution-posters/') || str_contains($file, 'uploads/aigc-builtin/')), 'shipped source');
    check(Catalog::identify('resource/distribution-posters/'.$name.'.png') === $asset, 'legacy local identity');
}
check(!empty(\app\common\service\storage\BuiltinMediaDefinitions::discover()), 'discover new assets in published definitions');
check(!\app\common\service\storage\BuiltinMediaDefinitions::reserved('uploads/site-media/22/example.png'), 'custom upload namespace');
$original = Catalog::ORIGIN.'/'.$keys['atelier'];
$custom = Catalog::ORIGIN.'/uploads/site-media/22/custom.png';
$payload = ['cover' => $original, 'settings' => json_encode(['image' => $original], JSON_UNESCAPED_SLASHES), 'custom' => $custom];
$presented = Catalog::present($payload, 22);
check(!str_contains($presented['cover'], Catalog::ORIGIN) && str_contains($presented['cover'], 'tenant_id=22'), 'tenant delivery');
check($presented['custom'] === $custom && $presented['settings'] !== $payload['settings'], 'scope and embedded settings');
check(Catalog::restoreSettings($presented, 22) === $payload, 'unchanged tenant editor round trip');
check(Catalog::restoreSettings($presented, 21) === $presented, 'different tenant');
check(Catalog::identify('https://unrelated.example/'.$keys['atelier']) === null, 'exact origin');
check(Catalog::fromReceipt(['storage_scope'=>'tenant','uri'=>$keys['atelier'],'storage_domain'=>Catalog::ORIGIN]) === null, 'private receipt');
$local = 'resource/distribution-posters/atelier.png';
$withdrawn = 'uploads/builtin/retired-fixture/nonexistent.png';
$references = [$original, $keys['atelier'], '/'.$keys['atelier'], $local, '/'.$local, $withdrawn, '/'.$withdrawn, Catalog::ORIGIN.'/'.$withdrawn];
$customized = [$original.'?imageMogr2/thumbnail/80x80', $original.'#custom', '//resource/distribution-posters/atelier.png', $custom];
foreach ($customized as $url) check(Catalog::present(['image'=>$url], 22)['image'] === $url, 'custom address changed');
request()->tenantId = 22;
foreach ($references as $ref) {
    $shown = \app\common\service\FileService::getFileUrl($ref);
    check(str_contains($shown, Catalog::ROUTE), 'file helper missed '.$ref);
    $restored = Catalog::restoreSettings(['image'=>$shown], 22)['image'];
    check($restored === $ref && \app\common\service\FileService::setFileUrl($restored) === $ref, 'file helper/editor changed '.$ref);
}
$receipt = ['storage_scope'=>'tenant','video_uri'=>$keys['atelier'],'cover'=>$original];
$legacy = [
    'nested' => ' { "props": {}, "list": [], "caption": "试衣", "count": 123456789012345678901, "ratio": 1.00, "image": "'.$local.'" } ',
    'encoded' => json_encode(['image'=>'/'.$local,'receipt'=>$receipt,'private'=>['uri'=>$original]]),
    'numericObject' => '{"0":"'.$original.'","1":{}}',
    'receipt' => $receipt,
];
$legacyShow = Catalog::present($legacy, 22);
check(str_contains($legacyShow['nested'], Catalog::ROUTE) && str_contains($legacyShow['encoded'], 'builtinMedia'), 'serialized legacy reference not routed');
check(json_decode($legacyShow['encoded'], true)['receipt'] === $receipt && $legacyShow['receipt'] === $receipt, 'tenant receipt changed');
check(Catalog::restoreSettings($legacyShow, 22) === $legacy, 'legacy JSON failed byte-for-byte round trip');
check(Catalog::restoreSettings($legacyShow, 23) === $legacyShow, 'another tenant restored these links');
$legacyShow['encoded'] = json_encode(['image'=>$custom]);
check(Catalog::restoreSettings($legacyShow, 22)['encoded'] === $legacyShow['encoded'], 'replaced tenant image overwritten');
$asset = Catalog::identify($original);
check(Source::read($asset, 8 * 1024 * 1024) !== '', 'local built-in poster can be read without storage configuration');
check(str_contains((string)Source::url($asset), '/uploads/aigc-builtin/') || str_contains((string)Source::url($asset), '/resource/distribution-posters/'), 'poster served by site');
$alternate = 'https://aigclikeadmin.oss-cn-shenzhen.aliyuncs.com/uploads/video/20260702/20260702030949da9924540.mp4';
check(Catalog::identify($alternate) !== null, 'legacy short-drama source listed');
check(Catalog::identify('https://aigclikeadmin.oss-cn-shenzhen.aliyuncs.com/uploads/tenant/custom.png') === null, 'arbitrary upload is outside catalogue');
check(Copies::tick() === 0, 'retired task performs no work');
echo "PASS local factory catalogue, editable legacy URLs, and unchanged tenant asset isolation\n";
