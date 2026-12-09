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
    check($sha === hash_file('sha256', $file) && str_contains($file, 'resource/distribution-posters/'), 'shipped source');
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
$config = ['default'=>'qcloud','engine'=>['qcloud'=>['bucket'=>'one','region'=>'one','domain'=>'https://example.invalid']]];
$destination = Copies::destination($config);
$config['engine']['qcloud']['secret_key'] = 'rotated';
check($destination === Copies::destination($config), 'credential rotation');
$config['engine']['qcloud']['bucket'] = 'two';
check($destination !== Copies::destination($config), 'bucket change');
echo "PASS factory catalogue, shipped media, tenant routing, form round trip, private assets and bucket identity\n";
