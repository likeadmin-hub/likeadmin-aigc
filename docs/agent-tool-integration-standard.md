# Agent 工具标准化接入规范（v1）

本规范定义 **LikeAdmin AIGC SaaS** 首页及工作区 Agent 接入新工具的统一标准。
遵循 **能力接缝（Capability Seam）** 原则：新工具只需实现 1 个标准 Provider 类并在 `server/config/agent_tools.php` 注册 1 行，即可自动接入：
- 模型自动发现（`find_creation_tools` / `describe_creation_tool`）
- 参数校验与算力预估（`plan_creation`）
- 同步执行或后台异步 Job 提交（`execute`）
- 后台进度回查、卡片展示与对话内实时查进度（`query` / `task_state`）
- 任务取消（`cancel`）
- 前端 `/app.aigc_llm.agent/config` 动态工具元数据展示（无需前端硬编码工具表）

---

## 1. 架构契约

```text
Agent 对话流（直连 SSE）
   │
   ├─ 发现工具 / 拼装提示词 ──▶ AgentToolRegistry::available() / promptHints()
   ├─ 预检与估价（无副作用） ──▶ Provider::prepare($run, $params)
   ├─ 提交执行 / 创建 Job    ──▶ Provider::execute($prepared)  ──▶ 异步工具立刻返回 task_id，主对话不阻塞
   ├─ 查进度（卡片 + 对话问进度）▶ Provider::query($run, $taskId)
   └─ 取消任务               ──▶ Provider::cancel($run, $taskId)
```

核心接口文件：
- 接口：`server/app/common/service/agent/contract/AgentToolProviderInterface.php`
- 通用基类：`server/app/common/service/agent/contract/AbstractAgentToolProvider.php`
- 应用中心创作工具基类：`server/app/common/service/agent/tools/providers/AbstractCreationAppToolProvider.php`
- 注册中心：`server/app/common/service/agent/tools/AgentToolRegistry.php`
- 声明式注册表：`server/config/agent_tools.php`

---

## 2. 接入步骤（只需 2 步）

### 第 1 步：实现工具 Provider 类

在 `server/app/common/service/agent/tools/providers/`（或应用自己的目录）创建类，实现 `AgentToolProviderInterface`（推荐继承 `AbstractAgentToolProvider` 或 `AbstractCreationAppToolProvider`）。

#### `descriptor()` 必填字段契约

| 字段 | 类型 | 说明 |
| :--- | :--- | :--- |
| `code` | `string` | 唯一工具编码，匹配 `^[a-z][a-z0-9_]{1,63}$`（如 `aigc_product_image`） |
| `name` | `string` | 面向用户的中文名称（如 `AI 商品图`） |
| `description` | `string` | 模型用于判断是否调用该工具的简明描述 |
| `category` | `string` | `media` \| `audio` \| `document` \| `reader` \| `studio` \| `custom` |
| `model_type` | `string` | 模型偏好槽位（`image` / `video` / `music` / `voice` / `''`） |
| `execution_mode` | `string` | `sync`（秒级同步返回）或 `async_job`（提交后台异步任务） |
| `billing_mode` | `string` | `free` \| `quote_confirm`（先出方案卡片确认再扣费） \| `direct` |
| `output_kind` | `string` | `image` \| `video` \| `audio` \| `document` \| `text` \| `json` |
| `input_types` | `string[]` | 输入类型提示，如 `['text', 'image']` |
| `version` | `string` | 工具契约版本，如 `home-1`（参数不兼容变更时递增） |
| `prompt_hint` | `string` | 仅在该工具启用时才拼入 System Prompt 的简短约束 |
| `supports_cancel` | `bool` | 是否支持 `cancel()` 取消进行中的任务 |

### 第 2 步：在 `server/config/agent_tools.php` 注册

```php
return [
    'providers' => [
        // 已有内置工具...
        \app\common\service\agent\tools\providers\MyNewToolProvider::class,
    ],
];
```

---

## 3. 最小标准模板

### 模板 A：基于应用中心的新创作工具（异步 Job）

```php
<?php
declare(strict_types=1);

namespace app\common\service\agent\tools\providers;

use app\common\service\app\aigc_product_image\AigcProductImageService;

final class ProductImageToolProvider extends AbstractCreationAppToolProvider
{
    public function descriptor(): array
    {
        return [
            'code' => 'aigc_product_image',
            'name' => 'AI 商品图',
            'description' => '上传商品原图生成电商场景图或白底图',
            'category' => 'media',
            'model_type' => 'image',
            'execution_mode' => 'async_job',
            'billing_mode' => 'quote_confirm',
            'output_kind' => 'image',
            'input_types' => ['text', 'image'],
            'version' => 'home-1',
            'prompt_hint' => '需要商品原图 file_id 与目标场景描述，先估价再提交。',
            'supports_cancel' => false,
        ];
    }

    protected function serviceClass(): string
    {
        return AigcProductImageService::class;
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'prompt' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4000],
                'reference_images' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 4,
                    'items' => ['type' => 'string', 'pattern' => '^of_[a-f0-9]{32}$'],
                ],
                'ratio' => ['type' => 'string'],
            ],
            'required' => ['prompt', 'reference_images'],
            'additionalProperties' => false,
        ];
    }

    protected function quoteAndFinalize(int $tenantId, int $userId, array $run, array &$params, string $modelSelection): array
    {
        // 返回标准 ['tenant' => float, 'user' => float, 'snapshot' => [...]]
        return AigcProductImageService::quote($tenantId, $userId, $params);
    }
}
```

### 模板 B：独立轻量同步工具（如外部查询 / 数据处理）

继承 `AbstractAgentToolProvider`，实现 `descriptor()`、`isAvailable()`、`schema()`、`describe()`、`prepare()`、`execute()`、`query()` 即可；同步工具在 `execute()` 返回 `['task_id' => ..., 'status' => 'success', 'result' => ...]`。

---

## 4. 安全与计费红线（验收必查）

1. **租户隔离与准入**：`isAvailable()` 与 `prepare()` / `execute()` 必须校验当前 `tenant_id` 与 `user_id` 对应用及模型的实时权限；关闭三方模型或停用应用后必须立即可见性消失。
2. **预检无副作用**：`prepare()` 只能做参数校验、素材鉴权和报价计算，**禁止扣减积分、禁止调用付费上游**。
3. **禁止裸 URL 注入**：模型传入的文件必须使用本会话授权的 `of_[a-f0-9]{32}` `file_id`，由服务端经 `OpenMaterials::resolve()` 解析并校验归属与安全地址。
4. **异步不阻塞对话**：耗时超过 3 秒的工具必须采用 `execution_mode = 'async_job'`，`execute()` 提交后立刻返回 `task_id` 与 `status = 'running'`，由后台轮询与 `query()` 汇报进度。
5. **进度标准化**：`query()` 返回的结果应包含可被 `AbstractAgentToolProvider::summarizeJobProgress()` 识别的 `status`、`progress`、`error` 及产物 URL/列表，确保用户可在对话里随时问“任务进度怎么样了”。
6. **可读错误**：面向用户的参数错误或渠道不可用抛 `\InvalidArgumentException`（或已脱敏文案），严禁向前端或模型暴露上游密钥、内部路径、SQL 或堆栈。

---

## 5. 验收检查清单

- [ ] `AgentToolRegistry::get($code)` 可正确解析并通过 `validateDescriptor()`。
- [ ] 租户停用该应用时，`GET /app.aigc_llm.agent/config` 的 `tools` 与 `tool_descriptors` 中不包含该工具。
- [ ] `prepare()` 对非法参数、越权 `file_id` 抛出明确 `\InvalidArgumentException` 且不扣费。
- [ ] `execute()` 重复提交幂等安全；异步工具返回后同会话可立即继续对话并可通过 `task_state` 查到真实进度。
- [ ] 工具完成后成品自动进入会话作品区，且前端可按对应格式（图片/视频/音频/文档）正常预览与下载。
