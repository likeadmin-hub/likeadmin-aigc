<?php

namespace app\api\controller\app\aigc_short_drama;

use app\api\controller\BaseApiController;
use app\common\service\app\aigc_short_drama\AigcShortDramaService;
use app\common\service\app\aigc_short_drama\ShortDramaLocalScriptParseService;
use app\common\service\app\aigc_short_drama\ShortDramaStoryDraft;
use Exception;
use Throwable;
use think\facade\Log;

class ScriptPlanController extends BaseApiController
{
    /** Persist an editable story/outline draft without creating a generation task. */
    public function saveDraft()
    {
        try {
            return $this->success('保存成功', ShortDramaStoryDraft::save(
                (int)$this->request->tenantId,
                $this->userId,
                $this->request->post()
            ));
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        } catch (Throwable $e) {
            Log::write('AI short drama save draft failed: ' . $e->getMessage(), 'error');
            return $this->fail('保存失败，请稍后重试');
        }
    }

    public function upload()
    {
        try {
            return $this->success('上传成功', AigcShortDramaService::uploadScript((int)$this->request->tenantId, $this->userId));
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function parseUpload()
    {
        try {
            return $this->success('剧本解析任务已提交', AigcShortDramaService::parseUploadedScript(
                (int)$this->request->tenantId,
                $this->userId,
                $this->request->post()
            ));
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        } catch (Throwable $e) {
            Log::error('AI short drama script parse upload failed: ' . $e->getMessage());
            return $this->fail('剧本解析提交失败，请稍后重试');
        }
    }

    /** Create a project and submit its uploaded screenplay to the tenant file-qa app. */
    public function createParseUpload()
    {
        try {
            return $this->success('剧本解析任务已提交', AigcShortDramaService::createAndParseUploadedScript(
                (int)$this->request->tenantId,
                $this->userId,
                $this->request->post()
            ));
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        } catch (Throwable $e) {
            Log::error('AI short drama home script parse upload failed: ' . $e->getMessage());
            return $this->fail('剧本解析提交失败，请稍后重试');
        }
    }

    /** Stream a single / chunk / merge LLM Q&A step for browser-extracted screenplay text. */
    public function streamLocalParse()
    {
        @ignore_user_abort(true);
        @set_time_limit(0);
        @ini_set('zlib.output_compression', '0');
        @ini_set('implicit_flush', '1');
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        $this->prepareStreamResponse();
        $this->emitStreamPing();

        $params = $this->streamParams();
        $taskId = trim((string)($params['task_id'] ?? ''));
        $projectId = (int)($params['project_id'] ?? 0);

        try {
            ShortDramaLocalScriptParseService::streamStep(
                (int)$this->request->tenantId,
                $this->userId,
                $params,
                function (string $event, array $data) {
                    $this->emitStreamEvent($event, $data);
                }
            );
        } catch (Exception $e) {
            Log::write('AI short drama local script stream failed: ' . $e->getMessage(), 'error');
            $errorMsg = trim($e->getMessage()) !== '' ? $e->getMessage() : '剧本流式解析失败，请点击重试继续';
            if ($taskId !== '') {
                try {
                    AigcShortDramaService::markLocalScriptParseFailed((int)$this->request->tenantId, $this->userId, $taskId, $errorMsg, $projectId);
                } catch (Throwable $ignored) {
                }
            }
            $this->emitStreamEvent('error', [
                'message' => $errorMsg,
                'retryable' => false,
                'task_id' => $taskId,
                'status' => 'failed',
            ]);
        } catch (Throwable $e) {
            Log::write('AI short drama local script stream fatal: ' . $e->getMessage(), 'error');
            $errorMsg = '剧本流式解析失败，请点击重试继续';
            if ($taskId !== '') {
                try {
                    AigcShortDramaService::markLocalScriptParseFailed((int)$this->request->tenantId, $this->userId, $taskId, $errorMsg, $projectId);
                } catch (Throwable $ignored) {
                }
            }
            $this->emitStreamEvent('error', [
                'message' => $errorMsg,
                'retryable' => false,
                'task_id' => $taskId,
                'status' => 'failed',
            ]);
        }
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        exit;
    }

    /** Persist a browser-assembled screenplay plan directly into a ready story_outline_v2 task. */
    public function commitLocalParse()
    {
        try {
            return $this->success('剧本解析完成', AigcShortDramaService::commitLocalScriptParse(
                (int)$this->request->tenantId,
                $this->userId,
                $this->streamParams()
            ));
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        } catch (Throwable $e) {
            Log::error('AI short drama local script commit failed: ' . $e->getMessage());
            return $this->fail('剧本保存失败，请稍后重试');
        }
    }

    public function create()
    {
        try {
            return $this->success('创建成功', AigcShortDramaService::createScriptPlan((int)$this->request->tenantId, $this->userId, $this->request->post()));
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function detail()
    {
        try {
            return $this->success('获取成功', AigcShortDramaService::scriptPlanDetail(
                (int)$this->request->tenantId,
                $this->userId,
                (string)$this->request->get('task_id', ''),
                (int)$this->request->get('project_id', 0)
            ));
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        } catch (Throwable $e) {
            // Detail is polled during generation and while switching episodes.
            // Log an unexpected runtime failure, but return the normal API
            // envelope so callers can retry without a browser-level exception.
            Log::error('AI short drama script detail failed: ' . $e->getMessage());
            return $this->fail('请求异常，请稍后重试');
        }
    }

    public function stream()
    {
        @ignore_user_abort(true);
        @set_time_limit(0);
        @ini_set('zlib.output_compression', '0');
        @ini_set('implicit_flush', '1');
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        $this->prepareStreamResponse();
        $this->emitStreamPing();

        try {
            AigcShortDramaService::streamScriptPlan(
                (int)$this->request->tenantId,
                $this->userId,
                $this->streamParams(),
                function (string $event, array $data) {
                    $this->emitStreamEvent($event, $data);
                }
            );
        } catch (Exception $e) {
            Log::write('AI short drama script stream controller failed: ' . $e->getMessage(), 'error');
            $this->emitStreamEvent('error', ['message' => $e->getMessage()]);
        } catch (Throwable $e) {
            Log::write('AI short drama script stream controller fatal: ' . $e->getMessage(), 'error');
            $this->emitStreamEvent('error', ['message' => '生成失败，请稍后重试']);
        }
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        exit;
    }

    public function saveStoryboard()
    {
        try {
            return $this->success('保存成功', AigcShortDramaService::saveStoryboard((int)$this->request->tenantId, $this->userId, $this->request->post()), 1, 1);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        } catch (Throwable $e) {
            Log::write('AI short drama save storyboard failed: ' . $e->getMessage(), 'error');
            return $this->fail('保存失败，请稍后重试');
        }
    }

    public function insertStoryboardShot()
    {
        try {
            return $this->success('新增成功', AigcShortDramaService::insertStoryboardShot((int)$this->request->tenantId, $this->userId, $this->request->post()), 1, 1);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        } catch (Throwable $e) {
            Log::write('AI short drama insert storyboard shot failed: ' . $e->getMessage(), 'error');
            return $this->fail('新增分镜失败，请稍后重试');
        }
    }

    public function copyStoryboardShot()
    {
        try {
            return $this->success('复制成功', AigcShortDramaService::copyStoryboardShot((int)$this->request->tenantId, $this->userId, $this->request->post()), 1, 1);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        } catch (Throwable $e) {
            Log::write('AI short drama copy storyboard shot failed: ' . $e->getMessage(), 'error');
            return $this->fail('复制分镜失败，请稍后重试');
        }
    }

    public function deleteStoryboardShot()
    {
        try {
            return $this->success('删除成功', AigcShortDramaService::deleteStoryboardShot((int)$this->request->tenantId, $this->userId, $this->request->post()), 1, 1);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        } catch (Throwable $e) {
            Log::write('AI short drama delete storyboard shot failed: ' . $e->getMessage(), 'error');
            return $this->fail('删除分镜失败，请稍后重试');
        }
    }

    public function saveVisualPlan()
    {
        try {
            return $this->success('保存成功', AigcShortDramaService::saveVisualPlan((int)$this->request->tenantId, $this->userId, $this->request->post()), 1, 1);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        } catch (Throwable $e) {
            Log::write('AI short drama save visual plan failed: ' . $e->getMessage(), 'error');
            return $this->fail('保存失败，请稍后重试');
        }
    }

    public function message()
    {
        try {
            return $this->success('提交成功', AigcShortDramaService::message((int)$this->request->tenantId, $this->userId, $this->request->post()));
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function retry()
    {
        try {
            $post = $this->request->post();
            $overrides = array_intersect_key($post, array_flip(['model_selections', 'model_id']));
            return $this->success('重试成功', AigcShortDramaService::retry(
                (int)$this->request->tenantId,
                $this->userId,
                (string)($post['task_id'] ?? ''),
                filter_var($post['confirm_interrupted_retry'] ?? false, FILTER_VALIDATE_BOOLEAN),
                $overrides
            ));
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function cancel()
    {
        try {
            return $this->success('取消成功', AigcShortDramaService::cancel((int)$this->request->tenantId, $this->userId, (string)$this->request->post('task_id', '')), 1, 1);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }

    private function emitStreamEvent(string $event, array $data): void
    {
        echo 'event: ' . $event . "\n";
        echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
        @ob_flush();
        @flush();
    }

    private function prepareStreamResponse(): void
    {
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-transform');
        header('Connection: keep-alive');
        header('Content-Encoding: none');
        header('X-Accel-Buffering: no');
    }

    private function emitStreamPing(): void
    {
        // Establish an unbuffered SSE response before the model's first token arrives.
        echo ': stream-ready ' . str_repeat(' ', 2048) . "\n\n";
        @ob_flush();
        @flush();
    }

    private function streamParams(): array
    {
        $params = $this->request->post();
        if (!empty($params)) {
            return $params;
        }
        $raw = file_get_contents('php://input');
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $json = json_decode($raw, true);
        return is_array($json) ? $json : [];
    }
}
