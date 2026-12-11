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
        public static function where(array $scope): self
        {
            if ($scope !== ['id'=>55, 'tenant_id'=>2, 'user_id'=>8]) throw new \RuntimeException('Image receipt must be tenant and user scoped');
            return new self();
        }

        public function value(string $field): string { return 'reserved'; }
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
    echo "Standard PPT asset slot checks passed\n";
}
