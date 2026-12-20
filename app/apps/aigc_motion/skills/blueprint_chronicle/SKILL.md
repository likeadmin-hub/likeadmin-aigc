---
code: blueprint_chronicle
name: 蓝图编年史
app_code: aigc_motion
category: 知识讲解
summary: 工程制图网格、细线矢量描边与横向时间轴推进的历史/架构/流程解说风格。
version: 1.0.0
author: platform
license: Apache-2.0
sort: 84
tags: [blueprint, timeline, technical]
---

# 蓝图编年史规范

1. **视觉系统**：制图蓝底（`#0B2545`）或浅灰工程白底（`#F4F6F9`），搭配细密坐标网格线、十字准星与等宽数字标注（`font-variant-numeric: tabular-nums`）。
2. **动效语言**：路径采用 SVG `stroke-dashoffset` 绘制生长，节点按年份/步骤依次点亮，摄像头沿横向或纵向坐标轴平滑平移。
3. **信息密度**：每个时间节点保持“年份/序号 + 短标题（≤ 8 字）+ 一句核心结论（≤ 18 字）”，便于观众在 3 秒内抓重点。
