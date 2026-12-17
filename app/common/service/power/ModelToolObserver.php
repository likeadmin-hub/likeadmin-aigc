<?php
declare(strict_types=1);

namespace app\common\service\power;

/** Server-owned tool consumer. Neither prompts nor HTTP fields set the continuation policy. */
interface ModelToolObserver
{
    public function observeTool(string $name): void;

    /** True only when the tool is the final answer of this model exchange.
     * No provider-native history may be forwarded to another inference. */
    public function isTerminalDecision(): bool;
}
