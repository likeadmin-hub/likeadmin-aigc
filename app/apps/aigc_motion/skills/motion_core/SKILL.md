---
code: motion_core
name: 动效脚本核心规范
app_code: aigc_motion
category: 核心工艺
summary: 基于 HTML/CSS/GSAP/HyperFrames 的确定性时间轴编写约定，保证 1080P/2K/4K 缩放锐利与最长 5 分钟稳定渲染。
version: 1.0.0
author: platform
license: Apache-2.0
sort: 99
tags: [motion, gsap, hyperframes, core]
---

# HTML/CSS/GSAP/HyperFrames 动效规范

1. **确定性时间轴（Deterministic Seek）**：所有动画必须由统一时间轴驱动，禁止依赖 `setTimeout`、`setInterval`、`Math.random()` 或实时网络时间，确保任意时间点 `seek(t)` 画面 100% 一致。
2. **分辨率无关布局（1080P / 2K / 4K 通配）**：
   - 使用逻辑基准画布（`16:9` → `1920×1080`，`9:16` → `1080×1920`，`1:1` → `1080×1080`），通过 `transform: scale()` 或渲染容器 `deviceScaleFactor`（`1080P=1.0`, `2K=1.333`, `4K=2.0`）无损输出。
   - 禁止写死低清位图；图标、边框、网格、图表优先使用 **SVG / CSS 矢量**，确保 4K 渲染依然锐利。
3. **长时长分段原则（≤ 5 分钟）**：超过 60 秒的动画必须拆分为多个独立 Scene / Segment 资产挂载到时间轴，避免单文件 DOM 过大导致无头浏览器内存飙升。
4. **安全与可编辑性**：
   - 禁止发起任意外网请求、读取本地文件或执行敏感脚本。
   - 主标题、副标题、关键数据优先暴露 `data-editable="true"` 与语义化 `id`（如 `head-title`、`metric-value`），方便右侧面板直接改字免重跑 LLM。
5. **中文字体与排版**：显式指定中文无衬线/衬线字体回退栈，设置合理 `line-height`（1.2–1.45）与 `word-break: keep-all`，防止标点孤立或容器溢出。
