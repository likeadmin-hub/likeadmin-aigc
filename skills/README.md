# 平台级 AI Skill 标准目录

本目录存放**全平台通用**的内置 Skill（跨应用共享，如品牌视觉规范、通用文案规则等）。

## 目录规范

```text
server/skills/<skill_code>/SKILL.md            # 全平台通用（app_code: '*'）
server/app/apps/<app_code>/skills/<skill_code>/SKILL.md  # 应用内置（随应用包安装/升级）
```

- `<skill_code>` 仅允许小写字母、数字、下划线、连字符（`^[a-z0-9][a-z0-9_-]{1,63}$`）。
- 每个目录以 `SKILL.md` 为主规范文件，顶部使用 YAML Frontmatter：

```markdown
---
code: brand_design
name: 品牌视觉规范
app_code: "*"
category: 通用
summary: 统一品牌配色、字体层级与留白比例的通用视觉规范
version: 1.0.0
license: Apache-2.0
---

正文写给 Agent 阅读的设计规则、节奏说明、约束和范例。
```

## 安全红线

- **禁止**在平台或租户 Skill 中依赖宿主机执行脚本（`.sh` / `.py` / `.php` / `.js` CLI 钩子）。
- 第三方 `.zip` 包导入时仅解析 `SKILL.md` / `Motion.md` / `DESIGN.md` 和白名单静态资源，可执行文件将被拦截。
- 运行时解析优先级：`租户自定义 DB` → `平台 DB（开放给租户）` → `应用内置目录` → `平台公共目录`。
