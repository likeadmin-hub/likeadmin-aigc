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
