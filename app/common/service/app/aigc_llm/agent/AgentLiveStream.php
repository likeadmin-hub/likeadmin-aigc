<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_llm\agent;

/**
 * Process-local transient SSE bridge (inspired by DeepSeek Harness's separation of
 * live assistant-stream chunks from durable session history).
 *
 * When a chat turn runs directly inside POST /agent/stream, tokens and thinking
 * deltas are pushed straight to the browser without waiting for DB polling, while
 * durable snapshots still persist at bounded intervals for reload/reconnect safety.
 */
final class AgentLiveStream
{
    /** @var array{run_id:int, emit:callable, connected:callable, reasoning:string, last_reasoning_persist:float}|null */
    private static ?array $active = null;

    /**
     * Execute $fn with a bound transient SSE emitter for $runId.
     *
     * @template T
     * @param callable(string, array<string, mixed>): void $emit
     * @param callable(): bool $connected
     * @param callable(): T $fn
     * @return T
     */
    public static function within(int $runId, callable $emit, callable $connected, callable $fn): mixed
    {
        $previous = self::$active;
        self::$active = [
            'run_id' => $runId,
            'emit' => $emit,
            'connected' => $connected,
            'reasoning' => '',
            'last_reasoning_persist' => 0.0,
        ];
        try {
            return $fn();
        } finally {
            self::$active = $previous;
        }
    }

    public static function isBound(int $runId): bool
    {
        return self::$active !== null && self::$active['run_id'] === $runId;
    }

    public static function isConnected(int $runId): bool
    {
        if (!self::isBound($runId)) {
            return false;
        }
        return (bool)(self::$active['connected'])();
    }

    public static function emitDelta(int $runId, string $kind, string $delta): void
    {
        if ($delta === '' || !self::isBound($runId) || !self::isConnected($runId)) {
            return;
        }
        (self::$active['emit'])('run.delta', [
            'run_id' => $runId,
            'kind' => $kind,
            'delta' => $delta,
        ]);
    }

    public static function emitActivity(int $runId, string $activity, string $label = ''): void
    {
        if (!self::isBound($runId) || !self::isConnected($runId)) {
            return;
        }
        (self::$active['emit'])('run.activity', [
            'run_id' => $runId,
            'activity' => $activity,
            'label' => $label,
        ]);
    }

    public static function emitSnapshot(int $runId, array $detail): void
    {
        if (!self::isBound($runId) || !self::isConnected($runId)) {
            return;
        }
        (self::$active['emit'])('run.snapshot', ['run' => $detail]);
    }

    /**
     * Stream a reasoning chunk immediately over SSE and persist a bounded copy
     * into run preferences so page reloads / follow() subscribers also see it.
     */
    public static function pushReasoning(array $run, string $delta, bool $forcePersist = false): void
    {
        $runId = (int)($run['id'] ?? 0);
        if ($runId <= 0) {
            return;
        }
        if ($delta !== '') {
            self::emitDelta($runId, 'reasoning', $delta);
        }
        if (self::isBound($runId)) {
            if ($delta !== '') {
                self::$active['reasoning'] = self::trimReasoning(self::$active['reasoning'] . $delta);
            }
            $now = microtime(true);
            if (!$forcePersist && ($now - self::$active['last_reasoning_persist']) < 0.8) {
                return;
            }
            self::$active['last_reasoning_persist'] = $now;
            $text = self::$active['reasoning'];
        } else {
            if ($delta === '' && !$forcePersist) {
                return;
            }
            $current = AgentStore::run((int)$run['tenant_id'], (int)$run['user_id'], $runId);
            $prefs = AgentStore::json($current['preferences']);
            $text = self::trimReasoning((string)($prefs['_thinking_text'] ?? '') . $delta);
        }
        if ($text === '') {
            return;
        }
        self::persistReasoning($run, $text);
    }

    public static function flushReasoning(array $run): void
    {
        $runId = (int)($run['id'] ?? 0);
        if ($runId <= 0 || !self::isBound($runId) || self::$active['reasoning'] === '') {
            return;
        }
        self::persistReasoning($run, self::$active['reasoning']);
    }

    private static function persistReasoning(array $run, string $text): void
    {
        try {
            $current = AgentStore::run((int)$run['tenant_id'], (int)$run['user_id'], (int)$run['id']);
            $prefs = AgentStore::json($current['preferences']);
            if (($prefs['_thinking_text'] ?? '') === $text) {
                return;
            }
            $prefs['_thinking_text'] = $text;
            $encoded = AgentStore::encode($prefs);
            if (strlen($encoded) > 60000) {
                $prefs['_thinking_text'] = mb_substr($text, -4000, null, 'UTF-8');
                $encoded = AgentStore::encode($prefs);
            }
            if (strlen($encoded) <= 65000) {
                AgentStore::update($run, ['preferences' => $encoded]);
            }
        } catch (\Throwable) {
            // Reasoning persistence is best-effort and must never fail generation or billing.
        }
    }

    private static function trimReasoning(string $text): string
    {
        return mb_strlen($text, 'UTF-8') > 12000 ? mb_substr($text, -12000, null, 'UTF-8') : $text;
    }
}
