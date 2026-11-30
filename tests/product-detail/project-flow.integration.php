<?php
declare(strict_types=1);

use app\common\enum\FileEnum;
use app\common\service\app\{AppAccessService, AppRegistryService};
use app\common\service\app\aigc_product_detail\{DetailAdministration, DetailCreationForm, DetailError, DetailMarket, DetailMarketConfig, DetailPanelMarket, DetailPlan, Projects, ProjectWorker};
use think\facade\Db;

require dirname(__DIR__, 2) . '/runtime-loader.php';
(new AigcRuntimeApp(dirname(__DIR__, 2)))->initialize();

$config = config('database.connections.mysql');
if (getenv('AIGC_PRODUCT_DETAIL_LOCAL_TEST') !== 'x_cn' || $config['hostname'] !== '127.0.0.1'
    || $config['database'] !== 'x_cn' || $config['prefix'] !== 'la_' || PHP_SAPI !== 'cli') {
    throw new RuntimeException('Requires the explicitly selected local x_cn database');
}
$sample = $argv[1] ?? '';
if (!is_file($sample) || getimagesize($sample)[0] !== 4000) {
    throw new RuntimeException('Pass the original six-screen sample image');
}

function checkDetail(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rejectsDetail(string $code, callable $action): void
{
    try {
        $action();
    } catch (DetailError $error) {
        checkDetail($error->errorCode === $code, "Expected $code, received " . $error->errorCode);
        return;
    }
    throw new RuntimeException("Expected rejection $code");
}

try {
    AppRegistryService::installFromLocalWithResult(Projects::APP, '1.0.453');
    throw new LogicException('A+ installation was accepted on the released core without its runtime');
} catch (RuntimeException $error) {
    checkDetail(str_contains($error->getMessage(), '不满足应用 ' . Projects::APP . ' 的系统版本要求'),
        'The old core must be rejected by the compatibility check before migrations');
}
AppRegistryService::installFromLocalWithResult(Projects::APP, '1.0.454');
checkDetail(AppRegistryService::isInstalled(Projects::APP), 'Application installation failed');

$entries = Db::name('app_frontend_entry')->where('app_code', Projects::APP)->column('path', 'terminal');
checkDetail(($entries['pc'] ?? null) === '/ai/tools/aigc_product_detail'
    && ($entries['uniapp'] ?? null) === '/apps/aigc_product_detail/pages/creator/index'
    && ($entries['tenant'] ?? null) === '/aigc-product-detail/config'
    && ($entries['platform'] ?? null) === '/aigc-product-detail/config', 'Frontend entry registration failed');
$schema = Db::name('app_api')->where('app_code', Projects::APP)->whereIn('scene', ['tenant_admin', 'platform_admin'])
    ->where('need_login', 1)->where('need_role_permission', 1)->count();
checkDetail($schema === 9, 'Admin API permissions were not installed');
checkDetail(!DetailAdministration::mayAccess([], 'app.aigc_product_detail.task/detail', false), 'Anonymous admin access was granted');

$tenant = random_int(1500000000, 1900000000);
$user = 1;
$uri = 'uploads/a-plus-test-' . bin2hex(random_bytes(8)) . '/source.jpg';
$file = public_path() . $uri;
mkdir(dirname($file), 0700, true);
$runtime = ProjectWorker::directory(['tenant_id' => $tenant, 'user_id' => $user, 'project_id' => 0]);
$root = dirname($runtime, 2);
Db::startTrans();
try {
    checkDetail(!in_array(Projects::APP, AppAccessService::frontendAppCodes($tenant), true),
        'A new standalone app was opened for a tenant without authorization');
    Db::name('tenant_app')->insert([
        'tenant_id' => $tenant, 'app_code' => Projects::APP, 'version' => '1.1.0',
        'buy_status' => 'paid', 'enable_status' => 'enabled', 'shelf_status' => 'on', 'expire_time' => time() + 3600,
    ]);
    checkDetail(in_array(Projects::APP, AppAccessService::frontendAppCodes($tenant), true),
        'Authorized app was missing from tenant availability');
    checkDetail(copy($sample, $file), 'Cannot stage sample upload');
    Db::name('tenant_file')->insert([
        'tenant_id' => $tenant, 'source_id' => $user, 'source' => FileEnum::SOURCE_USER,
        'type' => FileEnum::IMAGE_TYPE, 'uri' => $uri, 'name' => 'source.jpg', 'upload_origin' => 'local',
        'storage_scope' => 'platform', 'storage_engine' => 'local', 'create_time' => time(),
    ]);
    $facts = [
        ['label' => '类型', 'value' => '单板计算机'],
        ['label' => '显示输出', 'value' => '双屏输出'],
        ['label' => '存储', 'value' => 'microSD 卡槽'],
        ['label' => '网络', 'value' => '千兆以太网'],
        ['label' => '内存', 'value' => '2 GB'],
        ['label' => '供电', 'value' => 'USB-C 供电'],
    ];
    $params = ['product_name' => 'Raspberry Pi 4 Model B', 'images' => [['uri' => $uri]], 'facts' => $facts];
    $projects = new Projects($tenant, $user);
    $otherUser = new Projects($tenant, $user + 1);
    $otherTenant = new Projects($tenant + 1, $user);
    rejectsDetail('ASSET_FORBIDDEN', fn() => $otherUser->saveDraft(0, 0, $params));
    $draft = $projects->saveDraft(0, 0, $params);
    $id = $draft['id'];
    checkDetail($draft['status'] === 'draft' && $draft['profile']['assets'][0]['width'] === 4000, 'Invalid draft');
    rejectsDetail('INPUT_INVALID', fn() => $otherTenant->detail($id));
    checkDetail($otherUser->lists(0)['items'] === [], 'Another user can list the draft');
    $plan = [];
    $roles = ['hero', 'benefits', 'details', 'scene', 'specifications', 'brand_or_package'];
    foreach ($roles as $index => $role) {
        $plan[] = [
            'role' => $role, 'kind' => $index === 0 || $index === 2 ? 'photo' : ($index === 4 ? 'table' : 'cards'),
            'label' => $facts[$index]['label'], 'title' => $facts[$index]['value'],
            'title_options' => $index === 0 ? ['面向桌面项目的单板计算机'] : [],
            'fact_ids' => [sprintf('f%02d', $index + 1)],
        ];
    }
    $planned = $projects->savePlan($id, $draft['revision'], $plan);
    rejectsDetail('REVISION_CONFLICT', fn() => $projects->saveDraft($id, $draft['revision'], $params));
    rejectsDetail('PLAN_INVALID', fn() => $projects->confirm($id, $planned['revision'], str_repeat('0', 64), $planned['plan_hash']));
    $confirmed = $projects->confirm($id, $planned['revision'], $planned['profile_hash'], $planned['plan_hash']);
    $start = fn(string $key) => $projects->generate($id, $confirmed['revision'], $confirmed['plan_hash'], $key);
    $initial = $start('generate-first-six');
    checkDetail($initial['job_id'] === $start('generate-first-six')['job_id'], 'Duplicate submit created a job');
    rejectsDetail('GENERATION_ALREADY_ACCEPTED', fn() => $start('generate-other-key'));
    checkDetail(ProjectWorker::tick($initial['job_id']), 'Initial job did not run');
    $ready = $projects->detail($id);
    checkDetail($ready['status'] === 'ready', 'Render failed with ' . $ready['error_code']);
    checkDetail(count($ready['result']['sections']) === 6 && $ready['result']['long_image']['height'] === 8100, 'Wrong output dimensions');
    $hero = $ready['sections'][0];
    $before = $projects->requestExport($id, $ready['revision'], $ready['render_hash'], 'png', 'export-original-png');
    checkDetail(ProjectWorker::tick($before['job_id']), 'Initial export did not run');
    checkDetail(is_file($projects->exportFile($id, $before['job_id'])['path']), 'Initial export file missing');

    rejectsDetail('FACTS_UNCONFIRMED', fn() => $projects->edit($id, $hero['id'], $hero['revision'], ['title' => '未经确认的规格']));
    $editedJob = $projects->edit($id, $hero['id'], $hero['revision'], ['title' => $hero['title_options'][1]]);
    rejectsDetail('QUALITY_BLOCKED', fn() => $projects->exportFile($id, $before['job_id']));
    checkDetail(ProjectWorker::tick($editedJob['job_id']), 'Edit job did not run');
    $edited = $projects->detail($id);
    checkDetail($edited['status'] === 'ready', 'Edited render failed with ' . $edited['error_code']);
    checkDetail($edited['render_hash'] !== $ready['render_hash'], 'Edit did not change render hash');
    checkDetail($edited['result']['sections'][0]['photo'] === $ready['result']['sections'][0]['photo'], 'Edit changed the product photo');
    rejectsDetail('EXPORT_STALE', fn() => $projects->exportFile($id, $before['job_id']));
    rejectsDetail('REVISION_CONFLICT', fn() => $projects->edit($id, $hero['id'], $hero['revision'], ['title' => $hero['title']]));

    foreach (['png', 'zip'] as $format) {
        $job = $projects->requestExport($id, $edited['revision'], $edited['render_hash'], $format, 'export-current-' . $format);
        checkDetail(ProjectWorker::tick($job['job_id']), "Current $format export did not run");
        $detail = $projects->exportDetail($id, $job['job_id']);
        checkDetail($detail['state'] === 'success', "Export failed with " . $detail['error_code']);
        rejectsDetail('INPUT_INVALID', fn() => $otherUser->exportFile($id, $job['job_id']));
        $path = $projects->exportFile($id, $job['job_id'])['path'];
        if ($format === 'zip') {
            $zip = new ZipArchive();
            checkDetail($zip->open($path) === true && $zip->numFiles === 9, 'Missing ZIP payload');
            checkDetail(hash('sha256', $zip->getFromName('long-image.png')) === $edited['result']['long_image']['sha256'], 'ZIP contains a stale long image');
            $zip->close();
        }
        Db::name(Projects::JOB)->where('id', $job['job_id'])->update([
            'result_json' => json_encode(['expires_at' => time() - 1], JSON_THROW_ON_ERROR),
        ]);
        rejectsDetail('EXPORT_EXPIRED', fn() => $projects->exportFile($id, $job['job_id']));
    }

    checkDetail(hash_file('sha256', $projects->preview($id, $edited['render_hash'])) === $edited['result']['long_image']['sha256'], 'Preview differs from the export');
    rejectsDetail('EXPORT_STALE', fn() => $projects->preview($id, $ready['render_hash']));
    rejectsDetail('INPUT_INVALID', fn() => $otherUser->preview($id, $edited['render_hash']));
    rejectsDetail('INPUT_INVALID', fn() => $projects->requestExport(
        $id, $edited['revision'], $edited['render_hash'], 'amazon', 'amazon-current-zip', ''
    ));
    $amazon = $projects->requestExport(
        $id, $edited['revision'], $edited['render_hash'], 'amazon', 'amazon-current-zip', 'Raspberry Pi 4 Model B circuit board with visible ports'
    );
    checkDetail(ProjectWorker::tick($amazon['job_id']), 'A+ package job did not run');
    $amazonStatus = $projects->exportDetail($id, $amazon['job_id']);
    checkDetail($amazonStatus['state'] === 'success', 'A+ export failed with ' . $amazonStatus['error_code']);
    $amazonFile = $projects->exportFile($id, $amazon['job_id']);
    $zip = new ZipArchive();
    checkDetail(str_ends_with($amazonFile['name'], '-amazon-a-plus.zip') && $zip->open($amazonFile['path']) === true, 'A+ ZIP missing');
    $mapping = json_decode($zip->getFromName('manifest.json'), true, 32, JSON_THROW_ON_ERROR);
    $banner = $zip->getFromName('modules/01-hero.jpg');
    $dimensions = getimagesizefromstring($banner);
    checkDetail($dimensions[0] === 970 && $dimensions[1] === 300 && $dimensions['channels'] === 3
        && strlen($banner) < 2_000_000 && hash('sha256', $banner) === $mapping['files'][0]['sha256'], 'A+ banner outside profile');
    checkDetail(count($mapping['modules']) === 5 && $mapping['render_hash'] === $edited['render_hash']
        && $mapping['modules'][1]['headline'] === $edited['sections'][0]['title']
        && $mapping['modules'][4]['source_sections'] === ['s04', 's05', 's06']
        && $zip->locateName('long-image.png') === false, 'Invalid A+ module mapping');
    $zip->close();

    $record = DetailAdministration::detail($tenant, $id);
    checkDetail($record['section_count'] === 6 && $record['status'] === 'ready' && count($record['jobs']) === 6,
        'Admin project history is incomplete');
    checkDetail(!isset($record['profile_json']) && !isset($record['render_json']) && !isset($record['jobs'][0]['result_json']),
        'Admin history exposed private payloads');
    checkDetail(DetailAdministration::lists($tenant, 1, 'ready')['count'] === 1
        && DetailAdministration::lists($tenant + 1, 1, '')['count'] === 0, 'Admin history crossed a tenant boundary');
    rejectsDetail('INPUT_INVALID', fn() => DetailAdministration::detail($tenant + 1, $id));
    rejectsDetail('INPUT_INVALID', fn() => DetailAdministration::lists($tenant, 1, 'unknown'));

    $cancel = $projects->edit($id, $hero['id'], $edited['sections'][0]['revision'], ['title' => $hero['title']]);
    $canceled = $projects->cancel($id, $projects->detail($id)['revision']);
    checkDetail($canceled['status'] === 'canceled' && !ProjectWorker::tick($cancel['job_id']), 'Canceled job was processed');
    $projects->delete($id, $canceled['revision']);
    rejectsDetail('INPUT_INVALID', fn() => $projects->detail($id));
    $reference = DetailCreationForm::schema();
    checkDetail($reference['defaults']['section_count'] === 5 && $reference['defaults']['aspect_ratio'] === '9:16'
        && count($reference['options']['target_platform']) === 5 && count($reference['options']['country']) === 249
        && count($reference['options']['language']) === 18 && count($reference['options']['aspect_ratio']) === 13,
        'Reference creation form differs');
    $disabled = array_replace(DetailMarketConfig::effective($tenant), ['enabled' => false]);
    DetailMarketConfig::save($tenant, $disabled);
    checkDetail(DetailMarketConfig::effective($tenant)['enabled'] === false, 'Fixture cannot use a billable model');
    $creation = ['product_name' => 'Raspberry Pi', 'selling_points' => '单板计算机', 'section_count' => 1,
        'target_platform' => 'amazon', 'country' => 'US', 'language' => 'en', 'requirements' => 'Use a simple style'];
    $creationParams = ['creation' => $creation, 'images' => [['uri' => $uri]], 'brand_logos' => [['uri' => $uri]]];
    rejectsDetail('MARKET_UNCONFIGURED', fn() => $projects->creationPricing('9:16'));
    rejectsDetail('MARKET_UNCONFIGURED', fn() => $projects->start(0, 0, 'disabled-model-start', '', $creationParams));
    $draft = $projects->saveDraft(0, 0, $creationParams);
    $newId = $draft['id'];
    checkDetail($draft['profile']['creation']['aspect_ratio'] === '9:16' && count($draft['profile']['logos']) === 1,
        'Creation form was not persisted');
    rejectsDetail('MARKET_UNCONFIGURED', fn() => $projects->planningQuote($newId));
    rejectsDetail('INPUT_INVALID', fn() => DetailCreationForm::normalize(array_replace($creation, ['modules' => ['unknown']])));
    $stored = $projects->owned($newId);
    $validated = [
        'facts' => [['label' => 'Type', 'value' => 'Single-board computer', 'evidence' => '单板计算机']],
        'sections' => [['role' => 'hero', 'kind' => 'photo', 'label' => 'Overview', 'title' => 'Raspberry Pi', 'fact_ids' => ['f01']]],
    ];
    $fiction = $validated;
    $fiction['facts'][0]['evidence'] = '未提供的认证';
    rejectsDetail('FACTS_UNCONFIRMED', fn() => DetailMarket::validatePlan(DetailPlan::decode($stored['profile_json']), DetailPlan::encode($fiction)));
    $plan = DetailMarket::validatePlan(DetailPlan::decode($stored['profile_json']), DetailPlan::encode($validated));
    $numberedProfile = DetailPlan::decode($stored['profile_json']);
    $numberedProfile['creation']['selling_points'] = '降噪、立体环绕音';
    $numberedProfile['creation']['modules'] = ['brand'];
    $numberedProfile['section_count'] = 2;
    $numberedReply = [
        'facts' => [
            ['label' => 'Function', 'value' => 'Noise reduction', 'evidence_id' => 'e01'],
            ['label' => 'Audio', 'value' => 'Stereo surround sound', 'evidence_id' => 'e02'],
        ],
        'sections' => [
            ['role' => 'hero', 'kind' => 'photo', 'label' => 'Overview', 'title' => 'Product overview', 'fact_ids' => ['f01']],
            ['role' => 'brand', 'kind' => 'cards', 'label' => 'Product', 'title' => 'Product information', 'fact_ids' => ['f02']],
        ],
    ];
    $numberedPlan = DetailMarket::validatePlan($numberedProfile, DetailPlan::encode($numberedReply));
    checkDetail($numberedPlan['facts']['f01']['evidence'] === '降噪'
        && $numberedPlan['facts']['f02']['evidence'] === '立体环绕音'
        && $numberedPlan['sections'][1]['role'] === 'brand_or_package', 'Numbered source evidence and selected brand role were not preserved');
    $numberedProfile['creation']['modules'] = ['scene'];
    rejectsDetail('PLAN_INVALID', fn() => DetailMarket::validatePlan($numberedProfile, DetailPlan::encode($numberedReply)));
    $numberedReply['facts'][0]['evidence_id'] = 'e99';
    rejectsDetail('FACTS_UNCONFIRMED', fn() => DetailMarket::validatePlan($numberedProfile, DetailPlan::encode($numberedReply)));
    $planQuote = ['input_rate' => 0.01];
    $backgroundQuote = ['user_points' => 2, 'params' => ['model_id' => 'example', 'ratio' => '9:16', 'prompt' => 'Sample']];
    $priceKey = DetailMarket::creationPriceKey($planQuote, $backgroundQuote);
    $backgroundQuote['params']['prompt'] = 'Different product wording';
    checkDetail(DetailMarket::creationPriceKey($planQuote, $backgroundQuote) === $priceKey, 'Unbilled prompt text changed the form price');
    $backgroundQuote['user_points']++;
    checkDetail(DetailMarket::creationPriceKey($planQuote, $backgroundQuote) !== $priceKey, 'Price change was not detected');
    $projects->completeAnalysis($stored, $plan);
    $planned = $projects->detail($newId);
    checkDetail($planned['status'] === 'awaiting_confirmation' && $planned['profile']['facts']['f01']['evidence'] === '单板计算机',
        'Validated plan was not persisted');
    $profile = DetailPlan::decode($projects->owned($newId)['profile_json']);
    $stage = ProjectWorker::directory(['tenant_id' => $tenant, 'user_id' => $user, 'project_id' => $newId]);
    mkdir($stage, 0700, true);
    \app\common\service\app\aigc_product_detail\ProjectAssets::stage($profile['assets'], $stage);
    \app\common\service\app\aigc_product_detail\ProjectAssets::stage($profile['logos'], $stage, 'logo');
    $receipt = \app\common\service\app\aigc_product_detail\RenderRuntime::configured()->render([
        'schema_version' => 1, 'template' => DetailPlan::TEMPLATE, 'output_profile' => DetailPlan::OUTPUT,
        'aspect_ratio' => $creation['aspect_ratio'] ?? '9:16', 'language' => 'en',
        'sections' => [DetailPlan::layout($profile, $plan['sections'][0])], 'logos' => ['logo-1.img'],
    ], $stage, $stage);
    checkDetail($receipt['long_image']['width'] === 1080 && $receipt['long_image']['height'] === 1920,
        'Reference 9:16 did not render at the expected ratio');
    echo "PASS reference form, branded 9:16 render, supported market settings, and model evidence validation without a provider call\n";

    $mockMarket = $projects->saveDraft(0, 0, array_replace($creationParams, ['images' => [['uri' => $uri], ['uri' => $uri]], 'creation' => array_replace($creation, [
        'scene_mode' => 'generated', 'modules' => ['brand', 'hero', 'details', 'scene'], 'section_count' => 2, 'aspect_ratio' => '16:9',
    ])]));
    $marketRow = $projects->owned($mockMarket['id']);
    $profile = DetailPlan::decode($marketRow['profile_json']);
    $profile['composition_template'] = DetailPanelMarket::TEMPLATE;
    $directions = [
        'status' => 'ready',
        'style' => 'A unified studio art direction',
        'panels' => [
            ['module' => 'hero', 'product_reference' => 2, 'focus' => 'Product overview', 'title' => 'Raspberry Pi Single-Board Computer',
                'shot' => 'A wide front view with the whole board on the right',
                'feature_visual' => 'Use soft studio lighting to show the entire board', 'text_zone' => 'left'],
            ['module' => 'scene', 'product_reference' => 1, 'focus' => 'Desk arrangement',
                'title' => 'At the workbench', 'shot' => 'Overhead view with the board near the top edge',
                'feature_visual' => 'Copper light and a grounded workbench with the connectors in view', 'text_zone' => 'bottom',
                'image_observation' => 'A flat, compact board with visible external connectors'],
        ],
    ];
    $marketPlan = DetailPanelMarket::planDirections($profile, DetailPlan::encode($directions));
    $packProfile = $profile;
    $packProfile['creation']['language'] = 'en';
    $packProfile['creation']['selling_points'] = '三件套';
    $packReply = $directions;
    $packReply['panels'][1]['evidence_id'] = 'e01';
    $packReply['panels'][1]['title'] = '3-Piece Set With Pillowcases';
    $packReply['panels'][1]['copy'] = 'Includes 1 Comforter';
    $pack = DetailPanelMarket::planDirections($packProfile, DetailPlan::encode($packReply))['sections'][1];
    checkDetail($pack['title'] === '3-Piece Set' && $pack['blocks'][0]['copy'] === [] && empty($pack['server_copy']),
        'A seller-supplied pack count must not authorize model-added item names');
    checkDetail($marketPlan['sections'][0]['composition'] === 'cover'
        && str_contains($marketPlan['sections'][0]['direction'], $directions['panels'][0]['shot'])
        && $marketPlan['sections'][1]['title'] === 'At the workbench', 'Whole-page model output lost its reading order');
    $localizedProfile = $profile;
    $localizedProfile['creation']['product_name'] = 'Raspberry Pi 单板计算机';
    $localized = DetailPanelMarket::planDirections($localizedProfile, DetailPlan::encode($directions));
    checkDetail($localized['sections'][0]['title'] === 'Raspberry Pi Single-Board Computer'
        && empty($localized['sections'][0]['server_copy']), 'The checked English cover must be used for integrated design');
    $wrongLanguage = $directions;
    $wrongLanguage['panels'][0]['title'] = 'Raspberry Pi 单板计算机';
    rejectsDetail('PLAN_INVALID', fn() => DetailPanelMarket::planDirections($localizedProfile, DetailPlan::encode($wrongLanguage)));
    $wrongLanguage = $directions;
    $wrongLanguage['panels'][1]['copy'] = '桌面使用场景';
    rejectsDetail('PLAN_INVALID', fn() => DetailPanelMarket::planDirections($localizedProfile, DetailPlan::encode($wrongLanguage)));
    $shortEnglishReply = $packReply;
    $shortEnglishReply['panels'] = [$directions['panels'][0]];
    $localizedFacts = $localizedProfile;
    $localizedFacts['creation']['selling_points'] = '带拉链封口';
    $shortEnglishReply['fact_headlines'] = ['e01' => 'Zipper Closure'];
    rejectsDetail('PLAN_INVALID', fn() => DetailPanelMarket::planDirections($localizedFacts, DetailPlan::encode($shortEnglishReply)));
    $preserved = DetailPanelMarket::repairDraft($localizedFacts, DetailPlan::encode($shortEnglishReply));
    checkDetail(array_keys($preserved['locked_panels']) === [1] && $preserved['locked_style'] === $directions['style'],
        'A valid cover may be locked but a fact title cannot replace a missing composition');
    $wrongModule = $directions;
    $wrongModule['panels'][1]['module'] = 'cover';
    rejectsDetail('PLAN_INVALID', fn() => DetailPanelMarket::planDirections($profile, DetailPlan::encode($wrongModule)));
    $request = DetailPanelMarket::directions($profile);
    checkDetail($request['reference_product_count'] === 2 && !isset($request['panels']) && $request['evidence_sources']
        && $marketPlan['sections'][0]['photo']['file'] === 'product-2.img',
        'Vision must plan the page from the supplied facts without preset modules or a first image');
    $inlineProfile = $profile;
    $inlineProfile['creation']['selling_points'] = 'Rich stereo sound & ambient edge lighting, Up to 10 hours of playback, Wireless pairing, Capacity: 1,000 mAh, Bang & Olufsen';
    checkDetail(DetailPanelMarket::directions($inlineProfile)['evidence_sources'] === [
        'e01' => 'Rich stereo sound', 'e02' => 'ambient edge lighting', 'e03' => 'Up to 10 hours of playback',
        'e04' => 'Wireless pairing', 'e05' => 'Capacity: 1,000 mAh', 'e06' => 'Bang & Olufsen',
    ], 'Inline feature lists should preserve independent facts without splitting numbers or brands');
    $alignedProfile = $inlineProfile;
    $alignedProfile['creation']['section_count'] = 7;
    checkDetail(DetailPanelMarket::directions($alignedProfile)['primary_facts_by_screen'] === [
        2 => 'e01', 3 => 'e02', 4 => 'e03', 5 => 'e04', 6 => 'e05', 7 => 'e06',
    ] && DetailPanelMarket::directions($inlineProfile)['primary_facts_by_screen'] === [2 => 'e01'],
        'Every secondary panel should have an assigned fact when there are enough independent facts');
    $coverSummary = $directions;
    $coverSummary['style'] = str_repeat('Neutral contrast. ', 17);
    $coverSummary['panels'][0]['copy'] = 'Up to 10 hours of playback';
    $coverSummary['panels'][0]['evidence_id'] = 'e03';
    $coverSummary['panels'][1]['evidence_id'] = 'e03';
    $coverSummary['panels'][1]['title'] = 'Enjoy your playlist around the workbench';
    $acceptedSummary = DetailPanelMarket::planDirections($inlineProfile, DetailPlan::encode($coverSummary));
    checkDetail(count($acceptedSummary['sections']) === 2 && mb_strlen($acceptedSummary['sections'][0]['style']) <= 240,
        'The cover can summarize facts and the later panels may explain them');
    $coverSummary['panels'][0]['copy'] = 'Up to 20 hours of playback';
    rejectsDetail('PLAN_INVALID', fn() => DetailPanelMarket::planDirections($inlineProfile, DetailPlan::encode($coverSummary)));
    $invalidReference = $directions;
    $invalidReference['panels'][1]['product_reference'] = 3;
    rejectsDetail('PLAN_INVALID', fn() => DetailPanelMarket::planDirections($profile, DetailPlan::encode($invalidReference)));
    $orderedProfile = $profile;
    $orderedProfile['assets'] = [['sha256' => str_repeat('f', 64)], ['sha256' => str_repeat('0', 64)]];
    $ordered = \app\common\service\app\aigc_product_detail\DetailComposition::plan($orderedProfile);
    $orderedProfile['assets'] = array_reverse($orderedProfile['assets']);
    $reversed = \app\common\service\app\aigc_product_detail\DetailComposition::plan($orderedProfile);
    checkDetail($ordered[0]['photo']['file'] === 'product-2.img' && $reversed[0]['photo']['file'] === 'product-1.img',
        'Local preview should choose the same photo when upload order changes');
    $directions['panels'][1]['focus'] = 'Product overview!';
    rejectsDetail('PLAN_INVALID', fn() => DetailPanelMarket::planDirections($profile, DetailPlan::encode($directions)));
    $marketRow['profile_json'] = DetailPlan::encode($profile);
    $projects->completeAnalysis($marketRow, $marketPlan, ['key' => 'mock-generated-direction', 'background_quote' => ['purpose' => 'panels']]);
    $renderJob = $projects->detail($mockMarket['id'])['job']['job_id'];
    $marketStage = ProjectWorker::directory(['tenant_id' => $tenant, 'user_id' => $user, 'project_id' => $mockMarket['id']]);
    mkdir($marketStage, 0700, true);
    $fakeResults = [];
    foreach (['s01' => [201, 60, 90], 's02' => [40, 80, 190]] as $key => $color) {
        $fixture = imagecreatetruecolor(1072, 603);
        imagefill($fixture, 0, 0, imagecolorallocate($fixture, ...$color));
        ob_start();
        imagepng($fixture);
        $png = ob_get_clean();
        $hash = hash('sha256', $png);
        file_put_contents($marketStage . '/background-' . $hash . '.img', $png);
        $fakeResults[$key] = ['sha256' => $hash];
    }
    $slowTask = \app\common\model\app\aigc_image\AigcImageTask::create([
        'tenant_id' => $tenant, 'user_id' => $user, 'app_task_id' => 0, 'provider' => 'power_market',
        'provider_task_id' => '', 'status' => 'running', 'prompt' => 'Offline fixture',
        'reference_images' => [], 'provider_params_json' => [], 'delete_time' => 0,
    ]);
    $jobs = Db::name(Projects::JOB);
    $jobs->where('id', $renderJob)->update(['result_json' => DetailPlan::encode([
        'panel_tasks' => ['s01' => (int)$slowTask['id']], 'panel_resources' => ['s02' => $fakeResults['s02']],
    ])]);
    checkDetail(ProjectWorker::tick($renderJob), 'Mock partial panels were not processed');
    $partial = $projects->detail($mockMarket['id']);
    $partialItems = $partial['outputs'];
    checkDetail($partial['status'] === 'generating' && $partial['section_count'] === 2
        && array_column($partialItems, 'status') === ['running', 'success'], 'A slow first panel blocked later results');
    $previewHash = $partialItems[1]['preview_hash'];
    $previewPath = $projects->previewPanel($mockMarket['id'], 's02', $previewHash);
    checkDetail(hash_file('sha256', $previewPath) === $previewHash, 'Completed panel was not available before long image');
    rejectsDetail('QUALITY_BLOCKED', fn() => $projects->previewPanel($mockMarket['id'], 's01', $previewHash));
    rejectsDetail('INPUT_INVALID', fn() => (new Projects($tenant, $user + 1))->previewPanel($mockMarket['id'], 's02', $previewHash));
    $summaries = array_column($projects->lists(0)['items'], null, 'id');
    checkDetail($summaries[$mockMarket['id']]['outputs'] === $partialItems, 'History and detail disagree on partial results');
    $progress = DetailPlan::decode(Db::name(Projects::JOB)->where('id', $renderJob)->value('result_json'));
    $progress['panel_resources'] = $fakeResults;
    Db::name(Projects::JOB)->where('id', $renderJob)->update(['result_json' => DetailPlan::encode($progress), 'lease_until' => 0]);
    checkDetail(ProjectWorker::tick($renderJob), 'Mock market panels did not publish');
    $marketReady = $projects->detail($mockMarket['id']);
    checkDetail($marketReady['status'] === 'ready' && $marketReady['result']['template'] === DetailPanelMarket::TEMPLATE
        && $marketReady['amazon_available'], 'Generated panel set did not finish with export metadata');
    $manifest = $marketReady['result']['sections'];
    checkDetail(hash_file('sha256', $projects->previewPanel($mockMarket['id'], 's02', $previewHash)) === $previewHash,
        'An early preview must remain readable when the final set is published');
    checkDetail($manifest[0]['generated_sha256'] === $fakeResults['s01']['sha256'] && $manifest[1]['generated_sha256'] === $fakeResults['s02']['sha256'],
        'Generated assets were not bound to their original screen');
    $marketPng = imagecreatefrompng($projects->preview($mockMarket['id'], $marketReady['render_hash']));
    checkDetail(imagecolorat($marketPng, 200, 200) === ((201 << 16) | (60 << 8) | 90)
        && imagecolorat($marketPng, 200, 800) === ((40 << 16) | (80 << 8) | 190), 'Generated design should survive without template overlay');
    echo "PASS ordered model directions and completed image reuse without live market calls\n";

    echo "PASS six-screen draft, plan confirmation, worker, copy edit, PNG/ZIP/Amazon, ownership, admin history, stale export and cancel\n";
} finally {
    Db::rollback();
    unlink($file);
    rmdir(dirname($file));
    if (is_dir($root)) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($root);
    }
}
