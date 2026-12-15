<?php
declare(strict_types=1);

use app\common\service\agent\ToolCallLedger;

/** Feed a finite fixture to the production ledger without an SDK or a model.
 * Live scheduling and protocol history are tested with CreativeAgent. */
function replayToolBatches(array $registry,array $turns,callable $observe,callable $checkpoint): string
{
    $ledger=new ToolCallLedger($registry);
    foreach ($turns as $turn) {
        $checkpoint(false);
        if (!is_array($turn['calls']??null)) throw new InvalidArgumentException('Missing calls');
        if (!$turn['calls']) return $ledger->finishReply($turn['text']??null,$checkpoint);
        $receipts=$ledger->step($turn['calls'],$checkpoint);
        if (is_string($receipts)) return $receipts;
        $observe($receipts);
    }
    throw new RuntimeException('Incomplete fixture');
}
