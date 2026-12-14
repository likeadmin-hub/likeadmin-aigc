# PPT 设计与协作回归

生成任务结束时，StudioCheck 把无文案、无图片地址的 benchmark 计数写入本次运行的 quality。工作台对同一 revision 做浏览器实测后再更新一次。旧版本、失败任务、用户另行修改和未测量的文稿不能作为通过样本。不会因为评测调用模型或改稿。

## 每次改动

合并到本地 develop 后，在本地 PHP 8.2 环境执行以下命令。临时表测试只使用本机数据库。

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
