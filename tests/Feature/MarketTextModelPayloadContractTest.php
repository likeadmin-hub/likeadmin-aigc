<?php

namespace Tests\Feature;

use app\common\service\power\MarketTextModelRuntimeService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class MarketTextModelPayloadContractTest extends TestCase
{
    public function testK3EffortOnlyForBoundedAgentProposals(): void
    {
        $method = new ReflectionMethod(MarketTextModelRuntimeService::class, 'proposalParams');
        $model = ['model_code' => 'kimi-k3', 'protocol' => 'openai_chat'];
        $request = ['source_app_code' => 'aigc_llm', '_short_agent_proposal' => true,
            '_agent_tool_history' => true, 'enable_thinking' => false];
        $params = ['stream_options' => ['include_usage' => true], 'enable_thinking' => false];
        $adapted = $method->invoke(null, $model, $request, $params);
        self::assertSame(['stream_options' => $params['stream_options'], 'reasoning_effort' => 'low'], $adapted);
        foreach (['_agent_tool_history', '_short_agent_proposal', 'source_app_code', 'enable_thinking'] as $key) {
            $ordinary = $request;
            unset($ordinary[$key]);
            self::assertSame($params, $method->invoke(null, $model, $ordinary, $params));
        }
        self::assertSame($params, $method->invoke(null, ['model_code'=>'other'] + $model, $request, $params));
        self::assertSame($params, $method->invoke(null, ['protocol'=>'anthropic_messages'] + $model, $request, $params));
        self::assertSame('high', $method->invoke(null, $model, $request, ['reasoning_effort'=>'high'])['reasoning_effort']);
        $transport = new ReflectionMethod(MarketTextModelRuntimeService::class, 'transportPayload');
        $body = $transport->invoke(null, 'openai_chat', $model, [['role'=>'user','content'=>'test']], 'system',
            1024, $adapted, ['include_market_context'=>false]);
        self::assertSame('low', $body['reasoning_effort']);
        self::assertArrayNotHasKey('enable_thinking', $body);
        self::assertArrayNotHasKey('_short_agent_proposal', $body);
    }

    public function testShortDramaK3MapsThinkingOptOutToLowEffortAndReservesHeadroom(): void
    {
        $shortDramaParams = new ReflectionMethod(MarketTextModelRuntimeService::class, 'shortDramaK3Params');
        $shortDramaMax = new ReflectionMethod(MarketTextModelRuntimeService::class, 'shortDramaK3MaxTokens');
        $retry = new ReflectionMethod(MarketTextModelRuntimeService::class, 'compatibleGenerationParams');

        $kimi = ['model_code' => 'kimi-k3', 'protocol' => 'openai_chat', 'context_window' => 0, 'max_tokens' => 0];
        $qwen = ['model_code' => 'Qwen3.8-Omni-Flash', 'protocol' => 'openai_chat', 'context_window' => 1000000, 'max_output_tokens' => 131072];
        $params = ['stream_options' => ['include_usage' => true], 'enable_thinking' => false];

        $adapted = $shortDramaParams->invoke(null, $kimi, ['source_app_code' => 'aigc_short_drama'], 'aigc_short_drama', $params);
        self::assertSame(['stream_options' => ['include_usage' => true], 'reasoning_effort' => 'low'], $adapted);
        self::assertSame($params, $shortDramaParams->invoke(null, $kimi, ['source_app_code' => 'aigc_llm'], 'aigc_llm', $params));
        self::assertSame($params, $shortDramaParams->invoke(null, $qwen, ['source_app_code' => 'aigc_short_drama'], 'aigc_short_drama', $params));

        $responsesAdapted = $shortDramaParams->invoke(null, ['protocol' => 'openai_responses'] + $kimi, ['source_app_code' => 'aigc_short_drama'], 'aigc_short_drama', $params);
        self::assertSame(['effort' => 'low'], $responsesAdapted['reasoning'] ?? null);
        self::assertArrayNotHasKey('enable_thinking', $responsesAdapted);

        $messages = [['role' => 'user', 'content' => '生成短剧剧本 JSON']];
        self::assertSame(16384, $shortDramaMax->invoke(null, $kimi, [], 'aigc_short_drama', 1200, $messages, 'system'));
        self::assertSame(16384, $shortDramaMax->invoke(null, $kimi, [], 'aigc_short_drama', 4096, $messages, 'system'));
        self::assertSame(20480, $shortDramaMax->invoke(null, $kimi, [], 'aigc_short_drama', 8192, $messages, 'system'));
        self::assertSame(24288, $shortDramaMax->invoke(null, $kimi, [], 'aigc_short_drama', 12000, $messages, 'system'));
        self::assertSame(8192, $shortDramaMax->invoke(null, array_replace($kimi, ['max_output_tokens' => 8192]), [], 'aigc_short_drama', 4096, $messages, 'system'));
        self::assertSame(4096, $shortDramaMax->invoke(null, $qwen, [], 'aigc_short_drama', 4096, $messages, 'system'));
        self::assertSame(4096, $shortDramaMax->invoke(null, $kimi, [], 'aigc_llm', 4096, $messages, 'system'));

        self::assertSame([
            'params' => ['stream_options' => ['include_usage' => true]],
            'reason' => 'provider_unsupported_optional_parameter',
            'removed_params' => ['reasoning_effort'],
            'temperature' => null,
        ], $retry->invoke(null, 'InvalidParameter: reasoning_effort is not supported', $adapted));
    }

    public function testFirstTextRequestKeepsLocalBillingFieldsOffEveryNativeProtocol(): void
    {
        $initial = new ReflectionMethod(MarketTextModelRuntimeService::class, 'initialTransportOptions');
        $transport = new ReflectionMethod(MarketTextModelRuntimeService::class, 'transportPayload');
        $model = ['product_id' => 123, 'model_code' => 'fixture-text', 'channel_code' => 'fixture',
            'input' => ['sku_id' => 4, 'sku_key' => 'local_input'],
            'output' => ['sku_id' => 5, 'sku_key' => 'local_output']];
        foreach (['openai_chat', 'openai_responses', 'anthropic_messages'] as $protocol) {
            foreach ([[], ['_agent_tool_history' => true], ['_disable_compatibility_retry' => true]] as $request) {
                $options = $initial->invoke(null, $model, $request, false);
                self::assertFalse($options['include_market_context']);
                // Even stale transport flags and model parameter overrides
                // cannot turn local billing selectors into provider input.
                $options['include_market_context'] = true;
                $body = $transport->invoke(null, $protocol, $model,
                    [['role' => 'user', 'content' => 'hello']], 'system', 128,
                    ['market_product_id' => 999, 'sku_key' => 'local_override', 'input_pricing_sku_key' => 'local_override'], $options);
                foreach (['market_product_id', 'sku_id', 'sku_key', 'market_input_sku_id', 'input_pricing_sku_key', 'output_sku_key', 'price_source'] as $key) {
                    self::assertArrayNotHasKey($key, $body);
                }
                self::assertSame('fixture-text', $body['model']);
                self::assertSame('fixture', $body['channel']);
                self::assertTrue($body['stream']);
                self::assertNotEmpty($body[$protocol === 'openai_responses' ? 'input' : 'messages']);
            }
        }
    }

    public function testAnthropicTerminalEventDoesNotEraseOutputTruncation(): void
    {
        $parse = new ReflectionMethod(MarketTextModelRuntimeService::class, 'parseProviderPayload'); $parse->setAccessible(true);
        $apply = new ReflectionMethod(MarketTextModelRuntimeService::class, 'applyStreamEvent'); $apply->setAccessible(true);
        $state = ['request_id' => '', 'emitted_request_id' => '', 'content' => '', 'reasoning' => '', 'tool_calls' => []]; $emit = static function () {};
        foreach ([['type' => 'message_delta', 'delta' => ['stop_reason' => 'max_tokens']], ['type' => 'message_stop']] as $payload) {
            $event = $parse->invoke(null, $payload, '', true);
            $apply->invokeArgs(null, [$event, &$state, $emit]);
        }
        self::assertSame('max_tokens', $state['finish_reason']);
        self::assertSame('', $state['content'], 'Stop metadata is not model output');
        $event = $parse->invoke(null, ['choices' => [['message' => ['content' => '{}'], 'finish_reason' => 'length']]], '', false);
        self::assertSame('length', $event['finish_reason']);
    }
    public function testSyncedCommaSeparatedProtocolsAreParsedBeforeSelectingPayloadContract(): void
    {
        $protocol = new ReflectionMethod(MarketTextModelRuntimeService::class, 'protocolForModel');
        $protocol->setAccessible(true);

        foreach (['gpt-5.5', 'gpt-5.4', 'gpt-5.3-codex'] as $modelCode) {
            self::assertSame('openai_responses', $protocol->invoke(null, [
                'model_code' => $modelCode,
                'protocols' => 'openai_responses',
            ]));
            self::assertSame('openai_responses', $protocol->invoke(null, [
                'model_code' => $modelCode,
                'protocols' => '',
            ]));
        }
        self::assertSame('openai_chat', $protocol->invoke(null, [
            'model_code' => 'DeepSeek-V4-Pro',
            'protocols' => 'openai_chat,openai_responses,openai_completions,anthropic_messages',
        ]));
        self::assertSame('openai_chat', $protocol->invoke(null, [
            'model_code' => 'Qwen3.5-27B-Claude-4.6-Opus-Reasoning-Distilled',
            'protocols' => 'openai_chat,openai_responses,openai_completions,anthropic_messages',
        ]));
        self::assertSame('anthropic_messages', $protocol->invoke(null, [
            'model_code' => 'claude-sonnet-5',
            'protocols' => 'anthropic_messages',
        ]));
    }

    public function testTextModelRequestPayloadMatchesSelectedProtocol(): void
    {
        $payload = new ReflectionMethod(MarketTextModelRuntimeService::class, 'requestPayload');
        $payload->setAccessible(true);
        $messages = [['role' => 'user', 'content' => 'hello']];

        $responsesPayload = $payload->invoke(null, 'openai_responses', [
            'model_code' => 'gpt-5.5',
        ], $messages, 'system text', 2048, ['temperature' => 0.7, 'stream_options' => ['include_usage' => true]]);
        self::assertSame('gpt-5.5', $responsesPayload['model']);
        self::assertSame('system text', $responsesPayload['instructions']);
        self::assertSame($messages, $responsesPayload['input']);
        self::assertSame(2048, $responsesPayload['max_output_tokens']);
        self::assertArrayNotHasKey('messages', $responsesPayload);
        self::assertArrayNotHasKey('max_tokens', $responsesPayload);
        self::assertArrayNotHasKey('stream_options', $responsesPayload);

        $anthropicPayload = $payload->invoke(null, 'anthropic_messages', [
            'model_code' => 'claude-sonnet-5',
        ], $messages, 'system text', 2048, ['temperature' => 0.7, 'top_p' => 0.9, 'presence_penalty' => 0.1]);
        self::assertSame('claude-sonnet-5', $anthropicPayload['model']);
        self::assertSame([['role' => 'user', 'content' => [['type' => 'text', 'text' => 'hello']]]], $anthropicPayload['messages']);
        self::assertSame('system text', $anthropicPayload['system']);
        self::assertSame(2048, $anthropicPayload['max_tokens']);
        self::assertSame(0.7, $anthropicPayload['temperature']);
        self::assertArrayNotHasKey('top_p', $anthropicPayload);
        self::assertArrayNotHasKey('presence_penalty', $anthropicPayload);

        $chatPayload = $payload->invoke(null, 'openai_chat', [
            'model_code' => 'DeepSeek-V4-Pro',
        ], $messages, 'system text', 2048, ['temperature' => 0.7, 'stream_options' => ['include_usage' => true]]);
        self::assertSame('DeepSeek-V4-Pro', $chatPayload['model']);
        self::assertSame([['role' => 'system', 'content' => 'system text'], $messages[0]], $chatPayload['messages']);
        self::assertSame(2048, $chatPayload['max_tokens']);
        self::assertSame(['include_usage' => true], $chatPayload['stream_options']);
    }

    public function testSchemaLessReasoningModelCanExplicitlyDisableThinking(): void
    {
        $generationParams = new ReflectionMethod(MarketTextModelRuntimeService::class, 'generationParams');
        $generationParams->setAccessible(true);

        self::assertSame([
            'enable_thinking' => false,
            'stream_options' => ['include_usage' => true],
        ], $generationParams->invoke(null, [
            'model_code' => 'DeepSeek-V4-Pro',
            'default_params' => [],
            'params_schema' => [],
        ], [
            'enable_thinking' => false,
            'temperature' => 0.7,
        ]));
    }

    public function testUnsupportedSchemaLessThinkingParameterCanBeRemovedOnRetry(): void
    {
        $retry = new ReflectionMethod(MarketTextModelRuntimeService::class, 'compatibleGenerationParams');
        $retry->setAccessible(true);

        self::assertSame([
            'params' => [],
            'reason' => 'provider_unsupported_optional_parameter',
            'removed_params' => ['enable_thinking'],
            'temperature' => null,
        ], $retry->invoke(null, 'unknown parameter: enable_thinking', [
            'enable_thinking' => false,
        ]));
    }

    public function testProviderRejectedMarketContextIsRetriedWithoutLeakingBillingSelectors(): void
    {
        $retry = new ReflectionMethod(MarketTextModelRuntimeService::class, 'compatibleTransportOptions');
        $retry->setAccessible(true);

        self::assertSame([
            'params' => [],
            'transport' => ['include_market_context' => false, 'include_channel' => true],
            'reason' => 'provider_rejected_market_transport_context',
            'removed_params' => ['market_transport_context'],
            'temperature' => null,
        ], $retry->invoke(null, 'invalid_request_error: Unsupported parameter: input_pricing_sku_key', [
            'include_market_context' => true,
            'include_channel' => true,
        ]));
    }

    public function testTransportRetryDoesNotMaskAnUnrelatedInvalidRequest(): void
    {
        $retry = new ReflectionMethod(MarketTextModelRuntimeService::class, 'compatibleTransportOptions');
        $retry->setAccessible(true);

        self::assertNull($retry->invoke(null, 'invalid_request_error: Unsupported parameter: unsupported_feature', [
            'include_market_context' => true,
            'include_channel' => true,
        ]));
    }

    public function testTextModelErrorsKeepCodesAndParameterDetails(): void
    {
        $error = new ReflectionMethod(MarketTextModelRuntimeService::class, 'providerError');
        $error->setAccessible(true);

        self::assertSame('AccessDenied：上游暂时无法处理该模型，请稍后重试或切换模型', $error->invoke(null, [
            'error' => ['code' => 'AccessDenied', 'message' => 'model access is denied'],
        ]));
        self::assertSame('InvalidParameter：max_tokens must be less than 8192', $error->invoke(null, [
            'error' => ['code' => 'InvalidParameter', 'message' => 'max_tokens must be less than 8192'],
        ]));
        self::assertSame('上游暂时无法处理该模型，请稍后重试或切换模型', $error->invoke(null, [
            'error' => ['message' => 'provider is temporarily unavailable'],
        ]));
    }

    public function testClaudeCodeOnlyUpstreamErrorDoesNotExposePlaceholderCode(): void
    {
        $error = new ReflectionMethod(MarketTextModelRuntimeService::class, 'providerError');
        $error->setAccessible(true);

        self::assertSame('当前模型仅支持已授权的 Claude Code 渠道，不能通过当前算力市场转发。请切换模型，或由管理员配置官方 Claude API 渠道', $error->invoke(null, [
            'error' => [
                'code' => '<nil>',
                'message' => 'We have detected an anomaly in your client. Please use the standard Claude Code client for requests.',
            ],
        ]));
    }
}
