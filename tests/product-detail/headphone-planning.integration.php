<?php
declare(strict_types=1);

use app\common\enum\FileEnum;
use app\common\service\app\aigc_image\AigcImageService;
use app\common\service\app\aigc_product_detail\{DetailAdministration, DetailError, DetailMarketConfig, DetailPanelMarket, DetailPlan, Projects, ProjectWorker};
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
    public static ?array $correctedReply = null;
    public static int $corrections = 0;
    public static bool $settled = true;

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
        [$copyRule, $content] = explode("\n", $params['content'], 2);
        $request = DetailPlan::decode($content);
        $correcting = isset($request['previous_draft']);
        $sources = $request['request']['selling_points'] === '' ? [] : ['e01' => '降噪', 'e02' => '立体环绕音'];
        expectHeadphone(!isset($request['panels']) && $request['evidence_sources'] === $sources,
            'The vision fixture must receive the original facts without a preset screen sequence');
        expectHeadphone($correcting ? $params['reference_images'] === [] && self::$correctedReply !== null
            : count($params['reference_images']) === 1 && str_starts_with($params['reference_images'][0], 'data:image/'),
            'Only the first planning call should receive the original product image');
        expectHeadphone(str_contains($params['system_prompt'], 'Every panel answers a different shopper question'), 'Whole-page planning instruction missing');
        expectHeadphone(str_contains($params['system_prompt'], 'inspect all the product photos'), 'Visual evidence fallback missing');
        expectHeadphone(str_contains($copyRule, $request['visible_copy_language']), 'The requested copy language must be explicit');
        $receipt = ['app_task_id' => 1, 'consumption_id' => 1,
            'billing' => ['billing_status' => self::$settled ? 'settled' : 'settlement_failed', 'user_charge_points' => 0]];
        $onEvent('app_task', $receipt);
        self::$corrections += (int)$correcting;
        $params['_result_validator'](['content' => DetailPlan::encode($correcting ? self::$correctedReply : self::$reply)]);
        return $receipt;
    }
}

final class HeadphoneImageFixture
{
    public static string $uri;
    public static array $requests = [];
    public static bool $interruptAfterCreate = false;
    public static bool $rejectBeforeCreate = false;
    public static array $uncertainTasks = [];
    public static bool $settlingFirstImage = false;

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
        if (self::$rejectBeforeCreate) {
            self::$rejectBeforeCreate = false;
            throw new RuntimeException('Simulated image submit refusal');
        }
        expectHeadphone(str_contains($params['prompt'], '商品和文字构成完整画面')
            && !str_contains($params['prompt'], '文案将在服务器排版'), 'Copy and artwork must be designed together');
        self::$requests[] = DetailPlan::decode(substr($params['prompt'], strrpos($params['prompt'], "\n") + 1));
        $task = count(self::$requests);
        $onCreated(['id' => $task]);
        if (self::$interruptAfterCreate) {
            self::$interruptAfterCreate = false;
            throw new RuntimeException('Simulated interruption after image task creation');
        }
        return ['task_id' => $task];
    }

    public static function taskDetail(int $tenant, int $task, int $user): array
    {
        if (in_array($task, self::$uncertainTasks, true)) {
            return ['status' => 'pending_confirmation'];
        }
        $billing = $task === 1 && self::$settlingFirstImage ? 'pending' : 'settled';
        return ['status' => 'success', 'app_task_id' => $task, 'generation_task' => ['billing_status' => $billing], 'results' => [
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
    $start = static function (int $count, string $sellingPoints = '降噪、立体环绕音', string $tag = '', string $language = 'zh') use ($projects, $uri): array {
        $quote = $projects->creationPricing('16:9', 'generated', $count);
        expectHeadphone($quote['background']['user_points'] == 0, 'Expected zero-cost testing');
        $queued = $projects->start(0, 0, 'headphone-fixture-' . $count . $tag, $quote['quote_key'], [
            'images' => [['uri' => $uri]],
            'creation' => [
                'product_name' => '头戴式耳机', 'selling_points' => $sellingPoints, 'aspect_ratio' => '16:9', 'language' => $language,
                'modules' => ['brand', 'hero', 'details', 'scene', 'specification'], 'scene_mode' => 'generated', 'section_count' => $count,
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
    expectHeadphone($insufficient['status'] === 'failed' && $insufficient['error_code'] === DetailPanelMarket::MATERIAL_INSUFFICIENT
        && $insufficient['suggested_section_count'] === 4 && $history['suggested_section_count'] === 4
        && !isset($history['outputs']), 'Insufficient material should have one actionable history message');
    expectHeadphone(Db::name(Projects::JOB)->where('project_id', $insufficient['id'])->count() === 1
        && HeadphoneImageFixture::$requests === [], 'Insufficient material must not enqueue or submit image jobs');

    $panel = static fn(string $module, string $focus, string $title, string $prompt, string $evidence = '', string $observation = ''): array => [
        'module' => $module, 'product_reference' => 1, 'focus' => $focus, 'title' => $title,
        'prompt' => $prompt, 'evidence_id' => $evidence, 'image_observation' => $observation,
    ];
    $plan = ['status' => 'ready', 'style' => '黑橙配色，保留原商品结构与实际颜色', 'panels' => [
        $panel('cover', '商品全貌', '头戴式耳机', '用完整的耳机轮廓介绍商品'),
        $panel('hero', '听音时的降噪', '专注聆听', '用背景强弱对比视觉化降噪', 'e01'),
        $panel('hero', '立体声音体验', '立体环绕音', '用环绕的声音轨迹示意听音体验', 'e02'),
        $panel('details', '耳罩外形', '包耳式耳罩', '特写呈现耳罩轮廓', '', '耳罩呈椭圆形，外缘有黑色软垫'),
        $panel('hero', '头梁外观', '弧形头梁', '从上方突出头梁轮廓', '', '弧形头梁连接两侧耳罩'),
    ]];
    $invalid = $plan;
    $invalid['panels'][2]['evidence_id'] = 'e01';
    $profile = $insufficient['profile'];
    $profile['creation']['section_count'] = 5;
    expectHeadphone(DetailPanelMarket::validateDirections($profile, DetailPlan::encode($invalid)) === ['suggested_section_count' => 4],
        'Repeated source facts must not be accepted even when rewritten');
    $repeatedObservation = $plan;
    $repeatedObservation['panels'][4]['image_observation'] = $plan['panels'][3]['image_observation'];
    expectHeadphone(DetailPanelMarket::validateDirections($profile, DetailPlan::encode($repeatedObservation)) === ['suggested_section_count' => 4],
        'Repeated visual evidence cannot fill additional screens');
    $invalid = $plan;
    $invalid['panels'][1]['copy'] = '降噪深度 40 dB';
    try {
        DetailPanelMarket::validateDirections($profile, DetailPlan::encode($invalid));
        throw new RuntimeException('Invented specification was accepted');
    } catch (DetailError $error) {
        expectHeadphone($error->errorCode === 'PLAN_INVALID', 'Unexpected error for invented specification');
    }

    $generate = static function (array $project) use ($projects): array {
        expectHeadphone($project['status'] === 'generating' && $project['job']['phase'] === 'generate',
            'A valid whole-page plan should start the existing generation queue');
        $job = $project['job']['job_id'];
        for ($attempt = 0; $attempt < 5 && $project['status'] === 'generating'; $attempt++) {
            Db::name(Projects::JOB)->where('id', $job)->update(['lease_until' => 0]);
            expectHeadphone(ProjectWorker::tick($job), 'Image worker did not process the queued job');
            $project = $projects->detail($project['id']);
        }
        return $project;
    };
    HeadphoneVisionFixture::$reply = $plan;
    HeadphoneImageFixture::$interruptAfterCreate = true;
    HeadphoneImageFixture::$settlingFirstImage = true;
    $generating = $start(5);
    $job = $generating['job']['job_id'];
    expectHeadphone(ProjectWorker::tick($job), 'Image worker did not submit the queued tasks');
    Db::name(Projects::JOB)->where('id', $job)->update(['lease_until' => 0]);
    expectHeadphone(ProjectWorker::tick($job), 'Image worker did not read the created tasks');
    $generating = $projects->detail($generating['id']);
    expectHeadphone($generating['outputs'][0]['status'] === 'running', 'An image with unsettled billing must wait before being published');
    HeadphoneImageFixture::$settlingFirstImage = false;
    $generating = $generate($generating);
    $titles = array_column($plan['panels'], 'title');
    expectHeadphone($generating['status'] === 'ready' && $generating['section_count'] === 5
        && array_column($generating['sections'], 'title') === $titles, 'The five distinct headphone panels did not publish');
    expectHeadphone(array_column(HeadphoneImageFixture::$requests, 'authorized_visible_text') === array_map(
        static fn(string $title): array => [$title], $titles
    ), 'Each image must receive its own checked copy');
    expectHeadphone(array_column(HeadphoneImageFixture::$requests, 'image_observation') === array_column(array_slice($plan['panels'], 3), 'image_observation'),
        'Extracted visual observations must accompany their respective image requests');
    $long = getimagesize($projects->preview($generating['id'], $generating['render_hash']));
    expectHeadphone($long[0] === 1072 && $long[1] === 3015, 'Expected five ordered 16:9 panels in the long image');

    HeadphoneVisionFixture::$reply['panels'] = [$plan['panels'][0], $plan['panels'][3], $plan['panels'][4]];
    HeadphoneImageFixture::$uncertainTasks = [7];
    $partial = $generate($start(3, ''));
    expectHeadphone($partial['status'] === 'failed' && $partial['error_code'] === 'MARKET_REVIEW'
        && array_column($partial['outputs'], 'status') === ['success', 'failed', 'success']
        && count(HeadphoneImageFixture::$requests) === 8, 'A missing receipt must end the job and preserve other image results');
    expectHeadphone(is_file($projects->previewPanel($partial['id'], 's03', $partial['outputs'][2]['preview_hash'])),
        'The last successful image must still be readable');

    HeadphoneVisionFixture::$settled = false;
    $unsettled = $start(3, '', '-billing');
    expectHeadphone($unsettled['status'] === 'failed' && $unsettled['job']['state'] === 'failed'
        && $unsettled['error_code'] === 'MARKET_REVIEW' && count(HeadphoneImageFixture::$requests) === 8,
        'Unsettled planning must fail without submitting any image requests');
    HeadphoneVisionFixture::$settled = true;
    HeadphoneImageFixture::$rejectBeforeCreate = true;
    $rejected = $generate($start(3, '', '-rejected'));
    expectHeadphone($rejected['status'] === 'failed' && $rejected['error_code'] === 'PANEL_GENERATION_FAILED'
        && array_column($rejected['outputs'], 'status') === ['failed', 'success', 'success']
        && count(HeadphoneImageFixture::$requests) === 10, 'A refused submit must fail without waiting for a receipt');
    $failed = DetailAdministration::lists($tenant, 1, 'failed');
    expectHeadphone($failed['count'] === 4 && array_unique(array_column($failed['lists'], 'status')) === ['failed'],
        'All failed projects must appear under the failed filter');
    Db::name(Projects::PROJECT)->where(['id' => $partial['id'], 'tenant_id' => $tenant])->update(['status' => 'needs_attention']);
    Db::name(Projects::PROJECT)->where(['id' => $unsettled['id'], 'tenant_id' => $tenant])->update(['status' => 'draft']);
    expectHeadphone($projects->detail($partial['id'])['status'] === 'failed'
        && DetailAdministration::detail($tenant, $partial['id'])['status'] === 'failed'
        && DetailAdministration::lists($tenant, 1, 'failed')['count'] === 4
        && DetailAdministration::lists($tenant, 1, 'draft')['count'] === 0,
        'Older review records must appear as failed and remain filterable');
    $unsafe = $plan['panels'][1];
    $unsafe['copy'] = '深度降噪 40 dB';
    HeadphoneVisionFixture::$reply['panels'] = [$plan['panels'][0], $unsafe];
    $recovered = $generate($start(3, '降噪、立体环绕音', '-short-reply'));
    $recoveredRequests = array_slice(HeadphoneImageFixture::$requests, 10);
    expectHeadphone($recovered['status'] === 'ready' && $recovered['section_count'] === 3
        && array_column($recoveredRequests, 'authorized_visible_text') === [['头戴式耳机'], ['专注聆听'], ['立体环绕音']]
        && !str_contains(DetailPlan::encode($recoveredRequests), '40 dB'),
        'A short reply must recover from independent seller facts without passing invented specifications to image generation');
    HeadphoneVisionFixture::$reply = array_replace($plan, ['panels' => [$plan['panels'][0], $plan['panels'][3], $plan['panels'][4]]]);
    HeadphoneVisionFixture::$correctedReply = HeadphoneVisionFixture::$reply;
    $englishTitles = ['Over-Ear Headphones', 'Padded Ear Cups', 'Curved Headband'];
    foreach ($englishTitles as $index => $title) {
        HeadphoneVisionFixture::$correctedReply['panels'][$index]['title'] = $title;
    }
    $before = count(HeadphoneImageFixture::$requests);
    $localized = $generate($start(3, '', '-locale-correction', 'en'));
    expectHeadphone($localized['status'] === 'ready' && HeadphoneVisionFixture::$corrections === 1
        && array_column(array_slice(HeadphoneImageFixture::$requests, $before), 'authorized_visible_text')
            === array_map(static fn(string $title): array => [$title], $englishTitles),
        'The original wrong-language reply must be corrected and revalidated before images are submitted');
    HeadphoneVisionFixture::$correctedReply = HeadphoneVisionFixture::$reply;
    $before = count(HeadphoneImageFixture::$requests);
    $failedLocale = $start(3, '', '-locale-rejected', 'en');
    expectHeadphone($failedLocale['status'] === 'failed' && $failedLocale['error_code'] === 'PLANNING_FAILED'
        && HeadphoneVisionFixture::$corrections === 2 && count(HeadphoneImageFixture::$requests) === $before,
        'A second invalid copy reply must end the job before image submission');
    echo "PASS five image-backed headphone panels, integrated copy, no duplicate image submit, terminal receipt failures and partial downloads at zero points\n";
    echo "PASS short planner reply recovered without additional planner requests or invented specifications\n";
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
