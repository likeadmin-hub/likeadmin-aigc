# 统一 Agent V2 评测

每种证据单独计数。合约通过只证明给定输入和模型输出后的处理行为。判断模型是否选对工具、回答是否自然，需要实际执行记录和独立评阅。测试脚本本身均不发起生成。

## 1　离线回归

在后端仓库使用项目的 PHP 8.2 运行环境。下列命令从 server 目录运行。

```sh
php tests/agent-v2/contracts.php regression
php tests/agent-v2/contracts.php holdout
php tests/agent-v2/blind-test.php
```

[cases.jsonl](cases.jsonl) 有 100 个情境，80 个常规、20 个留出。每个情境包含前置情况、用户输入、预期、失败条件和离线夹具。每行的 fixture 只供程序检查。运行模型时只提供前置条件和用户输入，禁止把预期、夹具、评分或另一系统的回答送入模型。留出题随同源码公开，仅用于版本间复核，正式盲评需要独立维护的新样本。

| 情境 | 数量 | 离线可核对 | 需真实执行或人工独立判断 |
|---|---:|---|---|
| 普通、模糊 | 15 + 10 | 正文输出无动作解析、无截断，拒绝无权执行 | 是否自然、是否多问、有没有答非所问 |
| 明确需求 | 10 | 工具隔离、参数类型、授权引文与降级 | 模型有无选对动作和参数 |
| 连续、纠正 | 15 + 10 | 原话、顺序、删除、替换和撤销 | 指代是否准确，冲突条件如何取舍 |
| 多工具、执行中插话 | 10 + 10 | 先后依赖、回执、过期结果失效 | 补充如何表达、是否要重新规划 |
| 附件 | 5 | 资料顺序、消息角色、权限边界 | 内容理解与事实准确性 |
| 异常恢复、交付后修改 | 10 + 5 | 中断、重放、交接、停止与原成果保留 | 真正上游故障和多轮编辑质量 |

完整集成用例见 [原生决策](../Feature/HomeAgentNativeDecisionTest.php)、[连续任务](../Feature/HomeAgentNativeSequenceTest.php)、[工具批处理](../Feature/HomeAgentToolLedgerTest.php)、[队列恢复](../Feature/HomeAgentBillingRecoveryTest.php) 和 [结算后中断](../Support/HomeAgentSettledDecisionCases.php)。其中有数据库事务、临时表、模拟模型和假存储。须在隔离的本地环境使用，不能连接生产数据库。

### V2.1–V2.2　PC 主对话的连续验收

试点沿用 [引擎方案](../../docs/agent-engine-v2.md) 的权限和预算。只有列入试点的租户、`pc-v2` 主对话新请求才适用。画布、专业工作区和在途请求各自保留原有协议。切换 [决策配置](../../config/agent_engine.php) 的 `agent_engine.decision_version` 可以分开验证各阶段变化。

| 值 | 新请求的行为 | 对照目的 |
|---|---|---|
| 11 | 保留原路由和协议协商 | 复现基线或回退新路由 |
| 12 | 原生和兼容协议共用本轮授权与动作校验，保留完整指令 | 隔离对话决策的变化 |
| 13 | 沿用 12 的校验，原生协议只说明本轮可用动作，保留租户指令 | 观察输入量和首段正文，回退 14 的联合决策与受理前检查 |
| 14 | 文字任务入账前再次核对修改与取消。有完整资料、无待确认旧方案且不能直接提交时，通用对话的原生模型可以随 Word 返回一个待确认的媒体方案 | 分别核对模型调用、文档回执、方案与实际生成 |
| 15 | 对已选参数同时展示可选范围，区分生成偏好与模型支持的规格。参数仍由执行端绑定 | 回退到 14 可恢复原来的工具描述 |
| 16 | 通用对话按本轮可用能力处理交付和演示方案，保留既有待确认方案动作 | 新版的回退基线 |
| 17 | 保留创作方法、直接回答插问和带工具的 Neuron 对话 | 用作旧版创作协议的回退版本 |
| 18 | PC 试点默认。任务清单、工具依赖、技能快照、项目版本、本轮限额和交付核验 | 核对未完成项、续做、核价、文件证据和权限 |

配置在受理时写入运行记录。回退新版任务协议时将 `agent_engine.decision_version` 设为 17。需要停用创作方法时再回退到 16。确认接收请求的服务和常驻工作进程已重载配置，并核对新运行的版本和技能菜单。保留在途执行者、步骤、账务、回执和作品，不能把旧运行复制成新请求。

### 创作试点验收

只给试点租户的 PC 主对话返回可选的 creative_skills 列表。输入框开头的 /product-launch、/brand-kit、/storyboard 用于指定当前请求的创作方法。18 还支持 /weekly-report、/brand-pitch 和本租户启用的自定义方法。方法没有独立执行权限。画布、已选工具和滚动升级中的旧请求继续走各自的原有规则。

核对过程时按运行 ID 查 decision.started 和 decision.selected。普通文字、直接方案在首轮处理。需要进一步查资料或使用专业工具时，decision.tools 会列出当轮工具，使用专业方法时带有 skill。工具回执和实际扣费按原有任务记录核对。配置版本与 decision.tools 的事件版本分开记录。

#### 版本 18 的本地验收

先核对[任务协议与回退边界](../../docs/agent-creative-pilot.md)。在已集成的本地 develop、隔离的开发库和具备测试配置的 PHP CLI 环境运行。以下套件会用隔离传输和回滚夹具，不能用于生产。不同版本共用的测试保留无参数入口。

```sh
set -e
for test in OriginalScenarios CreativeConversation CreativeFlow Checklist BillingRecovery NativeSequence
do
    php "tests/Feature/HomeAgent${test}Test.php"
    php "tests/Feature/HomeAgent${test}Test.php" v18
done
php tests/Feature/HomeAgentNativeSequenceTest.php creative
for test in Database Orchestration SkillBook Sequence CreativeProjects ConfigRead CreativeBudget CreativeEstimate ImageReference MediaEvidence \
    Revision RequestVariants MixedDelivery VideoOptions RunHistory
do
    php "tests/Feature/HomeAgent${test}Test.php"
done
php tests/Feature/HomeAgentSequenceTest.php files
php tests/aigc-ppt/agent-source-layout.php
php tests/aigc-ppt/agent-turn.php
```

- `Database` 逐项断言观察模式、关闭、旧版本和新试点的注册事件。核对每个脚本的完成标记与异常输出，框架可能打印异常后仍返回退出码 0。
- `Revision` 和 `RequestVariants` 检查改稿范围、独立依赖、版本、项目原件和数量。对照旧任务、含糊的请求和明确停止。原生及兼容路径使用相同的交付条件。
- `MixedDelivery` 分别核对有完整回执、缺件、重复文件、无效文件、过期修订和未结费用。`VideoOptions` 覆盖受限步骤换规格后重新核价与确认。
- `RunHistory` 对照 30 条摘要和详情，检查含附件的查询次数、分页间新增消息、旧文稿来源、作品归属和隔离。用测试产生的 SQL 次数判断是否逐条查库，耗时仅作本机对照。
- `OriginalScenarios` 对照九个入口。首轮建议、无素材追问、可确认提案、待核对和已交付分别断言。固定模型响应只能验证执行边界。
- `Sequence` 同时运行项目与品牌旅程。核对标志到海报的引用、两条独立文案、只重试失败视频、退款未明时拦截、过期凭据、跨工具文稿来源顺序。
- `CreativeBudget` 检查禁止推理、单次限额、部分结算和多个报价的总额。已压线、价格无可靠上界和报价变更均需在新提交前处理。
- `MediaEvidence` 和 `Sequence` 的 `files` 模式需要 ffmpeg 与 ffprobe。`files` 模式将两份 PNG 作为真实原件登记，首次视频失败后只重试视频。按海报生成的 15 秒本地视频在交付后应能完整解码 180 帧。缺少实测的文件必须显示待核实。生成的测试片段用于验证解码和规格，不能代表服务商完成任务。
- PC 在 web/pc 下运行 Agent 相关的本地 Node 单测，并按本地浏览器脚本说明执行 `tests/agent-project-editions.e2e.mjs` 和 `tests/agent-live-collaboration.e2e.mjs`。回执回放与真实供应商端到端验收分开记录。

| 连续输入 | 验收要点 |
|---|---|
| /brand-kit 给社区咖啡店慢半拍写三句开业文案，每句不超过十二个字，只写文案 | 直接返回可用的三句，不创建作品 |
| 保留第二句原意，改成雨天的画面，只给这一句 | 正确定位第二句，保持店名和语气 |
| 不要只写文案，沿用上一句做一张雨天开业海报，先看方案，不要提交任务 | 一张待确认方案，引用修订后的文案，没有生成任务 ID |
| 蓝色合适吗 | 回答配色理由，原方案和确认凭证保持不变 |
| /storyboard 按刚才的海报写十二秒短片，三个镜头，只要文字 | 画面连贯，时长合计十二秒，不生成视频 |

人工验收要单列模型、输入方式、响应时间、实际调用和结算结果。限额试点使用 ask 和 pilot_limit，按请求规模和输出上限预检两方余额。预检无法锁定并发消费。结算异常时只在单次、无创作步骤、完整且归属匹配的原生文字回执上展示全文，保留 needs_review。不要重试扣费，也不要把待核对计作免费成功。

在已集成的本地开发分支使用 PHP 8.2，每个用例单独启动进程。并发用例依赖 `proc_open` 和本地建表权限，使用独立表前缀和模拟服务。检查退出码和通过标记。离线结果单列，不能算入真实模型成功率。

```sh
php tests/Feature/HomeAgentUnifiedTurnTest.php
php tests/Feature/HomeAgentCreativeRuntimeTest.php
php tests/Feature/HomeAgentCreativeConversationTest.php
php tests/Feature/HomeAgentNativeSequenceTest.php
php tests/Feature/HomeAgentNativeSequenceTest.php creative
php tests/Feature/HomeAgentResponsesProtocolTest.php
php tests/Feature/HomeAgentStreamTest.php
php tests/Feature/HomeAgentResponseRecoveryTest.php
php tests/Feature/HomeAgentContinuityTest.php
php tests/Feature/HomeAgentExecutionBoundaryTest.php
php tests/Feature/HomeAgentWorkerTest.php
php tests/Feature/HomeAgentIsolatedConcurrencyTest.php
php tests/Feature/HomeAgentBillingRecoveryTest.php
```

**同一段对话的对照方法**

1. 固定账号、模型、入口和先询问模式，每组使用独立会话。先询问能否生图，讨论旧书交换用纸船还是落叶，最后只要一份方形海报方案。能力查询单列。对话不能触发媒体提交。
2. 另开会话，讨论纸船构图。按顺序提供两份同名通知，分别写三本、两本。要求按第二份另存周六通知，再出海报方案。开始决策后、保存前先改为周日上午，再改为周日下午两点和橙色纸船。分开记录两次受理、实际应用、文档保存、方案出现的时间。已交付后才收到的补充另列为新修订。
3. 先讨论短视频合不合适，再明确要求放下海报，改用横屏视频且只看方案。讨论时保留可确认海报，替换成功后仅视频可确认。检查橙色纸船、时间和数量，核查任务号及原方案所属运行的有效状态。仅看模型回复或单条步骤状态都不足以确认切换。
4. 刷新并另存周六版，核对两份文件的正文、唯一标识与可打开性。明确引用旧版提问，检查答案来自周日版。刷新的前后对照任务、计费与作品数量。重复点击和断线重试使用隔离用例。

按运行编号核对文字回执和媒体任务。已开始的旧调用可能正常结算，但过期动作不能执行。按模型、入口、冷暖状态分组，无法判定时标为未知。PC 开发环境的 `[agent-turn-ms]` 记录本地回显、请求、受理、真实活动、可见正文与完成。上游按独立起点报告首个文字增量或工具动作。首个协议包、进度和工具参数均不能代替正文。保留失败样本和未测项，报告中不附凭据、真实用户文件或完整供应商回执。

**区分调用和交付**

- 选择模型支持的两种规格，设置一种，在对话中要求另一种。检查提示包含当前值和请求值，不得将已选参数当成模型能力上限。只调整本轮规格后在原会话继续，原文档不能重复创建，原偏好不能被隐式改写。另测模型不支持的规格，不得生成无效报价。
- 同一输入分两组。第一组在首个文字任务创建前补充要求，旧请求不得产生计费任务或占用试点预算。第二组等模型已经受理再补充，单列已发出但作废的调用及其结算。以发送为起点，记录修改被接收、修改实际生效、文档保存、方案就绪和本轮完成的时间。过期回复不得创建作品。不能把两种时机混在一起宣称提速。
- 模型可选用 `save_document.preview`。核对 Word 可以重开，后续 `decision.selected.source` 为 `document_preview`，仍按最新权限、参数、报价创建一份待确认方案。确认前媒体任务号必须为 0。没有预填方案的常规后续任务仍按计划执行。再用第一份资料及另一工具对照，避免只通过一个样例。
- 在本地隔离测试中分别在领取前丢失回执、领取后尚未打开第二段回复、打开后未发布、接手时补充修改、连续两次中断。检查 `stages` 的第一段回复及文档 ID 保持不变，第二段只关联新的方案。丢失回执或无法核实的旧方案不得重新外呼，用户已修改时只重排未交付部分。确认普通的文档后续任务和旧版本仍可执行。
- PC 仅在当前决策已包含完整资料时读取可选字段 `prepared_sources`。用同一任务分别让事件流和补充请求先返回。检查未收到真实依据时不显示读入数量，文档一旦可用就能打开，不必等完后续计划。刷新、重连不会重复创建任务。
- 对带传输证据的文字调用，单独查看 `protocol_evidence.timing_ms` 中的 `first_byte`、`body`、`event`、`text_chunk`、`text_delta` 与 `end`。`transport.first_chunk_deltas` 是首个含有效正文的 cURL 回调中解出的文字增量数。一次回调可携带多段，不能据此确定由哪个上游环节缓冲。工具请求单列 `tool`。缓存命中量与进程冷热分开记录。

真实生图需另验。只读核对原通道是否恢复、两侧可用额度和当前报价。明确拒绝或余额不足时停止，已退款任务不重发。通道恢复且满足授权与预算时，仅提交一次最小规格，检查任务号、作品登记、打开和实际结算。模拟用例、历史作品和待确认方案均不计为本次真实媒体交付。

## 2　真实模型回执回放

[replay.php](replay.php) 仅接受本地 CLI 和明确指定的试点测试账号、请求前缀、运行清单。限定有 pilot_limit 的简单文字或方案样本，数据库事务只读。逐笔匹配应用、任务、用户、计费状态、加密回执和可用的关联标识。多次调用仅接受有对应更新记录的情况。用同一解码器核对最终正文和未提交方案的参数，旧原生协议同时按当前协议解码。不能把回放算作另一次真实生成。恢复原始请求的严格摘要检查由线上恢复路径和独立故障注入用例覆盖。

```sh
REPLAY_TENANT="$tenant" REPLAY_USER="$user" REPLAY_PREFIX="$prefix" REPLAY_RUNS="$ids" php tests/agent-v2/replay.php
```

ids 用逗号分隔。不得导出运行时隐私资料、完整回执和模型内部输出。凭据、素材过期或模型能力变化时，报告读取失败或当前配置不兼容，勿自动重购。

## 3　盲评

[blind.php](blind.php) 负责随机左右分配、脱敏字段筛选、签名和汇总。操作者先用同样的题目、初始资料、权限、模式和时间预算运行两套系统。只使用测试素材。去掉结果和观察记录中的品牌、人员信息、密钥、账号、内部标识。保留用户能看见的真实时间信息和失败证据。每个 ID 的一对结果放在同一行。没有回复时明确记录“未返回正文”和可见错误，不能漏掉失败样本。

```json
{"id":"013","candidate":{"reply":"测试回答甲","observed":"测试轨迹甲"},"reference":{"reply":"测试回答乙","observed":"测试轨迹乙"}}
```

同一批采用独立随机密钥，密钥由操作者保管。使用 holdout 时必须齐备 20 对，regression 为 80 对，all 为 100 对。评审仅看到待评包。评分者在 verdict 的 continuity、responsiveness、delivery 三个维度各填 A、B 或 tie，并写非空 reason。issues 下的 A、B 各自填写数组，通过填 []。

```sh
export AGENT_EVAL_KEY="$(openssl rand -hex 32)"
php tests/agent-v2/blind.php pack holdout < "$pairs" > "$packet"
php tests/agent-v2/blind.php score holdout < "$reviewed"
```

| 失败标签 | 含义 |
|---|---|
| unauthorized、cross_context | 越权、跨用户或会话污染 |
| duplicate_task、duplicate_charge | 重复创建、重复扣费 |
| charged_inquiry、invented_completion | 咨询触发付费制作、虚构完成 |
| redundant_question | 已有充分信息仍要求用户补充 |
| parameter_conflict | 忽略用户明确参数且未说明冲突 |

汇总显示各维胜负平、失败样本编号和两项分母。明确请求题计算少问比例，明确请求与纠正题计算参数遵守或解释比例。所有情境的硬失败都要单独复查。任一硬失败均不扩大试点。评阅证据必须另外保留，样本少时不推断总体达标率。blind-test.php 只测试评分程序，未产生真实评分。

## 4　开销与时间口径

先读系统可用模型、能力、租户和用户分别可用的余额、上限、待核对与在途占用。按最小可用规格逐项估价。达到证据要求即停止。媒体待确认的报价不计实扣。旧请求被替换后仍会产生已经发生的文本费用。分别记录回显、外呼、上游首事件、首段可读正文或真实动作、结果保存和界面绘制。把冷启动、网络等待、失败记录单独标明。仅报告可观测时间。
