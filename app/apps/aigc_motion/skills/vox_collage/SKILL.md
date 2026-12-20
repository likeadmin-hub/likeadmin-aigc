---
code: vox_collage
name: 纸张拼贴科普解说
app_code: aigc_motion
category: 知识讲解
summary: 纸纹背景、撕纸拼贴、荧光笔高亮与节奏感卡片推拉的知识科普动画风格。
version: 1.0.0
author: platform
license: Apache-2.0
sort: 88
tags: [collage, paper, explainer]
---

# 纸张拼贴科普解说规范

1. **色彩与材质**：采用暖米白/再生纸底色（如 `#F3EFE6`）搭配低透明度噪点纹理，主墨色 `#1B1B1A`，强调色限用 1–2 个高辨识度荧光笔色（如亮黄 `#FFE047`、钴蓝 `#2563EB`）。
2. **构图元素**：使用轻微旋转角度（`-3°` ~ `+3°`）的卡片、胶带贴纸、SVG 撕纸边缘与手绘感箭头/下划线串联观点。
3. **动画语言**：入场采用“拍贴落桌”的干脆弹性节奏（`back.out(1.4)`），高亮色块从左向右 `scaleX` 扫过关键词，章节之间通过镜头微推（`scale 1.0 → 1.08`）衔接。
