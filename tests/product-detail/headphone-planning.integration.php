<?php
declare(strict_types=1);

use app\common\enum\FileEnum;
use app\common\service\app\aigc_image\AigcImageService;
use app\common\service\app\aigc_product_detail\{DetailError, DetailMarketConfig, DetailPanelMarket, DetailPlan, Projects, ProjectWorker};
use app\common\service\power\MarketTextModelRuntimeService;
use think\facade\Db;

function expectHeadphone(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class HeadphoneVisionFixture
{
    public static array $reply;

    public static function mediaOptions(int $tenant): array
    {
        return [['id' => 'vision-fixture', 'name' => 'Vision fixture']];
    }

    public static function resolveModel(int $tenant, string $selection, bool $vision): array
    {
        expectHeadphone($selection === 'vision-fixture' && $vision, 'Expected configured vision fixture');
        $rate = ['tenant_price' => 0, 'platform_price' => 0];
        return self::mediaOptions($tenant)[0] + [
            'input' => $rate, 'output' => $rate, 'market_input_sku_id' => 1, 'market_output_sku_id' => 2,
        ];
    }

    public static function generate(int $tenant, int $user, array $params, callable $onEvent): array
    {
        $request = DetailPlan::decode($params['content']);
        expectHeadphone(!isset($request['panels']) && $request['evidence_sources'] === ['e01' => '降噪', 'e02' => '立体环绕音'],
            'The vision fixture must receive the original facts without a preset screen sequence');
        expectHeadphone(count($params['reference_images']) === 1 && str_starts_with($params['reference_images'][0], 'data:image/'),
            'The vision fixture must receive the original product image');
        expectHeadphone(str_contains($params['system_prompt'], '每屏要回答一个不同的买家问题'), 'Whole-page planning instruction missing');
        $receipt = ['app_task_id' => 1, 'consumption_id' => 1, 'billing' => ['billing_status' => 'settled', 'user_charge_points' => 0]];
        $onEvent('app_task', $receipt);
        $params['_result_validator'](['content' => DetailPlan::encode(self::$reply)]);
        return $receipt;
    }
}

final class HeadphoneImageFixture
{
    public static string $uri;
    public static array $requests = [];

    public static function marketModelOptions(int $tenant): array
    {
        return [['id' => 'image-fixture', 'name' => 'Image fixture', 'available' => true, 'ratio_options' => ['16:9'],
            'supports_reference_images' => true, 'default_quality' => 'standard']];
    }

    public static function estimateMarketModel(int $tenant, array $params, array $options, string $app): array
    {
        return ['billing_unit' => 'image', 'market_sku_id' => 3, 'user_charge_points' => 0, 'tenant_cost_points' => 0];
    }

    public static function existingMarketSubmission(int $tenant, int $user, array $params, string $app): ?array
    {
        return null;
    }

    public static function generateMarketModelWithBillingOverride(
        int $tenant, int $user, array $params, array $options, string $app, callable $onCreated
    ): array {
        expectHeadphone($params['reference_images'] === [self::$uri] && $params['quantity'] === 1,
            'Each panel must be requested individually with the original product reference');
        self::$requests[] = DetailPlan::decode(substr($params['prompt'], strrpos($params['prompt'], "\n") + 1));
        $task = count(self::$requests);
        $onCreated(['id' => $task]);
        return ['task_id' => $task];
    }

    public static function taskDetail(int $tenant, int $task, int $user): array
    {
        return ['status' => 'success', 'results' => [
            ['image_uri' => self::$uri, 'storage_scope' => 'platform', 'storage_engine' => 'local'],
        ]];
    }
}

require dirname(__DIR__, 2) . '/runtime-loader.php';
class_alias(HeadphoneVisionFixture::class, MarketTextModelRuntimeService::class);
class_alias(HeadphoneImageFixture::class, AigcImageService::class);
(new AigcRuntimeApp(dirname(__DIR__, 2)))->initialize();

$config = config('database.connections.mysql');
if (getenv('AIGC_PRODUCT_DETAIL_LOCAL_TEST') !== 'x_cn' || $config['hostname'] !== '127.0.0.1'
    || $config['database'] !== 'x_cn' || $config['prefix'] !== 'la_' || PHP_SAPI !== 'cli') {
    throw new RuntimeException('Requires the explicitly selected local x_cn database');
}
$sample = $argv[1] ?? '';
expectHeadphone(is_file($sample) && getimagesize($sample) !== false, 'Pass the original headphone photo');

$tenant = random_int(1_500_000_000, 1_900_000_000);
$user = 1;
$uri = 'uploads/a-plus-test-' . bin2hex(random_bytes(8)) . '/headphones.jpg';
$file = public_path() . $uri;
HeadphoneImageFixture::$uri = $uri;
mkdir(dirname($file), 0700, true);
$runtime = dirname(ProjectWorker::directory(['tenant_id' => $tenant, 'user_id' => $user, 'project_id' => 0]), 2);

Db::startTrans();
try {
    expectHeadphone(copy($sample, $file), 'Could not stage the test photo');
    Db::name('tenant_file')->insert([
        'tenant_id' => $tenant, 'source_id' => $user, 'source' => FileEnum::SOURCE_USER, 'type' => FileEnum::IMAGE_TYPE,
        'uri' => $uri, 'name' => 'headphones.jpg', 'upload_origin' => 'local',
        'storage_scope' => 'platform', 'storage_engine' => 'local', 'create_time' => time(),
    ]);
    DetailMarketConfig::save($tenant, array_replace(DetailMarketConfig::effective($tenant), [
        'enabled' => true, 'planning_model' => 'vision-fixture', 'background_model' => 'image-fixture',
    ]));
    $projects = new Projects($tenant, $user);
    $start = static function (int $count) use ($projects, $uri): array {
        $quote = $projects->creationPricing('16:9', 'generated', $count);
        expectHeadphone($quote['background']['user_points'] == 0, 'Expected zero-cost testing');
        $queued = $projects->start(0, 0, 'headphone-fixture-' . $count, $quote['quote_key'], [
            'images' => [['uri' => $uri]],
            'creation' => [
                'product_name' => '头戴式耳机', 'selling_points' => '降噪、立体环绕音', 'aspect_ratio' => '16:9',
                'modules' => ['brand', 'hero', 'details', 'scene'], 'scene_mode' => 'generated', 'section_count' => $count,
            ],
        ]);
        expectHeadphone($queued['status'] === 'planning' && count($queued['outputs']) === $count,
            'The submitted count should remain visible while the planner runs');
        expectHeadphone(ProjectWorker::tick($queued['job']['job_id']), 'Planning worker did not run');
        return $projects->detail($queued['id']);
    };

    HeadphoneVisionFixture::$reply = ['status' => 'insufficient', 'suggested_section_count' => 4];
    $insufficient = $start(6);
    $history = $projects->lists(0)['items'][0];
    expectHeadphone($insufficient['status'] === 'needs_attention' && $insufficient['error_code'] === DetailPanelMarket::MATERIAL_INSUFFICIENT
        && $insufficient['suggested_section_count'] === 4 && $history['suggested_section_count'] === 4
        && !isset($history['outputs']), 'Insufficient material should have one actionable history message');
    expectHeadphone(Db::name(Projects::JOB)->where('project_id', $insufficient['id'])->count() === 1
        && HeadphoneImageFixture::$requests === [], 'Insufficient material must not enqueue or submit image jobs');

    $panel = static fn(string $module, string $focus, string $title, string $prompt, string $evidence = ''): array => [
        'module' => $module, 'product_reference' => 1, 'focus' => $focus, 'title' => $title, 'prompt' => $prompt, 'evidence_id' => $evidence,
    ];
    $plan = ['status' => 'ready', 'style' => '黑橙配色，保留原商品结构与实际颜色', 'panels' => [
        $panel('cover', '商品全貌', '头戴式耳机', '用完整的耳机轮廓介绍商品'),
        $panel('hero', '听音时的降噪', '专注聆听', '用背景强弱对比视觉化降噪', 'e01'),
        $panel('hero', '立体声音体验', '立体环绕音', '用环绕的声音轨迹示意听音体验', 'e02'),
        $panel('details', '耳罩外形', '包耳式耳罩', '特写呈现原图中可见的耳罩轮廓'),
    ]];
    $invalid = $plan;
    $invalid['panels'][2]['evidence_id'] = 'e01';
    $profile = $insufficient['profile'];
    $profile['creation']['section_count'] = 4;
    expectHeadphone(DetailPanelMarket::validateDirections($profile, DetailPlan::encode($invalid)) === ['suggested_section_count' => 3],
        'Repeated source facts must not be accepted even when rewritten');
    $invalid = $plan;
    $invalid['panels'][1]['copy'] = '降噪深度 40 dB';
    try {
        DetailPanelMarket::validateDirections($profile, DetailPlan::encode($invalid));
        throw new RuntimeException('Invented specification was accepted');
    } catch (DetailError $error) {
        expectHeadphone($error->errorCode === 'PLAN_INVALID', 'Unexpected error for invented specification');
    }

    HeadphoneVisionFixture::$reply = $plan;
    $generating = $start(4);
    expectHeadphone($generating['status'] === 'generating' && $generating['job']['phase'] === 'generate',
        'A valid whole-page plan should start the existing generation queue');
    $job = $generating['job']['job_id'];
    for ($attempt = 0; $attempt < 5 && $generating['status'] === 'generating'; $attempt++) {
        Db::name(Projects::JOB)->where('id', $job)->update(['lease_until' => 0]);
        expectHeadphone(ProjectWorker::tick($job), 'Image worker did not process the queued job');
        $generating = $projects->detail($generating['id']);
    }
    $titles = array_column($plan['panels'], 'title');
    expectHeadphone($generating['status'] === 'ready' && $generating['section_count'] === 4
        && array_column($generating['sections'], 'title') === $titles, 'The four distinct headphone panels did not publish');
    expectHeadphone(array_column(HeadphoneImageFixture::$requests, 'authorized_visible_text') === array_map(
        static fn(string $title): array => [$title], $titles
    ), 'Each image task must get its own title without template labels');
    $long = getimagesize($projects->preview($generating['id'], $generating['render_hash']));
    expectHeadphone($long[0] === 1072 && $long[1] === 2412, 'Expected four ordered 16:9 panels in the long image');
    echo "PASS original headphone photo: 6 screens stopped with a 4-screen suggestion, duplicate and invented facts rejected, 4 distinct image requests and long preview at zero points\n";
} finally {
    Db::rollback();
    unlink($file);
    rmdir(dirname($file));
    if (is_dir($runtime)) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($runtime, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($runtime);
    }
}
