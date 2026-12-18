<?php
declare(strict_types=1);

namespace app\common\service\agent\contract;

/**
 * Standard capability seam for every Home/Workspace Agent tool.
 *
 * New tools implement this interface and register once in config/agent_tools.php
 * without modifying AgentExecutionService or AgentCapabilityCatalog core logic.
 */
interface AgentToolProviderInterface
{
    /**
     * Static capability metadata.
     *
     * Required keys:
     * - code: string                Unique tool identifier (e.g. 'aigc_image', 'aigc_product_image')
     * - name: string                Human-readable display name
     * - description: string         Short model-facing summary of when to use this tool
     * - category: string            'media' | 'audio' | 'document' | 'reader' | 'studio' | 'custom'
     * - model_type: string          Model preference bucket ('image' | 'video' | 'music' | 'voice' | '')
     * - execution_mode: string      'sync' | 'async_job'
     * - billing_mode: string        'free' | 'quote_confirm' | 'direct'
     * - output_kind: string         'image' | 'video' | 'audio' | 'document' | 'text' | 'json'
     * - input_types: string[]       Supported logical inputs (e.g. ['text', 'image'])
     * - version: string             Contract version string (e.g. 'home-1')
     * - prompt_hint: string         Concise instruction injected only when this tool is active
     * - supports_cancel: bool       Whether cancel() can abort an in-flight job
     *
     * @return array<string, mixed>
     */
    public function descriptor(): array;

    /**
     * Live authorization & availability check for the given tenant and user.
     * Returning false removes the tool from discovery, prompt assembly, and execution.
     *
     * @param array<string, mixed> $context Optional runtime context (e.g. selection, workspace)
     */
    public function isAvailable(int $tenantId, int $userId, array $context = []): bool;

    /**
     * Assert that the tool may be entered from a direct skill/entry point.
     * Throws \InvalidArgumentException with a user-facing reason if unavailable.
     */
    public function assertEntry(int $tenantId, int $userId, string $selection = ''): void;

    /**
     * JSON Schema for the tool's user/model parameters.
     *
     * @return array<string, mixed>
     */
    public function schema(): array;

    /**
     * Static capability constraints surfaced to the model and UI plan cards.
     *
     * @return array<string, mixed>
     */
    public function constraints(): array;

    /**
     * Optional model/channel option catalog exposed in GET /agent/config.
     *
     * @return array<string, mixed>
     */
    public function modelOptions(int $tenantId): array;

    /**
     * Describe live schema, selected model, generation preferences, and usage instructions
     * for the current run.
     *
     * @param array<string, mixed> $run
     * @return array<string, mixed>
     */
    public function describe(array $run): array;

    /**
     * Side-effect-free validation, asset authorization, and billing quote.
     * Must NEVER deduct points or call paid upstream generation endpoints.
     *
     * @param array<string, mixed> $run
     * @param array<string, mixed> $params
     * @return array<string, mixed> Standard prepared snapshot with keys:
     *                              run_id, capability, inputs, params, quote, constraints
     */
    public function prepare(array $run, array $params): array;

    /**
     * Execute a sync tool or submit an async job from a previously prepared snapshot.
     * Async tools should return quickly with task_id and status='running'/'queued'.
     *
     * @param array<string, mixed> $prepared
     * @return array<string, mixed>
     */
    public function execute(array $prepared): array;

    /**
     * Query current progress and outputs of a submitted job.
     * Used by background workers, UI task cards, and conversational progress Q&A.
     *
     * @param array<string, mixed> $run
     * @return array<string, mixed>
     */
    public function query(array $run, int $taskId): array;

    /**
     * Best-effort cancellation of an in-flight job.
     * Return true if canceled or marked canceled; false if upstream does not support cancel.
     *
     * @param array<string, mixed> $run
     */
    public function cancel(array $run, int $taskId): bool;
}
