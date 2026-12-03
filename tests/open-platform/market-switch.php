<?php
require dirname(__DIR__, 2) . '/vendor/autoload.php';
(new think\App())->initialize();

use app\common\model\power\{PowerMarketProduct, PowerMarketSku};
use app\common\service\open_platform\{OpenCatalog, OpenContracts, OpenDirectory, OpenDocuments, OpenException, OpenGateway, OpenKeyService, OpenManagement, OpenStore};
use app\common\service\update\UpdateSourceClient;
use app\common\service\power\MarketPriceRuleService;
use think\facade\Db;

function check(bool $ok, string $why): void
{
    if (!$ok) throw new RuntimeException($why);
}
function rejects(callable $call, string $expected): void
{
    try {
        $call();
        throw new RuntimeException('Expected ' . $expected);
    } catch (OpenException $error) {
        check($error->errorType === $expected, 'Unexpected error: ' . $error->getMessage());
    }
}

$db = config('database.connections.mysql');
check($db['hostname'] === '127.0.0.1' && $db['database'] === 'z_cn', 'Local rollback test only');
$port = filter_var($argv[1] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1024,'max_range'=>65535]]);
check($port !== false, 'Pass the port of the local market switch fixture router');
request()->tenantId = 1;
request()->userId = 1;
Db::startTrans();
try {
    $tag = bin2hex(random_bytes(4));
    $model = 'gpt-image-2.6';
    $base = PowerMarketProduct::where(['resource_type'=>'model', 'upstream_model_code'=>$model, 'status'=>1])->find()->toArray();
    $sku = PowerMarketSku::where(['product_id'=>$base['id'], 'status'=>1, 'sale_status'=>1])->find()->toArray();
    unset($base['id'], $sku['id']);
    $base['create_time'] = $base['update_time'] = $sku['create_time'] = $sku['update_time'] = time();
    $product = PowerMarketProduct::create(array_replace($base, [
        'product_code'=>'market_switch_' . $tag, 'upstream_resource_key'=>'market_switch_' . $tag,
        'upstream_channel_code'=>'fixture-' . $tag,
    ]));
    $id = (int)$product['id'];
    $sku = PowerMarketSku::create(array_replace($sku, ['product_id'=>$id, 'sku_key'=>'market_switch_' . $tag]));
    MarketPriceRuleService::manual(0, $id, (int)$sku['id'], 20);
    MarketPriceRuleService::manual(1, $id, (int)$sku['id'], 30);

    foreach ([0, 1] as $tenant) {
        $settings = OpenStore::settings($tenant);
        $settings['tenant_enabled'] = true;
        $settings['features']['playground'] = $settings['features']['keys'] = true;
        OpenManagement::persistSettings($tenant, true, $settings);
    }
    $path = '/api/v1/tasks';
    $params = ['model'=>$model, 'channel'=>'fixture-' . $tag, 'prompt'=>'Fixture'];
    $code = 'market.p' . $id . '.model_task.s' . $sku['id'];
    $contracts = OpenStore::table('contract')->count();
    $documents = OpenStore::table('document')->count();

    OpenManagement::setMarketExposure(0, [$id], true, true);
    rejects(fn() => OpenContracts::match('POST', $path, $params, false, 1), 'not_found');
    OpenManagement::setMarketExposure(1, [$id], true, false);

    $spec = OpenDocuments::openapi(1);
    $variants = array_column(((array)$spec['paths'])[$path]['post']['x-contract-variants'] ?? [], null, 'code');
    check(($variants[$code]['operation']['x-callable'] ?? false) === true, 'Opening the switch did not expose the model in OpenAPI');
    $items = array_column(OpenCatalog::forConsole(1, 1), null, 'code');
    $operations = array_column($items['market_product_' . $id]['operations'], null, 'code');
    check(!empty($items['market_product_' . $id]['available']) && !empty($operations[$code]['published']), 'Model is missing from the debugger');
    rejects(fn() => OpenContracts::match('POST', $path, ['model'=>$model,'prompt'=>'Missing channel'], false, 1), 'not_found');
    $matched = OpenContracts::match('POST', $path, $params, false, 1);
    check($matched['code'] === $code && $matched['input']['properties']['image_urls']['items']['type'] === 'string', 'Gateway did not resolve the native image contract');
    check(OpenManagement::quote(1, 1, $code, $params)['reserved_points'] === 30.0, 'Debugger quote lost the existing retail price');

    $source = Db::name('update_source')->where('status',1)->order('id','desc')->find();
    unset($source['id']);
    $provider = 'http://127.0.0.1:' . $port;
    Db::name('update_source')->insert(array_replace($source, [
        'name'=>'market-switch-fixture', 'base_url'=>$provider, 'online_base_url'=>$provider,
        'license_key'=>'fixture', 'online_license_key'=>'fixture', 'dev_mode'=>0,
    ]));
    check(UpdateSourceClient::getSource()['active_base_url'] === $provider, 'Gateway escaped loopback');
    $key = OpenKeyService::create(1, 1, ['name'=>'market switch fixture', 'scopes'=>[(string)$id], 'ip_allowlist'=>['127.0.0.1/32']]);
    $request = new #[\AllowDynamicProperties] class($key['key'], $params, $code) {
        public bool $query = false;
        public string $idempotency = 'market-switch-fixture';
        public function __construct(private string $key, private array $payload, private string $code) {}
        public function method() { return $this->query ? 'GET' : 'POST'; }
        public function post() { return $this->payload; }
        public function get() { return []; }
        public function getInput() { return json_encode($this->payload); }
        public function file() { return []; }
        public function server($name, $default = '') { return $name === 'REMOTE_ADDR' ? '127.0.0.1' : $default; }
        public function header($name, $default = '') {
            return [
                'authorization'=>'Bearer ' . $this->key, 'content-type'=>'application/json',
                'x-open-operation-code'=>$this->code, 'x-open-debug'=>'1',
                'idempotency-key'=>$this->query ? '' : $this->idempotency,
            ][$name] ?? $default;
        }
    };
    $response = OpenGateway::handle($request, $path);
    $responseBody = OpenStore::json($response->getContent());
    check($response->getCode() === 200 && ($responseBody['data']['task_id'] ?? '') === $params['channel'], 'Provider did not accept the switched-on API: ' . $response->getContent());
    $receipt = OpenStore::table('request')->where(['key_id'=>$key['id'], 'upstream_task_id'=>$params['channel']])->find();
    check($receipt && $receipt['status'] === 'running', 'Accepted request did not enter the running state');
    $consumption = Db::name('ai_consumption_log')->where('consume_no', $receipt['request_id'])->find();
    check((float)$consumption['reserved_user_price'] === 30.0 && (float)$consumption['reserved_tenant_cost'] === 20.0, 'Accepted request did not freeze user and tenant prices');
    $directory = OpenStore::json(OpenDirectory::execute($key, '/api/v1/tasks', [])['body']);
    check(in_array($params['channel'], array_column($directory['data']['lists'], 'task_id'), true), 'Product-scoped task listing lost the automatic receipt');

    PowerMarketSku::where('id', $sku['id'])->update(['sale_status'=>0]);
    rejects(fn() => OpenContracts::match('POST', $path, $params, false, 1), 'not_found');
    PowerMarketSku::where('id', $sku['id'])->update(['sale_status'=>1]);
    OpenManagement::setMarketExposure(1, [$id], false, false);
    rejects(fn() => OpenContracts::match('POST', $path, $params, false, 1), 'not_found');
    $retry = OpenGateway::handle($request, $path);
    check($retry->getContent() === $response->getContent(), 'Closing the switch broke idempotent replay');
    $request->idempotency = 'market-switch-new';
    rejects(fn() => OpenGateway::handle($request, $path), 'not_found');
    $request->query = true;
    $query = OpenGateway::handle($request, $path . '/' . $params['channel']);
    $receipt = OpenStore::table('request')->where('id',$receipt['id'])->find();
    check($query->getCode() === 200 && $receipt['billing_status'] === 'settled' && (float)$receipt['actual_user'] === 30.0, 'Existing task failed to settle after closing the switch');
    check(Db::name('ai_consumption_log')->where('consume_no', $receipt['request_id'])->count() === 1, 'Replay created a second consumption record');
    check(OpenStore::table('contract')->count() === $contracts && OpenStore::table('document')->count() === $documents, 'Using catalogue contracts created publication records');
} finally {
    Db::rollback();
}
echo "PASS marketplace switch, OpenAPI, debugger, gateway, SKU pricing and cancellation\n";
