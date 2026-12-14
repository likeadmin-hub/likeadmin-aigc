<?php
declare(strict_types=1);

namespace app\common\service\power;

/** Optional progress channel. A tool name is never a receipt. */
interface ModelToolObserver
{
    public function observeTool(string $name): void;
}
