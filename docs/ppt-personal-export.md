# 个人幻灯片的版本与导出

## 历史版本

- `GET /app.aigc_ppt.document/history` 需要 `project_id`。默认按版本号倒序返回最多 100 条摘要。按最后一条的版本号传入 `before_revision` 可以继续往前翻。
- 指定 `revision` 后，该接口返回单个已保存版本，含 `document`。预览时不写当前文稿。
- `POST /app.aigc_ppt.file/export` 导出当前稿时仍需 `project_id` 和匹配的 `revision`。导出历史稿时传 `project_id` 和 `history_revision`，取回指定版本的文稿、标题和版本号。
- 上述操作都在登录用户和租户范围内校验文稿及引用的图片。已删除文稿的旧版本也无法访问。恢复时通过原有 `document/commit` 的 `restore` 操作提交，传入当前 `base_revision`、历史版本号 `target` 和唯一 `command_id`。

## 可选的 Google 幻灯片导出

默认关闭。下载 PowerPoint、PDF 和当前页 PNG 不依赖 Google。开启后每次导出由用户确认并选择 Google 账号。生成的是一份新副本，不与原稿双向同步。

1. 为应用启用 Google Drive API，并按 [Google 的设置说明](https://developers.google.com/identity/oauth2/web/guides/get-google-api-clientid) 创建 Web 应用客户端。将实际访问 PC 端的完整来源加入授权 JavaScript 来源。不同端口分别登记。
2. 在服务端部署环境的 `[PPT]` 配置中填写 `GOOGLE_SLIDES_CLIENT_ID`（公开的 Web 客户端 ID）与 `GOOGLE_SLIDES_ORIGINS`（英文逗号分隔的精确来源，含协议和非默认端口，不带路径）。使用 HTTPS，本地调试可用 localhost。不要填写密钥。按部署方式重载配置。
3. PC 端获取 `config/detail` 时携带 `web_origin`。仅匹配配置时，才会多返回 `google_slides_client_id`。该参数控制按钮可见性。Google 再独立核对实际来源和用户授权。
4. 浏览器需要可以加载 Google Identity Services、打开 Google 登录窗口，并访问 `www.googleapis.com`。仅在用户选择 Google 导出后加载相关 SDK。检查站点的 CSP 和弹窗策略，参照 Google 上述设置说明。

浏览器使用 [Google 的授权弹窗](https://developers.google.com/identity/oauth2/web/guides/use-token-model)，仅申请 [drive.file](https://developers.google.com/workspace/drive/api/guides/api-specific-auth) 权限，不将 Google 令牌写入业务接口或本地存储。用户确认后，浏览器将经过校验的 PPTX 直接提交至 [Drive 上传接口](https://developers.google.com/workspace/drive/api/guides/manage-uploads) 转为 Google 幻灯片。若中途关闭或网络中断，先查看个人云端硬盘再重试，以免重复创建。字体和新型图表可能受转换端的格式支持限制。
