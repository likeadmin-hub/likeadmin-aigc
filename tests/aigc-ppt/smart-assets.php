<?php

declare(strict_types=1);

namespace app\common\service\ai {
    final class AiTaskJobService
    {
        public static array $queued = [];
        public static int $enqueueCalls = 0;

        public static function enqueue(string $type, int $consumptionId, int $assetId, array $payload,
            int $priority, bool $wake, string $customKey): int
        {
            ++self::$enqueueCalls;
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
            if ($scope !== ['id'=>55, 'tenant_id'=>2, 'user_id'=>8, 'app_code'=>'aigc_ppt', 'action_code'=>'ppt_slide_image']) {
                throw new \RuntimeException('Smart image retry opened a receipt outside the project actor and action');
            }
            return new self();
        }

        public function field(string $fields): self { return $this; }
        public function find(): array { return self::$receipt; }
    }
}

namespace app\common\service\power {
    final class MarketImageModelRuntimeService
    {
        public static function options(int $tenant): array
        {
            return [['id'=>'fixture-image', 'market_product_id'=>31, 'name'=>'Fixture',
                'skus'=>[['tenant_unit_price'=>1]], 'ratio_options'=>['4:3']]];
        }
    }
}

namespace {
    require dirname(__DIR__, 2).'/vendor/autoload.php';

    use app\common\model\ai\AiConsumptionLog;
    use app\common\service\ai\AiTaskJobService;
    use app\common\service\app\aigc_ppt\{PptSlideAssets, PptSmartHtml};

    function expectSmartAsset(bool $condition, string $message): void
    {
        if (!$condition) throw new RuntimeException($message);
    }

    $project = ['id'=>42, 'tenant_id'=>2, 'user_id'=>8, 'attempt'=>7, 'phase'=>'',
        'status'=>'running', 'title'=>'Riverside library'];
    $options = ['workflow'=>'smart', 'page_format'=>PptSmartHtml::FORMAT, 'include_title'=>false, 'include_toc'=>false,
        'auto_images'=>['model'=>'fixture-image', 'limit'=>3, 'ratios'=>['4:3']]];
    $html = static fn(string $title, string $body): string =>
        '<section class="relative h-[720px] w-[1280px] overflow-hidden" data-slide-type="content">'
        .'<h2>'.$title.'</h2>'.$body.'</section>';
    $image = static fn(string $slot, string $brief): string =>
        '<img data-ppt-image="'.$slot.'" data-ppt-prompt="'.$brief.'" alt="Library photograph"'
        .' data-ppt-ratio="4:3" width="420" height="315" class="w-[420px] h-[315px] object-cover">';
    $slides = [
        PptSmartHtml::slide($html('Arrival', $image('photo', 'Sunlit library entrance')), 0, $options),
        PptSmartHtml::slide($html('Site plan', '<p>Two public routes join the main hall.</p>'), 1, $options),
        PptSmartHtml::slide($html('Reading areas', $image('reading', 'Window seating')), 2, $options),
        PptSmartHtml::slide($html('Outdoor areas', $image('garden', 'A shaded garden').$image('original', 'The building exterior')), 3, $options),
        PptSmartHtml::slide($html('Closing', $image('last', 'Dusk exterior')), 4, $options),
    ];
    $original = ['uri'=>'fixtures/original.png'];
    $slides[3]['figures'][1]['asset'] = $original;

    PptSlideAssets::queueSmart($project, $options, array_slice($slides, 0, 2), 0);
    PptSlideAssets::queueSmart($project, $options, $slides, 2);
    PptSlideAssets::queueSmart($project, $options, $slides, 0);

    $assets = &$options['smart_run']['assets'];
    $first = 'p0-photo';
    $second = 'p2-reading';
    $failed = 'p3-garden';
    expectSmartAsset(array_keys($assets) === [$first, $second, $failed] && AiTaskJobService::$enqueueCalls === 3
        && array_column(array_values(AiTaskJobService::$queued), 'slot') === [$first, $second, $failed]
        && str_contains($assets[$first]['prompt'], 'Sunlit library entrance')
        && str_contains($assets[$second]['prompt'], 'Window seating') && $assets[$second]['ratio'] === '4:3',
        'Smart image slots must keep their validated page and brief, respect the deck limit, and queue only once');
    expectSmartAsset(PptSlideAssets::pending($options) && PptSlideAssets::pageStatuses($options) === [
        0=>[['id'=>'photo', 'status'=>'pending']],
        2=>[['id'=>'reading', 'status'=>'pending']],
        3=>[['id'=>'garden', 'status'=>'pending']],
    ], 'The PC status contract does not match the Smart queue');

    $receive = new ReflectionMethod(PptSlideAssets::class, 'receive');
    $expected = $slides;
    $reading = ['uri'=>'fixtures/reading-area.png'];
    $entrance = ['uri'=>'fixtures/entrance.png'];
    expectSmartAsset($receive->invokeArgs(null, [&$assets[$second], &$slides, $reading])
        && $slides[2]['figures'][0]['asset'] === $reading && $slides[0] === $expected[0]
        && $slides[3] === $expected[3], 'An out-of-order image changed another page or its sibling slot');
    expectSmartAsset($receive->invokeArgs(null, [&$assets[$first], &$slides, $entrance])
        && $slides[0]['figures'][0]['asset'] === $entrance && $slides[2]['figures'][0]['asset'] === $reading
        && array_column($slides, 'html') === array_column($expected, 'html')
        && $slides[1] === $expected[1] && $slides[3] === $expected[3] && $slides[4] === $expected[4],
        'Image binding changed accepted layouts or unrelated pages');
    $assets[$failed]['image_id'] = 55;
    expectSmartAsset(!$receive->invokeArgs(null, [&$assets[$failed], &$slides, []]) && !PptSlideAssets::pending($options),
        'An unsuccessful image kept the Smart deck waiting after all slots were terminal');
    $originalPrompt = $assets[$failed]['prompt'];
    unset($assets);
    PptSlideAssets::finish($options, $slides);
    unset($options['smart_run']);
    $project['status'] = 'success';

    $blocked = static function (array $candidate, int $page, string $slot) use ($project, $options): void {
        $settings = $options;
        $queued = AiTaskJobService::$enqueueCalls;
        try {
            PptSlideAssets::retrySlot($project, $settings, $candidate, $page, $slot);
            throw new RuntimeException('An ineligible Smart image retry was enqueued');
        } catch (InvalidArgumentException) {
            expectSmartAsset($settings === $options && AiTaskJobService::$enqueueCalls === $queued,
                'A blocked Smart retry changed queue or workflow state');
        }
    };
    AiConsumptionLog::$receipt = ['run_status'=>'pending_confirmation', 'billing_status'=>'reserved'];
    $held = $slides;
    PptSlideAssets::markRetryable($project, $options, $held);
    expectSmartAsset(empty(array_column($held[3]['asset_slots'], null, 'id')['garden']['retryable']),
        'The PC retry button was enabled before the original charge settled');
    $blocked($slides, 3, 'garden');
    AiConsumptionLog::$receipt = ['run_status'=>'failed', 'billing_status'=>'refunded', 'error_code'=>'submit_failed',
        'upstream_task_id'=>'uncertain-provider-task'];
    $blocked($slides, 3, 'garden');

    AiConsumptionLog::$receipt = ['run_status'=>'failed', 'billing_status'=>'refunded', 'error_code'=>'upstream_failed'];
    $blocked($slides, 2, 'reading');
    $blocked($slides, 0, 'garden');
    $changedBrief = $slides;
    $changedBrief[3]['figures'][0]['brief'] = 'A different visual subject';
    $changedBrief[3]['html'] = str_replace('A shaded garden', 'A different visual subject', $changedBrief[3]['html']);
    $blocked($changedBrief, 3, 'garden');
    $filled = $slides;
    $filled[3]['figures'][0]['asset'] = ['uri'=>'fixtures/manual-picture.png'];
    $blocked($filled, 3, 'garden');
    $duplicate = $slides;
    $duplicate[1] = PptSmartHtml::slide($html('Site plan', $image('garden', 'Another photo')), 1, $options);
    $blocked($duplicate, 3, 'garden');

    $edited = $slides;
    $edited[3] = PptSmartHtml::slide(str_replace('Outdoor areas', 'Spaces for reading', $edited[3]['html']), 3, $options);
    $edited[3]['figures'][1]['asset'] = $original;
    PptSlideAssets::markRetryable($project, $options, $edited);
    expectSmartAsset((array_column($edited[3]['asset_slots'] ?? [], null, 'id')['garden'] ?? []) === [
        'id'=>'garden', 'status'=>'failed', 'retryable'=>true,
    ], 'A text-only Smart save discarded the failed image or its retry affordance');
    $priorCalls = AiTaskJobService::$enqueueCalls;
    $retry = $options;
    PptSlideAssets::retrySlot($project, $retry, $edited, 3, 'garden');
    $next = $retry['smart_run']['assets'][$failed];
    $queued = end(AiTaskJobService::$queued);
    expectSmartAsset(array_keys($retry['smart_run']['assets']) === [$failed] && $next['attempt'] === 8
        && $next['image_id'] === 0 && $next['retry_of'] === 55 && $next['prompt'] === $originalPrompt
        && AiTaskJobService::$enqueueCalls === $priorCalls + 1
        && $queued['slot'] === $failed && $queued['attempt'] === 8,
        'Confirmed refunded failure did not enqueue exactly the requested slot with its own new attempt');

    AiConsumptionLog::$receipt = ['run_status'=>'success', 'billing_status'=>'settled',
        'response_summary'=>['images'=>[['image_uri'=>'fixtures/late-garden.png']]]];
    $retry = $options;
    PptSlideAssets::retrySlot($project, $retry, $edited, 3, 'garden');
    $next = &$retry['smart_run']['assets'][$failed];
    expectSmartAsset($next['image_id'] === 55, 'A settled late image would be charged a second time');
    $late = ['uri'=>'fixtures/late-garden.png'];
    expectSmartAsset($receive->invokeArgs(null, [&$next, &$edited, $late]), 'The recovered image did not bind to its slot');
    unset($next);
    PptSlideAssets::finish($retry, $edited);
    expectSmartAsset(!isset($retry['smart_failed_assets'][3]['garden']) && $edited[3]['figures'][0]['asset'] === $late
        && $edited[3]['figures'][1]['asset'] === $original && $edited[0] === $slides[0] && $edited[2] === $slides[2]
        && $edited[3]['title'] === 'Spaces for reading',
        'Recovering one image replaced another picture, reset a text edit, or left the stale failure in place');

    echo "Smart PPT automatic image slot checks passed\n";
}
