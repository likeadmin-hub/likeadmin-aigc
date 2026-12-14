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
2. 主对话 PC 客户端同时带 presentation_client=pc-v1 与 task_client=pc-v2，服务端为新运行写入模式。observe 只登记起始信息。旧端继续读取原有 run.status 和 presentation。隐藏试点入口不改变已开始任务所属的执行方。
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

新增 POST taskCommand。请求包含 run_id（根任务）、session_id、command_id（16 至 96 位字母数字、下划线或连字符）、plan_version、revision、child_id、action。可按动作附 instruction、from_page。专业执行器决定动作是否合法，PPT 允许 guide、replace、steer、cancel。相同命令重试返回当前快照并保留原命令回执，不重做操作。异参复用同键、陈旧版本和跨会话请求被拒绝。付费制作仍需原有报价与确认。

## 接入另一个执行器

- 给 TaskAdapter 提供只读的归属判定与快照函数。可写执行器显式声明动作清单并再次校验权限和版本。多个执行器同时声称归属时拒绝执行。不要在公共类中解释页码、画布节点、镜头字段或模型私有参数。
- 通过 AgentExecutionService 的 taskAdapter 注册该执行器。在原有业务事务中调用 TaskCoordinator::apply，锁定根运行和专业状态，并原子记录 task.command。权限由已保存的归属、授权和业务状态决定。模型不能自行选择绕过该边界。
- 只传专业阶段、可公开的进度、动作结果、已保存版本和已核实回执。内部调用参数、素材路径、供应商密钥、模型内部推理与个人隐私不得进入任务摘要。
- 先验证无副作用适配器、只读、未注册、双重归属、越权、撤销、幂等、过期写入、崩溃恢复、重连和账本一致性，再逐步评估受限写入。

## 本地验收

遵守仓库的分支与本地集成规则。开发改动先合入本地 develop 再运行。tests/aigc-ppt/engine.php 提供独立适配器与投影校验，agent-turn.php 验证入口与读取范围。tests/Feature/CanvasConversationScopeTest.php 验证真实工作区隔离、只读和重开，HomeAgentDatabaseTest.php 等数据库测试使用本地可回滚环境。PC 相关测试在 web/pc/tests/agent-task-observer.test.cjs 和 studio-deck.test.cjs。

真实模型需单独授权和限额。验收命令、结构判定、独立复开检查、留出题与评审流程见 [测试说明](../tests/aigc-ppt/README.md)。首轮、修正、人工干预、未核实项分别保留。庞大的调用次数、单个成功项目和结构分数均无法证明线上总体表现。
