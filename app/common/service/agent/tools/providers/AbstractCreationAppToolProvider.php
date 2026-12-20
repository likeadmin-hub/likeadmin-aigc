<?php
declare(strict_types=1);

namespace app\common\service\agent\tools\providers;

use app\common\service\agent\contract\AbstractAgentToolProvider;
use app\common\service\app\AppAccessService;
use app\common\service\app\aigc_llm\agent\{
    AgentComposerSettings,
    AgentCreationContext,
    AgentMediaTemplate,
    AgentStore,
    AgentToolContext,
    AgentTurn,
};
use app\common\service\open_platform\{OpenMaterials, OpenPolicy, OpenSchema, OpenToolRequest};
use app\common\service\power\MarketCatalogReadScope;
use InvalidArgumentException;

/**
 * Reusable base adapter for SaaS App-Center creation tools (image, video, music, fitting, etc.).
 *
 * Handles tenant authorization, option caching, parameter/material validation,
 * scoped request binding, and standard query delegation.
 */
abstract class AbstractCreationAppToolProvider extends AbstractAgentToolProvider
{
    /** Fully qualified service class exposing ::config(), ::generate(), ::taskDetail(). */
    abstract protected function serviceClass(): string;

    /** Read tenant creation config (override if service uses a custom method name). */
    protected function loadCreationConfig(int $tenantId, string $selection = ''): array
    {
        $code = (string)$this->descriptor()['code'];
        $service = $this->serviceClass();
        return MarketCatalogReadScope::remember(
            'agent-config:' . $tenantId . ':' . $code,
            static fn(): array => $service::config($tenantId)
        );
    }

    /** Compute billing quote and optionally enrich $params before sealing the prepared snapshot. */
    abstract protected function quoteAndFinalize(int $tenantId, int $userId, array $run, array &$params, string $modelSelection, array $inputs = []): array;

    /** Dispatch the validated parameters to the underlying app service. */
    protected function dispatchToService(int $tenantId, int $userId, array $prepared, callable $onCreated): array
    {
        $service = $this->serviceClass();
        return $service::generate($tenantId, $userId, $prepared['params'], $onCreated);
    }

    protected function authorize(int $tenantId, int $userId, string $selection = ''): array
    {
        $code = (string)$this->descriptor()['code'];
        $denied = AppAccessService::assertTenantCanUse($tenantId, $code, $userId, true, false);
        if ($denied) {
            throw new InvalidArgumentException('当前账号不可使用此工具');
        }
        $config = $this->loadCreationConfig($tenantId, $selection);
        if ((int)($config['status'] ?? 0) !== 1) {
            throw new InvalidArgumentException('当前账号不可使用此工具');
        }
        return $config;
    }

    public function isAvailable(int $tenantId, int $userId, array $context = []): bool
    {
        try {
            $this->authorize($tenantId, $userId, (string)($context['selection'] ?? ''));
            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function assertEntry(int $tenantId, int $userId, string $selection = ''): void
    {
        $this->authorize($tenantId, $userId, $selection);
    }

    public function modelOptions(int $tenantId): array
    {
        return (array)($this->loadCreationConfig($tenantId)['option_config'] ?? []);
    }

    protected function resolveSelection(array $run): string
    {
        $type = (string)($this->descriptor()['model_type'] ?? '');
        $preferences = AgentStore::json($run['preferences'] ?? []);
        if ($type === 'music' && isset($preferences['_audio_defaults'])) {
            return (string)($preferences['_audio_defaults']['music'] ?? '');
        }
        return (string)($preferences['models'][$type] ?? '');
    }

    public function describe(array $run): array
    {
        $desc = $this->descriptor();
        $code = (string)$desc['code'];
        $turn = AgentStore::json($run['preferences'] ?? [])['_turn'] ?? [];
        if ($turn && !AgentTurn::allows($turn, $code)) {
            throw new InvalidArgumentException('此操作与本轮选定的创作方式不符');
        }
        $selection = $this->resolveSelection($run);
        $config = $this->authorize((int)$run['tenant_id'], (int)$run['user_id'], $selection);
        return [
            'code' => $code,
            'schema' => $this->schema(),
            'constraints' => $this->constraints(),
            'generation_preferences' => AgentComposerSettings::parameters(AgentStore::json($run['preferences'] ?? []), $code),
            'selected_model' => AgentCreationContext::selectedModel($config['option_config'] ?? [], $selection),
            'instruction' => $this->describeInstruction(),
        ];
    }

    protected function describeInstruction(): string
    {
        return 'generation_preferences 是用户指定的参数，必须遵守；未指定的参数按需求与模型能力规划。只能使用 selected_model；不自行替换。费用只能引用 plan_creation 成功返回的估价。素材字段仅传用户 file_id；试衣分别传 garment_images 服装图、model_images 模特图，不能猜测角色。音乐只支持歌曲或纯音乐，不支持配音/TTS；必须向用户说明 constraints 中的能力限制，不能承诺精确时长，也不能把计费规格说成输出时长保证。参数不兼容时解释具体原因，不能声称方案已经保存。';
    }

    public function prepare(array $run, array $params): array
    {
        $desc = $this->descriptor();
        $code = (string)$desc['code'];
        $tenantId = (int)$run['tenant_id'];
        $userId = (int)$run['user_id'];
        $this->authorize($tenantId, $userId);

        unset($params['model_id'], $params['channel']);
        $prefs = AgentStore::json($run['preferences'] ?? []);
        $params = array_replace($params, AgentComposerSettings::parameters($prefs, $code));
        $template = $prefs['_media_template'] ?? null;
        $useTemplate = ($template['tool'] ?? null) === $code;
        if ($useTemplate) {
            $params['reference_images'] = array_column(
                array_filter($template['references'] ?? [], static fn($asset) => ($asset['type'] ?? '') === 'image'),
                'uri'
            );
        }
        OpenSchema::validateRequest($params, $this->schema(), true);
        $inputs = $params;
        $type = (string)($desc['model_type'] ?? '');
        $selection = $this->resolveSelection($run);
        if ($useTemplate) {
            $params += AgentMediaTemplate::parameters($template, $selection, $inputs);
        }
        OpenPolicy::validateInput($params);
        $params = OpenMaterials::resolve($tenantId, $userId, $params);
        OpenMaterials::checkUrls($tenantId, $userId, $params);

        if ($selection === '') {
            throw new InvalidArgumentException(
                $type === 'music'
                    ? '音乐生成服务暂不可用，请联系管理员配置默认渠道'
                    : '请先在模型偏好中选择' . $type . '模型'
            );
        }
        $params['model_id'] = $selection;
        $params['channel'] = $selection;

        $quote = $this->quoteAndFinalize($tenantId, $userId, $run, $params, $selection, $inputs);

        return [
            'run_id' => (int)$run['id'],
            'capability' => [
                'code' => $code,
                'name' => (string)$desc['name'],
                'version' => (string)$desc['version'],
            ],
            'inputs' => $inputs,
            'params' => $params,
            'quote' => $quote,
            'constraints' => $this->constraints(),
        ];
    }

    public function execute(array $prepared): array
    {
        $request = request();
        $code = (string)($prepared['capability']['code'] ?? $this->descriptor()['code']);
        $this->authorize((int)$request->tenantId, (int)$request->userId);
        $scoped = OpenToolRequest::from($request, $prepared['params'], ['app_code' => $code, 'route' => 'POST tasks']);
        app()->instance('request', $scoped);
        try {
            return AgentToolContext::within($prepared, function () use ($request, $code, $prepared) {
                $tenantId = (int)$request->tenantId;
                $userId = (int)$request->userId;
                $bind = AgentToolContext::onCreated($tenantId, $userId, $code);
                return $this->dispatchToService($tenantId, $userId, $prepared, $bind);
            });
        } finally {
            app()->instance('request', $request);
        }
    }

    public function query(array $run, int $taskId): array
    {
        $service = $this->serviceClass();
        return $service::taskDetail((int)$run['tenant_id'], $taskId, (int)$run['user_id']);
    }
}
