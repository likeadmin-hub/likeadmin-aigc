#!/bin/sh
# Optional Baota Supervisor entry for the Motion MP4 Render Worker (Node + Chromium + FFmpeg).
set -eu

SERVER_DIR=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
WORKER_DIR="$SERVER_DIR/app/apps/aigc_motion/worker"
WORKER_ENTRY="$WORKER_DIR/src/server.mjs"
LOG_DIR="$SERVER_DIR/runtime/log"
LOG_FILE="$LOG_DIR/motion_render_worker.log"
NODE_BIN=${NODE_BIN:-$(command -v node || true)}
export PORT=${PORT:-4190}
export WORK_ROOT=${WORK_ROOT:-"$SERVER_DIR/public/uploads/motion_exports"}
export TEMPLATES_ROOT=${TEMPLATES_ROOT:-"$SERVER_DIR/public/aigc_motion_templates"}

mkdir -p "$LOG_DIR" "$WORK_ROOT"

if [ -z "$NODE_BIN" ] || [ ! -x "$NODE_BIN" ]; then
    printf '[%s] ERROR: node executable not found\n' "$(date '+%F %T')" >> "$LOG_FILE"
    exit 127
fi
if [ ! -f "$WORKER_ENTRY" ]; then
    printf '[%s] ERROR: Motion render worker entry not found: %s\n' "$(date '+%F %T')" "$WORKER_ENTRY" >> "$LOG_FILE"
    exit 127
fi

cd "$WORKER_DIR"
exec "$NODE_BIN" "$WORKER_ENTRY" >> "$LOG_FILE" 2>&1
