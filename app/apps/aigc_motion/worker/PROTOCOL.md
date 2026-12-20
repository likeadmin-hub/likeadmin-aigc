# `aigc_motion` 独立 Docker 渲染 Worker 协议（V1）

本 Worker 独立于宝塔 PHP 容器运行，采用 **HyperFrames + GSAP + Headless Chromium + FFmpeg**（Apache-2.0 生态），专门负责**媒体探测、静音切点、抽帧自检、以及 1080P / 2K / 4K（最长 5 分钟）MP4 渲染**。

## 1. 安全隔离红线

- **网络隔离**：禁访问内网地址、宿主机端口与元数据服务（防 SSRF）；仅允许读取服务端签发的短期只读素材地址或任务挂载目录。
- **禁任意 Shell**：只接收结构化白名单任务（`probe_media` / `detect_silence` / `extract_frames` / `validate_motion_html` / `render_timeline`），绝不直接执行 LLM 生成的命令行。
- **资源限额**：单任务限制 CPU/内存/磁盘与超时时间；超时或失败主动清理临时目录并回调主站退回预扣点数。

## 2. 输出规格矩阵

| 画幅 | 1080P (`scale=1.0`) | 2K (`scale=1.3333`) | 4K (`scale=2.0`) |
| :--- | :--- | :--- | :--- |
| `16:9` | `1920 × 1080` | `2560 × 1440` | `3840 × 2160` |
| `9:16` | `1080 × 1920` | `1440 × 2560` | `2160 × 3840` |
| `1:1` | `1080 × 1080` | `1440 × 1440` | `2160 × 2160` |

- **帧率**：`25 / 30 / 60 fps`（默认 `30 fps`）
- **时长上限**：`300,000 ms`（5 分钟）
- **编码**：`MP4`（`H.264 / yuv420p` + `AAC 48kHz` 立体声，响度建议标准化至 `-14 LUFS`）

## 3. 长视频与高分辨率分段策略

由 `MotionSpec::buildRenderSegments()` 预先计算切段：
- `4K` 且时长 `> 30s`：按 **20 秒/段** 渲染并无损拼接（防止 Chromium 内存溢出）。
- `2K` 且时长 `> 45s`，或任意分辨率 `> 60s`：按 **30 秒/段** 渲染。
- 每段单独输出 `seg_XXX.mp4` 后，使用 `ffmpeg -f concat` 拼接并合入统一音轨。

## 4. 白名单任务接口

| 任务类型 (`action`) | 用途 |
| :--- | :--- |
| `probe_media` | `ffprobe` 提取时长、分辨率、帧率、音视频轨参数 |
| `detect_silence` | `ffmpeg silencedetect` 输出语音停顿区间与整体音量 |
| `extract_frames` | 按指定时间戳抽帧或拼九宫格对比图，供多模态自检 |
| `validate_motion_html` | 沙箱无头校验 HTML/GSAP 脚本可加载、无未捕获异常、无外网请求 |
| `render_timeline` | 消费 `AigcMotionService::buildRenderJobPayload()`，按段渲染并回调进度（0–100） |
