# A+ 详情页排版渲染

M1 使用一套「简洁科技」模板与固定商品素材，验证原图画框及裁切、文字测量和长图导出。渲染器只读取工作目录内的本地素材，输出 (1080×1350) 分屏、无损拼接 PNG、独立文案和带校验值的清单。输出目录按渲染指纹分隔，调用方在读取产物前传入项目当前的渲染指纹。

渲染器要求 Python 3.10 或更新版本。建议在独立虚拟环境内使用 requirements.txt 安装固定版本。字体目录中配置 Noto Sans CJK SC Regular 与 Bold，文件分别命名为 NotoSansCJKsc-Regular.otf、NotoSansCJKsc-Bold.otf。验收使用 [Noto Sans CJK Sans2.004](https://github.com/notofonts/noto-cjk/releases/tag/Sans2.004)。字体、素材及渲染实现的校验值参与渲染指纹。

按项目规则，在集成了功能提交的本地 develop 执行验收。

```sh
python tests/product-detail/six-screen.py \
  --sample /path/to/a-plus-detail-sample \
  --fonts /path/to/local-noto-fonts \
  --output /path/to/local-acceptance-output
```

样例目录放置 sample-input.json 及其中声明的原始照片。真实照片由 [Suyash.dwivedi](https://commons.wikimedia.org/wiki/File:Raspberry_Pi_4,_2_GB_RAM_version_7.jpg) 提供，按 [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/) 署名，导出样例包含原图缩放及裁切。规格依据 [Raspberry Pi 官方资料](https://www.raspberrypi.com/products/raspberry-pi-4-model-b/#specifications)。样例产物及字体留在本地验收目录。

后台进程配置 `AIGC_PRODUCT_DETAIL_PYTHON` 指向虚拟环境中的 Python 可执行文件，`AIGC_PRODUCT_DETAIL_FONTS` 指向字体目录。PHP 渲染桥接器仅接收服务端准备的私有目录，返回经核验的产物回执。项目服务负责校验素材归属、托管文件和保存当前渲染指纹，再按项目权限提供下载。

AI 分屏的标题与文案由渲染器绘制。安装 Tesseract 和英语识别数据以检查生图是否残留文字，另按支持的创作语言安装所需识别包。可用 `AIGC_PRODUCT_DETAIL_TESSERACT` 指定可执行文件，默认通过 worker 的 `PATH` 查找 `tesseract`。识别发现文字或识别环境不可用时，使用对应的已校验商品原图排版。该流程不额外调用算力。

```sh
php tests/product-detail/runtime.php /path/to/output/<render-hash>/copy.json \
  /path/to/a-plus-detail-sample /path/to/private-acceptance-output
```
