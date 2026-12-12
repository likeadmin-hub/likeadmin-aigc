<?php

declare(strict_types=1);

namespace app\common\service\ai {
    final class AiTaskJobService
    {
        public static array $queued = [];

        public static function enqueue(string $type, int $consumptionId, int $assetId, array $payload,
            int $priority, bool $wake, string $customKey): int
        {
            self::$queued[$customKey] = $payload;
            return count(self::$queued);
        }
    }
}

namespace app\common\model\ai {
    final class AiConsumptionLog
    {
        public static array $receipt = [];

        public static function where(array $scope): self
        {
            $basic = ['id'=>55, 'tenant_id'=>2, 'user_id'=>8];
            if ($scope !== $basic && $scope !== $basic + ['app_code'=>'aigc_ppt', 'action_code'=>'ppt_slide_image']) {
                throw new \RuntimeException('Image receipt must be scoped to its tenant, owner and PPT action');
            }
            return new self();
        }

        public function value(string $field): string { return 'reserved'; }
        public function field(string $fields): self { return $this; }
        public function find(): array { return self::$receipt; }
    }
}

namespace app\common\service\power {
    final class MarketImageModelRuntimeService
    {
        public static array $reservation = [];
        public static array $submission = [];
        public static array $images = [['image_uri'=>'fixtures/ppt.png']];

        public static function options(int $tenant): array
        {
            return [['id'=>'power-market-image', 'market_product_id'=>31, 'name'=>'Fixture',
                'skus'=>[['tenant_unit_price'=>1]], 'ratio_options'=>[]]];
        }

        public static function reserve(int $tenant, int $user, string $action, string $key, array $selection, array $request): array
        {
            self::$reservation = ['selection'=>$selection, 'request'=>$request, 'key'=>$key];
            return ['app_task_id'=>40, 'consumption_id'=>55];
        }

        public static function linkBusinessTask(int $task, int $project): void {}

        public static function submit(int $consumption, array $request): void { self::$submission = $request; }

        public static function refresh(int $consumption): array { return ['status'=>'success', 'images'=>self::$images]; }
    }
}

namespace {
    require dirname(__DIR__, 2).'/vendor/autoload.php';

    use app\common\model\ai\AiConsumptionLog;
    use app\common\service\ai\AiTaskJobService;
    use app\common\service\app\aigc_ppt\{PptCover, PptStandardAssets, PptStandardLayouts};
    use app\common\service\power\MarketImageModelRuntimeService as MarketImage;

    $project = ['id'=>42, 'attempt'=>7, 'title'=>'Reading room'];
    $profile = PptStandardLayouts::find('paired-image-cards');
    $ratio = $profile['assets'][0]['aspect_ratio'] ?? '';
    if ($ratio === '') throw new RuntimeException('The paired layout lost its visual sizing contract');
    $paired = ['layout_id'=>'paired-image-cards', 'layout'=>'list', 'title'=>'Open spaces', 'figures'=>[
        ['id'=>'visual-1', 'brief'=>'Sunlit entrance', 'heading'=>'Entrance'],
        ['id'=>'visual-2', 'brief'=>'Quiet reading nook', 'heading'=>'Reading nook'],
    ]];
    $cover = ['layout_id'=>'cover-visual-left', 'layout'=>'cover', 'title'=>'Reading room', 'image_brief'=>'Reading room exterior'];
    $options = ['auto_images'=>['model'=>'power-market-image', 'limit'=>3, 'ratios'=>[$ratio]]];
    PptStandardAssets::queue($project, $options, 0, $cover);
    PptStandardAssets::queue($project, $options, 1, $paired);
    PptStandardAssets::queue($project, $options, 1, $paired);
    PptStandardAssets::queue($project, $options, 2, $paired);

    $assets = $options['standard_run']['assets'];
    if (array_keys($assets) !== ['p0', 'p1-visual-1', 'p1-visual-2'] || count(AiTaskJobService::$queued) !== 3
        || $assets['p1-visual-1']['ratio'] !== $ratio || $assets['p1-visual-2']['figure'] !== 'visual-2'
        || !str_contains($assets['p1-visual-2']['prompt'], 'Quiet reading nook')
        || !str_contains($assets['p1-visual-2']['prompt'], '"image_card_heading":"Reading nook"')) {
        throw new RuntimeException('Slot identity, prompt, deduplication, crop or allowance was not preserved');
    }

    $legacy = $assets['p1-visual-1'];
    $legacy['image_id'] = 55;
    $legacyOptions = ['auto_images'=>['model'=>'power-market-image', 'limit'=>3, 'ratios'=>[]],
        'standard_run'=>['assets'=>['p1'=>$legacy]]];
    PptStandardAssets::queue($project, $legacyOptions, 1, $paired);
    $resumed = $legacyOptions['standard_run']['assets'];
    if (array_keys($resumed) !== ['p1', 'p1-visual-2'] || $resumed['p1']['image_id'] !== 55
        || $resumed['p1-visual-2']['ratio'] !== '' || PptStandardAssets::pageStatuses($legacyOptions) !== [1=>[
            ['id'=>'visual-1', 'status'=>'pending'], ['id'=>'visual-2', 'status'=>'pending'],
        ]]) {
        throw new RuntimeException('Legacy reservation or market-default crop was not preserved');
    }

    $checkpoint = [];
    $saveCheckpoint = static function (array $values) use (&$checkpoint): void { $checkpoint[] = $values; };
    $image = $project + ['cover'=>'{}', 'tenant_id'=>2, 'user_id'=>8, 'image_id'=>0, 'image_model'=>'power-market-image',
        'image_slot'=>'standard-p1-visual-1', 'image_brief'=>$assets['p1-visual-1']['prompt'], 'image_ratio'=>$ratio];
    $receipt = PptCover::resolve($image, $saveCheckpoint, 'ppt_slide_image');
    if (($receipt['uri'] ?? '') !== 'fixtures/ppt.png' || (MarketImage::$reservation['selection']['ratio'] ?? '') !== $ratio
        || MarketImage::$reservation['request'] !== MarketImage::$submission || $checkpoint[0]['image_id'] !== 55
        || !str_ends_with(MarketImage::$reservation['key'], 'standard-p1-visual-1')) {
        throw new RuntimeException('The marketplace did not reserve and submit the same slot and ratio');
    }
    MarketImage::$images = [];
    try {
        PptCover::resolve(array_replace($image, ['image_id'=>55]), $saveCheckpoint, 'ppt_slide_image');
        throw new RuntimeException('A market result without an image must not be accepted');
    } catch (InvalidArgumentException $error) {
        if (end($checkpoint) !== ['image_id'=>0]) throw new RuntimeException('Terminal unusable image was not checkpointed', 0, $error);
    }

    $project += ['tenant_id'=>2, 'user_id'=>8, 'phase'=>'', 'status'=>'success'];
    $slides = [$cover, $paired];
    $slides[1]['figures'][0]['asset'] = ['uri'=>'fixtures/first-image.png'];
    $options['standard_run']['assets']['p0']['status'] = 'success';
    $options['standard_run']['assets']['p1-visual-1']['status'] = 'success';
    $options['standard_run']['assets']['p1-visual-2']['status'] = 'failed';
    $options['standard_run']['assets']['p1-visual-2']['image_id'] = 55;
    PptStandardAssets::finish($options, $slides);
    unset($options['standard_run']);

    $expectBlocked = static function (array $fixture, string $slot) use ($project, $options): void {
        $settings = $options;
        $queued = AiTaskJobService::$queued;
        try {
            PptStandardAssets::retrySlot($project, $settings, $fixture, 1, $slot);
            throw new RuntimeException('An ineligible slot was allowed to enqueue a retry');
        } catch (InvalidArgumentException) {
            if ($settings !== $options || $queued !== AiTaskJobService::$queued) {
                throw new RuntimeException('An ineligible retry modified workflow or queue state');
            }
        }
    };
    AiConsumptionLog::$receipt = ['run_status'=>'pending_confirmation', 'billing_status'=>'reserved'];
    $held = $slides;
    PptStandardAssets::markRetryable($project, $options, $held);
    if (isset($held[1]['asset_slots'][1]['retryable'])) throw new RuntimeException('Pending billing was advertised as retryable');
    $expectBlocked($slides, 'visual-2');
    AiConsumptionLog::$receipt = [
        'run_status'=>'failed', 'billing_status'=>'refunded', 'error_code'=>'submit_failed', 'upstream_task_id'=>'potentially-accepted',
    ];
    $expectBlocked($slides, 'visual-2');
    AiConsumptionLog::$receipt['error_code'] = 'upstream_failed';
    $expectBlocked($slides, 'visual-1');
    $changed = $slides;
    $changed[1]['figures'][1]['brief'] = 'The figure no longer uses the original prompt';
    $expectBlocked($changed, 'visual-2');
    $eligible = $slides;
    PptStandardAssets::markRetryable($project, $options, $eligible);
    $visible = ['id'=>'visual-2', 'status'=>'failed', 'retryable'=>true];
    if ($eligible[1]['asset_slots'][1] !== $visible) throw new RuntimeException('Terminal failure eligibility exposed invalid metadata');

    $newRequest = $options;
    $key = 'p1-visual-2';
    PptStandardAssets::retrySlot($project, $newRequest, $slides, 1, 'visual-2');
    $next = $newRequest['standard_run']['assets'][$key];
    if (count($newRequest['standard_run']['assets']) !== 1 || $next['attempt'] !== 8
        || $next['image_id'] !== 0 || $next['retry_of'] !== 55
        || $next['prompt'] !== $assets[$key]['prompt'] || $next['ratio'] !== ''
        || AiTaskJobService::$queued['native_ppt_studio:asset:42:8:'.$key]['slot'] !== $key) {
        throw new RuntimeException('Retry did not retain exactly one slot with a new idempotent attempt');
    }
    AiConsumptionLog::$receipt = [
        'run_status'=>'success', 'billing_status'=>'settled', 'response_summary'=>['images'=>[['image_uri'=>'fixtures/late.png']]],
    ];
    $recovered = $options;
    PptStandardAssets::retrySlot($project, $recovered, $slides, 1, 'visual-2');
    if ($recovered['standard_run']['assets'][$key]['image_id'] !== 55) {
        throw new RuntimeException('A settled late result was not recovered with its original receipt');
    }
    $recovered['standard_run']['assets'][$key]['status'] = 'success';
    PptStandardAssets::finish($recovered, $slides);
    if (isset($recovered['standard_failed_assets'][1]['visual-2']) || $slides[1]['asset_slots'] !== [
        ['id'=>'visual-1', 'status'=>'success'], ['id'=>'visual-2', 'status'=>'success'],
    ] || $slides[1]['figures'][0]['asset']['uri'] !== 'fixtures/first-image.png') {
        throw new RuntimeException('Retry changed an already successful sibling slot');
    }

    $plannedProject = array_replace($project, ['id'=>43, 'status'=>'running']);
    $outline = [['title'=>'Reading room'], ['title'=>'Open spaces', 'summary'=>'A sunlit entrance welcomes visitors. A reading nook offers quiet.']];
    $profiles = [PptStandardLayouts::find($cover['layout_id']), $profile];
    $planned = ['auto_images'=>['model'=>'power-market-image', 'limit'=>4, 'ratios'=>[$ratio]]];
    $initialQueue = count(AiTaskJobService::$queued);
    PptStandardAssets::queuePlanned($plannedProject, $planned, $outline, $profiles);
    PptStandardAssets::queuePlanned($plannedProject, $planned, $outline, $profiles);
    $plannedAssets = &$planned['standard_run']['assets'];
    if (array_keys($plannedAssets) !== ['p0', 'p1-visual-1', 'p1-visual-2']
        || count(AiTaskJobService::$queued) !== $initialQueue + 3
        || $plannedAssets[$key]['layout_id'] !== 'paired-image-cards'
        || !str_contains($plannedAssets[$key]['prompt'], 'A reading nook offers quiet')) {
        throw new RuntimeException('Layout publication did not reserve each reviewed visual exactly once');
    }

    $receive = new ReflectionMethod(PptStandardAssets::class, 'receive');
    $published = [$cover];
    $early = ['uri'=>'fixtures/nook.png'];
    if ($receive->invokeArgs(null, [&$plannedAssets[$key], &$published, $early])
        || $plannedAssets[$key]['status'] !== 'ready' || !PptStandardAssets::pending($planned)
        || count($published) !== 1
        || PptStandardAssets::pageStatuses($planned)[1][1] !== ['id'=>'visual-2', 'status'=>'pending']) {
        throw new RuntimeException('A ready image must be kept privately until the matching page exists');
    }
    $published[1] = $paired;
    PptStandardAssets::bindPage($planned, 1, $published[1]);
    PptStandardAssets::queue($plannedProject, $planned, 1, $published[1]);
    if (($published[1]['figures'][1]['asset'] ?? []) !== $early || isset($published[1]['figures'][0]['asset'])
        || $plannedAssets[$key]['status'] !== 'success' || isset($plannedAssets[$key]['receipt'])
        || count(AiTaskJobService::$queued) !== $initialQueue + 3) {
        throw new RuntimeException('Page binding must attach the original image without scheduling a replacement');
    }
    $late = ['uri'=>'fixtures/entrance.png'];
    if (!$receive->invokeArgs(null, [&$plannedAssets['p1-visual-1'], &$published, $late])
        || ($published[1]['figures'][0]['asset'] ?? []) !== $late || ($published[1]['figures'][1]['asset'] ?? []) !== $early) {
        throw new RuntimeException('An image arriving after page publication must still fill only its own slot');
    }

    $fallback = ['auto_images'=>$planned['auto_images']];
    PptStandardAssets::queuePlanned($plannedProject, $fallback, $outline, $profiles);
    $fallbackAssets = &$fallback['standard_run']['assets'];
    $fallbackAssets['p1-visual-1']['image_id'] = 55;
    $otherLayout = ['layout_id'=>'visual-left', 'layout'=>'list', 'title'=>'Open spaces', 'image_brief'=>'Different target',
        'scene'=>['visuals'=>[['type'=>'image']]]];
    PptStandardAssets::bindPage($fallback, 1, $otherLayout);
    PptStandardAssets::queue($plannedProject, $fallback, 1, $otherLayout);
    if (empty($fallbackAssets['p1-visual-1']['skip_on_completion']) || $fallbackAssets[$key]['status'] !== 'skipped'
        || isset(PptStandardAssets::pageStatuses($fallback)[1])
        || count(AiTaskJobService::$queued) !== $initialQueue + 3) {
        throw new RuntimeException('A fallback must hide only its own slots without abandoning or replacing a reserved request');
    }
    $fallbackSlides = [$cover, $otherLayout];
    if ($receive->invokeArgs(null, [&$fallbackAssets['p1-visual-1'], &$fallbackSlides, $late])
        || $fallbackAssets['p1-visual-1']['status'] !== 'skipped' || $fallbackAssets['p1-visual-1']['image_id'] !== 55
        || isset($fallbackSlides[1]['asset'])) {
        throw new RuntimeException('Reconcile a late receipt for the superseded layout without attaching it to the fallback');
    }

    echo "Standard PPT asset slot checks passed\n";
}
