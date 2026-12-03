# A+ 详情页

安装应用 code 为 `aigc_product_detail`。通过应用中心安装本地源码，创建项目、分屏和任务表，注册权限以及 PC 和 UniApp 前端入口。租户单独开通、启用并上架后，用户才能在 PC 和 H5 使用。支持 H5 浏览器，原生小程序入口提示使用 H5。

应用安装要求系统版本至少为 1.0.454，且系统已经包含 A+ 的控制器、渲染进程和前端入口。先部署包含这些组件的系统，再安装应用。

## 渲染与部署

Docker Compose 默认启动 `product-detail-worker`，镜像包含渲染依赖、Noto 字体和 OCR。它与 Web PHP 共用私有 `runtime`、上传和存储卷。通用 `ai-worker` 继续处理上游生图结果、资源转存和积分结算。

宝塔使用现有的统一 AI 守护进程启动 A+ worker。启动时检查 Python、Pillow 的 RAQM 支持及 Noto 字体。缺少虚拟环境时在本站 `runtime` 中配置，依赖可用后才领取任务。以 root 启动的统一守护可以通过 Debian 或 RHEL 9 的系统仓库补齐宿主机依赖，随后以站点 PHP 用户运行 A+。以站点用户启动时，使用宿主机已安装的 Python、字体和 FriBidi。已有 `AIGC_PRODUCT_DETAIL_PYTHON` 和 `AIGC_PRODUCT_DETAIL_FONTS` 配置通过验证后继续使用。详见 [渲染环境与字体许可](worker/README.md)。

涉及后台代码的系统升级提交后，既有周期命令在更新锁释放后通知本站托管的 A+ worker 收尾并重载。排版环境未就绪时，worker 在统一守护日志记录原因并重试准备。Docker 部署从 `product-detail-worker` 镜像获取依赖，更新时同步更新该服务。

自定义进程管理器可运行 `php think product-detail:worker`，附加 `--once` 时只处理一项可领取任务。worker 和 Web PHP 需要访问同一份私有 `runtime/aigc-product-detail` 产物。Amazon 素材包使用 PHP GD 和 ZipArchive，分屏 ZIP 使用 ZipArchive。

项目使用租户和用户上传凭据校验原图归属，并在后台重新比对原图摘要。预览和下载需要用户登录和项目归属。导出绑定当前渲染版本且下载记录在 30 分钟后过期。

## 用户接口

接口前缀为 `/api/app.aigc_product_detail.`，统一使用 `code/msg/data` 响应。业务错误通过 `data.error_code` 返回。

| 方法 | 动作 | 主要参数 |
| --- | --- | --- |
| GET | config/detail | 获取模版、输出、语言、图数、屏数与导出格式 |
| POST | project/save | `project_id?`、`expected_revision?`、`product_name`、`language`、`section_count`、`images[{uri}]`、`facts[{label,value}]` |
| GET | project/lists | `before?` 项目 ID 游标 |
| GET | project/detail | `project_id` |
| GET | project/preview | `project_id`、`render_hash`，返回受保护的当前长图 |
| POST | project/cancel 或 project/delete | `project_id`、`expected_revision` |
| POST | plan/save | `project_id`、`expected_revision`、`sections`，每屏包含角色、版式、标题、可选备用标题及事实 ID |
| POST | plan/confirm | `project_id`、`expected_revision`、`profile_hash`、`plan_hash` |
| POST | generate/index | `project_id`、`expected_revision`、`plan_hash`、`idempotency_key` |
| POST | layout/save | `project_id`、`section_id`、该屏 `expected_revision`、`patch`（已确认标题、已确认事实、细节照片裁切） |
| POST | export/create | `project_id`、`expected_revision`、`render_hash`、`format`、`idempotency_key`。Amazon 素材包还需 `alt_text`。 |
| GET | export/detail 或 export/download | `project_id`、`job_id` |

原图排版流程支持手动填写商品事实和分屏方案，生成及编辑重排使用原图和固定模板，免模型积分。智能创作先策划整页，再逐屏生成并合成长图。

## 后台管理

应用中心同步后，平台和已开通租户的后台导航均提供「A+ 详情页」模块。创作配置显示当前模板、语言、图片与分屏限制和导出规格。租户管理员可按角色权限设置应用标题、封面、排序及展示状态。平台创作记录支持按租户和状态筛选，租户创作记录仅查询当前租户。项目详情展示生成、重排及导出任务状态，产物预览和下载沿用用户端权限。

## Amazon Basic A+（美国站）

`amazon_a_plus_basic_us_v1` 输出 970×300 的 RGB JPEG（72 DPI、低于 2 MB）、图片替代文本、文案和模块映射。模块组合为 1 个 Standard Image & Dark Text Overlay（上传图像，留空叠加文案）和最多 4 个 Standard Text，按原分屏顺序保留文案。请在 Seller Central 按映射人工装配，提交前检查桌面和手机预览。

规则核查日期为 2026-11-27。参考 [Seller Central A+ 技术要求](https://sellercentral.amazon.com/help/hub/reference/external/GLG4RQK2Y2RJADU4)、[Amazon 970×300 模块示例](https://kdp.amazon.com/en_US/help/topic/GCKLH8V7ULLD5EXY)、[Amazon 模块及 altText 字段](https://github.com/amzn/selling-partner-api-models/blob/main/models/aplus-content-api-model/aplusContent_2020-11-01.json)。

## 算力市场创作

- 平台端「创作配置」可保存默认配置，租户未单独保存时继承平台配置。启用智能生成时需要同时填写视觉策划模型、分屏生图模型及各自的提示词。选定的生图分辨率至少要有一个支持商品参考图、可按张报价的画面比例。
- 策划按市场输入和输出 Token 的实际用量结算。生图按配置的分辨率、画面比例和屏数报价。
- 复杂文字需要 Pillow RAQM 和对应本地字体。阿拉伯语、印地语、泰语分别使用 `NotoSansArabic`、`NotoSansDevanagari`、`NotoSansThai` 的 Regular/Bold 字重。可补充各语言 Noto Sans 字体用于缺失字形的环境。
