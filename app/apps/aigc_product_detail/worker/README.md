# A+ 商品详情图渲染

A+ 后台使用 PHP CLI 和 GD 合成分屏与长图。ImageMagick 负责素材解码、方向校正和色彩转换。Pango 与 Noto 字体负责多语言排版。生成图包含 sRGB 色彩配置。Tesseract 可用时会检查生图中是否已有可读文字。无法完成检查时保留原有的保守回退逻辑。

Docker 的 A+ Worker 镜像包含所需工具。宝塔站点可在 Worker 使用的 PHP CLI 环境检查依赖。

```sh
php app/apps/aigc_product_detail/worker/render.php --check
```

Noto 字体按系统字体配置查找。如需继续使用已部署的自定义字体，设置 `AIGC_PRODUCT_DETAIL_FONTS`。Web 和 Worker 应使用同一份私有作品目录。原有作品的读取、删屏、长图和素材包下载沿用原有清单与文件格式。

渲染验收从仓库根目录运行，并传入独立输出目录。

```sh
php tests/product-detail/php-render.php "$(mktemp -d)"
```
