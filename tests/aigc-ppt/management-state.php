<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\{PptWorkflow, PptPolicy};

foreach (['design'=>'awaiting_template','template'=>'awaiting_template','outline'=>'awaiting_outline','render'=>'completed'] as $stage=>$label) {
    foreach (['pending','running','failed','success'] as $status) {
        if (PptPolicy::recordStatus($stage,$status) !== ($status === 'success' ? $label : $status)) {
            throw new RuntimeException('Unexpected state for '.$stage.' '.$status);
        }
    }
    foreach ([null, 'standard', 'smart', 'unknown'] as $mode) {
        $smart = $stage !== 'design' && $mode === 'smart';
        if (PptWorkflow::displayMode($stage, $mode) !== ($smart ? 'smart' : 'standard')) {
            throw new RuntimeException('Unexpected workflow for '.$stage);
        }
    }
}
