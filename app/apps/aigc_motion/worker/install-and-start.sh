#!/usr/bin/env bash
# ==============================================================================
# AIGC Motion 渲染 Worker 一键安装与启动脚本（免 Docker）
# 支持环境：Ubuntu / Debian / CentOS / Rocky / AlmaLinux / OpenCloudOS / 宝塔面板
# 架构支持：x86_64 (amd64) / aarch64 (arm64)
#
# 用法：
#   bash install-and-start.sh
#   bash install-and-start.sh /www/wwwroot/你的站点目录/server/app/apps/aigc_motion/worker
#
# 可选环境变量：
#   PORT=4190                       监听端口（默认 4190）
#   WORK_ROOT=/work/motion          任务交换目录（默认 /work/motion）
#   WORKER_TOKEN=""                 与 PHP 配置 aigc_motion.worker_token 保持一致
#   INSTALL_ONLY=1                  仅安装依赖，不自动启动（适合在宝塔 Node项目 里托管）
# ==============================================================================
set -euo pipefail

PORT="${PORT:-4190}"
WORK_ROOT="${WORK_ROOT:-/work/motion}"
WORKER_TOKEN="${WORKER_TOKEN:-}"
INSTALL_ONLY="${INSTALL_ONLY:-0}"
PLAYWRIGHT_BROWSERS_PATH="${PLAYWRIGHT_BROWSERS_PATH:-/opt/ms-playwright}"

log()  { printf '\033[1;32m[INFO]\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m[WARN]\033[0m %s\n' "$*"; }
err()  { printf '\033[1;31m[ERR ]\033[0m %s\n' "$*" >&2; }

# ------------------------------------------------------------------------------
# 0. 自动定位 worker 目录
# ------------------------------------------------------------------------------
detect_worker_dir() {
    if [ -n "${1:-}" ] && [ -f "${1}/src/server.mjs" ]; then
        (cd "$1" && pwd)
        return
    fi
    local script_dir
    script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
    if [ -f "${script_dir}/src/server.mjs" ]; then
        echo "$script_dir"
        return
    fi
    if [ -f "${PWD}/src/server.mjs" ]; then
        echo "$PWD"
        return
    fi
    if [ -d "/www/wwwroot" ]; then
        local found
        found="$(find /www/wwwroot -maxdepth 6 -path "*/aigc_motion/worker/src/server.mjs" 2>/dev/null | head -n 1 || true)"
        if [ -n "$found" ]; then
            dirname "$(dirname "$found")"
            return
        fi
    fi
    echo ""
}

WORKER_DIR="$(detect_worker_dir "${1:-}")"
if [ -z "$WORKER_DIR" ]; then
    err "未能自动定位 aigc_motion/worker 目录，请传入路径执行："
    err "  bash $0 /www/wwwroot/你的站点目录/server/app/apps/aigc_motion/worker"
    exit 1
fi
log "Worker 目录: $WORKER_DIR"

# ------------------------------------------------------------------------------
# 1. 检测系统、架构、包管理器
# ------------------------------------------------------------------------------
ARCH_RAW="$(uname -m)"
case "$ARCH_RAW" in
    x86_64|amd64)  ARCH="amd64" ;;
    aarch64|arm64) ARCH="arm64" ;;
    *)             ARCH="amd64" ;;
esac

PKG=""
if command -v apt-get >/dev/null 2>&1; then
    PKG="apt"
elif command -v dnf >/dev/null 2>&1; then
    PKG="dnf"
elif command -v yum >/dev/null 2>&1; then
    PKG="yum"
fi
log "系统架构: ${ARCH_RAW} (${ARCH})，包管理器: ${PKG:-未知}"

pkg_update_once=0
pkg_install() {
    if [ "$PKG" = "apt" ]; then
        if [ "$pkg_update_once" -eq 0 ]; then
            DEBIAN_FRONTEND=noninteractive apt-get update -y >/dev/null 2>&1 || true
            pkg_update_once=1
        fi
        DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends "$@" >/dev/null 2>&1
    elif [ "$PKG" = "dnf" ]; then
        dnf install -y "$@" >/dev/null 2>&1
    elif [ "$PKG" = "yum" ]; then
        yum install -y "$@" >/dev/null 2>&1
    else
        return 1
    fi
}

# ------------------------------------------------------------------------------
# 2. 检测 / 选择 Node.js >= 20（兼容系统、宝塔 Node 版本管理器、nvm）
# ------------------------------------------------------------------------------
find_node_bin() {
    local candidates=()
    if command -v node >/dev/null 2>&1; then
        candidates+=("$(command -v node)")
    fi
    # 宝塔 Node 版本管理器路径（取最新 >= 20）
    if [ -d "/www/server/nodejs" ]; then
        while IFS= read -r b; do
            candidates+=("$b")
        done < <(ls -1d /www/server/nodejs/v2[0-9]*/bin/node /www/server/nodejs/v[3-9][0-9]*/bin/node 2>/dev/null | sort -Vr || true)
    fi
    # nvm 路径
    if [ -d "${HOME:-/root}/.nvm/versions/node" ]; then
        while IFS= read -r b; do
            candidates+=("$b")
        done < <(ls -1d "${HOME:-/root}/.nvm/versions/node"/v2[0-9]*/bin/node 2>/dev/null | sort -Vr || true)
    fi
    for bin in "${candidates[@]:-}"; do
        [ -x "$bin" ] || continue
        local maj
        maj="$("$bin" -p 'process.versions.node.split(".")[0]' 2>/dev/null || echo 0)"
        if [ "${maj:-0}" -ge 20 ]; then
            echo "$bin"
            return
        fi
    done
    echo ""
}

NODE_BIN="$(find_node_bin)"
if [ -z "$NODE_BIN" ]; then
    warn "未检测到 Node.js >= 20，尝试自动安装 Node.js 20..."
    if [ "$PKG" = "apt" ]; then
        curl -fsSL https://deb.nodesource.com/setup_20.x | bash - >/dev/null 2>&1 || true
        pkg_install nodejs || true
    elif [ "$PKG" = "dnf" ] || [ "$PKG" = "yum" ]; then
        curl -fsSL https://rpm.nodesource.com/setup_20.x | bash - >/dev/null 2>&1 || true
        pkg_install nodejs || true
    fi
    NODE_BIN="$(find_node_bin)"
fi
if [ -z "$NODE_BIN" ]; then
    err "无法自动安装 Node.js >= 20。请在宝塔「网站 → Node项目 → Node版本管理器」安装 v20 或 v22 后重跑本脚本。"
    exit 1
fi
NODE_DIR="$(dirname "$NODE_BIN")"
export PATH="${NODE_DIR}:${PATH}"
NPM_BIN="${NODE_DIR}/npm"
NPX_BIN="${NODE_DIR}/npx"
[ -x "$NPM_BIN" ] || NPM_BIN="$(command -v npm || true)"
[ -x "$NPX_BIN" ] || NPX_BIN="$(command -v npx || true)"
log "使用 Node.js: $($NODE_BIN -v) ($NODE_BIN)"

# ------------------------------------------------------------------------------
# 3. 安装 FFmpeg & FFprobe（优先复用系统/宝塔 ffmpeg管理器 → 系统源 → 静态二进制包）
# ------------------------------------------------------------------------------
detect_bt_ffmpeg() {
    local candidates=(
        "/usr/local/bin/ffmpeg"
        "/usr/bin/ffmpeg"
        "/www/server/ffmpeg/ffmpeg"
        "/www/server/ffmpeg/bin/ffmpeg"
    )
    if [ -d "/www/server/ffmpeg" ]; then
        while IFS= read -r b; do
            candidates+=("$b")
        done < <(find /www/server/ffmpeg -maxdepth 3 -type f -name ffmpeg 2>/dev/null || true)
    fi
    for bin in "${candidates[@]}"; do
        if [ -x "$bin" ]; then
            echo "$bin"
            return
        fi
    done
    echo ""
}

install_ffmpeg() {
    local existing_ffmpeg=""
    if command -v ffmpeg >/dev/null 2>&1; then
        existing_ffmpeg="$(command -v ffmpeg)"
    else
        existing_ffmpeg="$(detect_bt_ffmpeg)"
    fi
    if [ -n "$existing_ffmpeg" ]; then
        local fdir
        fdir="$(dirname "$existing_ffmpeg")"
        export PATH="${fdir}:${PATH}"
        if [ "$existing_ffmpeg" != "/usr/local/bin/ffmpeg" ] && ! command -v ffmpeg >/dev/null 2>&1; then
            ln -sf "$existing_ffmpeg" /usr/local/bin/ffmpeg 2>/dev/null || true
            [ -x "${fdir}/ffprobe" ] && ln -sf "${fdir}/ffprobe" /usr/local/bin/ffprobe 2>/dev/null || true
        elif [ -d "$fdir" ] && [ ! -e /usr/local/bin/ffmpeg ] && [ "$existing_ffmpeg" != "/usr/bin/ffmpeg" ]; then
            ln -sf "$existing_ffmpeg" /usr/local/bin/ffmpeg 2>/dev/null || true
            [ -x "${fdir}/ffprobe" ] && ln -sf "${fdir}/ffprobe" /usr/local/bin/ffprobe 2>/dev/null || true
        fi
        log "已检测到 FFmpeg: ${existing_ffmpeg} ($("$existing_ffmpeg" -version 2>/dev/null | head -n 1))"
        return
    fi

    log "安装 FFmpeg..."
    # 方案 1：系统源
    if pkg_install ffmpeg; then
        if command -v ffmpeg >/dev/null 2>&1 && command -v ffprobe >/dev/null 2>&1; then
            log "通过系统源安装 FFmpeg 成功"
            return
        fi
    fi

    # 方案 2：静态二进制包（不依赖 yum/rpmfusion，兼容 CentOS/Rocky/Debian）
    warn "系统源未找到 ffmpeg，切换至静态二进制包安装..."
    local tmp_dir
    tmp_dir="$(mktemp -d /tmp/ffmpeg-install.XXXXXX)"
    local urls=(
        "https://johnvansickle.com/ffmpeg/releases/ffmpeg-release-${ARCH}-static.tar.xz"
    )
    local ok=0
    for url in "${urls[@]}"; do
        if curl -fsSL --connect-timeout 15 --max-time 300 -o "${tmp_dir}/ffmpeg.tar.xz" "$url"; then
            if tar -xJf "${tmp_dir}/ffmpeg.tar.xz" -C "$tmp_dir" 2>/dev/null; then
                local fbin
                fbin="$(find "$tmp_dir" -maxdepth 2 -type f -name ffmpeg | head -n 1 || true)"
                if [ -n "$fbin" ]; then
                    local fdir
                    fdir="$(dirname "$fbin")"
                    cp -f "${fdir}/ffmpeg" /usr/local/bin/ffmpeg
                    [ -f "${fdir}/ffprobe" ] && cp -f "${fdir}/ffprobe" /usr/local/bin/ffprobe
                    chmod +x /usr/local/bin/ffmpeg /usr/local/bin/ffprobe 2>/dev/null || true
                    ok=1
                    break
                fi
            fi
        fi
    done
    rm -rf "$tmp_dir"

    if [ "$ok" -eq 1 ] && command -v ffmpeg >/dev/null 2>&1; then
        log "静态版 FFmpeg 安装成功: $(ffmpeg -version 2>/dev/null | head -n 1)"
        return
    fi

    err "FFmpeg 安装失败。请检查服务器外网访问或手动将 ffmpeg/ffprobe 放到 /usr/local/bin/"
    exit 1
}
install_ffmpeg

# ------------------------------------------------------------------------------
# 4. 安装中文字体（防止视频中文变方块）
# ------------------------------------------------------------------------------
install_cjk_fonts() {
    if command -v fc-list >/dev/null 2>&1 && [ -n "$(fc-list :lang=zh 2>/dev/null | head -n 1 || true)" ]; then
        log "已检测到中文字体，跳过安装"
        return
    fi
    log "安装中文字体..."
    pkg_install fontconfig >/dev/null 2>&1 || true
    if [ "$PKG" = "apt" ]; then
        pkg_install fonts-noto-cjk fonts-liberation || pkg_install fonts-wqy-zenhei || true
    else
        pkg_install google-noto-sans-cjk-sc-fonts || pkg_install wqy-zenhei-fonts wqy-microhei-fonts || true
    fi

    if ! (command -v fc-list >/dev/null 2>&1 && [ -n "$(fc-list :lang=zh 2>/dev/null | head -n 1 || true)" ]); then
        warn "系统源未装到中文字体，尝试下载 NotoSansCJKsc-Regular.otf..."
        mkdir -p /usr/share/fonts/noto-cjk
        curl -fsSL --connect-timeout 15 --max-time 180 -o /usr/share/fonts/noto-cjk/NotoSansSC-Regular.otf \
            "https://github.com/googlefonts/noto-cjk/raw/main/Sans/OTF/SimplifiedChinese/NotoSansCJKsc-Regular.otf" || true
    fi
    command -v fc-cache >/dev/null 2>&1 && fc-cache -f >/dev/null 2>&1 || true
    log "中文字体检查完成"
}
install_cjk_fonts

# ------------------------------------------------------------------------------
# 5. 安装无头浏览器（优先复用并通过实测的系统 Chromium，否则自动用 Playwright 下载）
# ------------------------------------------------------------------------------
test_chromium_bin() {
    local bin="$1"
    [ -x "$bin" ] || return 1
    if command -v timeout >/dev/null 2>&1; then
        timeout 15 "$bin" --headless --no-sandbox --disable-gpu --disable-dev-shm-usage --dump-dom about:blank >/dev/null 2>&1
    else
        "$bin" --headless --no-sandbox --disable-gpu --disable-dev-shm-usage --dump-dom about:blank >/dev/null 2>&1
    fi
}

detect_system_chromium() {
    for bin in chromium chromium-browser google-chrome google-chrome-stable; do
        if command -v "$bin" >/dev/null 2>&1; then
            command -v "$bin"
            return
        fi
    done
    echo ""
}

# 安装 Chromium 运行依赖库（无论用系统还是 Playwright 都尽量补齐）
if [ "$PKG" = "apt" ]; then
    pkg_install ca-certificates libnss3 libatk1.0-0 libatk-bridge2.0-0 libcups2 libdrm2 libxkbcommon0 libxcomposite1 libxdamage1 libxfixes3 libxrandr2 libgbm1 libasound2 || true
elif [ "$PKG" = "dnf" ] || [ "$PKG" = "yum" ]; then
    pkg_install ca-certificates alsa-lib atk cups-libs gtk3 libXcomposite libXcursor libXdamage libXext libXi libXrandr libXScrnSaver libXtst pango libdrm mesa-libgbm nss libxkbcommon || true
fi

CHROMIUM_PATH="$(detect_system_chromium)"
export PLAYWRIGHT_BROWSERS_PATH
mkdir -p "$PLAYWRIGHT_BROWSERS_PATH"

if [ -n "$CHROMIUM_PATH" ] && ! test_chromium_bin "$CHROMIUM_PATH"; then
    warn "检测到系统 Chromium (${CHROMIUM_PATH})，但无头启动自检失败（可能是 Snap 封装或版本不兼容），将改用 Playwright 自带 Chromium。"
    CHROMIUM_PATH=""
fi

if [ -z "$CHROMIUM_PATH" ]; then
    log "尝试通过系统源安装 Chromium..."
    if [ "$PKG" = "apt" ]; then
        pkg_install chromium || pkg_install chromium-browser || true
    else
        pkg_install chromium || true
    fi
    candidate="$(detect_system_chromium)"
    if [ -n "$candidate" ] && test_chromium_bin "$candidate"; then
        CHROMIUM_PATH="$candidate"
    else
        [ -n "$candidate" ] && warn "新装系统 Chromium (${candidate}) 启动自检仍失败，将回退到 Playwright 自带 Chromium。"
        CHROMIUM_PATH=""
    fi
fi

# ------------------------------------------------------------------------------
# 6. 准备工作目录与 Node 依赖
# ------------------------------------------------------------------------------
mkdir -p "$WORK_ROOT"
if id www >/dev/null 2>&1; then
    chown -R www:www "$WORK_ROOT" 2>/dev/null || true
    chmod -R 755 "$WORK_ROOT" 2>/dev/null || true
fi

cd "$WORKER_DIR"
if [ -n "$CHROMIUM_PATH" ]; then
    log "使用系统 Chromium: $CHROMIUM_PATH（跳过重复下载）"
    PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1 "$NPM_BIN" install --omit=dev --no-audit --no-fund
else
    log "未找到系统 Chromium，安装 Worker 依赖并由 Playwright 下载 Chromium..."
    "$NPM_BIN" install --omit=dev --no-audit --no-fund
    # 尝试直连下载，失败自动回退国内镜像
    if ! "$NPX_BIN" playwright-core install chromium; then
        warn "默认源下载 Chromium 失败，尝试国内 npmmirror 镜像..."
        PLAYWRIGHT_DOWNLOAD_HOST=https://registry.npmmirror.com/-/binary/playwright \
            "$NPX_BIN" playwright-core install chromium
    fi
    "$NPX_BIN" playwright-core install-deps chromium >/dev/null 2>&1 || true
    chmod -R a+rX "$PLAYWRIGHT_BROWSERS_PATH" 2>/dev/null || true
fi

# 语法自检
"$NODE_BIN" --check src/server.mjs
"$NODE_BIN" --check src/renderer.mjs
log "Worker 语法校验通过"

if [ "$INSTALL_ONLY" = "1" ]; then
    log "INSTALL_ONLY=1，已完成全部依赖安装。"
    log "可在宝塔「Node项目」添加目录 ${WORKER_DIR}，启动项选 start，端口 ${PORT}。"
    exit 0
fi

# ------------------------------------------------------------------------------
# 7. 启动与进程守护（PM2 → systemd → nohup 三级自动降级）
# ------------------------------------------------------------------------------
is_port_listening() {
    if command -v ss >/dev/null 2>&1; then
        ss -tln 2>/dev/null | grep -q ":${PORT} "
    elif command -v netstat >/dev/null 2>&1; then
        netstat -tln 2>/dev/null | grep -q ":${PORT} "
    else
        curl -fsS --max-time 2 "http://127.0.0.1:${PORT}/health" >/dev/null 2>&1
    fi
}

if is_port_listening; then
    log "端口 ${PORT} 已在运行中，无需重复启动。"
    exit 0
fi

FFMPEG_BIN_PATH="$(command -v ffmpeg || true)"
FFMPEG_DIR_PATH=""
[ -n "$FFMPEG_BIN_PATH" ] && FFMPEG_DIR_PATH="$(dirname "$FFMPEG_BIN_PATH")"
WORKER_PATH="${NODE_DIR}:${FFMPEG_DIR_PATH:+${FFMPEG_DIR_PATH}:}/usr/local/bin:/usr/bin:/bin"

APP_NAME="aigc-motion-worker"
RUN_ENV=(
    "PORT=${PORT}"
    "WORK_ROOT=${WORK_ROOT}"
    "WORKER_TOKEN=${WORKER_TOKEN}"
    "PLAYWRIGHT_BROWSERS_PATH=${PLAYWRIGHT_BROWSERS_PATH}"
    "PATH=${WORKER_PATH}"
)
if [ -n "$CHROMIUM_PATH" ]; then
    RUN_ENV+=("CHROMIUM_PATH=${CHROMIUM_PATH}")
else
    RUN_ENV+=("PLAYWRIGHT_PREFER_BUNDLED=1")
fi

if command -v pm2 >/dev/null 2>&1; then
    log "使用 PM2 启动 ${APP_NAME}..."
    pm2 delete "$APP_NAME" >/dev/null 2>&1 || true
    env "${RUN_ENV[@]}" pm2 start "${WORKER_DIR}/src/server.mjs" --name "$APP_NAME" --interpreter "$NODE_BIN"
    pm2 save >/dev/null 2>&1 || true
elif command -v systemctl >/dev/null 2>&1 && [ -d /etc/systemd/system ] && [ "$(id -u)" -eq 0 ]; then
    log "使用 systemd 启动 ${APP_NAME}..."
    SERVICE_FILE="/etc/systemd/system/${APP_NAME}.service"
    {
        echo "[Unit]"
        echo "Description=AIGC Motion Render Worker"
        echo "After=network.target"
        echo ""
        echo "[Service]"
        echo "Type=simple"
        echo "WorkingDirectory=${WORKER_DIR}"
        for kv in "${RUN_ENV[@]}"; do
            echo "Environment=\"${kv}\""
        done
        echo "ExecStart=${NODE_BIN} ${WORKER_DIR}/src/server.mjs"
        echo "Restart=always"
        echo "RestartSec=3"
        echo ""
        echo "[Install]"
        echo "WantedBy=multi-user.target"
    } > "$SERVICE_FILE"
    systemctl daemon-reload
    systemctl enable "$APP_NAME" >/dev/null 2>&1 || true
    systemctl restart "$APP_NAME"
else
    log "使用 nohup 后台启动 ${APP_NAME}..."
    LOG_FILE="/tmp/${APP_NAME}.log"
    PID_FILE="/tmp/${APP_NAME}.pid"
    env "${RUN_ENV[@]}" nohup "$NODE_BIN" "${WORKER_DIR}/src/server.mjs" >"$LOG_FILE" 2>&1 &
    echo $! > "$PID_FILE"
    log "日志路径: ${LOG_FILE}（PID: $(cat "$PID_FILE")）"
fi

# ------------------------------------------------------------------------------
# 8. 健康检查
# ------------------------------------------------------------------------------
for _ in $(seq 1 15); do
    if is_port_listening; then
        log "启动成功！aigc-motion-worker 已监听 127.0.0.1:${PORT}"
        log "工作目录: ${WORK_ROOT}"
        [ -n "$CHROMIUM_PATH" ] && log "Chromium: ${CHROMIUM_PATH}" || log "Chromium: Playwright (${PLAYWRIGHT_BROWSERS_PATH})"
        exit 0
    fi
    sleep 1
done

err "服务启动后未能检测到端口 ${PORT} 监听，请查看日志排查："
err "  PM2:     pm2 logs ${APP_NAME}"
err "  systemd: journalctl -u ${APP_NAME} -n 50"
err "  nohup:   cat /tmp/${APP_NAME}.log"
exit 1
