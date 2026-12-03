# 深度复刻处理节点

分析与导出使用项目的 `depth-replication:worker` 队列。运行 PHP worker 的节点需安装 FFmpeg、FFprobe、Python 3.11、Video Depth Anything Small 和本目录的 Python 依赖。默认 CPU 使用 196 像素短边推理，CUDA 使用 322 像素。首版处理 15 秒以内、最多 900 帧的整景视频，输出沿用原片显示尺寸与时间轴。调光基于长边最多 448 像素的工作帧，AAC 等兼容音轨直接复用。

在处理节点部署一次；下面的命令从后端仓库根目录运行。权重与虚拟环境位于应用源码之外。

```sh
install -d /opt/likeadmin-depth
python3.11 -m venv /opt/likeadmin-depth/venv
/opt/likeadmin-depth/venv/bin/pip install -r app/apps/aigc_depth_replication/worker/requirements.txt
git clone https://github.com/DepthAnything/Video-Depth-Anything.git /opt/likeadmin-depth/model
git -C /opt/likeadmin-depth/model checkout --detach 4f5ae23172ba60fd7bc11ef671cca678842c7072
curl --fail --location https://huggingface.co/depth-anything/Video-Depth-Anything-Small/resolve/main/video_depth_anything_vits.pth -o /opt/likeadmin-depth/small.pth
echo '13379300b739e659f076a59d52e9801bd8d38c541a7e71f73bbca4dcfb013609  /opt/likeadmin-depth/small.pth' | sha256sum -c -
```

`DEPTH_MODEL_HOME` 可指定包含 `model/`、`small.pth` 和 `venv/` 的目录，`DEPTH_PYTHON` 可单独指定解释器。守护进程优先使用已有配置或完整的 `/opt/likeadmin-depth`。没有现成配置的站点由统一 AI worker 在 `runtime/depth-models/` 准备 CPU 环境，校验固定版本的源码和权重后发布。首次安装需要访问 PyPI、PyTorch CPU wheel 源、GitHub 和 Hugging Face。还需要 Python 3.11、ffmpeg 和 ffprobe。有权限的现有站点守护进程可从系统现有的 apt 或 dnf 仓库补装缺少的主机依赖。

PHP-FPM 与消费者共享 `runtime/depth_replication/`。新分析与导出在 worker 校验通过后开放提交。已排队任务等待就绪，历史中的失败记录可在就绪后重新分析。分析缓存保留七天，导出文件由租户素材存储管理。
