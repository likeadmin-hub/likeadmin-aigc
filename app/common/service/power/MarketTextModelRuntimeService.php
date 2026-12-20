<?php

namespace app\common\service\power;

use app\common\model\ai\AiAppTask;
use app\common\model\ai\AiConsumptionEvent;
use app\common\model\ai\AiConsumptionLog;
use app\common\model\power\PowerMarketProduct;
use app\common\model\power\PowerMarketSku;
use app\common\model\power\TenantPowerMarketSkuPrice;
use app\common\service\ai\UpstreamErrorMessageService;
use app\common\service\point\PointService;
use app\common\service\update\UpdateSourceClient;
use Exception;
use think\facade\Db;
use think\facade\Log;

/**
 * Executes text models selected from the local power market. Business apps do
 * not depend on the AIGC chat application or its channel/model tables.
 */
class MarketTextModelRuntimeService
{
    public const APP_CODE = 'power_market_text';
    private const REQUEST_TIMEOUT_SECONDS = 1200;
    private const CONNECT_TIMEOUT_SECONDS = 30;
    private const DEFAULT_MAX_OUTPUT_TOKENS = 8192;
    private const OUTPUT_TOKEN_PARAMS = ['max_tokens' => true, 'max_completion_tokens' => true, 'max_output_tokens' => true];
    private const MAX_COMPATIBILITY_ATTEMPTS = 4;
    private const MAX_MODEL_FALLBACK_ATTEMPTS = 3;
    /** @var array<int, string> */
    private const MARKET_CONTEXT_KEYS = [
        'market_product_id', 'market_sku_id', 'sku_id', 'market_sku_key', 'sku_key', 'pricing_sku_key',
        'market_input_sku_id', 'input_sku_id', 'market_input_sku_key', 'input_sku_key', 'input_pricing_sku_key',
        'market_output_sku_id', 'output_sku_id', 'market_output_sku_key', 'output_sku_key', 'output_pricing_sku_key',
        'price_source',
    ];

    public static function textOptions(int $tenantId): array
    {
        return MarketHealth::attachOptions(self::options($tenantId, false));
    }

    public static function mediaOptions(int $tenantId, bool $video = false): array
    {
        return MarketHealth::attachOptions(array_values(array_filter(self::options($tenantId, true), static function(array $model) use ($video): bool {
            if (!$video) return true;
            foreach ($model['capability_profile']['fields'] ?? [] as $field) if ($field['key'] === 'supports_video') return $field['value'] === true;
            return false;
        })));
    }

    public static function modelGroups(int $tenantId): array
    {
        return [
            self::group($tenantId, 'script_plan', '剧本策划模型', false),
            self::group($tenantId, 'vision_describe', '视觉文本模型', true),
        ];
    }

    public static function estimateTokens(string $text): int
    {
        return max(1, (int)ceil(mb_strlen($text, 'UTF-8') / 1.5));
    }

    /** @return array<string, mixed> */
    public static function resolveModel(int $tenantId, $selection, bool $requiresVision = false): array
    {
        $wanted = is_array($selection)
            ? (string)($selection['id'] ?? $selection['product_id'] ?? $selection['model_code'] ?? '')
            : (string)$selection;
        $wantedSkuId = is_array($selection)
            ? (int)($selection['market_sku_id'] ?? $selection['sku_id'] ?? $selection['market_input_sku_id'] ?? 0)
            : 0;
        $options = self::options($tenantId, $requiresVision);
        foreach ($options as $option) {
            if ($wantedSkuId > 0 && in_array($wantedSkuId, [(int)($option['market_sku_id'] ?? 0), (int)($option['market_input_sku_id'] ?? 0), (int)($option['market_output_sku_id'] ?? 0)], true)) {
                return $option;
            }
            if (in_array($wanted, [(string)$option['id'], (string)$option['product_id'], (string)$option['model_code'], 'market_text_' . (string)$option['product_id']], true)) {
                return $option;
            }
        }
        if ($wanted !== '' || $wantedSkuId > 0) {
            throw new Exception('所选文本模型未上架或已不可用');
        }
        if ($options === []) {
            throw new Exception($requiresVision ? '暂无可用的视觉文本模型' : '暂无可用的文本模型');
        }
        return $options[0];
    }

    /** Supported protocols translate to the same business tool contract. No model fallback. */
    public static function resolveAgentModel(int $tenantId, string $selection, bool $requiresVision = false): array
    {
        $model=self::resolveModel($tenantId,$selection,$requiresVision);
        if(!in_array(self::protocolForModel($model), ['openai_chat', 'anthropic_messages', 'openai_responses'], true))throw new \InvalidArgumentException('当前 Agent 尚未接入此模型的工具协议，请选择兼容对话工具调用的模型');
        return $model;
    }

    /**
     * Resolve the effective server-side model without executing a provider
     * request.  Callers use this for preflight so an attachment can silently
     * move an incompatible saved preference onto a tenant-enabled vision
     * model.  The browser receives neither the decision nor provider details.
     *
     * @return array<string,mixed>
     */
    public static function resolveRoutedModel(int $tenantId, $selection, bool $requiresVision = false): array
    {
        return self::routeModel($tenantId, $selection, $requiresVision);
    }

    /** Operator-only evidence collection, without changing advertised capabilities. */
    public static function probeImageCapability(int $tenantId, array $selection, string $content, array $images, ?callable $onEvent = null): array
    {
        $params=self::visionProbeParams($tenantId,$selection,$content,$images);
        return self::generate($tenantId,0,$params,$onEvent,true,$selection);
    }

    private static function visionProbeParams(int $tenantId,array $selection,string $content,array $images): array
    {
        if($tenantId<=0||empty($selection['id'])||trim($content)===''||mb_strlen($content)>1000||count($images)<1||count($images)>2)
            throw new \InvalidArgumentException('视觉能力探测参数无效');
        foreach($images as $image){
            if(!is_string($image)||!preg_match('#^data:image/(png|jpeg|webp);base64,(.+)$#s',$image,$match))throw new \InvalidArgumentException('视觉探测仅接受实际本地图片数据');
            $bytes=base64_decode($match[2],true);$info=$bytes===false?false:@getimagesizefromstring($bytes);
            if($bytes===false||strlen($bytes)>10485760||!$info||!in_array($info['mime']??'', ['image/png','image/jpeg','image/webp'],true))throw new \InvalidArgumentException('视觉能力探测图片无效');
        }
        return ['content'=>trim($content),'reference_images'=>array_values($images),'model_selection'=>$selection,
            'system_prompt'=>'这是管理员的真实图片能力探测，只根据实际收到的图片作答。','max_tokens'=>512,'request_timeout_seconds'=>180,
            'action_code'=>'decoration_capability_probe','source_app_code'=>'system_default','business_table'=>'decoration_vision_probe','business_id'=>1,
            '_disable_model_fallback'=>true,'_disable_transient_retry'=>true,'_disable_compatibility_retry'=>true,'_decoration_preserve_uncertain'=>true,
            '_require_final_content'=>true,'_decoration_native_responses_transport'=>true];
    }

    private static function assertVisionProbeScope(int $tenantId,int $userId,array $params,bool $tenantAdmin): void
    {
        if($tenantId<=0||$userId!==0||!$tenantAdmin||($params['action_code']??'')!=='decoration_capability_probe'
            ||($params['business_table']??'')!=='decoration_vision_probe'||empty($params['reference_images'])
            ||empty($params['_disable_model_fallback'])||empty($params['_disable_transient_retry'])||empty($params['_disable_compatibility_retry'])
            ||\app\common\service\open_platform\OpenCallContext::active())throw new \InvalidArgumentException('视觉能力探测身份或调用范围无效');
        self::visionProbeParams($tenantId,(array)($params['model_selection']??[]),(string)($params['content']??''),(array)$params['reference_images']);
    }

    private static function assertVisionProbeModel(array $selection,array $model): void
    {
        if((string)($selection['id']??'')!==(string)$model['id'])throw new \InvalidArgumentException('视觉探测模型身份不一致');
        if(isset($selection['product_id'])&&(int)$selection['product_id']!==(int)$model['id'])throw new \InvalidArgumentException('视觉探测产品身份不一致');
        $skus=array_filter(array_map('intval',[$model['market_sku_id']??0,$model['market_input_sku_id']??0,$model['market_output_sku_id']??0]));
        foreach(['market_sku_id','sku_id','market_input_sku_id'] as $key)if(array_key_exists($key,$selection)&&(!is_scalar($selection[$key])||!preg_match('/^[1-9][0-9]*$/D',(string)$selection[$key])||!in_array((int)$selection[$key],$skus,true)))throw new \InvalidArgumentException('视觉探测规格已变化或不可用');
    }

    private static function preserveUncertainSubmission(bool $tenantAdmin,string $action,array $params,string $message,bool $operatorProbe=false): bool
    {
        if ((($params['source_app_code'] ?? '') === 'aigc_story_commerce' && !empty($params['_story_commerce_preserve_uncertain'])) || (($params['source_app_code'] ?? '') === 'aigc_store_visit' && !empty($params['_store_visit_preserve_uncertain']))) {
            return \app\common\service\ai\MarketVideoSubmissionService::ambiguous($message);
        }
        if (in_array($params['source_app_code'] ?? '', ['aigc_product_video', 'aigc_sale_video', 'aigc_video_replication'], true) && !empty($params['_product_video_preserve_uncertain'])) {
            return \app\common\service\ai\MarketVideoSubmissionService::ambiguous($message);
        }
        return $tenantAdmin&&($action==='decoration_agent_text'||$operatorProbe)
            &&!empty($params['_decoration_preserve_uncertain'])
            &&preg_match('/timeout|timed out|超时|cURL|connection|reset|empty response|无效响应/i',$message)===1;
    }

    /**
     * @param array<string, mixed> $params content, system_prompt, model_selection, action_code
     * @return array<string, mixed>
     */
    public static function generate(int $tenantId, int $userId, array $params, ?callable $onEvent = null, bool $tenantAdminConsumption = false, ?array $operatorCapabilityProbe = null, ?TextModelExecutionPolicy $executionPolicy = null, ?callable $beforeReconnect = null, ?callable $beforeAdmission = null): array
    {
        // Server-only argument for tenant-admin authoring tools; never read from params.
        if ($tenantAdminConsumption && ($tenantId <= 0 || $userId !== 0)) throw new Exception('租户后台调用身份无效');
        $content = trim((string)($params['content'] ?? ''));
        if ($content === '') {
            throw new Exception('请输入文本内容');
        }
        $resultValidator=$params['_result_validator']??null;
        if ($resultValidator!==null && !is_callable($resultValidator)) throw new Exception('文本结果校验器无效');
        $referenceImages = array_values(array_filter(array_map('strval', (array)($params['reference_images'] ?? []))));
        $messages = self::normalizeMessages($content, $referenceImages, $params['messages'] ?? [], !empty($params['_agent_tool_history']));
        $hasVideo = false;
        foreach ($messages as $message) foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $part)
            if (in_array($part['type'] ?? '', ['video_url','input_video'], true)) $hasVideo = true;
        $requiresVision = $referenceImages !== [] || !empty($params['requires_vision']);
        if ($operatorCapabilityProbe !== null) {
            self::assertVisionProbeScope($tenantId,$userId,$params,$tenantAdminConsumption);
            if(($params['model_selection']??null)!==$operatorCapabilityProbe)throw new \InvalidArgumentException('视觉探测模型身份不一致');
        }
        // Only the separate server-side operator method supplies this sixth argument.
        // Client request fields cannot opt out of ordinary capability resolution.
        $model = $operatorCapabilityProbe !== null ? self::resolveModel($tenantId,$operatorCapabilityProbe,false) : (\app\common\service\open_platform\OpenCallContext::textModel() ?? (!empty($params['_disable_model_fallback'])
            ? self::resolveModel($tenantId, $params['model_selection'] ?? $params['model_id'] ?? '', $requiresVision)
            : self::resolveRoutedModel($tenantId, $params['model_selection'] ?? $params['model_id'] ?? '', $requiresVision)));
        if($operatorCapabilityProbe!==null)self::assertVisionProbeModel($operatorCapabilityProbe,$model);
        if ($hasVideo && !in_array((string)$model['id'], array_column(self::mediaOptions($tenantId, true), 'id'), true)) throw new Exception('所选模型不支持视频理解，请选择视频分析模型');
        if ($hasVideo && !in_array(self::protocolForModel($model), ['openai_chat','openai_responses'], true)) throw new Exception('该视频模型的输入协议尚未接入');
        if ($hasVideo) $params['_disable_model_fallback'] = true;
        if ($executionPolicy !== null) $executionPolicy->assertModel($model, (string)($params['source_app_code'] ?? ''));
        if ($tenantAdminConsumption) {
            // Persist zero retail price so delayed usage settlement has the same payer.
            $model['input']['tenant_price'] = 0;
            $model['output']['tenant_price'] = 0;
            $model['input']['cached_tenant_price'] = 0;
        }
        if ($executionPolicy !== null) $executionPolicy->prepareReceipt();
        $action = (string)($params['action_code'] ?? $params['source_type'] ?? 'text_generate');
        $appCode = self::safeCode((string)($params['source_app_code'] ?? $params['app_code'] ?? 'aigc_short_drama'), 'aigc_short_drama');
        $modelConfig = self::modelConfig($params);
        $maxTokens = self::resolveMaxTokens($model, $modelConfig, !empty($params['_use_provider_output_budget']));
        $maxTokens = self::shortDramaK3MaxTokens($model, $params, $appCode, $maxTokens, $messages, (string)($params['system_prompt'] ?? ''));
        $generationParams = self::generationParams($model, $modelConfig);
        $generationParams = self::proposalParams($model, $params, $generationParams);
        $generationParams = self::shortDramaK3Params($model, $params, $appCode, $generationParams);
        if (!empty($params['_strict_output_budget']) && in_array($params['source_app_code'] ?? '', ['aigc_ppt','aigc_llm'], true)) {
            // Keep the explicit application output ceiling authoritative over market metadata aliases.
            $generationParams = array_diff_key($generationParams, self::OUTPUT_TOKEN_PARAMS);
        }
        if($executionPolicy!==null)$generationParams=$executionPolicy->generationParams($model,$generationParams);
        // Neuron's canonical history does not carry signed thinking blocks.
        // Do not enable a mode whose tool continuation we cannot faithfully replay.
        if (!empty($params['_agent_tool_history']) && self::protocolForModel($model) === 'anthropic_messages') {
            $generationParams['thinking'] = ['type' => 'disabled'];
        }
        if (!empty($params['_agent_tool_history']) && self::protocolForModel($model) === 'openai_responses') {
            $generationParams['store'] = false;
            if ($onEvent instanceof ModelToolObserver && $onEvent->isTerminalDecision()) {
                unset($generationParams['include']);
                // The decoder can authorize exactly one completed action.
                if (!empty($params['tools'])) $generationParams['parallel_tool_calls']=false;
            } else {
                $generationParams['include'] = ['reasoning.encrypted_content'];
            }
            unset($generationParams['previous_response_id'], $generationParams['conversation']);
        }
        // Agent runtimes may supply OpenAI-compatible function schemas. These
        // are capability metadata, not provider credentials, and must reach
        // the selected market text channel unchanged.
        foreach (['tools', 'tool_choice', 'response_format'] as $key) {
            if (array_key_exists($key, $params) && $params[$key] !== null && $params[$key] !== '') {
                $generationParams[$key] = $params[$key];
            }
        }
        $businessTable = self::safeCode((string)($params['business_table'] ?? ($appCode === 'aigc_canvas' ? 'aigc_canvas_run' : 'aigc_short_drama_script_task')), $appCode === 'aigc_canvas' ? 'aigc_canvas_run' : 'aigc_short_drama_script_task');
        $businessId = (int)($params['business_id'] ?? 0);
        $homeAgent = in_array($appCode, ['aigc_llm', 'aigc_canvas'], true) && $businessTable === 'aigc_llm_agent_run';
        // Check both payers for every text entry before creating a task or calling upstream.
        // Actual token quantities still come only from the provider receipt.
        self::assertCanStartTextGeneration($tenantId, $userId, $model);
        if ($homeAgent) {
            \app\common\service\app\aigc_llm\agent\AgentTextReceipt::prepare();
        }
        $requestSummary = [
            'content_length' => array_sum(array_map(static fn(array $message): int => self::messageContentLength($message['content'] ?? ''), $messages)),
            'message_count' => count($messages),
            'system_prompt_length' => mb_strlen((string)($params['system_prompt'] ?? ''), 'UTF-8'),
            'reference_image_count' => count($referenceImages),
            'model_code' => $model['model_code'],
            'generation_params' => $maxTokens === null
                ? array_diff_key($generationParams, self::OUTPUT_TOKEN_PARAMS)
                : $generationParams + ['max_tokens' => $maxTokens],
        ];
        // A random local correlation ID only. No prompts, provider
        // credentials or recovery payloads enter the task summary.
        if ($homeAgent && $appCode==='aigc_llm' && $action==='agent_chat'
            && is_string($params['_agent_decision_id'] ?? null)
            && preg_match('/^[a-f0-9]{32}$/D', $params['_agent_decision_id'])) {
            $requestSummary['agent_decision_id'] = $params['_agent_decision_id'];
        }
        if ($homeAgent && is_array($params['_agent_reading_source'] ?? null)) {
            $requestSummary['agent_reading_source'] = array_intersect_key($params['_agent_reading_source'], array_flip(['file_id','offset','end','unit','text_offset']));
        }
        // Token SKU amounts must come from the upstream usage record. Showing a
        // locally guessed total or reserving max_tokens makes the price wrong.
        $reserve = self::quote($model, 0, 0);
        if ($beforeAdmission!==null && !$homeAgent) throw new \LogicException('Unexpected text admission callback');
        $context = self::createConsumption($tenantId, $userId, $model, $action, $requestSummary, $reserve, (int)($params['parent_app_task_id'] ?? 0), $appCode, $businessTable, $businessId, $beforeAdmission);
        $openTextCall = \app\common\service\open_platform\OpenCallContext::id() !== '';
        $result = null;
        $usage = [];
        $started = microtime(true);
        $requestTimeout = self::resolveRequestTimeout($params);
        try {
            if ($onEvent) $onEvent('app_task', [
                'app_task_id' => (int)$context['appTask']['id'],
                'consumption_id' => (int)$context['consumption']['id'],
            ]);
            self::event((int)$context['consumption']['id'], 'submit', 'running', ['model_code' => $model['model_code']]);
            $compatibilityAttempts = 0;
            $transportOptions = self::initialTransportOptions($model,$params,$tenantAdminConsumption,$operatorCapabilityProbe!==null);
            $ownsRecovery = $homeAgent && $beforeReconnect !== null && !$openTextCall && $executionPolicy === null;
            if ($ownsRecovery) $transportOptions['protect_agent_dispatch'] = true;
            while (true) {
                try {
                    $result = self::request($model, $messages, (string)($params['system_prompt'] ?? ''), $maxTokens, $generationParams, $onEvent, $requestTimeout, $transportOptions);
                    if ($executionPolicy !== null) {
                        try {$executionPolicy->recordReceipt($context['consumption']->toArray(),$context['appTask']->toArray(),$result,true);}
                        catch (\Throwable $receiptError) {
                            $usage=self::normalizeUsage((array)($result['usage']??[]));
                            try {self::deferSettlement($context,$result,$usage,$receiptError);} catch(\Throwable $ignored) {}
                            throw new TextSettlementPending((int)$context['consumption']['id'],$result,$usage,$receiptError);
                        }
                    }
                    if ($homeAgent) {
                        try { \app\common\service\app\aigc_llm\agent\AgentTextReceipt::record($context['consumption']->toArray(), $context['appTask']->toArray(), $result, true); }
                        catch (\Throwable $receiptError) {
                            // A response already exists. Never reinterpret persistence failure as provider rejection.
                            $usage = self::normalizeUsage((array)($result['usage'] ?? []));
                            try { self::deferSettlement($context, $result, $usage, $receiptError); }
                            catch (\Throwable $persistError) { Log::error('Agent receipt review write failed: '.get_class($persistError)); }
                            throw new TextSettlementPending((int)$context['consumption']['id'], $result, $usage, $receiptError);
                        }
                    }
                    if (empty($params['_agent_tool_history'])) unset($result['_responses_output']);
                    if ($openTextCall) {
                        $usage = self::normalizeUsage((array)($result['usage'] ?? []));
                        \app\common\service\open_platform\OpenTextLifecycle::recordResult($context, $result, $usage);
                    }
                    if($executionPolicy!==null&&($result['content_source']??'content')!=='content'){
                        $usage=self::normalizeUsage((array)($result['usage']??[]));
                        $error=new \RuntimeException('模型未返回最终正文，请调整思考模式后重新生成');
                        self::deferSettlement($context,$result,$usage,$error,true);
                        throw new TextSettlementPending((int)$context['consumption']['id'],$result,$usage,$error,$error->getMessage());
                    }
                    if (!empty($params['_require_final_content']) && ($result['content_source'] ?? 'content') !== 'content') {
                        throw new Exception('文本模型未返回最终正文，请检查模型输出配置后重试');
                    }
                    if ($resultValidator!==null) self::validateStructuredResult($context,$result,$resultValidator);
                    break;
                } catch (\Throwable $initialError) {
                    if ($initialError instanceof TextSettlementPending) throw $initialError;
                    // Only the worker can opt in, and only before any request
                    // bytes went out. Never leave this receipt or switch model.
                    if ($ownsRecovery) {
                        if ($result !== null || !MarketTextFailurePolicy::canReconnect($initialError, $compatibilityAttempts)) throw $initialError;
                        usleep(250000);
                        if (!$beforeReconnect()) throw $initialError;
                        ++$compatibilityAttempts;
                        self::event((int)$context['consumption']['id'], 'retry', 'running', ['reason'=>'transport_not_sent']);
                        continue;
                    }
                    if ($initialError instanceof MarketTextModelProviderException && ($initialError->partialResult !== null || $initialError->gatewayRefunded)) throw $initialError;
                    if ($openTextCall || !empty($params['_agent_tool_history']) || !empty($params['_disable_compatibility_retry'])) throw $initialError;
                    $retry = self::compatibleGenerationParams($initialError->getMessage(), $generationParams);
                    if ($retry === null) {
                        $retry = self::compatibleTransportOptions($initialError->getMessage(), $transportOptions);
                    }
                    if ($retry === null && empty($params['_disable_transient_retry']) && self::isTransientProviderFailure($initialError->getMessage())) {
                        $retry = [
                            'params' => $generationParams,
                            'reason' => 'provider_temporarily_unavailable',
                            'removed_params' => [],
                            'temperature' => null,
                        ];
                    }
                    if ($retry === null || $compatibilityAttempts >= self::MAX_COMPATIBILITY_ATTEMPTS) {
                        throw $initialError;
                    }
                    if (isset($retry['transport']) && is_array($retry['transport'])) {
                        $transportOptions = $retry['transport'];
                    } else {
                        $generationParams = $retry['params'];
                    }
                    $compatibilityAttempts++;
                    self::event((int)$context['consumption']['id'], 'retry', 'running', [
                        'reason' => $retry['reason'],
                        'removed_params' => $retry['removed_params'],
                        'temperature' => $retry['temperature'],
                    ]);
                    if ($retry['reason'] === 'provider_temporarily_unavailable') {
                        usleep($compatibilityAttempts * 500000);
                    }
                }
            }
            $usage = self::normalizeUsage((array)($result['usage'] ?? []));
            $canSettle = self::canSettleUsage($model, $usage);
            if ($canSettle && (int)$usage['prompt_tokens'] <= 0 && (int)$usage['completion_tokens'] <= 0) {
                $usage['prompt_tokens'] = (int)$usage['total_tokens'];
            }
            $actual = self::quote($model, $canSettle ? (int)$usage['prompt_tokens'] : 0, $canSettle ? (int)$usage['completion_tokens'] : 0, $canSettle ? (int)($usage['cached_input_tokens'] ?? 0) : 0);
            try {
                self::settle($context, $actual, $usage, $result, (int)round((microtime(true) - $started) * 1000));
            } catch (\Throwable $settlementError) {
                if (!$openTextCall) {
                    try{self::deferSettlement($context,$result,$usage,$settlementError);}
                    catch(\Throwable $persistError){Log::error('Text settlement evidence write failed for consumption '.$context['consumption']['id'].': '.get_class($persistError));}
                    throw new TextSettlementPending((int)$context['consumption']['id'],$result,$usage,$settlementError);
                }
                \app\common\service\open_platform\OpenTextLifecycle::defer($context, $result, $usage, $settlementError);
            }
            $billingStatus = (string)AiConsumptionLog::where('id', (int)$context['consumption']['id'])->value('billing_status');
            return array_replace($result, [
                'effective_max_tokens' => $maxTokens ?? 0,
                'model_code' => $model['model_code'],
                'model_name' => $model['name'],
                'channel_code' => $model['channel_code'],
                'provider' => 'power_market',
                'app_task_id' => (int)$context['appTask']['id'],
                'consumption_id' => (int)$context['consumption']['id'],
                'billing' => ['billing_status' => $billingStatus] + $actual,
                'usage' => $usage,
            ]);
        } catch (\Throwable $e) {
            if($e instanceof TextSettlementPending)throw $e;
            if ($e instanceof MarketTextModelProviderException && $e->gatewayRefunded) {
                self::fail($context, $e->getMessage(), $e->protocolCode);
                throw $e;
            }
            if ($e instanceof MarketTextModelProviderException && $e->partialResult !== null) {
                $result = $e->partialResult;
                if(!$openTextCall&&MarketTextFailurePolicy::preGenerationRejection($result)){
                    MarketTextUsageReview::resolveNativeRejection($tenantId,$userId,(int)$context['consumption']['id'],$result,true);
                    throw new MarketTextModelProviderException('所选模型暂不可用，本次未生成且不收费，请切换模型',false);
                }
                if($executionPolicy!==null){try{$executionPolicy->recordReceipt($context['consumption']->toArray(),$context['appTask']->toArray(),$result,false);}catch(\Throwable $ignored){}}
                if ($homeAgent) {
                    try { \app\common\service\app\aigc_llm\agent\AgentTextReceipt::record($context['consumption']->toArray(), $context['appTask']->toArray(), $result, false); }
                    catch (\Throwable $receiptError) { Log::error('Agent partial text receipt failed for consumption '.$context['consumption']['id'].': '.get_class($receiptError)); }
                }
                $usage = self::normalizeUsage((array)$result['usage']) + ['usage_complete' => false];
                if ($openTextCall) {
                    \app\common\service\open_platform\OpenTextLifecycle::defer($context, $result, $usage, $e);
                    throw $e;
                }
                self::deferSettlement($context, $result, $usage, $e, true);
                throw new TextSettlementPending((int)$context['consumption']['id'], $result, $usage, $e, '模型回复未完整结束，已保留收到的内容；费用待核对，未执行本轮工具，请勿重复提交');
            }
            if ($homeAgent && $result !== null) {
                $usage = self::normalizeUsage((array)($result['usage'] ?? []));
                try { self::deferSettlement($context, $result, $usage, $e); }
                catch (\Throwable $persistError) { Log::error('Agent result review write failed: '.get_class($persistError)); }
                throw new TextSettlementPending((int)$context['consumption']['id'], $result, $usage, $e);
            }
            if ($e instanceof MarketTextModelProviderException && $e->transportInfo !== []) {
                self::event((int)$context['consumption']['id'], 'transport_failed', 'failed', $e->transportInfo);
                if ($appCode === 'aigc_short_drama' && !$e->requestNotSent()) {
                    AiConsumptionLog::where('id', (int)$context['consumption']['id'])->update(['run_status'=>'pending_confirmation',
                        'error_code'=>'submission_uncertain','error_message'=>$e->getMessage(),'update_time'=>time()]);
                    throw $e;
                }
            }
            if ($openTextCall && !\app\common\service\open_platform\OpenTextLifecycle::rejectionConfirmed()) {
                \app\common\service\open_platform\OpenTextLifecycle::defer($context, $result, $usage, $e);
                throw $e;
            }
            if (self::preserveUncertainSubmission($tenantAdminConsumption,$action,$params,$e->getMessage(),$operatorCapabilityProbe!==null)) {
                AiConsumptionLog::where('id', (int)$context['consumption']['id'])->update(['run_status'=>'pending_confirmation','error_code'=>'submission_uncertain','error_message'=>$e->getMessage(),'update_time'=>time()]);
                throw $e;
            }
            if ($executionPolicy !== null && $executionPolicy->preserveUncertain($e->getMessage())) {
                AiConsumptionLog::where('id', (int)$context['consumption']['id'])->update(['run_status'=>'pending_confirmation','error_code'=>'submission_uncertain','error_message'=>$e->getMessage(),'update_time'=>time()]);
                throw $e;
            }
            self::fail($context, $e->getMessage(), 'provider_error');
            $fallback = self::fallbackModel($tenantId, $model, $requiresVision, (array)($params['_market_model_fallback_ids'] ?? []));
            if (empty($params['_disable_model_fallback']) && $fallback !== null && self::isExplicitModelUnavailable($e->getMessage())) {
                // This response proves the selected model was never accepted.
                // The failed consumption has already been settled/refunded above,
                // so a new task for an enabled compatible model cannot duplicate
                // a paid Provider request. Never apply this path to timeouts.
                $params['model_selection'] = (string)$fallback['id'];
                $params['_market_model_fallback_ids'] = array_values(array_unique(array_merge(
                    array_map('strval', (array)($params['_market_model_fallback_ids'] ?? [])),
                    [(string)$model['id']]
                )));
                return self::generate($tenantId, $userId, $params, $onEvent, $tenantAdminConsumption);
            }
            throw $e instanceof Exception ? $e : new Exception('文本模型调用失败，请稍后重试');
        }
    }

    /**
     * Uploaded images must never be sent to a text-only model. If a saved
     * preference becomes incompatible, silently use the tenant's first enabled
     * vision model rather than asking the browser to understand model routing.
     *
     * @return array<string,mixed>
     */
    private static function routeModel(int $tenantId, $selection, bool $requiresVision): array
    {
        if (!$requiresVision) return self::resolveModel($tenantId, $selection, false);
        try {
            return self::resolveModel($tenantId, $selection, true);
        } catch (Exception) {
            $options=self::options($tenantId,true);
            if ($options===[]) throw new Exception('暂无可用的视觉文本模型');
            return $options[0];
        }
    }

    /** @param array<int,mixed> $excluded */
    private static function fallbackModel(int $tenantId, array $current, bool $requiresVision, array $excluded): ?array
    {
        $excluded=array_values(array_unique(array_filter(array_map('strval',$excluded))));
        $currentId=(string)($current['id']??'');
        if ($currentId!=='') $excluded[]=$currentId;
        if (count($excluded)>self::MAX_MODEL_FALLBACK_ATTEMPTS) return null;
        foreach (self::options($tenantId,$requiresVision) as $candidate) {
            if (!in_array((string)($candidate['id']??''),$excluded,true)) return $candidate;
        }
        return null;
    }

    private static function isExplicitModelUnavailable(string $message): bool
    {
        $message=strtolower(trim($message));
        foreach (['model_not_found','model not found','invalid_model','invalid model','unsupported_model','unsupported model','model unavailable','模型不存在','模型不可用','模型已下架'] as $needle) {
            if (str_contains($message,$needle)) return true;
        }
        return false;
    }

    public static function bindBusinessTask(int $appTaskId, string $table, int $businessId): void
    {
        if ($appTaskId > 0) {
            AiAppTask::where('id', $appTaskId)->update(['business_table' => $table, 'business_id' => $businessId, 'update_time' => time()]);
        }
    }

    /**
     * Releases reservations for an abandoned business task. This is idempotent
     * so stale-task recovery and a late provider failure cannot refund twice.
     */
    public static function failAppTask(int $appTaskId, string $message, string $code = 'abandoned'): void
    {
        if ($appTaskId <= 0) {
            return;
        }
        Db::transaction(function () use ($appTaskId, $message, $code) {
            $task = AiAppTask::lock(true)->findOrEmpty($appTaskId);
            if ($task->isEmpty()) {
                return;
            }
            if(in_array((string)$task['status'],['success','failed','canceled','cancelled'],true))return;
            $logs = AiConsumptionLog::where('app_task_id', $appTaskId)->lock(true)->select();
            foreach ($logs as $consumption) {
                if ((string)$consumption['billing_status'] !== 'reserved') {
                    continue;
                }
                PointService::releaseReservedBusinessAmountsInCurrentTransaction(
                    (int)$consumption['tenant_id'],
                    (int)$consumption['user_id'],
                    (float)$consumption['reserved_tenant_cost'],
                    (float)$consumption['reserved_user_price'],
                    (string)$consumption['consume_no'] . '-release',
                    '文本模型任务中断退回',
                    self::extra($task, $consumption, 'refunded')
                );
                $now = time();
                $consumption->save([
                    'run_status' => 'failed',
                    'billing_status' => 'refunded',
                    'error_code' => $code,
                    'error_message' => mb_substr($message, 0, 1000),
                    'finish_time' => $now,
                    'update_time' => $now,
                ]);
                self::event((int)$consumption['id'], 'refund', 'success', ['reason' => $message]);
            }
            $now = time();
            $task->save([
                'status' => 'failed',
                'progress' => 100,
                'result_summary' => ['error' => mb_substr($message, 0, 500)],
                'finish_time' => $now,
                'update_time' => $now,
            ]);
        });
    }

    /**
     * A browser connection can disappear after the provider has already sent a
     * complete response. When the business task recovers that response from its
     * stream snapshot, settle the still-reserved market consumption exactly once.
     */
    public static function settleRecoveredAppTask(int $appTaskId, string $content, string $providerRequestId = ''): void
    {
        if ($appTaskId <= 0 || trim($content) === '') {
            return;
        }
        Db::transaction(function () use ($appTaskId, $content, $providerRequestId) {
            $task = AiAppTask::lock(true)->findOrEmpty($appTaskId);
            if ($task->isEmpty()) {
                return;
            }
            $tenantTotal = 0.0;
            $userTotal = 0.0;
            $settledAny = false;
            foreach (AiConsumptionLog::where('app_task_id', $appTaskId)->lock(true)->select() as $consumption) {
                if (!in_array((string)$consumption['billing_status'], ['reserved', 'pending_usage'], true)) {
                    continue;
                }
                $usage = [
                    'prompt_tokens' => 0,
                    'completion_tokens' => 0,
                    'total_tokens' => 0,
                    'settlement_basis' => 'awaiting_actual_usage',
                ];
                $now = time();
                $consumption->save([
                    'upstream_request_id' => $providerRequestId ?: (string)$consumption['upstream_request_id'],
                    'run_status' => 'success',
                    'billing_status' => 'pending_usage',
                    'usage_snapshot' => $usage,
                    'response_summary' => ['output_length' => mb_strlen($content, 'UTF-8'), 'recovered_from_stream' => true],
                    'finish_time' => $now,
                    'update_time' => $now,
                ]);
                $settledAny = true;
                self::event((int)$consumption['id'], 'await_usage', 'pending', $usage);
            }
            if (!$settledAny) {
                return;
            }
            $now = time();
            $task->save([
                'status' => 'success',
                'progress' => 100,
                'actual_tenant_cost' => (float)$task['actual_tenant_cost'] + $tenantTotal,
                'actual_user_price' => (float)$task['actual_user_price'] + $userTotal,
                'finish_time' => $now,
                'update_time' => $now,
            ]);
        });
    }

    /** Reuse a durable provider receipt; this method performs no upstream request. */
    public static function settleCopywritingReceipt(int $tenantId,int $userId,int $consumptionId,array $receipt): string
    {
        return Db::transaction(function()use($tenantId,$userId,$consumptionId,$receipt){
            $c=AiConsumptionLog::where(['id'=>$consumptionId,'tenant_id'=>$tenantId,'user_id'=>$userId,'app_code'=>'aigc_copywriting'])->lock(true)->find();
            if(!$c)throw new \InvalidArgumentException('文案消费记录不存在');
            $task=AiAppTask::where(['id'=>$c['app_task_id'],'tenant_id'=>$tenantId,'user_id'=>$userId,'app_code'=>'aigc_copywriting','business_table'=>'aigc_copywriting_task'])->lock(true)->find();
            if(!$task||(int)$task['business_id']!==(int)$receipt['task_id']||(int)$receipt['consumption_id']!==$consumptionId)throw new \InvalidArgumentException('文案回执任务不匹配');
            if(in_array((string)$c['billing_status'],['settled','refunded'],true))return (string)$c['billing_status'];
            if(empty($receipt['complete']))return 'pending_usage';
            $result=$receipt['result'];$usage=self::normalizeUsage((array)($result['usage']??[]));$snapshot=(array)$c['price_snapshot'];
            if(!self::canSettleUsageFromSnapshot($snapshot,$usage))return 'pending_usage';
            if((int)$usage['prompt_tokens']<=0&&(int)$usage['completion_tokens']<=0)$usage['prompt_tokens']=(int)$usage['total_tokens'];
            if((string)$c['billing_status']==='settlement_failed')$c->save(['billing_status'=>'pending_usage']);
            $actual=self::quote($snapshot,(int)$usage['prompt_tokens'],(int)$usage['completion_tokens'],(int)($usage['cached_input_tokens']??0));
            self::settle(['consumption'=>$c,'appTask'=>$task],$actual,$usage,$result,0);
            return (string)AiConsumptionLog::where('id',$consumptionId)->value('billing_status');
        });
    }

    /** @return array<string, mixed> */
    private static function group(int $tenantId, string $key, string $label, bool $vision): array
    {
        $options = MarketHealth::attachOptions(self::options($tenantId, $vision));
        return [
            'key' => $key,
            'label' => $label,
            'app_code' => self::APP_CODE,
            'type' => 'llm',
            'description' => $vision ? '支持参考图理解与中文描述生成' : '通过算力市场文本模型生成剧本与分镜',
            'options' => $options,
            'default' => (string)($options[0]['id'] ?? ''),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private static function options(int $tenantId, bool $vision): array
    {
        return MarketCatalogReadScope::run(static fn(): array => MarketCatalogReadScope::remember('text:' . $tenantId . ':' . (int)$vision, static fn(): array => self::buildOptions($tenantId, $vision)));
    }

    private static function buildOptions(int $tenantId, bool $vision): array
    {
        $products = PowerMarketProduct::where(['resource_type' => PowerMarketService::TYPE_MODEL, 'model_type' => 'text', 'status' => 1])
            ->order(['update_time' => 'desc', 'id' => 'desc'])->select()->toArray();
        $products = TenantModelPolicyService::filterProducts($tenantId, $products);
        TenantPowerMarketService::applyProductDisplays($tenantId, $products);
        $catalogueSkus = MarketCatalogSkuReader::forProducts($tenantId, array_column($products, 'id'));
        $options = [];
        foreach ($products as $product) {
            $snapshot = self::arrayValue($product['source_payload'] ?? []);
            if ($vision && !self::supportsVision($snapshot, $product)) {
                continue;
            }
            $prices = self::formatMarketPrices($catalogueSkus[(int)$product['id']]['available'] ?? [], $tenantId);
            if ($prices === []) {
                continue;
            }
            $meta = MarketModelCapabilities::applyMetadata($product, (array)($snapshot['market_metadata'] ?? []));
            $capacity = TextModelCapacity::metadata(array_replace($meta, ['model_code' => (string)$product['upstream_model_code']]));
            $protocols = self::protocolList($meta['protocols'] ?? []);
            $options[] = [
                ...MarketModelSource::product($product),
                'id' => (string)$product['id'],
                'product_id' => (int)$product['id'],
                'resource_type' => PowerMarketService::TYPE_MODEL,
                'model_type' => 'text',
                'category_code' => 'text',
                'category_name' => '文本生成',
                'name' => (string)$product['name'],
                'description' => (string)$product['description'],
                'display_icon' => (string)($product['display_icon'] ?? ''),
                'model_code' => (string)$product['upstream_model_code'],
                'channel_code' => (string)$product['upstream_channel_code'],
                'provider_model' => (string)$product['upstream_model_code'],
                'protocol' => self::protocol((string)($meta['protocol'] ?? ''), $protocols, (string)$product['upstream_model_code']),
                'protocols' => $protocols,
                'max_tokens' => max(0, (int)($meta['max_tokens'] ?? 0)),
                'max_output_tokens' => $capacity['max_output_tokens'],
                'context_window' => $capacity['context_window'],
                'max_input_tokens' => $capacity['max_input_tokens'],
                'default_params' => self::arrayValue($meta['default_params'] ?? []),
                'params_schema' => self::arrayValue($meta['params_schema'] ?? []),
                'capabilities' => array_replace(self::arrayValue($meta['capabilities'] ?? []), PowerMarketService::capability($product)),
                'capability_profile' => MarketModelCapabilities::profile($product),
                'developer_doc_slug' => (string)($meta['developer_doc_slug'] ?? ''),
                'api_doc' => (string)($meta['api_doc'] ?? ''),
                'supports_vision' => self::supportsVision($snapshot, $product),
                'input' => $prices['input'],
                'output' => $prices['output'],
                'market_product_id' => (int)$product['id'],
                'market_sku_id' => (int)$prices['input']['sku_id'],
                'sku_id' => (int)$prices['input']['sku_id'],
                'market_input_sku_id' => (int)$prices['input']['sku_id'],
                'market_output_sku_id' => (int)$prices['output']['sku_id'],
                'market_input_sku_key' => (string)$prices['input']['sku_key'],
                'market_output_sku_key' => (string)$prices['output']['sku_key'],
                'price_source' => 'power_market_text_model',
                'billing_unit' => 'token',
                'billing_unit_size' => max(
                    MarketUsageSettlementService::unitSize($prices['input']),
                    MarketUsageSettlementService::unitSize($prices['output'])
                ),
                'settlement_mode' => 'actual_usage',
                'platform_unit_cost' => $prices['input']['platform_price'],
                'tenant_unit_price' => $prices['input']['tenant_price'],
                'platform_input_unit_cost' => $prices['input']['platform_price'],
                'platform_output_unit_cost' => $prices['output']['platform_price'],
                'tenant_input_unit_price' => $prices['input']['tenant_price'],
                'tenant_output_unit_price' => $prices['output']['tenant_price'],
                'enabled' => true,
                'sort' => (int)($product['id'] ?? 0),
            ];
        }
        return MarketModelSource::officialFirst($options);
    }

    /** @return array<string, array<string, mixed>> */
    private static function formatMarketPrices(array $markets, int $tenantId): array
    {
        $valid = [];
        foreach ($markets as $market) {
            $sku = $market['sku'];
            $rates = MarketFileQaTokenPricing::display($sku, $tenantId);
            if ($rates !== null) {
                if (!$rates['valid']) continue;
                $parts = [];
                foreach (['input','output'] as $side) $parts[$side] = [
                    'sku_id'=>(int)$sku['id'],'sku_key'=>(string)$sku['sku_key'],'usage_unit'=>'token',
                    'usage_unit_size'=>$rates['usage_unit_size'],'token_rate_side'=>$side,
                    'platform_price'=>(float)$rates['cost'][$side],'tenant_price'=>(float)$rates['sale'][$side],
                    'cached_platform_price'=>(float)$rates['cost']['cached_input'],'cached_tenant_price'=>(float)$rates['sale']['cached_input'],
                ];
                return $parts;
            }
            $valid[] = [
                'sku_id' => (int)$sku['id'], 'sku_key' => (string)$sku['sku_key'], 'usage_unit' => (string)$sku['usage_unit'], 'usage_unit_size' => MarketUsageSettlementService::unitSize($sku),
                'upstream_price' => (float)$sku['upstream_price'], 'platform_price' => (float)$sku['sale_points'],
                'tenant_price' => $market['tenant_price'],
            ];
        }
        if ($valid === []) return [];
        $input = $valid[0]; $output = $valid[0];
        foreach ($valid as $item) {
            $hint = strtolower($item['sku_key'] . ' ' . $item['usage_unit']);
            if (str_contains($hint, 'input') || str_contains($hint, 'prompt')) $input = $item;
            if (str_contains($hint, 'output') || str_contains($hint, 'completion')) $output = $item;
        }
        return compact('input', 'output');
    }

    private static function supportsVision(array $snapshot, array $product = []): bool
    {
        $product['source_payload'] = $snapshot;
        return !empty(PowerMarketService::capability($product)['supports_vision']);
    }

    public static function assertCanStartTextGeneration(int $tenantId, int $userId, array $model): void
    {
        try {
            PointService::assertCanConsumeAmounts($tenantId,$userId,
                max((float)$model['input']['platform_price'],(float)$model['output']['platform_price'])>0?0.01:0,
                max((float)$model['input']['tenant_price'],(float)$model['output']['tenant_price'])>0?0.01:0);
        } catch (\RuntimeException $e) {
            // The worker exposes admission errors; do not turn a shortage into an opaque retry message.
            throw new TextAdmissionRejected($e->getMessage(),0,$e);
        }
    }

    private static function quote(array $model, int $inputTokens, int $outputTokens, int $cachedTokens = 0): array
    {
        $input = (array)$model['input']; $output = (array)$model['output'];
        $cachedTokens = min($inputTokens, max(0, $cachedTokens));
        return [
            'tenant_cost_points' => self::points((($inputTokens-$cachedTokens) * (float)$input['platform_price'] + $cachedTokens * (float)($input['cached_platform_price'] ?? $input['platform_price'])) / MarketUsageSettlementService::unitSize($input) + $outputTokens * (float)$output['platform_price'] / MarketUsageSettlementService::unitSize($output)),
            'user_charge_points' => self::points((($inputTokens-$cachedTokens) * (float)$input['tenant_price'] + $cachedTokens * (float)($input['cached_tenant_price'] ?? $input['tenant_price'])) / MarketUsageSettlementService::unitSize($input) + $outputTokens * (float)$output['tenant_price'] / MarketUsageSettlementService::unitSize($output)),
            'prompt_tokens' => $inputTokens, 'completion_tokens' => $outputTokens,
        ];
    }

    /** @return array{app_task: AiAppTask, consumption: AiConsumptionLog} */
    private static function createConsumption(int $tenantId, int $userId, array $model, string $action, array $summary, array $reserve, int $parentTaskId, string $appCode, string $businessTable, int $businessId, ?callable $beforeAdmission = null): array
    {
        return Db::transaction(function () use ($tenantId, $userId, $model, $action, $summary, $reserve, $parentTaskId, $appCode, $businessTable, $businessId, $beforeAdmission) {
            // Server-owned only. Serialize late corrections with the creation
            // of the first receipt. No transport or provider work under lock.
            if ($beforeAdmission!==null) $beforeAdmission($businessId);
            $now = time();
            $appTask = $parentTaskId > 0 ? AiAppTask::lock(true)->findOrEmpty($parentTaskId) : AiAppTask::create([
                'task_no' => self::no('AT'), 'tenant_id' => $tenantId, 'user_id' => $userId, 'app_code' => $appCode,
                'action_code' => $action, 'business_table' => $businessTable, 'business_id' => $businessId,
                'parent_task_id' => 0, 'status' => 'running', 'progress' => 10, 'request_summary' => $summary, 'result_summary' => [],
                'estimated_tenant_cost' => $reserve['tenant_cost_points'], 'estimated_user_price' => $reserve['user_charge_points'],
                'actual_tenant_cost' => 0, 'actual_user_price' => 0, 'idempotency_key' => self::no('IK'), 'create_time' => $now, 'update_time' => $now, 'finish_time' => 0,
            ]);
            if ($appTask->isEmpty()) throw new Exception('应用任务不存在');
            $consumeNo = self::no('C');
            $consumption = AiConsumptionLog::create([
                'consume_no' => $consumeNo, 'app_task_id' => (int)$appTask['id'], 'tenant_id' => $tenantId, 'user_id' => $userId,
                'app_code' => $appCode, 'action_code' => $action, 'resource_type' => 'model', 'product_id' => (int)$model['product_id'],
                'sku_id' => (int)$model['input']['sku_id'], 'model_code' => (string)$model['model_code'], 'api_code' => (string)$model['channel_code'],
                'protocol' => (string)$model['protocol'], 'provider' => 'power_market', 'upstream_request_id' => '', 'upstream_task_id' => '',
                'quantity' => 0, 'usage_unit' => 'token', 'usage_snapshot' => ['settlement_basis' => 'awaiting_actual_usage'],
                'price_snapshot' => ['input' => $model['input'], 'output' => $model['output'], 'model_code' => $model['model_code'], 'usage_unit' => 'token', 'usage_unit_size' => (float)$model['billing_unit_size']],
                'request_summary' => $summary, 'response_summary' => [], 'run_status' => 'submitting', 'billing_status' => 'pending_usage',
                'reserved_tenant_cost' => 0, 'reserved_user_price' => 0,
                'actual_tenant_cost' => 0, 'actual_user_price' => 0, 'tenant_point_sn' => $consumeNo . '-reserve', 'user_point_sn' => $consumeNo . '-reserve',
                'error_code' => '', 'error_message' => '', 'refresh_requested_at' => 0, 'create_time' => $now, 'update_time' => $now, 'finish_time' => 0,
            ]);
            self::event((int)$consumption['id'], 'reserve', 'success', $reserve + ['settlement_mode' => 'actual_usage']);
            return compact('appTask', 'consumption');
        });
    }

    private static function settle(array $context, array $actual, array $usage, array $result, int $elapsed): void
    {
        Db::transaction(function () use ($context, $actual, $usage, $result, $elapsed) {
            $c = AiConsumptionLog::lock(true)->findOrEmpty((int)$context['consumption']['id']); if ($c->isEmpty() || $c['billing_status'] === 'settled') return;
            if(!in_array((string)$c['billing_status'],['pending_usage','reserved'],true))throw new Exception('该记录已终结或待人工核对，不能自动重新扣费');
            $task = AiAppTask::lock(true)->findOrEmpty((int)$c['app_task_id']); $now = time();
            $hasActualUsage = self::canSettleUsageFromSnapshot(self::arrayValue($c['price_snapshot'] ?? []), $usage);
            if ($hasActualUsage) {
                PointService::assertCanConsumeAmounts((int)$c['tenant_id'], (int)$c['user_id'], (float)$actual['tenant_cost_points'], (float)$actual['user_charge_points']);
                PointService::consumeBusinessAmountsInCurrentTransaction((int)$c['tenant_id'], (int)$c['user_id'], (float)$actual['tenant_cost_points'], (float)$actual['user_charge_points'], (string)$c['consume_no'], self::billingRemark((string)$c['app_code'], 'settled'), self::extra($task, $c, 'settled'));
            }
            $c->save([
                'upstream_request_id' => (string)($result['provider_request_id'] ?? ''),
                'upstream_task_id' => (string)($result['upstream_task_id'] ?? $c['upstream_task_id']),
                'run_status' => 'success',
                'billing_status' => $hasActualUsage ? 'settled' : 'pending_usage',
                'usage_snapshot' => $usage + ['settlement_basis' => $hasActualUsage ? 'actual_usage' : 'awaiting_actual_usage'],
                'response_summary' => ['output_length' => mb_strlen((string)($result['content'] ?? ''), 'UTF-8')]
                    + (isset($result['protocol_evidence']) ? ['protocol_evidence' => $result['protocol_evidence']] : []),
                'actual_tenant_cost' => $hasActualUsage ? $actual['tenant_cost_points'] : 0,
                'actual_user_price' => $hasActualUsage ? $actual['user_charge_points'] : 0,
                'tenant_point_sn' => $hasActualUsage ? (string)$c['consume_no'] : '',
                'user_point_sn' => $hasActualUsage ? (string)$c['consume_no'] : '',
                'finish_time' => $now,
                'update_time' => $now,
            ]);
            $task->save(['status' => 'success', 'progress' => 100, 'actual_tenant_cost' => (float)$task['actual_tenant_cost'] + ($hasActualUsage ? (float)$actual['tenant_cost_points'] : 0), 'actual_user_price' => (float)$task['actual_user_price'] + ($hasActualUsage ? (float)$actual['user_charge_points'] : 0), 'finish_time' => $now, 'update_time' => $now]);
            self::event((int)$c['id'], $hasActualUsage ? 'settle' : 'await_usage', $hasActualUsage ? 'success' : 'pending', $usage, $elapsed);
        });
    }

    /** Preserve trusted usage and the submit-time price snapshot for an explicit audit decision. */
    /** A completed paid reply failing local structure is not a provider rejection. */
    private static function validateStructuredResult(array $context,array $result,callable $validator):void
    {
        try{$validator($result);}
        catch(\Throwable $error){
            if(!in_array($error->getMessage(),['INVALID_AGENT_INTENT','INVALID_AGENT_INTAKE','INVALID_AGENT_ACTION','UNSUPPORTED_MODEL_RESPONSE'],true)
                || in_array($result['finish_reason']??'',['content_filter','refusal','safety'],true))throw $error;
            $usage=self::normalizeUsage((array)($result['usage']??[]));
            try{
                self::deferSettlement($context,$result,$usage,$error);
                $c=$context['consumption'];
                AiConsumptionEvent::create(['consumption_id'=>(int)$c['id'],'event_type'=>'validation_receipt','event_status'=>'pending','attempt_no'=>1,
                    'payload_summary'=>['reason'=>'structured_response_invalid','output_length'=>mb_strlen((string)($result['content']??''))],
                    'payload_ciphertext'=>\app\common\service\open_platform\OpenVault::seal(json_encode(['consumption_id'=>(int)$c['id'],'tenant_id'=>(int)$c['tenant_id'],'user_id'=>(int)$c['user_id'],'result'=>$result],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)),
                    'http_status'=>0,'elapsed_ms'=>0,'create_time'=>time()]);
            }catch(\Throwable $persistError){Log::error('Structured text receipt review persistence failed: '.get_class($persistError));}
            throw new TextSettlementPending((int)$context['consumption']['id'],$result,$usage,$error,'模型结构化回复已保留，费用待核对；未执行本轮操作');
        }
    }

    private static function deferSettlement(array $context,array $result,array $usage,\Throwable $error,bool $incomplete=false): void
    {
        Db::transaction(function()use($context,$result,$usage,$error,$incomplete){
            $c=AiConsumptionLog::lock(true)->findOrEmpty((int)$context['consumption']['id']);
            if($c->isEmpty()||!in_array((string)$c['billing_status'],['pending_usage','reserved'],true))return;
            $now=time();
            $c->save(['run_status'=>$incomplete?'failed':'success','billing_status'=>'settlement_failed','usage_snapshot'=>$usage+['settlement_basis'=>$incomplete?'awaiting_provider_receipt':'awaiting_settlement'],
                'upstream_request_id'=>(string)($result['provider_request_id']??$c['upstream_request_id']),
                'upstream_task_id'=>(string)($result['upstream_task_id']??$c['upstream_task_id']),
                'response_summary'=>['output_length'=>mb_strlen((string)($result['content']??''),'UTF-8')] + (isset($result['protocol_evidence']) ? ['protocol_evidence'=>$result['protocol_evidence']] : []),
                'error_code'=>$incomplete?'provider_stream_incomplete':'settlement_failed','error_message'=>$incomplete?'回复未完整结束，费用待核对':'结果已确认，费用结算待核对','finish_time'=>$now,'update_time'=>$now]);
            AiAppTask::where('id',$c['app_task_id'])->update(['status'=>$incomplete?'failed':'success','progress'=>100,'finish_time'=>$now,'update_time'=>$now]);
            AiConsumptionEvent::create(['consumption_id'=>(int)$c['id'],'event_type'=>'settlement_deferred','event_status'=>'failed','attempt_no'=>1,
                'payload_summary'=>['reason'=>$incomplete?'provider_stream_incomplete':'wallet_settlement_failed','error_type'=>get_class($error),
                    'protocol_diagnostic'=>(array)($result['protocol_diagnostic']??[])],
                'payload_ciphertext'=>\app\common\service\open_platform\OpenVault::seal(json_encode([
                    'consumption_id'=>(int)$c['id'],'tenant_id'=>(int)$c['tenant_id'],'user_id'=>(int)$c['user_id'],
                    'complete'=>!$incomplete,'result'=>$result,'usage'=>$usage,'error'=>$error->getMessage()],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)),
                'http_status'=>0,'elapsed_ms'=>0,'create_time'=>$now]);
        });
    }

    private static function fail(array $context, string $message, string $code): void
    {
        Db::transaction(function () use ($context, $message, $code) {
            $c = AiConsumptionLog::lock(true)->findOrEmpty((int)$context['consumption']['id']); if ($c->isEmpty() || !in_array((string)$c['billing_status'], ['reserved', 'pending_usage'], true)) return;
            $task = AiAppTask::lock(true)->findOrEmpty((int)$c['app_task_id']);
            PointService::releaseReservedBusinessAmountsInCurrentTransaction((int)$c['tenant_id'], (int)$c['user_id'], (float)$c['reserved_tenant_cost'], (float)$c['reserved_user_price'], (string)$c['consume_no'] . '-release', self::billingRemark((string)$c['app_code'], 'failed'), self::extra($task, $c, 'refunded'));
            $now = time(); $c->save(['run_status' => 'failed', 'billing_status' => 'refunded', 'error_code' => $code, 'error_message' => mb_substr($message, 0, 1000), 'finish_time' => $now, 'update_time' => $now]);
            $task->save(['status' => 'failed', 'progress' => 100, 'result_summary' => ['error' => mb_substr($message, 0, 500)], 'finish_time' => $now, 'update_time' => $now]); self::event((int)$c['id'], 'refund', 'success', ['reason' => $message]);
        });
    }

    /** @return array<string, mixed> */
    private static function request(array $model, array $messages, string $system, ?int $maxTokens, array $generationParams, ?callable $onEvent, int $requestTimeout, array $transportOptions = []): array
    {
        $source = UpdateSourceClient::getSource(); $base = self::sourceBaseUrl((string)($source['active_base_url'] ?? $source['base_url'] ?? '')); $key = (string)($source['active_api_key'] ?? $source['api_key'] ?? $source['license_key'] ?? '');
        $sslVerify = UpdateSourceClient::sslVerify($source);
        if ($base === '' || $key === '') throw new Exception('文本模型 API 暂不可用');
        $protocol = self::protocolForModel($model); $path = match ($protocol) { 'openai_responses' => '/api/v1/responses', 'anthropic_messages' => '/api/v1/messages', default => '/api/v1/chat/completions' };
        if ($messages === []) {
            throw new Exception('请输入文本内容');
        }
        $payload=self::transportPayload($protocol,$model,$messages,$system,$maxTokens,$generationParams,$transportOptions);
        return self::curl($base . $path, $key, $payload, $onEvent, $sslVerify, $requestTimeout,
            $protocol === 'openai_responses' && !empty($transportOptions['require_native_responses']),
            !empty($transportOptions['protect_agent_dispatch']));
    }

    private static function initialTransportOptions(array $model,array $params,bool $tenantAdminConsumption,bool $operatorCapabilityProbe=false): array
    {
        $decorationResponses=$tenantAdminConsumption
            && (($params['action_code']??'')==='decoration_agent_text'||$operatorCapabilityProbe)
            && !empty($params['_decoration_native_responses_transport'])
            && self::protocolForModel($model)==='openai_responses';
        // Local immutable SKU snapshots own billing for every caller. Native
        // text endpoints route by model/channel, including callers without retries.
        return ['include_market_context'=>false,'include_channel'=>true,'require_native_responses'=>$decorationResponses];
    }

    /** Routing stays on model/channel; local SKU snapshots never depend on the wire body. */
    private static function transportPayload(string $protocol,array $model,array $messages,string $system,?int $maxTokens,array $generationParams,array $transportOptions): array
    {
        $payload = self::requestPayload($protocol, $model, $messages, $system, $maxTokens, $generationParams);
        foreach (self::MARKET_CONTEXT_KEYS as $key) unset($payload[$key]);
        $channelCode = trim((string)($model['channel_code'] ?? ''));
        if (($transportOptions['include_channel'] ?? true) === true && $channelCode !== '') {
            $payload['channel'] = $channelCode;
        }
        // Do this last so neither a model default nor an application override
        // can disable SSE for a market text request.
        $payload['stream'] = true;
        return $payload;
    }

    /** Build the provider-specific request body without leaking protocol details to business apps. */
    private static function requestPayload(string $protocol, array $model, array $messages, string $system, ?int $maxTokens, array $generationParams): array
    {
        $options = self::protocolGenerationParams($protocol, $generationParams);
        if ($maxTokens === null) $options = array_diff_key($options, self::OUTPUT_TOKEN_PARAMS);
        $limitKey = $protocol === 'openai_responses' ? 'max_output_tokens' : 'max_tokens';
        $outputLimit = $maxTokens === null ? [] : [$limitKey => $maxTokens];
        if ($protocol === 'openai_responses') {
            return array_merge([
                'model' => $model['model_code'],
                'instructions' => $system,
                'input' => ResponsesMessagesAdapter::input($messages, (array)($options['text']['format'] ?? [])),
            ], $outputLimit, $options);
        }
        if ($protocol === 'anthropic_messages') {
            $payload = [
                'model' => $model['model_code'],
                'messages' => AnthropicMessagesAdapter::messages($messages),
            ] + $outputLimit;
            if ($system !== '') {
                $payload['system'] = $system;
            }
            return array_merge($payload, $options);
        }
        return array_merge([
            'model' => $model['model_code'],
            'messages' => array_merge($system === '' ? [] : [['role' => 'system', 'content' => $system]], $messages),
        ], $outputLimit, $options);
    }

    /** Remove or translate options which are not valid for the selected protocol. */
    private static function protocolGenerationParams(string $protocol, array $generationParams): array
    {
        if ($protocol === 'openai_responses') return ResponsesMessagesAdapter::params($generationParams);
        if ($protocol !== 'anthropic_messages') {
            if ($protocol !== 'openai_chat') {
                unset($generationParams['stream_options']);
            }
            return $generationParams;
        }

        // Claude Messages does not accept OpenAI-only penalties, response_format,
        // stream_options, or the application's boolean thinking switch.
        foreach (['stream_options', 'presence_penalty', 'frequency_penalty', 'response_format', 'enable_thinking'] as $key) {
            unset($generationParams[$key]);
        }
        // Anthropic accepts temperature or top_p, but not both in one request.
        if (array_key_exists('temperature', $generationParams)) {
            unset($generationParams['top_p']);
        }
        if (isset($generationParams['tools']) && is_array($generationParams['tools'])) {
            $generationParams['tools'] = self::anthropicTools($generationParams['tools']);
            if ($generationParams['tools'] === []) {
                unset($generationParams['tools'], $generationParams['tool_choice']);
            }
        }
        if (isset($generationParams['tool_choice'])) {
            $toolChoice = self::anthropicToolChoice($generationParams['tool_choice']);
            if ($toolChoice === []) {
                unset($generationParams['tool_choice']);
            } else {
                $generationParams['tool_choice'] = $toolChoice;
            }
        }
        return $generationParams;
    }

    /** @return array<int, array<string, mixed>> */
    private static function anthropicTools(array $tools): array
    {
        $result = [];
        foreach ($tools as $tool) {
            if (!is_array($tool)) {
                continue;
            }
            $function = is_array($tool['function'] ?? null) ? $tool['function'] : $tool;
            $name = trim((string)($function['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $item = ['name' => $name, 'input_schema' => is_array($function['parameters'] ?? null) ? $function['parameters'] : ['type' => 'object', 'properties' => []]];
            $description = trim((string)($function['description'] ?? ''));
            if ($description !== '') {
                $item['description'] = $description;
            }
            $result[] = $item;
        }
        return $result;
    }

    /** @return array<string, string> */
    private static function anthropicToolChoice($value): array
    {
        if (is_string($value)) {
            return match (strtolower($value)) {
                'auto' => ['type' => 'auto'],
                'none' => ['type' => 'none'],
                'required', 'any' => ['type' => 'any'],
                default => [],
            };
        }
        if (!is_array($value)) {
            return [];
        }
        $function = is_array($value['function'] ?? null) ? $value['function'] : $value;
        $name = trim((string)($function['name'] ?? ''));
        return $name === '' ? [] : ['type' => 'tool', 'name' => $name];
    }

    /** @return array<int, array{role:string, content:mixed}> */
    private static function normalizeMessages(string $content, array $referenceImages, $value, bool $agentTools = false): array
    {
        $messages = [];
        foreach (is_array($value) ? $value : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $role = strtolower(trim((string)($item['role'] ?? 'user')));
            if ($agentTools && $role === 'tool' && !empty($item['tool_call_id']) && is_string($item['content'] ?? null)) {
                $messages[] = ['role' => 'tool', 'tool_call_id' => (string)$item['tool_call_id'], 'content' => $item['content']];
                continue;
            }
            if ($agentTools && $role === 'assistant' && !empty($item['tool_calls']) && is_array($item['tool_calls'])) {
                $row = ['role' => 'assistant', 'content' => (string)($item['content'] ?? ''), 'tool_calls' => $item['tool_calls']];
                if (is_array($item['_responses_output'] ?? null)) $row['_responses_output'] = $item['_responses_output'];
                $messages[] = $row;
                continue;
            }
            if (!in_array($role, ['user', 'assistant'], true)) {
                continue;
            }
            $messageContent = $item['content'] ?? '';
            if (is_string($messageContent) || is_numeric($messageContent)) {
                $messageContent = trim((string)$messageContent);
            }
            if ($messageContent === '' || $messageContent === []) {
                continue;
            }
            $messages[] = ['role' => $role, 'content' => $messageContent];
        }
        if ($messages !== []) {
            return $messages;
        }
        $messageContent = $referenceImages === []
            ? $content
            : array_merge([['type' => 'text', 'text' => $content]], array_map(static fn($url) => ['type' => 'image_url', 'image_url' => ['url' => $url]], $referenceImages));
        return [['role' => 'user', 'content' => $messageContent]];
    }

    private static function messageContentLength($content): int
    {
        return mb_strlen(self::messageText($content), 'UTF-8');
    }

    /** Extract textual message parts without counting structured media URLs. */
    private static function messageText($value): string
    {
        if (is_string($value) || is_numeric($value)) {
            return (string)$value;
        }
        if (!is_array($value)) {
            return '';
        }
        if (array_key_exists('text', $value)) {
            return self::messageText($value['text']);
        }
        if (array_key_exists('content', $value)) {
            return self::messageText($value['content']);
        }

        $parts = [];
        foreach ($value as $key => $item) {
            if (is_int($key)) {
                $text = self::messageText($item);
                if ($text !== '') {
                    $parts[] = $text;
                }
            }
        }
        return implode('', $parts);
    }

    private static function resolveMaxTokens(array $model, array $overrides, bool $useProviderOutputBudget = false): ?int
    {
        if (!$useProviderOutputBudget) {
            return TextModelCapacity::output($model, (int)($overrides['max_tokens'] ?? 0), self::DEFAULT_MAX_OUTPUT_TOKENS);
        }
        if (self::protocolForModel($model) !== 'anthropic_messages') return null;

        // Messages requires max_tokens even when the caller defers to the model's budget.
        $capacity = TextModelCapacity::metadata($model)['max_output_tokens'];
        return TextModelCapacity::output($model, 0, $capacity ?: self::DEFAULT_MAX_OUTPUT_TOKENS);
    }

    private static function resolveRequestTimeout(array $params): int
    {
        $requested = (int)($params['request_timeout_seconds'] ?? 0);
        if ($requested <= 0) {
            return self::REQUEST_TIMEOUT_SECONDS;
        }
        return max(10, min(self::REQUEST_TIMEOUT_SECONDS, $requested));
    }

    /** @return array{params:array<string,mixed>, reason:string, removed_params:array<int,string>, temperature:?float}|null */
    private static function compatibleGenerationParams(string $message, array $generationParams): ?array
    {
        $temperature = self::requiredTemperature($message, $generationParams);
        if ($temperature !== null) {
            $params = $generationParams;
            $params['temperature'] = $temperature;
            return [
                'params' => $params,
                'reason' => 'provider_temperature_constraint',
                'removed_params' => [],
                'temperature' => $temperature,
            ];
        }

        $message = strtolower($message);
        if (!str_contains($message, 'unsupported')
            && !str_contains($message, 'unknown parameter')
            && !str_contains($message, 'invalid parameter')
            && !str_contains($message, 'invalidparameter')
            && !str_contains($message, 'unrecognized')
            && !str_contains($message, 'not support')) {
            return null;
        }
        $parameterHints = [
            'stream_options' => ['stream_options', 'include_usage'],
            'enable_thinking' => ['enable_thinking', 'thinking'],
            'thinking' => ['thinking', 'enable_thinking'],
            'reasoning_effort' => ['reasoning_effort', 'reasoning'],
            'reasoning' => ['reasoning'],
            'response_format' => ['response_format', 'json_object', 'json schema'],
            'tools' => ['tools', 'tool_calls', 'function calling', 'function_call'],
            'tool_choice' => ['tool_choice'],
        ];
        $params = $generationParams;
        $removed = [];
        foreach ($parameterHints as $parameter => $hints) {
            if (!array_key_exists($parameter, $params)) {
                continue;
            }
            foreach ($hints as $hint) {
                if (str_contains($message, $hint)) {
                    unset($params[$parameter]);
                    $removed[] = $parameter;
                    break;
                }
            }
        }
        if ($removed === []) {
            return null;
        }
        if (in_array('tools', $removed, true) && array_key_exists('tool_choice', $params)) {
            unset($params['tool_choice']);
            $removed[] = 'tool_choice';
        }
        return [
            'params' => $params,
            'reason' => 'provider_unsupported_optional_parameter',
            'removed_params' => array_values(array_unique($removed)),
            'temperature' => null,
        ];
    }

    /**
     * Some market gateways forward their own billing selectors to the upstream
     * model unchanged. A standards-compliant upstream then rejects those
     * selectors as unknown request parameters. Retry once without the complete
     * market context only after it explicitly rejects one of those known keys.
     * This remains model-agnostic and does not mask ordinary invalid requests.
     *
     * @return array{params:array<string,mixed>,transport:array<string,bool>,reason:string,removed_params:array<int,string>,temperature:null}|null
     */
    private static function compatibleTransportOptions(string $message, array $transportOptions): ?array
    {
        $message = strtolower($message);
        if (!str_contains($message, 'unsupported')
            && !str_contains($message, 'unknown parameter')
            && !str_contains($message, 'invalid parameter')
            && !str_contains($message, 'not support')) {
            return null;
        }

        if (($transportOptions['include_market_context'] ?? true) === true) {
            foreach (self::MARKET_CONTEXT_KEYS as $key) {
                if (str_contains($message, strtolower($key))) {
                    $transport = $transportOptions;
                    $transport['include_market_context'] = false;
                    return [
                        'params' => [],
                        'transport' => $transport,
                        'reason' => 'provider_rejected_market_transport_context',
                        'removed_params' => ['market_transport_context'],
                        'temperature' => null,
                    ];
                }
            }
        }

        if (($transportOptions['include_channel'] ?? true) === true && str_contains($message, 'channel')) {
            $transport = $transportOptions;
            $transport['include_channel'] = false;
            return [
                'params' => [],
                'transport' => $transport,
                'reason' => 'provider_rejected_channel_selector',
                'removed_params' => ['channel'],
                'temperature' => null,
            ];
        }

        return null;
    }

    private static function requiredTemperature(string $message, array $generationParams): ?float
    {
        if (!preg_match('/(?:only|must be)\s+([01](?:\.\d+)?)\s+is\s+allowed\s+for\s+this\s+model/i', $message, $matches)) {
            return null;
        }
        $temperature = (float)$matches[1];
        if ($temperature < 0 || $temperature > 2 || (isset($generationParams['temperature']) && abs((float)$generationParams['temperature'] - $temperature) < 0.000001)) {
            return null;
        }
        return $temperature;
    }

    private static function isTransientProviderFailure(string $message): bool
    {
        $message = strtolower($message);
        foreach ([
            'currently overloaded',
            'server overloaded',
            'service unavailable',
            'temporarily unavailable',
            'too many requests',
            'rate limit',
            'http 429',
            'http 503',
        ] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }
        return false;
    }

    private static function safeCode(string $value, string $fallback): string
    {
        $value = trim($value);
        return preg_match('/^[a-z][a-z0-9_]{1,63}$/', $value) ? $value : $fallback;
    }

    private static function billingRemark(string $appCode, string $status): string
    {
        $appName = match ($appCode) {
            'aigc_canvas' => 'infinite_canvas',
            'aigc_llm' => 'aigc_chat',
            default => 'short_drama',
        };
        return $appName . '_text_model_' . ($status === 'failed' ? 'refund' : 'settle');
    }

    /** @return array<string, mixed> */
    private static function modelConfig(array $params): array
    {
        $config = (array)($params['model_config'] ?? []);
        foreach (['max_tokens', 'temperature', 'top_p', 'presence_penalty', 'frequency_penalty', 'enable_thinking'] as $key) {
            if (array_key_exists($key, $params)) {
                $config[$key] = $params[$key];
            }
        }
        if (self::validResponseFormat($params['response_format'] ?? null)) {
            $config['response_format'] = $params['response_format'];
        }
        if (!empty($params['tools']) && is_array($params['tools'])) {
            $config['tools'] = array_values($params['tools']);
        }
        if (isset($params['tool_choice']) && (is_string($params['tool_choice']) || is_array($params['tool_choice']))) {
            $config['tool_choice'] = $params['tool_choice'];
        }
        return $config;
    }

    /**
     * Only forward known generation defaults declared by the selected market model.
     * This keeps provider-specific options isolated to models that actually expose them.
     */
    private static function generationParams(array $model, array $overrides): array
    {
        $defaults = self::arrayValue($model['default_params'] ?? []);
        $allowed = array_fill_keys(self::declaredGenerationParamKeys($model, $defaults), true);
        // The market catalogue can omit a parameter schema for an otherwise
        // executable model. Short-drama JSON generation must be able to
        // explicitly disable reasoning in that case; reasoning can consume the
        // entire output budget before a structured response is completed.
        // Keep this deliberately narrow. If a provider does not accept it, the
        // existing unsupported-parameter retry removes it before retrying.
        if (array_key_exists('enable_thinking', $overrides) && $overrides['enable_thinking'] === false) {
            $allowed['enable_thinking'] = true;
        }
        $result = [];
        foreach ($defaults as $key => $value) {
            $key = (string)$key;
            if (!isset($allowed[$key]) || !self::isGenerationParamValue($value)) {
                continue;
            }
            $result[$key] = $value;
        }
        foreach ($overrides as $key => $value) {
            $key = (string)$key;
            if (!isset($allowed[$key]) || !self::isGenerationParamValue($value)) {
                continue;
            }
            if ($key === 'response_format' && !self::validResponseFormat($value)) {
                continue;
            }
            $result[$key] = $key === 'tools' && is_array($value) ? array_values($value) : $value;
        }
        // OpenAI Chat streams omit token usage unless it is explicitly requested.
        // Keep it in generation params so unsupported-option compatibility handling
        // can remove it before a safe retry; other protocols supply usage natively.
        if (self::protocolForModel($model) === 'openai_chat') {
            $result['stream_options'] = (array)($result['stream_options'] ?? []) + ['include_usage' => true];
        }
        return $result;
    }

    /** Internal shortcut only for single, bounded Agent tool proposals. A client
     * cannot set this through model_config. K3 always reasons, even with a
     * boolean opt-out, and defaults to its most expensive reasoning effort. */
    private static function proposalParams(array $model, array $request, array $generation): array
    {
        if (($request['_short_agent_proposal'] ?? false) !== true ||
            ($request['source_app_code'] ?? '') !== 'aigc_llm' || empty($request['_agent_tool_history']) ||
            ($request['enable_thinking'] ?? null) !== false ||
            strtolower(trim((string)($model['model_code'] ?? ''))) !== 'kimi-k3' ||
            self::protocolForModel($model) !== 'openai_chat') {
            return $generation;
        }
        unset($generation['enable_thinking'], $generation['thinking']);
        $generation['reasoning_effort'] ??= 'low';
        return $generation;
    }

    /** Short-drama structured JSON stages pass small output budgets assuming
     * enable_thinking=false disables reasoning. Kimi K3 always reasons and
     * ignores boolean thinking opt-outs, so lower its native reasoning effort
     * on short-drama requests without altering other apps or planning signatures. */
    private static function shortDramaK3Params(array $model, array $request, string $appCode, array $generation): array
    {
        if ($appCode !== 'aigc_short_drama'
            || !empty($request['_agent_tool_history'])
            || \app\common\service\open_platform\OpenCallContext::active()
            || strtolower(trim((string)($model['model_code'] ?? ''))) !== 'kimi-k3') {
            return $generation;
        }
        $protocol = self::protocolForModel($model);
        if (!in_array($protocol, ['openai_chat', 'openai_responses'], true)) {
            return $generation;
        }
        unset($generation['enable_thinking'], $generation['thinking']);
        if ($protocol === 'openai_chat') {
            $generation['reasoning_effort'] ??= 'low';
        } elseif (!isset($generation['reasoning']) && !isset($generation['reasoning_effort'])) {
            $generation['reasoning'] = ['effort' => 'low'];
        }
        return $generation;
    }

    /** Reserve shared reasoning-token headroom for Kimi K3 on short-drama
     * structured JSON calls so mandatory reasoning_content cannot exhaust a
     * small max_tokens budget before final JSON content finishes. */
    private static function shortDramaK3MaxTokens(array $model, array $request, string $appCode, ?int $maxTokens, array $messages, string $system): ?int
    {
        if ($maxTokens === null
            || $maxTokens <= 0
            || $appCode !== 'aigc_short_drama'
            || !empty($request['_agent_tool_history'])
            || !empty($request['_strict_output_budget'])
            || \app\common\service\open_platform\OpenCallContext::active()
            || strtolower(trim((string)($model['model_code'] ?? ''))) !== 'kimi-k3') {
            return $maxTokens;
        }
        $target = max($maxTokens, min(32768, max(16384, $maxTokens + 12288)));
        $resolved = TextModelCapacity::output($model, $target, self::DEFAULT_MAX_OUTPUT_TOKENS);
        $capacity = TextModelCapacity::metadata($model);
        $contextWindow = (int)($capacity['context_window'] ?? 0);
        if ($contextWindow > 0) {
            $inputChars = mb_strlen($system, 'UTF-8')
                + array_sum(array_map(static fn(array $message): int => self::messageContentLength($message['content'] ?? ''), $messages));
            $estimatedInput = max(1, (int)ceil($inputChars / 1.5));
            $remaining = max(0, $contextWindow - $estimatedInput - 1024);
            if ($remaining > $maxTokens) {
                $resolved = min($resolved, $remaining);
            } elseif ($remaining > 0) {
                return $maxTokens;
            }
        }
        return max($maxTokens, $resolved);
    }

    /** @return array<int,string> */
    private static function declaredGenerationParamKeys(array $model, array $defaults): array
    {
        $excluded = array_fill_keys([
            'model', 'messages', 'prompt', 'input', 'content', 'system', 'system_prompt',
            'max_tokens', 'callback_url', 'callback', 'idempotency_key',
            'market_product_id', 'market_sku_id', 'sku_id'
        ], true);
        if (strtolower(trim((string)($model['model_code'] ?? ''))) === 'kimi-k3') {
            // K3 output aliases are resolved by TextModelCapacity, not free-form options.
            $excluded['max_completion_tokens'] = $excluded['max_output_tokens'] = true;
        }
        $keys = [];
        foreach (array_keys($defaults) as $key) {
            $key = (string)$key;
            if (!isset($excluded[$key])) {
                $keys[] = $key;
            }
        }
        $schema = self::arrayValue($model['params_schema'] ?? []);
        $properties = self::arrayValue($schema['properties'] ?? []);
        foreach (array_keys($properties !== [] ? $properties : $schema) as $key) {
            $key = (string)$key;
            if (!isset($excluded[$key])) {
                $keys[] = $key;
            }
        }
        foreach (['tools', 'tool_choice', 'response_format'] as $key) {
            if (isset($defaults[$key]) || array_key_exists($key, $properties) || array_key_exists($key, $schema)) {
                $keys[] = $key;
            }
        }
        return array_values(array_unique($keys));
    }

    private static function isGenerationParamValue($value): bool
    {
        return $value !== null && $value !== '' && (is_scalar($value) || is_array($value));
    }

    private static function validResponseFormat($value): bool
    {
        if (!is_array($value) || empty($value['type']) || !is_string($value['type'])) {
            return false;
        }
        if ($value['type'] === 'json_schema' && isset($value['json_schema']) && !is_array($value['json_schema'])) {
            return false;
        }
        return true;
    }

    private static function curl(string $url, string $key, array $payload, ?callable $onEvent, bool $sslVerify, int $requestTimeout, bool $requireNativeResponses = false, bool $protectDispatch = false): array
    {
        // Upstream text generation is always SSE. Callers without a UI stream
        // still consume SSE here and receive the assembled result afterwards.
        $onEvent = $onEvent ?? static function (string $event, array $data): void {
        };
        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $key,
            'Accept: text/event-stream',
        ];

        $state = ['content' => '', 'reasoning' => '', 'usage' => [], 'request_id' => '', 'emitted_request_id' => '', 'error' => '', 'tool_calls' => [], 'delta_count' => 0, 'responses_expected' => $requireNativeResponses];
        $buffer = '';
        $body = '';
        $receivedEvent = false;
        $receivedSseEvent = false;
        $startedAt = microtime(true);
        $lastHeartbeatAt = $startedAt;
        if ($protectDispatch) {
            $state['clock_start']=hrtime(true);
            $state['transport']=['chunks'=>0,'text_chunks'=>0,'text_deltas'=>0,'first_chunk_deltas'=>0];
            $state['callback_ns']=0;
        }
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => min(self::CONNECT_TIMEOUT_SECONDS, $requestTimeout),
            CURLOPT_TIMEOUT => $requestTimeout,
            CURLOPT_TCP_KEEPALIVE => 1,
            CURLOPT_TCP_KEEPIDLE => 30,
            CURLOPT_TCP_KEEPINTVL => 15,
            CURLOPT_SSL_VERIFYPEER => $sslVerify,
            CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$state): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $state['upstream_task_id'] = '';
                } elseif (preg_match('/^X-Task-Id:\h*(task_[a-f0-9]{24})\h*$/iD', rtrim($line, "\r\n"), $match)) {
                    $state['upstream_task_id'] = $match[1];
                }
                return strlen($line);
            },
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => static function ($curl, $downloadTotal, $downloadNow, $uploadTotal, $uploadNow) use ($onEvent, $startedAt, &$lastHeartbeatAt, &$state): int {
                $now = microtime(true);
                if ($now - $lastHeartbeatAt >= 5) {
                    $lastHeartbeatAt = $now;
                    if (isset($state['clock_start'])) $entered=hrtime(true);
                    $onEvent('heartbeat', ['elapsed_ms' => (int)round(($now - $startedAt) * 1000)]);
                    if (isset($entered)) $state['callback_ns']+=hrtime(true)-$entered;
                }
                return 0;
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$buffer, &$body, &$receivedEvent, &$receivedSseEvent, &$state, $onEvent, $key): int {
                if (isset($state['clock_start']) && $chunk!=='') {
                    $entered=hrtime(true);
                    $state['chunk_time']=(int)round(($entered-$state['clock_start'])/1000000);
                    $state['timing_ms']['body']??=$state['chunk_time'];
                    ++$state['transport']['chunks'];
                }
                $body .= $chunk;
                foreach (self::takeSseBlocks($buffer, $chunk) as $block) {
                    $event = self::parseSseBlock($block);
                    if ($event !== null) {
                        $receivedEvent = true;
                        $receivedSseEvent = true;
                        self::receiveStreamEvent($event, $state, $onEvent, $key);
                    }
                }
                if (isset($entered)) $state['callback_ns']+=hrtime(true)-$entered;
                return strlen($chunk);
            },
        ]);
        curl_exec($ch);

        // The socket may time out after a complete, billable response. Only
        // fully framed terminal evidence received before EOF can authorize it.
        $usage=$state['usage'];
        $closedWithUsage=trim($buffer)==='' && empty($state['error'])
            && ((int)($usage['total_tokens']??0)>0 || (int)($usage['output_tokens']??$usage['completion_tokens']??0)>0)
            && (!empty($state['responses_complete']) && !empty($state['native_output_present'])
                || !empty($state['anthropic_complete']) || !empty($state['chat_done']) && !empty($state['finish_reason']));
        foreach (self::takeSseBlocks($buffer, '', true) as $block) {
            $event = self::parseSseBlock($block);
            if ($event !== null) {
                $receivedEvent = true;
                $receivedSseEvent = true;
                self::receiveStreamEvent($event, $state, $onEvent, $key);
            }
        }
        if (!$receivedEvent) {
            $event = self::parseJsonResponse($body, true);
            // A successful buffered JSON response violates the streaming
            // contract. Only decode it to retain a provider error message.
            if (($event['type'] ?? '') === 'error') {
                self::applyStreamEvent($event, $state, $onEvent, $key);
            }
        }

        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $transportInfo = curl_getinfo($ch);
        if (isset($state['clock_start'])) {
            // Timings only. curl_getinfo also contains the upstream URL.
            foreach (['pretransfer_time'=>'ready','starttransfer_time'=>'first_byte'] as $keyName=>$label) {
                if (($transportInfo[$keyName]??0)>0) $state['timing_ms'][$label]=(int)round($transportInfo[$keyName]*1000);
            }
            $state['timing_ms']['end']=self::elapsedMs($state);
        }
        $transportInfo['errno'] = $errno;
        $status = (int)$transportInfo['http_code'];
        curl_close($ch);

        $lateDisconnect=$closedWithUsage && $status>=200 && $status<300 && in_array($errno,[18,28,56],true);
        if ($errno && !$lateDisconnect) {
            $state['native_error_code'] = 'transport_errno_' . $errno;
            // A gateway may accept the job and then disconnect before the
            // first token. Retain its receipt even with no response body.
            $state['acknowledged_dispatch'] = $protectDispatch && (!empty($state['upstream_task_id']) || !empty($state['request_id']));
            throw self::transportException($error, $state, $transportInfo);
        }
        if ($status >= 400) {
            \app\common\service\open_platform\OpenCallContext::providerFailure($status,$body,!empty($state['content'])||!empty($state['reasoning'])||!empty($state['tool_calls']));
            if (UpstreamErrorMessageService::isClaudeClientRestricted($body)) {
                $response = trim(preg_replace('/\s+/u', ' ', strip_tags($body)) ?? $body);
                Log::write('Market text model rejected by Claude client policy: http=' . $status . ' response=' . mb_substr($response, 0, 1500, 'UTF-8'));
            }
            throw self::providerException(self::providerError($body) ?: '文本模型调用失败（HTTP ' . $status . '）',
                UpstreamErrorMessageService::allowsModelFallback($body), $state ?? []);
        }
        if ($state['error'] !== '') {
            \app\common\service\open_platform\OpenCallContext::providerFailure($status,$body,!empty($state['content'])||!empty($state['reasoning'])||!empty($state['tool_calls']));
            throw self::providerException($state['error'], !empty($state['model_fallback_allowed']), $state);
        }
        if ($requireNativeResponses && (empty($state['responses']) || !empty($state['legacy_output_event_count']))) {
            $state['native_error_code'] = 'responses_protocol_mismatch';
            throw self::providerException('模型未返回要求的原生Responses完整回复，未执行本轮工具；费用待核对', false, $state);
        }
        $terminalDecision = $onEvent instanceof ModelToolObserver && $onEvent->isTerminalDecision();
        try {
            self::assertStreamComplete($state, $validationIssue, $terminalDecision);
        } catch (\RuntimeException $error) {
            // An incomplete tool response must not fall back to a different model.
            if (isset($validationIssue)) $state['native_validation_issue'] = $validationIssue;
            $state['native_error_code'] = empty($state['responses_complete']) && !empty($state['responses']) ? 'responses_missing_completion' : 'native_output_validation';
            throw self::providerException($error->getMessage(), false, $state);
        }
        // Some OpenAI-compatible reasoning models emit their only textual output
        // under reasoning_content. Preserve it as a last-resort response instead
        // of treating a completed provider request as an empty result.
        $contentSource = 'content';
        if (trim((string)$state['content']) === '' && trim((string)$state['reasoning']) !== '') {
            $contentSource = 'reasoning';$state['content_source']='reasoning';
            $state['content'] = $state['reasoning'];
        }
        if (!$receivedEvent || (trim((string)$state['content']) === '' && empty($state['tool_calls']))) {
            $state['native_error_code'] = 'native_empty_output';
            throw self::providerException('文本模型未返回有效内容', false, $state);
        }
        return [
            'content' => $state['content'],
            'content_source' => $contentSource,
            'usage' => $state['usage'],
            'provider_request_id' => $state['request_id'],
            'upstream_task_id' => $state['upstream_task_id'] ?? '',
            'tool_calls' => $state['tool_calls'],
            'stream_mode' => $receivedSseEvent ? 'sse' : 'buffered_response',
            'stream_delta_count' => (int)$state['delta_count'],
            'protocol_evidence' => self::protocolEvidence($state),
            'finish_reason' => (string)($state['finish_reason'] ?? ''),
            // This is also the source of persisted crash-recovery receipts.
            '_responses_output' => $terminalDecision ? [] : (array)($state['responses_output'] ?? []),
        ];
    }

    /** @return array<string, mixed> */
    private static function requestJson(string $url, array $payload, array $headers, bool $sslVerify, int $requestTimeout): array
    {
        $body = '';
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => min(self::CONNECT_TIMEOUT_SECONDS, $requestTimeout),
            CURLOPT_TIMEOUT => $requestTimeout,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => $sslVerify,
            CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
        ]);
        $response = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $transportInfo = curl_getinfo($ch);
        $transportInfo['errno'] = $errno;
        $status = (int)$transportInfo['http_code'];
        curl_close($ch);
        $body = is_string($response) ? $response : '';
        if ($errno) {
            throw self::transportException($error, [], $transportInfo);
        }
        if ($status >= 400) {
            throw self::providerException(self::providerError($body) ?: '文本模型调用失败（HTTP ' . $status . '）',
                UpstreamErrorMessageService::allowsModelFallback($body), $state ?? []);
        }
        $event = self::parseJsonResponse($body, false);
        if ($event === null || ($event['type'] ?? '') === 'error') {
            throw self::providerException((string)($event['message'] ?? '文本模型返回格式异常'), !empty($event['model_fallback_allowed']));
        }
        $content = (string)($event['content'] ?? '');
        $toolCalls = (array)($event['tool_calls'] ?? []);
        if (trim($content) === '' && empty($toolCalls)) {
            throw new Exception('文本模型未返回有效内容');
        }
        return [
            'content' => $content,
            'usage' => (array)($event['usage'] ?? []),
            'provider_request_id' => (string)($event['provider_request_id'] ?? ''),
            'tool_calls' => $toolCalls,
            'finish_reason' => (string)($event['finish_reason'] ?? ''),
        ];
    }

    private static function transportException(string $error, array $state, array $info): MarketTextModelProviderException
    {
        // curl_getinfo also contains the URL: persist only timing and counters.
        $evidence = array_intersect_key($info, array_flip(['errno','request_size','size_upload','size_download',
            'pretransfer_time','http_code','header_size','namelookup_time','connect_time','appconnect_time','total_time']));
        $base = self::providerException(self::networkError($error), false, $state);
        $exception = new MarketTextModelProviderException($base->getMessage(), false, $base->partialResult, $evidence, $base->protocolCode, $base->gatewayRefunded);
        return $exception->requestNotSent()
            ? new MarketTextModelProviderException('文本模型连接暂时不可用（请求尚未发送）：' . self::networkError($error), false, null, $evidence, $base->protocolCode)
            : $exception;
    }

    private static function networkError(string $error): string
    {
        $error = trim($error);
        $lower = strtolower($error);
        if (str_contains($lower, 'certificate key usage') || str_contains($lower, 'certificate verify failed') || str_contains($lower, 'ssl certificate')) {
            return '接口渠道 SSL 证书校验失败，请在系统服务 > 接口渠道关闭 SSL 校验，或更换符合规范的 HTTPS 证书';
        }
        return '文本模型网络请求失败：' . mb_substr($error ?: '连接异常', 0, 120);
    }

    /** TCP/cURL chunks need not end at a line, character or SSE event boundary. */
    private static function takeSseBlocks(string &$buffer, string $chunk, bool $flush = false): array
    {
        $buffer .= $chunk;
        // Delay a final CR until we know whether the next byte is LF. Normalize
        // the assembled buffer, never each transport chunk independently.
        $pendingCr = !$flush && str_ends_with($buffer, "\r");
        $ready = $pendingCr ? substr($buffer, 0, -1) : $buffer;
        $ready = str_replace(["\r\n", "\r"], "\n", $ready);
        $blocks = explode("\n\n", $ready);
        $buffer = array_pop($blocks) . ($pendingCr ? "\r" : '');
        if ($flush && $buffer !== '') {
            $blocks[] = $buffer;
            $buffer = '';
        }
        return $blocks;
    }

    /** @return array<string, mixed>|null */
    private static function parseSseBlock(string $block): ?array
    {
        if (str_starts_with($block, "\xEF\xBB\xBF")) $block = substr($block, 3);
        $eventName = '';
        $data = [];
        foreach (preg_split('/\r?\n/', trim($block)) ?: [] as $line) {
            if (str_starts_with($line, 'event:')) {
                $eventName = trim(substr($line, 6));
            } elseif (str_starts_with($line, 'data:')) {
                $data[] = trim(substr($line, 5));
            }
        }
        $payload = trim(implode("\n", $data));
        if ($payload === '') {
            return null;
        }
        if ($payload === '[DONE]') {
            return ['type' => 'done'];
        }
        $json = json_decode($payload, true);
        return is_array($json) ? self::parseProviderPayload($json, $eventName, true) : null;
    }

    /** @return array<string, mixed>|null */
    private static function parseJsonResponse(string $body, bool $stream): ?array
    {
        $json = json_decode(trim($body), true);
        if (is_array($json['data'] ?? null)) {
            $json = $json['data'];
        }
        return is_array($json) ? self::parseProviderPayload($json, '', $stream) : null;
    }

    /** @param array<string, mixed> $state */
    private static function elapsedMs(array $state): int
    {
        return (int)round((hrtime(true)-$state['clock_start'])/1000000);
    }

    /** Observe the first parsed event separately from the first usable
     * output. Protocol heartbeats, hidden reasoning and tool arguments alone
     * never count as text. Time callback entry, excluding any database work. */
    private static function receiveStreamEvent(array $event,array &$state,callable $onEvent,string $key): void
    {
        if (!isset($state['clock_start'])) {
            self::applyStreamEvent($event,$state,$onEvent,$key);
            return;
        }
        $at=self::elapsedMs($state);
        $state['timing_ms']['event']??=$at;
        // A raw fragment can arrive before safe ordering permits publication.
        // Do not count hidden reasoning, argument fragments or empty events.
        $native=($event['type']??'')==='responses_event';
        if ($native && ($event['payload']['type']??'')==='response.output_item.added'
            && ($event['payload']['item']['type']??'')==='message') $state['timing_ms']['message']??=$at;
        $fragment=$native&&($event['payload']['type']??'')==='response.output_text.delta'
            ?($event['payload']['delta']??null)
            :(($event['type']??'')==='delta'?($event['content']??null):null);
        if (is_string($fragment) && trim($fragment)!=='') {
            $state['timing_ms']['text_delta']??=$at;
            // Count cURL callbacks, not network packets. The relevant chunk
            // is the one that completed the event, even across split UTF-8.
            $transport=&$state['transport'];
            $number=$transport['chunks'];
            if (!$transport['text_deltas']) {
                $state['timing_ms']['text_chunk']=$state['chunk_time'];
                $transport['first_text_chunk']=$number;
                $transport['prior_callback_ms']=(int)round($state['callback_ns']/1000000);
            }
            if (($state['last_text_chunk']??0)!==$number) ++$transport['text_chunks'];
            $state['last_text_chunk']=$number;
            ++$transport['text_deltas'];
            if ($transport['first_text_chunk']===$number) ++$transport['first_chunk_deltas'];
        }
        self::applyStreamEvent($event,$state,$onEvent,$key);
        if (!isset($state['timing_ms']['text']) && trim($state['content'])!=='') $state['timing_ms']['text']=$at;
        if (!empty($state['responses_tool_starts']) || !empty($state['tool_calls'])) $state['timing_ms']['tool']??=$at;
    }

    private static function applyStreamEvent(array $event, array &$state, callable $onEvent, string $requestKey = ''): void
    {
        if (($event['type'] ?? '') === 'responses_event') {
            $state['responses_event_count'] = (int)($state['responses_event_count'] ?? 0) + 1;
            if (in_array($event['payload']['type'] ?? '', ['response.completed', 'response.failed', 'response.incomplete'], true)) $state['responses_terminal_seen'] = true;
            if (!empty($event['payload']['response']['usage']) && is_array($event['payload']['response']['usage'])) {
                $state['usage_event_count'] = (int)($state['usage_event_count'] ?? 0) + 1;
                $state['usage_sources']['responses_native'] = true;
            }
            ResponsesMessagesAdapter::apply($event['payload'], $state, $onEvent, $requestKey);
            return;
        }
        // Only actual non-native output signals a protocol downgrade. Auxiliary
        // usage/heartbeat/[DONE] events cannot satisfy or invalidate native closure.
        if ((($event['type'] ?? '') === 'delta' && (string)($event['content'] ?? '') !== '') || !empty($event['tool_calls'])) {
            $state['legacy_output_event_count'] = (int)($state['legacy_output_event_count'] ?? 0) + 1;
        }
        if (($event['type']??'')==='done') $state['chat_done']=true;
        if (($event['type'] ?? '') === 'done' || !empty($event['finish_reason'])) $state['legacy_terminal_seen'] = true;
        if (!empty($event['anthropic'])) $state['anthropic'] = true;
        if (!empty($event['anthropic_complete'])) $state['anthropic_complete'] = true;
        if (isset($event['tool_block_stop'])) {
            foreach ($state['tool_calls'] as &$call) {
                if (($call['index'] ?? -1) === $event['tool_block_stop'] && ($call['function']['arguments'] ?? '') === '') $call['function']['arguments'] = '{}';
            }
            unset($call);
        }
        if (!empty($event['finish_reason']) && ($event['finish_reason'] !== 'stop' || empty($state['finish_reason']))) {
            $state['finish_reason'] = (string)$event['finish_reason'];
        }
        $requestId = trim((string)($event['provider_request_id'] ?? ''));
        if ($requestId !== '') {
            $state['request_id'] = $requestId;
            if ($requestId !== $state['emitted_request_id']) {
                $state['emitted_request_id'] = $requestId;
                $onEvent('provider_request', ['provider_request_id' => $requestId]);
            }
        }
        if (($event['type'] ?? '') === 'error') {
            $state['error'] = (string)($event['message'] ?? '文本模型调用失败');
            $state['model_fallback_allowed'] = !empty($event['model_fallback_allowed']);
            return;
        }
        if (!empty($event['usage']) && is_array($event['usage'])) {
            $state['usage_event_count'] = (int)($state['usage_event_count'] ?? 0) + 1;
            $state['usage_sources'][!empty($event['anthropic']) ? 'anthropic_messages' : 'compatible_sse'] = true;
            $state['usage'] = array_replace_recursive((array)($state['usage'] ?? []), $event['usage']);
        }
        if (!empty($event['tool_calls']) && is_array($event['tool_calls'])) {
            $state['tool_calls'] = self::mergeToolCalls((array)$state['tool_calls'], $event['tool_calls']);
            $onEvent('tool_calls', ['tool_calls' => $state['tool_calls']]);
        }
        if (($event['type'] ?? '') !== 'delta') {
            return;
        }
        $delta = (string)($event['content'] ?? '');
        if ($delta === '') {
            return;
        }
        if (!empty($event['reasoning'])) {
            $state['reasoning'] .= $delta;
        } else {
            $state['content'] .= $delta;
        }
        $state['delta_count'] = (int)($state['delta_count'] ?? 0) + 1;
        if (empty($event['reasoning'])) {
            $onEvent('delta', ['delta' => $delta]);
        } else {
            $onEvent('reasoning', ['delta' => $delta]);
        }
    }

    /** @return array<string, mixed>|null */
    private static function parseProviderPayload(array $json, string $eventName = '', bool $stream = false): ?array
    {
        if (isset($json['code']) && is_numeric($json['code']) && empty($json['choices']) && empty($json['output'])) {
            $providerMessage = self::providerError($json);
            if ((int)$json['code'] !== 0 || $providerMessage !== '' || array_key_exists('data', $json)) {
                return ['type' => 'error', 'message' => $providerMessage ?: 'Provider request failed', 'model_fallback_allowed' => UpstreamErrorMessageService::allowsModelFallback($json)];
            }
        }
        if (isset($json['error'])) {
            return ['type' => 'error', 'message' => self::providerError($json) ?: '文本模型调用失败', 'model_fallback_allowed' => UpstreamErrorMessageService::allowsModelFallback($json)];
        }
        $eventType = strtolower((string)($json['type'] ?? $json['event'] ?? $eventName));
        if (str_starts_with($eventType, 'response.')) return ['type' => 'responses_event', 'payload' => ['type' => $eventType] + $json];
        if (in_array($eventType, ['error', 'failed', 'fail', 'response.failed', 'response.incomplete'], true)) {
            return ['type' => 'error', 'message' => self::providerError($json) ?: '文本模型调用失败', 'model_fallback_allowed' => UpstreamErrorMessageService::allowsModelFallback($json)];
        }
        $nativeEvent = AnthropicMessagesAdapter::event($json, $eventType);
        if ($nativeEvent !== null) return $nativeEvent;
        foreach (['data', 'result', 'output', 'response'] as $key) {
            if (!empty($json[$key]) && is_array($json[$key]) && self::looksLikePayload($json[$key])) {
                $event = self::parseProviderPayload($json[$key], $eventName, $stream);
                if ($event !== null) {
                    if (empty($event['provider_request_id'])) {
                        $event['provider_request_id'] = self::providerRequestId($json);
                    }
                    return $event;
                }
            }
        }

        $requestId = self::providerRequestId($json);
        $usage = self::usageFromPayload($json);
        $choice = is_array($json['choices'][0] ?? null) ? $json['choices'][0] : [];
        $output = is_array($json['output'][0] ?? null) ? $json['output'][0] : [];
        $outputContent = is_array($output['content'][0] ?? null) ? $output['content'][0] : [];
        $delta = self::extractText([
            $choice['delta']['content'] ?? null,
            $choice['message']['content'] ?? null,
            $choice['text'] ?? null,
            $json['delta']['text'] ?? null,
            $json['delta']['content'] ?? null,
            is_string($json['delta'] ?? null) ? $json['delta'] : null,
            $json['content'] ?? null,
            $json['output_text'] ?? null,
            $json['text'] ?? null,
            $json['answer'] ?? null,
            $json['message']['content'] ?? null,
            $json['result']['content'] ?? null,
            $json['result']['text'] ?? null,
            $stream ? null : ($outputContent['text'] ?? $outputContent['content'] ?? null),
            $stream ? null : ($json['response']['output_text'] ?? $json['response']['output'] ?? null),
        ]);
        $reasoning = $delta === '' ? self::extractText([
            $choice['delta']['reasoning_content'] ?? null,
            $choice['message']['reasoning_content'] ?? null,
            $choice['delta']['reasoning'] ?? null,
            $choice['message']['reasoning'] ?? null,
            $json['reasoning_content'] ?? null,
            $json['reasoning'] ?? null,
        ]) : '';
        $toolCalls = self::toolCallsFromPayload($json, $choice, $output);
        $finishReason = (string)($choice['finish_reason'] ?? $json['stop_reason'] ?? $json['delta']['stop_reason'] ?? $json['finish_reason'] ?? '');
        if ($delta !== '') {
            return ['type' => 'delta', 'content' => $delta, 'usage' => $usage, 'provider_request_id' => $requestId, 'tool_calls' => $toolCalls, 'finish_reason' => $finishReason];
        }
        if ($reasoning !== '') {
            return ['type' => 'delta', 'content' => $reasoning, 'reasoning' => true, 'usage' => $usage, 'provider_request_id' => $requestId, 'tool_calls' => $toolCalls, 'finish_reason' => $finishReason];
        }
        if (!empty($toolCalls)) {
            return ['type' => 'tool_calls', 'tool_calls' => $toolCalls, 'usage' => $usage, 'provider_request_id' => $requestId, 'finish_reason' => $finishReason];
        }
        $terminal = $finishReason !== '' || in_array($eventType, [
            'done', 'finish', 'finished', 'complete', 'completed', 'message_stop', 'response.completed', 'response.failed',
        ], true);
        if ($terminal) {
            return ['type' => 'done', 'finish_reason' => $finishReason ?: 'stop', 'usage' => $usage, 'provider_request_id' => $requestId];
        }
        if ($usage !== []) {
            return ['type' => 'usage', 'usage' => $usage, 'provider_request_id' => $requestId];
        }
        return null;
    }

    /** @return array<int, array<string, mixed>> */
    private static function toolCallsFromPayload(array $json, array $choice, array $output): array
    {
        $calls = $choice['delta']['tool_calls'] ?? $choice['message']['tool_calls'] ?? $choice['tool_calls'] ?? $json['tool_calls'] ?? [];
        if (!is_array($calls)) {
            $calls = [];
        }
        // Responses API represents a function call as an output item instead.
        if ($calls === [] && (($output['type'] ?? '') === 'function_call' || !empty($output['name']))) {
            $calls[] = [
                'id' => (string)($output['call_id'] ?? $output['id'] ?? ''),
                'function' => [
                    'name' => (string)($output['name'] ?? ''),
                    'arguments' => $output['arguments'] ?? '{}',
                ],
            ];
        }
        return array_values(array_filter($calls, static fn($call): bool => is_array($call)));
    }

    /** @return array<int, array<string, mixed>> */
    private static function mergeToolCalls(array $current, array $incoming): array
    {
        // Block indices can be sparse (text/thinking blocks occupy other slots).
        $indexed = [];
        foreach ($current as $position => $call) $indexed[(int)($call['index'] ?? $position)] = $call;
        $current = $indexed;
        foreach ($incoming as $position => $call) {
            if (!is_array($call)) {
                continue;
            }
            $index = (int)($call['index'] ?? $position);
            $existing = is_array($current[$index] ?? null) ? $current[$index] : [];
            $existingFunction = is_array($existing['function'] ?? null) ? $existing['function'] : [];
            $function = is_array($call['function'] ?? null) ? $call['function'] : [];
            $incomingId = $call['id'] ?? '';
            if (!is_string($incomingId)) throw new \RuntimeException('模型工具调用标识格式错误', 422);
            $existingId = (string)($existing['id'] ?? '');
            if ($incomingId !== '' && $existingId !== '' && $incomingId !== $existingId) {
                throw new \RuntimeException('模型工具调用标识发生冲突', 422);
            }
            // Compatible gateways may repeat an empty id on every argument delta.
            // It is not a new identity and must never erase the first received id.
            if ($incomingId === '' && $existingId !== '') unset($call['id']);
            if (array_key_exists('arguments', $function)) {
                $arguments = $function['arguments'];
                $previous = (string)($existingFunction['arguments'] ?? '');
                if (is_array($arguments) || $arguments instanceof \stdClass) {
                    if (is_array($arguments) && $arguments !== [] && array_is_list($arguments)) throw new \RuntimeException('模型工具参数必须为对象', 422);
                    $complete = json_encode($arguments === [] ? new \stdClass() : $arguments, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    if ($previous !== '' && !str_starts_with($complete, $previous)) throw new \RuntimeException('模型工具参数发生冲突', 422);
                    $existingFunction['arguments'] = $complete;
                } elseif (is_string($arguments)) {
                    $existingFunction['arguments'] = $previous . $arguments;
                } elseif ($arguments !== null) throw new \RuntimeException('模型工具参数格式错误', 422);
            }
            foreach (['name'] as $key) {
                if (!empty($function[$key])) {
                    $existingFunction[$key] = $function[$key];
                }
            }
            $current[$index] = array_merge($existing, $call, ['index' => $index, 'function' => $existingFunction]);
        }
        ksort($current);
        return array_values($current);
    }

    private static function looksLikePayload(array $payload): bool
    {
        foreach (['choices', 'delta', 'content', 'text', 'answer', 'response', 'message', 'usage', 'output', 'reasoning', 'reasoning_content', 'error'] as $key) {
            if (array_key_exists($key, $payload)) {
                return true;
            }
        }
        return false;
    }

    private static function providerRequestId(array $json): string
    {
        $response = is_array($json['response'] ?? null) ? $json['response'] : [];
        $message = is_array($json['message'] ?? null) ? $json['message'] : [];
        return (string)($json['id'] ?? $json['request_id'] ?? $response['id'] ?? $message['id'] ?? '');
    }

    /** @return array<string, mixed> */
    private static function usageFromPayload(array $json): array
    {
        $response = is_array($json['response'] ?? null) ? $json['response'] : [];
        $message = is_array($json['message'] ?? null) ? $json['message'] : [];
        $usage = $json['usage'] ?? $response['usage'] ?? $message['usage'] ?? [];
        return is_array($usage) ? $usage : [];
    }

    private static function extractText(array $values): string
    {
        foreach ($values as $value) {
            $text = self::stringifyText($value);
            if ($text !== '') {
                return $text;
            }
        }
        return '';
    }

    private static function stringifyText($value): string
    {
        if (is_string($value) || is_numeric($value)) {
            return (string)$value;
        }
        if (!is_array($value)) {
            return '';
        }
        foreach (['text', 'content', 'value'] as $key) {
            if (array_key_exists($key, $value)) {
                return self::stringifyText($value[$key]);
            }
        }
        $parts = [];
        foreach ($value as $item) {
            $text = self::stringifyText($item);
            if ($text !== '') {
                $parts[] = $text;
            }
        }
        return implode('', $parts);
    }

    /** Safe parser observations only: never wire bodies, credentials, URLs or image data. */
    private static function protocolEvidence(array $state): array
    {
        $responses = (int)($state['responses_event_count'] ?? 0);
        $legacy = (int)($state['legacy_output_event_count'] ?? 0);
        $nativeStatus = (string)($state['native_response_status'] ?? '');
        $status = $responses > 0 ? $nativeStatus : (string)($state['finish_reason'] ?? '');
        if (!in_array($status, ['', 'completed', 'failed', 'incomplete', 'in_progress', 'stop', 'length', 'tool_calls', 'end_turn', 'max_tokens', 'stop_sequence'], true)) $status = 'other';
        return [
            'expected_native_responses' => !empty($state['responses_expected']),
            'branch' => $responses > 0 ? ($legacy > 0 ? 'mixed' : 'native_responses') : (!empty($state['anthropic']) ? 'anthropic_messages' : ($legacy > 0 ? 'legacy_sse' : 'unclassified_sse')),
            'native_event_count' => $responses, 'legacy_output_event_count' => $legacy,
            'terminal_seen' => $responses > 0 ? !empty($state['responses_terminal_seen']) : (!empty($state['anthropic']) ? !empty($state['anthropic_complete']) : !empty($state['legacy_terminal_seen'])),
            'terminal_status' => $status,
            'output_present' => $responses > 0 && array_key_exists('native_output_present', $state) ? (bool)$state['native_output_present'] : null,
            'usage_event_count' => (int)($state['usage_event_count'] ?? 0),
            'usage_sources' => array_values(array_intersect(['responses_native', 'anthropic_messages', 'compatible_sse'], array_keys($state['usage_sources'] ?? []))),
        ] + (isset($state['timing_ms']) ? ['timing_ms'=>$state['timing_ms']] : [])
          + (isset($state['transport']) ? ['transport'=>$state['transport']] : []);
    }

    private static function assertStreamComplete(array $state, ?string &$validationIssue = null, bool $terminalDecision = false):void
    {
        AnthropicMessagesAdapter::assertComplete($state);
        ResponsesMessagesAdapter::assertComplete($state, $validationIssue, $terminalDecision);
        if(empty($state['anthropic'])&&empty($state['responses'])&&empty($state['legacy_terminal_seen'])){
            $state['native_error_code']='legacy_missing_completion';
            throw self::providerException('文本模型响应中断，未收到完成回执；已保留收到的内容，费用待核对',false,$state);
        }
    }

    private static function providerException(string $message, bool $fallbackAllowed, array $state = []): Exception
    {
        $hasOutput = !empty($state['content']) || !empty($state['reasoning']) || !empty($state['tool_calls'])
            || (int)($state['delta_count'] ?? 0) > 0;
        $hasNativePartial = (!empty($state['anthropic']) || !empty($state['responses'])) && !empty($state['request_id']);
        $hasExpectedPartial = !empty($state['responses_expected']) && ($hasOutput || !empty($state['usage']));
        // OpenAI-compatible deltas are evidence of acceptance too, even without a final usage frame.
        $partial = $hasNativePartial || $hasExpectedPartial || $hasOutput || !empty($state['usage']) || !empty($state['acknowledged_dispatch']) ? [
            'content' => (string)($state['content'] ?? ''),
            'content_source' => (string)($state['content_source']??'content'),
            'protocol_evidence' => self::protocolEvidence($state),
            'provider_request_id' => (string)($state['request_id'] ?? ''),
            'upstream_task_id' => (string)($state['upstream_task_id'] ?? ''),
            'usage' => (array)($state['usage'] ?? []),
            // Never hand partial calls to Neuron or a delayed continuation.
            'tool_calls' => [],
            'protocol_diagnostic' => ['code' => (string)($state['native_error_code'] ?? 'native_stream_error'), 'last_event' => substr((string)($state['native_event_type'] ?? ''), 0, 80), 'provider_code' => (string)($state['native_provider_code'] ?? ''),
                'provider_type'=>(string)($state['native_provider_type']??''),'provider_message'=>(string)($state['native_provider_message']??''),'response_status'=>(string)($state['native_response_status']??''),
                'output_present'=>(bool)($state['native_output_present']??false),'output_items'=>(int)($state['native_output_item_count']??0),'visible_chars'=>mb_strlen((string)($state['content']??'')),'reasoning_chars'=>mb_strlen((string)($state['reasoning']??'')),
                'delta_count'=>(int)($state['delta_count']??0),'reasoning_delta_count'=>(int)($state['native_reasoning_delta_count']??0),'function_delta_count'=>(int)($state['native_function_delta_count']??0)]
                + (isset($state['native_validation_issue']) ? ['validation_issue'=>$state['native_validation_issue']] : []),
        ] : null;
        $gatewayRefunded = !empty($state['gateway_refunded']);
        $code = (string)($state['native_error_code'] ?? '');
        if ($gatewayRefunded) {
            $message = '模型响应未完整结束，本次未扣积分';
            $gatewayCode = (string)($state['native_provider_code'] ?? '');
            if (in_array($gatewayCode, ['provider_stream_incomplete', 'provider_stream_failed'], true)) $code = $gatewayCode;
        }
        return new MarketTextModelProviderException($message, $fallbackAllowed && !$hasOutput && $partial === null && !$gatewayRefunded, $partial, [], $code, $gatewayRefunded);
    }

    private static function providerError($payload): string
    {
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            $payload = is_array($decoded) ? $decoded : $payload;
        }
        if (is_array($payload)) {
            return UpstreamErrorMessageService::fromResponse($payload, '');
        }
        return self::friendlyError(trim(strip_tags((string)$payload)));
    }

    private static function friendlyError(string $message): string
    {
        $message = trim($message);
        if ($message !== '' && str_contains($message, 'SKU') && str_contains($message, '定价') && str_contains($message, '未配置')) {
            return '算力市场文本模型 SKU 定价未配置，请先同步/上架文本模型 SKU 并确认租户售价后再生成';
        }
        return UpstreamErrorMessageService::normalize($message);
    }

    private static function marketContext(array $model): array
    {
        $input = (array)($model['input'] ?? []);
        $output = (array)($model['output'] ?? []);
        $inputSkuId = (int)($input['sku_id'] ?? 0);
        $outputSkuId = (int)($output['sku_id'] ?? 0);
        $inputSkuKey = trim((string)($input['sku_key'] ?? ''));
        $outputSkuKey = trim((string)($output['sku_key'] ?? ''));
        return array_filter([
            'market_product_id' => (int)($model['product_id'] ?? 0),
            'market_sku_id' => $inputSkuId,
            'sku_id' => $inputSkuId,
            'market_sku_key' => $inputSkuKey,
            'sku_key' => $inputSkuKey,
            'pricing_sku_key' => $inputSkuKey,
            'market_input_sku_id' => $inputSkuId,
            'input_sku_id' => $inputSkuId,
            'market_input_sku_key' => $inputSkuKey,
            'input_sku_key' => $inputSkuKey,
            'input_pricing_sku_key' => $inputSkuKey,
            'market_output_sku_id' => $outputSkuId,
            'output_sku_id' => $outputSkuId,
            'market_output_sku_key' => $outputSkuKey,
            'output_sku_key' => $outputSkuKey,
            'output_pricing_sku_key' => $outputSkuKey,
            'price_source' => 'power_market_text_model',
        ], static fn($value) => $value !== '' && $value !== 0 && $value !== null);
    }

    private static function normalizeUsage(array $usage): array
    {
        $prompt = (int)($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0); $completion = (int)($usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0);
        $fields=['input'=>isset($usage['prompt_tokens'])||isset($usage['input_tokens']),
            'output'=>isset($usage['completion_tokens'])||isset($usage['output_tokens']),
            'total'=>isset($usage['total_tokens'])||isset($usage['totalTokens']),'valid'=>true];
        foreach(['prompt_tokens','input_tokens','completion_tokens','output_tokens','total_tokens','totalTokens'] as $key){
            if(isset($usage[$key])&&(!is_numeric($usage[$key])||!is_finite((float)$usage[$key])||(float)$usage[$key]<0||(float)$usage[$key]!==floor((float)$usage[$key])))$fields['valid']=false;
        }
        $cached = $usage['cached_input_tokens'] ?? $usage['prompt_tokens_details']['cached_tokens'] ?? $usage['input_tokens_details']['cached_tokens'] ?? 0;
        if (!is_numeric($cached) || (float)$cached < 0 || (float)$cached !== floor((float)$cached) || (float)$cached > $prompt) $fields['valid'] = false;
        return ['prompt_tokens' => max(0, $prompt), 'completion_tokens' => max(0, $completion), 'total_tokens' => max(0, (int)($usage['total_tokens'] ?? $usage['totalTokens'] ?? ($prompt + $completion))), 'provider_reported' => $usage['provider_reported'] ?? $usage !== [],
            'cached_input_tokens'=>max(0, (int)$cached),
            'token_fields'=>$usage['token_fields']??$fields];
    }

    private static function canSettleUsage(array $model, array $usage): bool
    {
        return self::canSettleUsageFromSnapshot([
            'input' => (array)($model['input'] ?? []),
            'output' => (array)($model['output'] ?? []),
        ], $usage);
    }

    private static function canSettleUsageFromSnapshot(array $snapshot, array $usage): bool
    {
        $prompt = (int)($usage['prompt_tokens'] ?? 0);
        $completion = (int)($usage['completion_tokens'] ?? 0);
        $total = (int)($usage['total_tokens'] ?? 0);
        $fields=$usage['token_fields']??['input'=>isset($usage['prompt_tokens']),'output'=>isset($usage['completion_tokens']),'total'=>isset($usage['total_tokens']),'valid'=>true];
        if(empty($fields['valid'])||$prompt<0||$completion<0||$total<0)return false;
        if(!empty($fields['input'])||!empty($fields['output'])){
            // Missing is not zero. Inconsistent totals are not a basis for a charge.
            return !empty($fields['input'])&&!empty($fields['output'])&&($prompt+$completion)>0
                &&(empty($fields['total'])||$total===$prompt+$completion);
        }
        if ($total <= 0) {
            return false;
        }
        $input = (array)($snapshot['input'] ?? []);
        $output = (array)($snapshot['output'] ?? []);
        return (float)($input['platform_price'] ?? 0) / MarketUsageSettlementService::unitSize($input) === (float)($output['platform_price'] ?? 0) / MarketUsageSettlementService::unitSize($output)
            && (float)($input['tenant_price'] ?? 0) / MarketUsageSettlementService::unitSize($input) === (float)($output['tenant_price'] ?? 0) / MarketUsageSettlementService::unitSize($output);
    }

    private static function protocol(string $default, array $protocols, string $modelCode = ''): string
    {
        $modelCode = strtolower(trim($modelCode));
        // Marketplace metadata can lag behind a product migration. Claude and
        // Anthropic models must never be sent through Chat Completions.
        if (preg_match('/(^|\s)(claude|anthropic)([^a-z0-9]|$)/', $modelCode) === 1) {
            return 'anthropic_messages';
        }
        $protocols = self::protocolList($protocols);
        $defaults = self::protocolList($default);
        $value = $defaults[0] ?? '';
        if ($value !== '' && ($protocols === [] || in_array($value, $protocols, true))) {
            return match ($value) {
                'openai_responses' => 'openai_responses',
                'anthropic_messages' => 'anthropic_messages',
                default => 'openai_chat',
            };
        }
        if (preg_match('/^gpt-5(?:[._-]|$)/i', $modelCode) && ($protocols === [] || in_array('openai_responses', $protocols, true))) {
            return 'openai_responses';
        }
        foreach (['openai_chat', 'openai_responses', 'openai_completions', 'anthropic_messages'] as $protocol) {
            if (in_array($protocol, $protocols, true)) {
                return $protocol;
            }
        }
        return $value !== '' ? $value : 'openai_chat';
    }

    private static function protocolForModel(array $model): string
    {
        $identity = implode(' ', [
            (string)($model['model_code'] ?? ''),
            (string)($model['provider_model'] ?? ''),
            (string)($model['channel_code'] ?? ''),
            (string)($model['name'] ?? ''),
        ]);
        return self::protocol((string)($model['protocol'] ?? ''), self::protocolList($model['protocols'] ?? []), $identity);
    }
    /** @return array<int,string> */
    private static function protocolList($value): array
    {
        $aliases = [
            'responses' => 'openai_responses',
            'openai_responses' => 'openai_responses',
            'messages' => 'anthropic_messages',
            'anthropic' => 'anthropic_messages',
            'anthropic_messages' => 'anthropic_messages',
            'chat' => 'openai_chat',
            'openai_chat' => 'openai_chat',
            'completions' => 'openai_completions',
            'openai_completions' => 'openai_completions',
        ];
        $items = [];
        foreach (is_array($value) ? $value : [$value] as $item) {
            foreach (preg_split('/[,|\s]+/', strtolower(trim((string)$item)), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $protocol) {
                $normalized = $aliases[$protocol] ?? '';
                if ($normalized !== '') {
                    $items[] = $normalized;
                }
            }
        }
        return array_values(array_unique($items));
    }
    private static function sourceBaseUrl(string $baseUrl): string { $parts = parse_url(trim($baseUrl)); if (!is_array($parts) || empty($parts['host'])) return rtrim($baseUrl, '/'); return (string)($parts['scheme'] ?? 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . (int)$parts['port'] : ''); }
    private static function arrayValue($value): array { if (is_array($value)) return $value; $decoded = is_string($value) ? json_decode($value, true) : []; return is_array($decoded) ? $decoded : []; }
    // Wallets and their independent ledgers use two decimals. Keep SKU unit
    // prices intact and round only the combined final charge, exactly once.
    private static function points($value): float { return round(max(0, (float)$value), 2); }
    private static function no(string $prefix): string { return $prefix . date('YmdHis') . strtoupper(substr(bin2hex(random_bytes(6)), 0, 10)); }
    private static function extra(AiAppTask $task, AiConsumptionLog $consumption, string $stage): array { return ['app_code' => (string)$task['app_code'], 'task_id' => (int)$task['id'], 'app_task_no' => (string)$task['task_no'], 'consumption_id' => (int)$consumption['id'], 'consume_no' => (string)$consumption['consume_no'], 'billing_stage' => $stage]; }
    private static function event(int $id, string $type, string $status, array $payload, int $elapsed = 0): void { AiConsumptionEvent::create(['consumption_id' => $id, 'event_type' => $type, 'event_status' => $status, 'attempt_no' => 1, 'payload_summary' => $payload, 'payload_ciphertext' => '', 'http_status' => 0, 'elapsed_ms' => $elapsed, 'create_time' => time()]); }
}
