<?php
declare(strict_types=1);

use app\common\enum\FileEnum;
use app\common\service\app\aigc_image\AigcImageService;
use app\common\service\app\aigc_product_detail\{DetailAdministration, DetailCreationForm, DetailError, DetailMarketConfig, DetailPanelMarket, DetailPlan, DetailSettings, Projects, ProjectWorker};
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
        $usesPhotos = !$correcting || $request['screens_to_design'] !== [];
        expectHeadphone($usesPhotos
            ? count($params['reference_images']) === 1 && str_starts_with($params['reference_images'][0], 'data:image/')
            : $params['reference_images'] === [], 'Visual replanning should use the photos and text-only repair should omit them');
        expectHeadphone(!$correcting || self::$correctedReply !== null, 'Unexpected repair call');
        expectHeadphone(str_contains($params['system_prompt'], 'Every panel answers a different shopper question'), 'Whole-page planning instruction missing');
        expectHeadphone(str_contains($params['system_prompt'], 'inspect all the product photos'), 'Visual evidence fallback missing');
        expectHeadphone(str_contains($params['system_prompt'], 'A selected module can span several screens')
            && str_contains($params['system_prompt'], 'One usable product photo can be the reference for every requested screen'),
            'Single-photo module guidance missing');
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
        return [['id' => 'image-fixture', 'name' => 'Image fixture', 'available' => true,
            'ratio_options' => ['16:9', '9:16', '3:4'], 'supports_reference_images' => true, 'default_quality' => '1k',
            'resolution_options' => [
                ['value' => '1k', 'label' => '1K'], ['value' => '2k', 'label' => '2K'], ['value' => '4k', 'label' => '4K'],
            ],
            'skus' => [
                ['quality_options' => ['1k'], 'ratio_options' => ['16:9', '9:16']],
                ['quality_options' => ['2k'], 'ratio_options' => ['16:9', '3:4']],
                ['quality_options' => ['4k'], 'ratio_options' => ['3:4']],
            ],
        ]];
    }

    public static function estimateMarketModel(int $tenant, array $params, array $options, string $app): array
    {
        return match ($params['quality']) {
            '2k' => ['billing_unit' => 'image', 'market_sku_id' => 4, 'user_charge_points' => 7, 'tenant_cost_points' => 5],
            '4k' => ['billing_unit' => 'token', 'market_sku_id' => 5, 'user_charge_points' => 0, 'tenant_cost_points' => 0],
            default => ['billing_unit' => 'image', 'market_sku_id' => 3, 'user_charge_points' => 0, 'tenant_cost_points' => 0],
        };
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
        $request = DetailPlan::decode(substr($params['prompt'], strrpos($params['prompt'], "\n") + 1));
        $copyInstruction = $request['authorized_visible_text'] === [] ? 'Render the panel without added text'
            : 'Render authorized_visible_text verbatim';
        expectHeadphone(str_starts_with($params['prompt'], 'Design one full-bleed product detail panel')
            && str_contains($params['prompt'], $copyInstruction)
            && !str_contains($params['prompt'], '文案将在服务器排版'), 'Lead with the planned artwork and render its copy together');
        self::$requests[] = $request;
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
    $auto = DetailMarketConfig::effective($tenant);
    foreach ([
        ['planning_model' => ''],
        ['background_model' => ''],
        ['planning_prompt' => '   '],
        ['panel_prompt' => '   '],
    ] as $incomplete) {
        try {
            DetailMarketConfig::save($tenant, array_replace($auto, $incomplete));
            throw new RuntimeException('Incomplete AI configuration was enabled');
        } catch (DetailError $error) {
            expectHeadphone($error->errorCode === 'INPUT_INVALID'
                && DetailMarketConfig::effective($tenant) === $auto, 'Rejected settings must preserve the saved configuration');
        }
    }
    $disabled = array_replace($auto, ['enabled' => false, 'background_model' => '']);
    DetailMarketConfig::save($tenant, $disabled);
    expectHeadphone(DetailMarketConfig::effective($tenant) === $disabled, 'An administrator must still be able to save disabled settings');
    Db::name('aigc_product_detail_creation_config')->where('tenant_id', $tenant)
        ->update(['config_json' => DetailPlan::encode(array_replace($disabled, ['enabled' => true]))]);
    $legacy = DetailSettings::options($tenant);
    expectHeadphone(!empty($legacy['panel_generation_error']) && $legacy['creation_form']['options']['aspect_ratio'] === [],
        'A previously saved partial configuration must explain that AI creation is unavailable');
    DetailMarketConfig::save($tenant, $auto);
    $autoQuote = $projects->creationPricing('16:9', 'generated', 2);
    expectHeadphone($auto['panel_resolution'] === 'auto' && $autoQuote['background']['user_points'] === 0.0,
        'Existing settings should quote the model default');
    expectHeadphone(array_column(DetailMarketConfig::admin($tenant)['background_models'][0]['resolution_options'], 'value') === ['1k', '2k'],
        'Token-based tiers should not appear for A+ panels');
    DetailMarketConfig::save($tenant, array_replace($auto, ['panel_resolution' => '2k']));
    $configured = DetailSettings::options($tenant)['creation_form'];
    $explicitQuote = $projects->creationPricing('16:9', 'generated', 2);
    $explicitPanel = DetailPanelMarket::quote($tenant, '3:4', 2);
    expectHeadphone(array_diff(['16:9', '3:4'], array_column($configured['options']['aspect_ratio'], 'value')) === []
        && count($configured['options']['aspect_ratio']) === 2 && $configured['defaults']['aspect_ratio'] !== '9:16',
        'Only ratios supported by the selected tier should be available');
    expectHeadphone($explicitQuote['background']['user_points'] === 14.0 && $explicitQuote['quote_key'] !== $autoQuote['quote_key']
        && $explicitPanel['params']['market_sku_id'] === 4 && $explicitPanel['params']['quality'] === '2k',
        'Selected resolution must control the quote key, SKU and points');
    expectHeadphone(DetailCreationForm::dimensions('3:4') === [1080, 1440], 'Resolution must not change the export size');
    try {
        $projects->creationPricing('9:16', 'generated', 2);
        throw new RuntimeException('An unsupported ratio received a quote');
    } catch (DetailError $error) {
        expectHeadphone($error->errorCode === 'MODEL_UNAVAILABLE', 'Unexpected unsupported-ratio error');
    }
    try {
        DetailMarketConfig::save($tenant, array_replace($auto, ['panel_resolution' => '4k']));
        throw new RuntimeException('An incompatible resolution was saved');
    } catch (DetailError $error) {
        expectHeadphone($error->errorCode === 'MODEL_UNAVAILABLE', 'Unexpected resolution validation error');
    }
    DetailMarketConfig::save($tenant, $auto);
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

    $panel = static fn(string $module, string $focus, string $title, string $shot, string $feature, string $zone,
        string $evidence = '', string $observation = ''): array => [
        'module' => $module, 'product_reference' => 1, 'focus' => $focus, 'title' => $title,
        'shot' => $shot, 'feature_visual' => $feature, 'text_zone' => $zone,
        'evidence_id' => $evidence, 'image_observation' => $observation,
    ];
    $plan = ['status' => 'ready', 'style' => '黑橙配色，保留原商品结构与实际颜色', 'panels' => [
        $panel('cover', '商品全貌', '头戴式耳机', 'Three-quarter studio shot of the complete silhouette', 'A soft rim light reveals the headband outline', 'left'),
        $panel('hero', '听音时的降噪', '专注聆听', 'Eye-level centered portrait against an unfocused city', 'Use background contrast to visualize a quiet listening space', 'top', 'e01'),
        $panel('hero', '立体声音体验', '立体环绕音', 'Low three-quarter angle with a tilt in the left half', 'Curved sound trails surround the product', 'right', 'e02'),
        $panel('details', '耳罩外形', '包耳式耳罩', 'An oblique macro crop of the ear pads', 'Side lighting picks out the curve of the padding', 'bottom', '', '耳罩呈椭圆形，外缘有黑色软垫'),
        $panel('hero', '头梁外观', '弧形头梁', 'An overhead shot cropped to one side of the arch', 'The outline arcs against contrasting orange', 'right', '', '弧形头梁连接两侧耳罩'),
    ]];
    $invalid = $plan;
    $invalid['panels'][2]['evidence_id'] = 'e01';
    $profile = $insufficient['profile'];
    $profile['creation']['section_count'] = 5;
    $rejectPlan = static function (array $draft) use ($profile): void {
        try {
            DetailPanelMarket::planDirections($profile, DetailPlan::encode($draft));
        } catch (DetailError $error) {
            expectHeadphone($error->errorCode === 'PLAN_INVALID', 'Unexpected planning rejection');
            return;
        }
        throw new RuntimeException('An invalid plan was accepted');
    };
    $rejectPlan($invalid);
    $repeatedObservation = $plan;
    $repeatedObservation['panels'][4] = $panel(
        'scene', '桌面陈列', '桌面一角', 'Wide side view of the product on a clear tabletop',
        'Soft window light picks out the visible padding in a wider setting', 'right',
        '', $plan['panels'][3]['image_observation'],
    );
    $reused = DetailPanelMarket::planDirections($profile, DetailPlan::encode($repeatedObservation));
    expectHeadphone(count($reused['sections']) === 5 && $reused['sections'][4]['composition'] === 'scene',
        'A distinct scene may reuse a visible product feature from the only photo');
    $repeatedObservation['panels'][4] = array_replace($repeatedObservation['panels'][4], array_intersect_key(
        $plan['panels'][3], array_flip(['shot', 'feature_visual'])
    ));
    $rejectPlan($repeatedObservation);
    $invalid = $plan;
    $invalid['panels'][1]['copy'] = '降噪深度 40 dB';
    $rejectPlan($invalid);
    $uniform = $plan;
    foreach ($uniform['panels'] as &$screen) {
        $screen['text_zone'] = 'top';
    }
    unset($screen);
    $rejectPlan($uniform);
    expectHeadphone(array_keys(DetailPanelMarket::repairDraft($profile, DetailPlan::encode($uniform))['locked_panels']) === [1, 2, 3],
        'Uniform typography should leave enough screens unlocked to restore three regions');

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
    HeadphoneVisionFixture::$correctedReply = array_replace($plan, ['panels' => array_slice($plan['panels'], 0, 3)]);
    HeadphoneVisionFixture::$correctedReply['panels'][1]['shot'] = 'Unwanted replacement shot in the repair reply';
    $recovered = $generate($start(3, '降噪、立体环绕音', '-short-reply'));
    $recoveredRequests = array_slice(HeadphoneImageFixture::$requests, 10);
    expectHeadphone($recovered['status'] === 'ready' && $recovered['section_count'] === 3
        && array_column($recoveredRequests, 'authorized_visible_text') === [['头戴式耳机'], ['专注聆听'], ['立体环绕音']]
        && str_contains($recoveredRequests[1]['visual_direction'], $plan['panels'][1]['shot'])
        && str_contains($recoveredRequests[2]['visual_direction'], $plan['panels'][2]['feature_visual'])
        && !str_contains(DetailPlan::encode($recoveredRequests), '40 dB'),
        'Replan the missing visual and preserve a valid composition while removing incorrect copy');
    HeadphoneVisionFixture::$reply = array_replace($plan, ['panels' => [$plan['panels'][0], $plan['panels'][3], $plan['panels'][4]]]);
    HeadphoneVisionFixture::$correctedReply = HeadphoneVisionFixture::$reply;
    $englishTitles = ['Over-Ear Headphones', 'Padded Ear Cups', 'Curved Headband'];
    foreach ($englishTitles as $index => $title) {
        HeadphoneVisionFixture::$correctedReply['panels'][$index] = ['title' => $title];
    }
    HeadphoneVisionFixture::$correctedReply['style'] = 'Unwanted style change';
    $before = count(HeadphoneImageFixture::$requests);
    $localized = $generate($start(3, '', '-locale-correction', 'en'));
    $localizedRequests = array_slice(HeadphoneImageFixture::$requests, $before);
    expectHeadphone($localized['status'] === 'ready' && HeadphoneVisionFixture::$corrections === 2
        && array_column($localizedRequests, 'authorized_visible_text') === array_map(static fn(string $title): array => [$title], $englishTitles)
        && array_column($localizedRequests, 'consistent_style') === array_fill(0, 3, $plan['style'])
        && $localizedRequests[1]['visual_direction'] === HeadphoneImageFixture::$requests[3]['visual_direction'],
        'Wrong-language reply must keep the original validated composition and style');
    HeadphoneVisionFixture::$correctedReply = HeadphoneVisionFixture::$reply;
    $before = count(HeadphoneImageFixture::$requests);
    $failedLocale = $start(3, '降噪、立体环绕音', '-locale-rejected', 'en');
    expectHeadphone($failedLocale['status'] === 'failed' && $failedLocale['error_code'] === 'PLANNING_FAILED'
        && HeadphoneVisionFixture::$corrections === 3 && count(HeadphoneImageFixture::$requests) === $before,
        'A second invalid reply must not discard seller facts or submit untranslated copy');

    HeadphoneVisionFixture::$reply = ['status' => 'ready', 'style' => $plan['style'], 'panels' => [
        array_replace($plan['panels'][0], ['title' => '50 小时续航', 'copy' => '支持蓝牙 5.3']),
    ]];
    $cover = $generate($start(1, '', '-image-only-cover'));
    expectHeadphone($cover['status'] === 'ready' && $cover['section_count'] === 1 && HeadphoneVisionFixture::$corrections === 3
        && HeadphoneImageFixture::$requests[$before]['authorized_visible_text'] === ['头戴式耳机']
        && str_contains(HeadphoneImageFixture::$requests[$before]['visual_direction'], $plan['panels'][0]['shot']),
        'A single-photo cover should preserve the artwork direction and discard unsupported specifications without a repair call');

    HeadphoneVisionFixture::$reply = ['status' => 'insufficient', 'suggested_section_count' => 1];
    $photoOnly = $generate($start(2, '', '-image-only-two'));
    $photoOnlyRequests = array_slice(HeadphoneImageFixture::$requests, $before + 1);
    expectHeadphone($photoOnly['status'] === 'ready' && $photoOnly['section_count'] === 2
        && HeadphoneVisionFixture::$corrections === 3
        && array_column($photoOnly['sections'], 'composition') === ['cover', 'details']
        && array_column($photoOnlyRequests, 'authorized_visible_text') === [['头戴式耳机'], ['细节展示']]
        && $photoOnlyRequests[0]['visual_direction'] !== $photoOnlyRequests[1]['visual_direction'],
        'A single photo must support both a product cover and a selected detail module if the planner reports insufficient material');

    HeadphoneVisionFixture::$reply = ['status' => 'ready', 'style' => $plan['style'], 'panels' => [$plan['panels'][0]]];
    HeadphoneVisionFixture::$correctedReply = HeadphoneVisionFixture::$reply;
    $localizedCover = $generate($start(1, '', '-image-only-locale', 'en'));
    expectHeadphone($localizedCover['status'] === 'ready' && $localizedCover['section_count'] === 1
        && HeadphoneImageFixture::$requests[$before + 3]['authorized_visible_text'] === ['Highlights'],
        'A one-photo fallback must retain the requested text language after an invalid repair reply');

    $before = count(HeadphoneImageFixture::$requests);
    HeadphoneVisionFixture::$reply = ['status' => 'insufficient', 'suggested_section_count' => 2];
    $tenPanels = $generate($start(10, '', '-image-only-ten'));
    $tenRequests = array_slice(HeadphoneImageFixture::$requests, $before);
    $moduleCounts = array_count_values(array_column($tenPanels['sections'], 'composition'));
    expectHeadphone($tenPanels['status'] === 'ready' && $tenPanels['section_count'] === 10
        && count($tenRequests) === 10 && count(array_unique(array_column($tenRequests, 'visual_direction'))) === 10
        && $moduleCounts['cover'] === 1 && $moduleCounts['details'] > 1 && $moduleCounts['scene'] > 1
        && $moduleCounts['hero'] === 1 && $moduleCounts['brand'] === 1
        && in_array([], array_column($tenRequests, 'authorized_visible_text'), true),
        'One photo must support ten distinct compositions without duplicated headlines or invented product facts');
    echo "PASS five image-backed headphone panels, integrated copy, no duplicate image submit, terminal receipt failures and partial downloads at zero points\n";
    echo "PASS missing visuals replanned with photos, and copy-only repair preserves the original composition\n";
    echo "PASS one photo supports one, two and ten screens with separate compositions and no invented copy\n";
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
