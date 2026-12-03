<?php
require dirname(__DIR__, 2) . '/vendor/autoload.php';
(new think\App())->initialize();

use app\common\model\power\{PowerMarketProduct, PowerMarketSku};
use app\common\service\open_platform\{OpenCatalog, OpenContracts, OpenDirectory, OpenDocuments, OpenException, OpenGateway, OpenKeyService, OpenManagement, OpenMarketContractCompiler, OpenStore};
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

    $params['image_urls'] = ['https://example.com/fixture-reference.png'];
    check(OpenManagement::quote(1, 1, $code, $params)['reserved_points'] === 30.0, 'GPT Image reference array changed the fixed call quote');
    rejects(fn() => OpenManagement::quote(1, 1, $code, array_replace($params, [
        'image_urls'=>array_fill(0,7,'https://example.com/fixture-reference.png'),
    ])), 'invalid_request');
    $source = Db::name('update_source')->where('status',1)->order('id','desc')->find();
    unset($source['id']);
    $provider = 'http://127.0.0.1:' . $port;
    Db::name('update_source')->insert(array_replace($source, [
        'name'=>'market-switch-fixture', 'base_url'=>$provider, 'online_base_url'=>$provider,
        'license_key'=>'fixture', 'online_license_key'=>'fixture', 'dev_mode'=>0,
    ]));
    check(UpdateSourceClient::getSource()['active_base_url'] === $provider, 'Gateway escaped loopback');
    $key = OpenKeyService::create(1, 1, ['name'=>'market switch fixture', 'scopes'=>[(string)$id], 'ip_allowlist'=>['127.0.0.1/32']]);
    $makeRequest = static fn(string $key, array $params, string $code) => new #[\AllowDynamicProperties] class($key, $params, $code) {
        public bool $query = false;
        public bool $debug = true;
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
                'x-open-operation-code'=>$this->code, 'x-open-debug'=>$this->debug ? '1' : '',
                'idempotency-key'=>$this->query ? '' : $this->idempotency,
            ][$name] ?? $default;
        }
    };
    $request = $makeRequest($key['key'],$params,$code);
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
    $video = PowerMarketProduct::where(['resource_type'=>'model','upstream_model_code'=>'minimax-h3-768-ms','status'=>1])->find()->toArray();
    $videoId = (int)$video['id'];
    OpenManagement::setMarketExposure(0, [$videoId], true, true);
    OpenManagement::setMarketExposure(1, [$videoId], true, false);
    $videoOperation = array_values(array_filter(array_column(OpenCatalog::forConsole(1, 1), null, 'code')['market_product_' . $videoId]['operations'],
        static fn(array $op): bool => !empty($op['market_managed'])))[0];
    $videoExample = (array)$videoOperation['example'];
    $estimate = OpenManagement::quote(1, 1, $videoOperation['code'], $videoExample);
    check($estimate['items'][0]['reserved_units'] === 6.0, 'H3 text example did not quote six requested seconds');
    check(in_array('content', $videoOperation['schema']['required'], true), 'H3 content is not required in the debugger');
    check(!isset($videoOperation['schema']['properties']['callback_url']), 'Debugger showed a callback field the gateway rejects');
    rejects(fn() => OpenManagement::quote(1, 1, $videoOperation['code'], array_replace($videoExample, ['callback_url'=>'https://example.com/hook'])), 'invalid_callback');
    $content = $videoExample['content'];
    $content[] = (object)['type'=>'image_url', 'role'=>'reference_image', 'image_url'=>(object)['url'=>'https://example.com/reference.png']];
    $content[] = (object)['type'=>'audio_url', 'role'=>'reference_audio', 'audio_url'=>(object)['url'=>'https://example.com/reference.wav']];
    $mixed = array_replace($videoExample, ['content'=>$content,'ratio'=>'adaptive','duration'=>15,'aigc_watermark'=>false]);
    $estimate = OpenManagement::quote(1, 1, $videoOperation['code'], $mixed);
    check($estimate['items'][0]['reserved_units'] === 15.0, 'Mixed image/audio example did not quote requested duration');
    rejects(fn() => OpenManagement::quote(1, 1, $videoOperation['code'], array_replace($mixed, ['content'=>[$content[0], $content[2]]])), 'invalid_request');
    $c1Code = 'minimax-h3-1080p-c1';
    $c1 = PowerMarketProduct::where(['resource_type'=>'model','upstream_model_code'=>$c1Code,'status'=>1])->find();
    if (!$c1) {
        $fixture = $video;
        unset($fixture['id']);
        $meta = $fixture['source_payload']['market_metadata'];
        $meta['params_schema']['model']['enum'] = [$c1Code];
        $meta['params_schema']['resolution']['enum'] = ['1080P'];
        $meta['params_schema']['duration']['enum'] = range(4,15);
        $meta['default_params']['resolution'] = $meta['params_schema']['resolution']['default'] = '1080P';
        $meta['params_schema']['resolution']['example'] = '1080P';
        $meta['developer_doc_content'] = str_replace(['minimax-h3-768-ms','768P'], [$c1Code,'1080P'], $meta['developer_doc_content']);
        $fixture['source_payload']['market_metadata'] = $meta;
        $c1 = PowerMarketProduct::create(array_replace($fixture, [
            'create_time'=>time(),'update_time'=>time(),'upstream_model_code'=>$c1Code,
            'product_code'=>'market_switch_c1_' . $tag, 'upstream_resource_key'=>'market_switch_c1_' . $tag,
        ]));
        $c1Id = (int)$c1['id'];
        $sourceSku = PowerMarketSku::where(['product_id'=>$videoId,'status'=>1,'sale_status'=>1])->find()->toArray();
        unset($sourceSku['id']);
        $c1Sku = PowerMarketSku::create(array_replace($sourceSku, [
            'create_time'=>time(),'update_time'=>time(),'product_id'=>$c1Id,'sku_key'=>'market_switch_c1_' . $tag,
        ]));
        MarketPriceRuleService::manual(0, $c1Id, (int)$c1Sku['id'], 20);
        MarketPriceRuleService::manual(1, $c1Id, (int)$c1Sku['id'], 20);
    }
    OpenManagement::setMarketExposure(0, [(int)$c1['id']], true, true);
    OpenManagement::setMarketExposure(1, [(int)$c1['id']], true, false);
    $videoKey = OpenKeyService::create(1, 1, ['name'=>'H3 field fixture','scopes'=>[(string)$videoId,(string)$c1['id']]]);
    $c1Body = array_replace($mixed, ['model'=>$c1Code,'resolution'=>'1080P']);
    $consoleItems = array_column(OpenCatalog::forConsole(1,1), null, 'code');
    $c1Operation = $consoleItems['market_product_' . $c1['id']]['operations'][0];
    foreach ([$videoExample,$mixed,$c1Body] as $index => $input) {
        $op = $index === 2 ? $c1Operation : $videoOperation;
        $quote = OpenManagement::quote(1, 1, $op['code'], $input);
        $request = $makeRequest($videoKey['key'], $input, $op['code']);
        $request->idempotency .= '-h3-' . $index;
        $request->debug = $index !== 2;
        $response = OpenGateway::handle($request, $path);
        $task = OpenStore::json($response->getContent())['data']['task_id'] ?? '';
        check($response->getCode() === 200 && $task === $input['model'] . ($index ? '-mixed' : '-text'), 'H3 wire altered the request or upstream rejected it: ' . $response->getContent());
        $request->query = true;
        $query = OpenGateway::handle($request, $path . '/' . $task);
        $receipt = OpenStore::table('request')->where(['key_id'=>$videoKey['id'],'upstream_task_id'=>$task])->find();
        check($query->getCode() === 200 && $receipt['billing_status'] === 'settled'
            && (float)$receipt['actual_user'] === (float)$quote['reserved_points'], 'H3 requested seconds did not settle at the quoted price: ' . $query->getContent() . ' ' . json_encode([$receipt['billing_status'],$receipt['actual_user'],$quote['reserved_points']]));
    }
    $appProducts = Db::name('power_market_product')->where(['resource_type'=>'app_api','status'=>1])
        ->whereIn('upstream_app_code',['happy_horse','wan'])->whereIn('upstream_api_code',['submit','create'])->column('id');
    OpenManagement::setMarketExposure(0, $appProducts, true, true);
    OpenManagement::setMarketExposure(1, $appProducts, true, false);
    $checkedAppModels = [];
    foreach (OpenMarketContractCompiler::plan(1, [], $appProducts)['products'] as $app) {
        foreach ($app['drafts'] as $draft) {
            $input = $draft['config']['example'];
            $variant = $input['model'] ?? '';
            if (!in_array($variant, ['happyhorse-1.1-t2v','wan2.7-r2v'], true)) continue;
            $estimate = OpenManagement::quote(1, 1, $draft['code'], $input);
            check($estimate['reserved_points'] > 0, 'Application pricing lost the selected model and media fields');
            $checkedAppModels[] = $variant;
            if ($variant === 'happyhorse-1.1-t2v') {
                rejects(fn() => OpenManagement::quote(1, 1, $draft['code'], array_replace($input,['model'=>'happyhorse-1.1-i2v'])), 'invalid_sku');
            }
        }
    }
    check(in_array('happyhorse-1.1-t2v',$checkedAppModels,true) && in_array('wan2.7-r2v',$checkedAppModels,true), 'Missing native application quote coverage');
    check(OpenStore::table('contract')->count() === $contracts && OpenStore::table('document')->count() === $documents, 'Using catalogue contracts created publication records');
} finally {
    Db::rollback();
}
echo "PASS GPT Image reference-array limit and wire, H3 text and mixed image/audio, debugger and direct API, exact settlement and idempotent switch-off\n";
