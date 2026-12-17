# Agent 任务与专业执行器试点

## 试点范围

当前完整写入示例是 PC 主对话到可编辑演示文稿。图像、视频可生成待确认方案，文档走现有作品服务，画布只验证授权读取任务。暂不将短剧、画布写入、音视频生产或所有客户端称为已完成迁移。

| 层 | 实现 | 负责的行为 |
| --- | --- | --- |
| 任务 | AgentTask、TaskCoordinator、TaskJournal | 根运行作为 task.id，跨回合以 source_task_id 表达引用，关联专业执行、命令、版本和回执 |
| 决策 | AgentKernel、AgentRuntime、TaskPlanner | 按已登记的动作和依赖推进，执行器持有租约与状态写入权 |
| 工具 | AgentTurn、AgentCapabilityCatalog、TaskAdapter | 服务器依据已有任务选择一个执行器。入口限制可写类型，查看、咨询、提交授权分开校验 |
| 模型与消耗 | AgentTextAdmission、MarketTextModelRuntimeService、TaskCharges | 限额试验按调用上界准入。沿用原价格与结算，汇总实际、占用和待核对笔数 |
| 上下文 | AgentTopicService、AgentWorkspaceScope、PresentationSelection、PptMemory | 同租户、用户、工作区、主题、作品版本、页码和允许的偏好。临时要求不写入长期偏好 |
| 对话与作品 | AgentExecutionService、AgentPresentation、PresentationProgress、Projects | 一张卡片持续呈现专业执行。保持原有 Studio 排版、素材、审稿、重试、编辑和导出逻辑 |

## 兼容和范围

1. 配置位于 config/agent_engine.php。agent_engine.observe_tenants 与 agent_engine.pilot_tenants 接受逗号分隔的租户编号。缺省均为空。两者有交集时采用 pilot。不要把本机名单提交到仓库。
2. 主对话 PC 客户端带 `presentation_client=pc-v2` 与 `task_client=pc-v2`。直接生成模式下，服务端为明确的制稿请求试算后入队。询问模式在会话卡确认一次后入队。制稿沿用本轮费用上限，后台执行大纲、排版和检查。历史运行和 `pc-v1` 客户端沿用各自的确认流程。
3. 复用原有运行、事件、项目、子运行、版本及价格表。未新增数据库结构、应用编码、菜单、套餐或后台队列。扩展字段为可选。不要在用户编辑的内容或模型参数里携带服务端权限。
4. 关闭或缩小租户名单后按本机部署方式重载服务和长期运行的队列进程。先确认没有正在处理的任务。恢复前核账并核对作品版本。不要启动第二个执行方补交已受理的动作。

## 接口行为

主对话使用现有 submit、detail、runs 与流接口。根对话运行成功表示该轮回复落库，交付由 task.state 和 verified_revision 单独判定。内容或权限无法确认时返回 unavailable，不返回专业卡片。来源读取受限时不能用聊天中历史文字顶替当前作品。查进度只读取现有状态。

| 字段 | 约定 |
| --- | --- |
| id、session_id、entry | 运行、所属会话和进入时的工具。auto 可路由到受支持的作品类型 |
| adapter、artifact_id、revision、verified_revision | 执行器、专业作品及版本。只有对应已检查版本允许从主卡导出 |
| run_id、seq、cursor、plan_version | 专业子运行与其序号、根事件游标、计划版本。重连读取完整快照，子运行编号变更后序号可重新计数 |
| source_task_id、reference | 上游根任务和绑定的项目、版本、页码。stale 为真时重新读取，不继承旧授权 |
| charge_scope、charges | turn 只表示当前对话，task 汇总主轮和该作品所有关联执行。估算不作为实际扣费，不累加被引用作品的旧账 |
| completed、planned、remaining_images、quality | 已存页、大纲进度、仍在处理的配图位置、独立审稿页和待处理问题。已审页可以仍需重排 |

quality 的可选数组都用从 1 开始的页码。review_pages 是拿到初审回执的页，unreviewed 是缺少初审的页，deferred_pages 是还未重排的页，pending_verification 是缺少有效复核结果的页，issue_pages 是仍有内容或版面问题的页。初审计数达到总页数仍可能有待复核页。只有状态 delivered 且 verified_revision 等于当前版本才可展示已检查的交付入口。复核失败保留原稿，历史任务不会自动覆盖或补收费用。

长稿试点复用现有报价和审稿时限。先分批写入和初审，再按页风险排序。每次重排前核对剩余时间，优先保留生成候选与比较所需时间，余量充足才尝试第二个设计。未处理的页单列显示。运行中的排程存于既有任务上下文，不增加数据库表。

新增 POST taskCommand。请求包含 run_id（根任务）、session_id、command_id（16 至 96 位字母数字、下划线或连字符）、plan_version、revision、child_id、action。可按动作附 instruction、from_page。专业执行器决定动作是否合法，PPT 允许 guide、replace、steer、cancel。相同命令重试返回当前快照并保留原命令回执，不重做操作。异参复用同键、陈旧版本和跨会话请求被拒绝。制稿采用服务端报价，按本轮生成模式取得授权。

## 接入另一个执行器

- 给 TaskAdapter 提供只读的归属判定与快照函数。可写执行器显式声明动作清单并再次校验权限和版本。多个执行器同时声称归属时拒绝执行。不要在公共类中解释页码、画布节点、镜头字段或模型私有参数。
- 通过 AgentExecutionService 的 taskAdapter 注册该执行器。在原有业务事务中调用 TaskCoordinator::apply，锁定根运行和专业状态，并原子记录 task.command。权限由已保存的归属、授权和业务状态决定。模型不能自行选择绕过该边界。
- 只传专业阶段、可公开的进度、动作结果、已保存版本和已核实回执。内部调用参数、素材路径、供应商密钥、模型内部推理与个人隐私不得进入任务摘要。
- 先验证无副作用适配器、只读、未注册、双重归属、越权、撤销、幂等、过期写入、崩溃恢复、重连和账本一致性，再逐步评估受限写入。

## PC 创作试点与框架边界

新 PC 主对话使用现有的 `pc-v2` 协商。仅 `pilot`、无独立工作区且决策版本为 17 的运行启用创作清单。会话和队列仍保留各自冻结的版本。配置 `agent_engine.decision_version=16` 可让后续新请求回到兼容路径，不会替换已持久化的任务或撤回外部提交。SDK 回退须配套还原使用它的代码、锁文件和依赖，并在核账和排空工作进程后按部署流程重载。

- 直接回复与单次决策保留短路径。需要多轮调用工具时，主对话通过 `CreativeAgent` 进入 Neuron AI 4.1.34 的对话节点。自定义工具节点负责整批校验，在可能产生副作用之前检查业务租约、取消、执行权限和幂等记录。框架心跳不会代替业务检查。
- SDK 级的中断和取消只作用于对应线程内尚未执行的调用。主对话拒绝把要求 SDK 审批的工具注册到业务批量执行路径。已提交的外部任务继续通过原来的任务号查询和对账，不能通过重新运行框架或撤销对话触发重试或退款。
- 自动执行必须有当前用户对相应成品的明确要求。列举、咨询、待确认、附条件的费用约束、跨类型误选和规格冲突不能扩大授权。多个图片阶段还需按顺序区分交付类型。只要求看方案时沿用询问流程。提供商明确报告截断或过滤时不执行不完整的动作，保留推理用量记录。

### 进度与交付

主对话的 `task.delivery` 扩展字段均可缺省。专业 PPT 子任务继续使用自己的审稿、版本、进度与导出状态。旧客户端可继续读取已有字段。

| 字段 | 解释 |
| --- | --- |
| `items[]` | 每项给出 kind、label、tool、count 和 received。以本次要求和可归属的结果核对数量，已移除、已替代、错误或重复的回执不能补数 |
| `writing[]` | 复合创作中随首次决策保存的独立文字，提供 kind 和 text。仅接受要求内的种类及数量。PC 按纯文本展示，不传给媒体执行器 |
| `unverified[]` | 以 step_id 和 fields 标记缺少实测的 ratio 或 duration。文件已登记仍可能缺少实测值，不能据此自动再生成 |
| `phase` | `incomplete` 表示有交付缺项，`needs_input` 表示等待补充。未解决的费用问题优先核对。补项入口只填写可编辑草稿，不发送、不自动重试 |

文件登记与规格比对不能证明画面、文案和品牌语义符合预期。未识别的要求仍需要人工核对。只回复文字且未开始制作时，按对话反馈处理，不用一段文字冒充文件回执。

### 项目图片与幻灯片

同一创作项目可以保留部分成功的作品。后续失败不覆盖已完成的文件，也不会把未成功的要求或旧执行授权写进另一轮。PC 幻灯片请求可传可选的 `presentation_options.project_work_id`，值为当前项目显式选中的一项图片作品编号，和其他上传资料合计最多 8 项。只支持不超过 10 MB 的 JPEG、PNG 或 WebP。

服务端按租户、用户、项目版本、原会话和可用文件校验，保存现有文件的指针。准备方案和创建新演示项目时重新校验，发生失效时要求重新选择。返回的 `presentation.project_source` 只公开 id、title 和 create_time。已经创建的演示项目按原有历史权限读取。限额文字试点不能添加该图片。

### 创作试点离线验收

在已合入任务提交的本地 develop 上使用项目 PHP 8.2 和隔离测试数据，逐个运行下列脚本。需要数据库的脚本必须使用可回滚的本机测试环境，避免并行占用同一事务夹具。九个原始场景使用受控模型响应，不能作为在线模型成功率。

```sh
php tests/Feature/HomeAgentNeuronApprovalTest.php
php tests/Feature/HomeAgentOriginalScenariosTest.php
php tests/Feature/HomeAgentCreativeFlowTest.php
php tests/Feature/HomeAgentChecklistTest.php
php tests/Feature/HomeAgentSequenceTest.php
php tests/Feature/HomeAgentCreativeProjectsTest.php
php tests/Feature/HomeAgentPlanManagementTest.php
php tests/Feature/HomeAgentNativeSequenceTest.php
php tests/Feature/HomeAgentNativeSequenceTest.php creative
php tests/Feature/HomeAgentIsolatedConcurrencyTest.php
```

## 本地验收

遵守仓库的分支与本地集成规则。开发改动先合入本地 develop 再运行。tests/aigc-ppt/engine.php 提供独立适配器与投影校验，agent-turn.php 验证入口与读取范围。tests/Feature/CanvasConversationScopeTest.php 验证真实工作区隔离、只读和重开，HomeAgentDatabaseTest.php 等数据库测试使用本地可回滚环境。PC 相关测试在 web/pc/tests/agent-task-observer.test.cjs 和 studio-deck.test.cjs。

真实模型需单独授权和限额。验收命令、结构判定、独立复开检查、留出题与评审流程见 [测试说明](../tests/aigc-ppt/README.md)。首轮、修正、人工干预、未核实项分别保留。庞大的调用次数、单个成功项目和结构分数均无法证明线上总体表现。
