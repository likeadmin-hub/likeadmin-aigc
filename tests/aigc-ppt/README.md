# PPT 设计与协作回归

生成任务结束时，StudioCheck 把无文案、无图片地址的 benchmark 计数写入本次运行的 quality。工作台对同一 revision 做浏览器实测后再更新一次。旧版本、失败任务、用户另行修改和未测量的文稿不能作为通过样本。不会因为评测调用模型或改稿。

## 每次改动

合并到本地 develop 后，在本地 PHP 8.2 环境执行以下命令。临时表测试只使用本机数据库。

    php tests/aigc-ppt/entry.php
    php tests/aigc-ppt/management.php
    php tests/aigc-ppt/dialog-model.php
    php tests/aigc-ppt/model-sharing.php
    php tests/aigc-ppt/task-model-policy.php
    php tests/aigc-ppt/design.php
    php tests/aigc-ppt/leases.php --local-temp-tables
    php tests/aigc-ppt/queue.php --local-temp-tables
    python3 tests/decoration-agent/unified-worker.py
    python3 tests/virtualpay-unified-worker.py

宝塔统一入口 scripts/start-ai-task-worker.sh 负责管理常规执行进程和追问进程。使用其他进程管理器时，在原常规 worker 之外运行 php think ai:task-worker --worker=result --ppt-live --batch=1 --sleep=1。保持普通 worker 在线。统一入口启动两个专用消费者。它们只领取独立的 PPT 追问，普通消费者仍可接手。验证时在两个不同项目排版时同时追问，分别记录排队、首段、终答时间和失败原因。重放同一个 command_id 应只创建一个追问。模拟掉线后核对主稿 revision 和追问引用的快照版本。

## 固定样本与复测

使用内部测试租户与合成资料。选定模型、页数、配图上限、审稿策略、视口与字体，保存每个场景的输入和这些配置。不同配置用不同场景名，避免混合比较。每次调整规划、模型、提示词、字体或导出后在相同条件下重新生成并打开成稿，等到画布实测结束。真实生成按系统报价计费，下面的回放只读已有项目。

| 场景 | 固定输入要点 | 人工检查 |
| --- | --- | --- |
| nature | 12 页自然课，两张图，优先第 10 页观察卡 | 封面与微距图主体裁切，观察和推测分开，记录区空间 |
| exhibit | 16 页展览提案，两张图，优先第 14 页 | 动线顺序、不同场景是否能辨认、志愿者分工是否并列 |
| retail | 20 页三店工作坊，无图，优先第 18 页 | 分母、原生表格可编辑、末段可读性、追问答案的证据 |
| stress | 30 页中英混排，包含表格、长标题、手工锁定元素 | 不覆盖人工修改，长文案不裁切，审稿超时明确列出漏审页 |

定稿输入的第一行单独写“按逐页定稿排版”，随后每页一行，用竖线分隔标题、摘要及最多六个要点。主题生成和逐页定稿分成独立场景，不混报写作成功率。

## 只读基线与历史

在本机 server 根目录执行。stdin 提供本机项目归属、稳定的场景名、页数和最少含图页数，示例 ID 换成测试项目。默认要求完整视觉审稿。对明确关闭审稿的单独场景设置 "review":false。样本输出和基线放到仓库之外，保留首次和失败样本。下例每次生成带时间的独立文件。

    mkdir -p ../output/ppt-quality
    dir=../output/ppt-quality
    cat > "$dir/suite.json" <<'JSON'
    {"tenant_id":1,"user_id":1,"cases":{"nature":{"project_id":101,"pages":12,"image_pages":2},"retail":{"project_id":102,"pages":20}}}
    JSON
    php tests/aigc-ppt/benchmark.php --local-read-only < "$dir/suite.json" > "$dir/candidate.json"

首次退出码为 0 后人工复看浏览器画面、重导入和办公软件渲染，确认内容、视觉层级和图片适配，再把 candidate.json 保存为新的只读基线。不要把失败结果覆盖到现有基线。后续只替换同名场景对应的项目 ID，保留相同目标，然后执行以下命令。每行一份指标，可直接按日期和场景做趋势分析。

    result="$dir/run-$(date -u +%Y%m%dT%H%M%SZ).json"
    php tests/aigc-ppt/benchmark.php --local-read-only "$dir/baseline.json" < "$dir/suite.json" > "$result"
    code=$?
    if [ "$code" -lt 2 ]; then cat "$result" >> "$dir/history.jsonl"; fi
    exit "$code"

退出码 0 表示通过，1 表示有缺测、未完成、缺图、溢出、审稿覆盖不足或相对退步，2 表示本地环境、归属、输入或基线不匹配。基线与结果只含 UTC、场景代号、数值、风险页号和检查代码，场景名不要含客户信息。未打开浏览器时 overflow 为 null。reviewed 按有效视觉初审页码去重，不把复核或候选对比算作新页。missing_media 统计未兑现的图位，image_pages 统计绑定资产的页，文件是否能实际解码仍需浏览器和导出核验。

相比基线新增审稿中断、风险页、弱层级页、超时未重排页，或相似布局连续超过两页且长于基线时触发比较告警。布局按媒体类型、正文列、块数和对象中心所在的四列三行区域粗分，弱层级按标题与正文中位字号之比低于 1.4 标记。两者都是复核线索，不能替代对内容正确性与美感的判断。每次记录生成失败率和实际消耗，保留典型缩略图与人工结论。将确认的失败模式补入 design.php 或浏览器用例，复跑固定集后再更新基线。

## 异常与独立报价

出现回执异常时保留原记录。完整生成、任务版本未变且只有可选审稿中断时，系统执行本地检查并记录 review_interrupted、deferred，历史失败稿可用 finish_review 恢复。这个动作不会重发请求。审稿中断的样本可以用作故障恢复对照，但不能宣称视觉重排通过。基线只代表同条件的对照样本，不能代表发布准入。

只问页面、图片进展时工作台直接显示已同步的状态。有判断需求的追问继续独立试算。ask_live 报价选择 design_advice 时，只使用已配置的版式角色进行只读设计咨询。切换后须重新试算，原报价不能复用。不会切换平台、租户或主任务的模型。

命令对同一版本的原始页面重新运行当前结构检查，沿用已记录的审稿、实测与溢出信息，不回写项目。新增规则首次检出历史缺陷时，保留既有基线和新的失败记录，人工判断结果后再更新对照。

## Agent 会话验收

记录方案时先保存待确认快照，再按需单独保存结算快照。确认后重读会按实际任务状态检查，不能覆盖原快照。新记录中的 plan.confirmed 只表示服务端接受了有效的方案确认，重复提交同一确认不会重复记录。图片和视频按同一租户、用户、业务任务和 app_task_id 核对账单。报告中的 model_calls 统计计费回执条数，包含后续出图或视频任务，明细用 source 区分来源。未支持的任务类型或缺失的关联会使统计失败。

本地 develop 下执行 `php tests/aigc-ppt/acceptance-test.php` 自测判分器。将同一测试用户的记录按对话顺序写入仓库外的 JSON，交给 `php tests/aigc-ppt/acceptance.php --local-read-only < cases.json > report.json`。只读取已有记录，不创建请求。测试租户、用户和运行编号必须来自同一次实验，样本名用不含用户信息的代号。

```json
{"tenant_id":1,"user_id":1,"cases":{
  "daily":{"run_id":101,"goal":"slides","clear":true,"delivery":true,"tool":"slides","params":{"pages":2,"images":0,"review_plan":false}},
  "quote":{"run_id":102,"goal":"read","from":"daily","contains":["行动建议"]},
  "ask":{"run_id":103,"goal":"consult","tool":"image"},
  "video":{"run_id":104,"goal":"video","tool":"video","params":{"duration":5},"from":"ask","contains":["林间"]},
  "change":{"run_id":105,"goal":"answer","adjust":true,"contains":["新要求"]}
}}
```

- 试验前固定输入、模型、参数和预期，区分纯咨询、文字、文稿、读稿、图片或视频报价。只在足够明确、期望直接获得方案的场景设置 clear。只有可确认的方案才计入直接响应，按工具、去空白的原始需求及演示参数去重，重复样本有一次失败就计失败。至少 20 个不同样本才对 95% 判定，不能由同一个案例反复重试替代。首轮时长与文稿阶段时长分列，费用来自实际任务记录，包含同一运行的文本调用与首轮制稿。文件有后续编辑时按当前版本评估，历史记录应留存原报告。
- 退出 0 只表示本次自动断言通过。1 表示样本未通过或明确场景不足，2 表示输入、访问或环境错误。判分器不推断咨询是否正确、补充要求是否真正被理解、项目引用是否充分。用 contains 给出预期文字，并检查原始作品。没有提交生成不代表文本咨询免费。
- 回放计数只验证已存储的请求与任务身份。额外执行 queue.php 临时表的重放、故障、授权与补充要求测试，对照扣费凭证。进度需对照每条事件在 UI 上的展示。作品需用 PC 的 studio-deck.test.cjs 复测，AGENT_TEST_DECK 可指定仓库外的无配图 deck.v2 测试样本。导出后还要在实际办公软件中复开、改字、改表和保存。上面的单个报告不能代替全部九项验收。

### 固定的 PC 试点回归集

`acceptance-pilot.json` 固定 20 条明确的创作需求，另含读稿、补充要求、咨询、工具边界与切回原稿。每个条目提供 text、可选的 intent 和 options、独立的 expect。按文件顺序执行，from 指定沿用的会话，其他条目使用新会话。测试端使用 PC 的确认模式，只有 delivery 为真时才允许在单独批准的测试预算内确认制作，图片、视频仅看方案。amend 在模型第一次调用期间发送 adjustment。重复提交使用相同请求标识，记录两次返回的运行编号和项目编号，检查账单明细。对比新版本请使用新会话和新的请求标识，不覆盖首次失败。

将之前的输入格式改为 `{"tenant_id":1,"user_id":1,"suite":"pilot-v1","runs":{"conversion":101,"readback":102}}`，补齐 runs 内的其余条目，使用前述同一只读命令。缺项、多项、重复运行编号和输入不匹配均不能通过。此命令不发请求，不消耗算力。运行前需另行决定并控制测试预算。已被后续消息取消的方案不能视为当前可确认，建议在下一轮之前留存只读观测。

当前记录的完整性检查包括正文、讲者备注、原生表格里的待核实数字和具名占位。设计评测遇到 unfinished_copy 时不能建立通过基线。自动检查无法保证事实或因果关系正确，仍需对照原始需求与交付物。账单标识互异只证明未重复记录同一标识，不代表每一次调用都有必要。没有实际提交的任务不参与 single_execution 统计。

费用明细 receipts 按调用列出用途、耗时、状态和实际扣费，timeline 为相对会话请求开始的事件秒数，不能把并行调用的耗时直接相加当作用户等待时间。prompt_contains 只核对真实媒体方案的参数，不采信助手自述。当前通道不支持某个固定数量时，原始方案用例仍记录为未得到方案。另以 goal 为 decline、preflight 为 true 并给出非空 contains 验证不计费的拦截。此检查要求存在 plan.unsupported、无模型调用和无生成动作，不能与明确方案的通过数混用。
### 引擎试点 v2

旧 pilot-v1 保留历史口径。新实验在只读 acceptance.php 输入及每条 case 指定 schema 为 2。clear 题需提供 expected_input、subjects（产物主题至少命中一项）、tool（自动组 auto，指定组实际技能）及 params。每组至少 20 个不同需求，固定同一组文字和限制，输入不匹配、重复追问、错主题或参数错误均不放行。两组分别看 structural，不能替代语义盲评。保留初次报告。需要检查文档正文时，observations[run_id].document 提供 file_id 与从真实文件复开的 reopened_body。

有交付时分开核对首稿、子阶段、页数与图数，auto_review 为真时同一版本须有完整审稿证据。可用 reference、changed_copy、export、submissions、visible_events 声明外部验证目标。observations 仅接收独立采集的版本引用、修改后的原文、文件复开和编辑结果、每次实际提交的逻辑动作键、界面可见事件序列。未采集不计通过，严禁把期望值回填为观测。N01 至 N10 及正常对照由 acceptance-test.php 覆盖。使用隔离的合成测试资料，按未见题、旧题回归、故障演练和实际交付分列。

### 成对测试与独立评审

schema 2 用同一份 expected_input 比较自动入口与指定工具。每个入口使用独立会话。两组各自的 19/20 达标线和能否组成 20 对有效对照分开记录。缺一边、复用会话、把重试混入首轮，都会导致该批失去可比性。另存复测报告，保留首次失败。结构通过不能单独作为开放依据。

评审清单保存在仓库外面，内容为 8 个对象组成的 JSON 数组。每个对象包含样本名 name、相对清单的目录 directory、确认版本 revision。每个样本包含 before.pptx、reopen.json 及从 1 开始的 preview-1.png 等预览。十页以上的页码补齐两位。复开记录包含 sha256、slides、images、revision、reopened_office。出包前确认预览来自同一导出件，且素材与内容已获得评审授权并去标识。原始资料、对照表和输出均不入库。

```sh
python3 tests/aigc-ppt/test-blind-review.py
python3 tests/aigc-ppt/blind-review.py prepare /path/to/manifest.json /new/packets
python3 tests/aigc-ppt/blind-review.py score /new/packets/private-key.json /path/to/a.json /path/to/b.json
```

每人只使用一份离线 HTML。评审者独立给出分数、页码和理由。缺项、错批次、重复包或重复评审代号无法通过。程序无法验证评审者身份和独立性。任一项分差至少 2 分需复核，每项均分至少 3 且综合至少 4 才能通过视觉评审。无评审记录标待评。事实、可编辑性、计费和权限仍需单独核验。

## 交付后的独立渲染检查

仅对本地合成测试稿执行。在安装 LibreOffice 和 Python pdfplumber 的测试环境，先完成复开、编辑和保存验证。样本目录应包含 before.pptx 和含 sha256、revision、slides、reopened_office 的 reopen.json。以下命令从受信任的 PPTX 重新生成临时 PDF，不读取旧截图。

```sh
python3 tests/aigc-ppt/office-audit.py "$SAMPLE" > "$SAMPLE/audit.json"
```

验收样本指定 export 和 office_check 为 true，在 observations 内该运行的 export 节点提供 sha256、revision、editable、reopened，并将检查输出原样绑定到 audit。版本、文件摘要、页数、文本可见性、字符重叠和出界均参与判定。退出码 1 表示存在需复核的页面。此项为含可编辑文字的试点稿筛查，旋转文字、纯图页、复杂装饰、字体差异和图文语义仍需人工评审。未检查的旧样本不得声称通过此项。

### 交付与方案的追加诊断

在 schema 2 的交付题中可显式设置 `verify_snapshot: true`。复用工作室的同一份进度投影，要求当前状态为 delivered，绑定已核验的同一版本且未完成页为空。视觉审稿覆盖率、办公软件复开和可编辑性仍分开检查。对声明为 clear 的幻灯片方案可用 `require_summary: true` 拦截空概述和明显截断的句尾。此项只能检出结构问题，仍需核对实际主题与用户限制。

在冻结样本之后发现的新问题，以附加判定表记录。保留原门槛、原成绩和失败样本，不用复测或同义词校正覆盖首轮统计。

对于有明确原句或已知错误承诺的题目，可选填 `must_include` 及 `must_exclude` 非空词组列表。文档检查复开后的正文，媒体检查实际方案提示词，幻灯片检查方案概述，咨询检查回复。缺失内容不能作为排除项通过的依据。该检查只验证指定字词，语义和事实仍需单独核实。
