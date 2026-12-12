<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\PptSmartGeneration;

function expectBatchPlan(bool $valid, string $reason): void
{
    if (!$valid) throw new RuntimeException($reason);
}

$limited = ['max_output_tokens'=>4400];
$small = ['capabilities'=>['max_output_tokens'=>4096]];
expectBatchPlan(PptSmartGeneration::batchEnd([], 0, 8) === 2
    && PptSmartGeneration::batchEnd([], 4, 8, 1) === 5
    && PptSmartGeneration::batchEnd([], 7, 8) === 8
    && PptSmartGeneration::batchEnd($small, 0, 8) === 1
    && PptSmartGeneration::batchEnd($limited, 0, 8) === 2,
    'Batch range exceeded the model capacity, recovery range, or remaining pages');

expectBatchPlan(PptSmartGeneration::outputLimit([], 2) === 5200
    && PptSmartGeneration::outputLimit([], 1) === 3600
    && PptSmartGeneration::outputLimit([], 1, true) === 3800
    && PptSmartGeneration::outputLimit(['max_output_tokens'=>2500], 1, true) === 2500
    && PptSmartGeneration::outputLimit($limited, 2) === 4400,
    'An ordinary or recovery request exceeded its safety ceiling or the market model limit');

expectBatchPlan(PptSmartGeneration::canPair([], 2106, 32)
    && PptSmartGeneration::canPair([], 1800, 42.5)
    && !PptSmartGeneration::canPair([], 2190, 32)
    && !PptSmartGeneration::canPair([], 1800, 43)
    && !PptSmartGeneration::canPair($limited, 2106, 32)
    && !PptSmartGeneration::canPair($small, 1000, 20)
    && !PptSmartGeneration::canPair([], 0, 28)
    && !PptSmartGeneration::canPair([], 1000, 0),
    'A paired request was not guarded by measured tokens, time, and channel limits');

echo "Smart batch planning honors token and time headroom\n";
