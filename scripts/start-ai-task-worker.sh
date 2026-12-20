#!/bin/sh
# Baota Supervisor entry: supervise all background AI workers as one process
# group. Do not create separate Baota entries for individual queue consumers.
set -eu

SERVER_DIR=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
PID_FILE="$SERVER_DIR/runtime/ai_task_worker.pid"
LOG_DIR="$SERVER_DIR/runtime/log"
LOG_FILE="$LOG_DIR/ai_task_worker.log"
START_LOG="$LOG_DIR/ai_task_worker_start.log"
PHP_BIN=${PHP_BIN:-/www/server/php/82/bin/php}
PRICE_SYNC_CHECK_INTERVAL=${PRICE_SYNC_CHECK_INTERVAL:-3600}
case "$PRICE_SYNC_CHECK_INTERVAL" in
    ''|*[!0-9]*|0) PRICE_SYNC_CHECK_INTERVAL=3600 ;;
esac
# Match the exact project Think command. PHP may be invoked as either `php`
# or an absolute Baota PHP path, so the executable itself must not be part of
# the process match.
WORKER_MATCH="$SERVER_DIR/think ai:task-worker"
EPISODE_MATCH="$SERVER_DIR/think short-drama:episode-worker"
PLANNING_MATCH="$SERVER_DIR/think short-drama:planning-worker"
SHORT_DRAMA_AGENT_MATCH="$SERVER_DIR/think short-drama:canvas-agent-worker"
HOME_AGENT_MATCH="$SERVER_DIR/think home-agent:worker"
RETIRED_VIDEO_MATCH="$SERVER_DIR/think micro-video:worker"
DEPTH_MATCH="$SERVER_DIR/think depth-replication:worker"
PRODUCT_VIDEO_MATCH="$SERVER_DIR/think product-video:worker"
PRODUCT_DETAIL_MATCH="$SERVER_DIR/think product-detail:worker"
DECORATION_AGENT_MATCH="$SERVER_DIR/think decoration:agent-worker"
OEM_BRAND_MATCH="$SERVER_DIR/think brand:worker"
COPYWRITING_MATCH="$SERVER_DIR/think copywriting:worker"
MOTION_AGENT_MATCH="$SERVER_DIR/think aigc-motion:agent-worker"

mkdir -p "$LOG_DIR"

log_startup() {
    printf '[%s] %s\n' "$(date '+%F %T')" "$*" >> "$START_LOG"
}

log_startup "starting worker: server=$SERVER_DIR php=$PHP_BIN pid=$$"
cd "$SERVER_DIR"
if [ ! -x "$PHP_BIN" ]; then
    log_startup "ERROR: PHP executable not found or not executable: $PHP_BIN"
    exit 127
fi
if [ ! -f "$SERVER_DIR/think" ]; then
    log_startup "ERROR: Think command not found: $SERVER_DIR/think"
    exit 127
fi

stop_pid() {
    target="$1"
    [ -n "$target" ] || return 0
    case "$target" in *[!0-9]*) return 0 ;; esac
    kill -0 "$target" 2>/dev/null || return 0
    command=$(ps -p "$target" -o command= 2>/dev/null || true)
    case "$command" in
        *"$WORKER_MATCH"*|*"$EPISODE_MATCH"*|*"$PLANNING_MATCH"*|*"$SHORT_DRAMA_AGENT_MATCH"*|*"$HOME_AGENT_MATCH"*|*"$RETIRED_VIDEO_MATCH"*|*"$PRODUCT_VIDEO_MATCH"*|*"$PRODUCT_DETAIL_MATCH"*|*"$DEPTH_MATCH"*|*"$DECORATION_AGENT_MATCH"*|*"$OEM_BRAND_MATCH"*|*"$COPYWRITING_MATCH"*|*"$MOTION_AGENT_MATCH"*)
            kill -TERM "$target" 2>/dev/null || true
            grace=20
            case "$command" in *"$HOME_AGENT_MATCH"*|*"$RETIRED_VIDEO_MATCH"*|*"$PRODUCT_VIDEO_MATCH"*|*"$PRODUCT_DETAIL_MATCH"*|*"$DEPTH_MATCH"*|*"$COPYWRITING_MATCH"*|*"$MOTION_AGENT_MATCH"*) grace=1800 ;; esac
            i=0
            while kill -0 "$target" 2>/dev/null && [ "$i" -lt "$grace" ]; do sleep 1; i=$((i + 1)); done
            kill -0 "$target" 2>/dev/null && kill -KILL "$target" 2>/dev/null || true
            ;;
    esac
}

if [ -f "$PID_FILE" ]; then
    stop_pid "$(cat "$PID_FILE" 2>/dev/null || true)"
fi

# Only exact commands for this absolute checkout are eligible for termination.
ps -axo pid=,command= | while IFS= read -r line; do
    pid=$(printf '%s\n' "$line" | awk '{print $1}')
    command=${line#"$pid"}
    case "$command" in
        *"$WORKER_MATCH"*|*"$EPISODE_MATCH"*|*"$PLANNING_MATCH"*|*"$SHORT_DRAMA_AGENT_MATCH"*|*"$HOME_AGENT_MATCH"*|*"$RETIRED_VIDEO_MATCH"*|*"$PRODUCT_VIDEO_MATCH"*|*"$PRODUCT_DETAIL_MATCH"*|*"$DEPTH_MATCH"*|*"$DECORATION_AGENT_MATCH"*|*"$OEM_BRAND_MATCH"*|*"$COPYWRITING_MATCH"*|*"$MOTION_AGENT_MATCH"*) stop_pid "$pid" ;;
    esac
done

rm -f "$PID_FILE"
export AI_TASK_WORKER_PID_FILE="$PID_FILE"
echo "$$" > "$PID_FILE"
log_startup "exec: $PHP_BIN $SERVER_DIR/think ai:task-worker"

# One Baota Supervisor entry owns the general task worker, short-drama queues,
# short-drama Agent conversation queue, home creation
# Agent, product detail, decoration Agent, OEM, and smart copywriting queue. Keep every
# child in this script's process group so one restart starts the complete set
# and no queue is silently left behind.
pids=""
virtual_pid=""
price_sync_pid=""
monitor_sleep=""
# This bounded side loop is deliberately separate from critical queue consumers:
# a payment-channel failure must never restart AI/OEM workers or their tasks.
start_virtual_maintenance() {
    (
        stopping=0
        sleeper=""
        trap 'stopping=1; [ -z "$sleeper" ] || kill -TERM "$sleeper" 2>/dev/null || true' TERM INT
        while [ "$stopping" -eq 0 ]; do
            # Ignore group TERM only for the current bounded operation. The loop
            # stops scheduling and waits for it to finish its durable writes.
            (trap '' TERM INT; exec "$PHP_BIN" "$SERVER_DIR/think" virtualpay:maintain) >> "$LOG_FILE" 2>&1 &
            current=$!
            while kill -0 "$current" 2>/dev/null; do wait "$current" || true; done
            [ "$stopping" -eq 0 ] || break
            sleep 60 &
            sleeper=$!
            wait "$sleeper" || true
            sleeper=""
        done
    ) &
    virtual_pid=$!
}
# Daily upstream price sync runs in an isolated side loop (hourly check with a
# durable 24h schedule in power-market:price-sync) so upstream pricing API
# failures never restart in-flight AI/OEM workers.
start_price_sync_maintenance() {
    (
        stopping=0
        sleeper=""
        trap 'stopping=1; [ -z "$sleeper" ] || kill -TERM "$sleeper" 2>/dev/null || true' TERM INT
        while [ "$stopping" -eq 0 ]; do
            (trap '' TERM INT; exec "$PHP_BIN" "$SERVER_DIR/think" power-market:price-sync) >> "$LOG_FILE" 2>&1 &
            current=$!
            while kill -0 "$current" 2>/dev/null; do wait "$current" || true; done
            [ "$stopping" -eq 0 ] || break
            sleep "$PRICE_SYNC_CHECK_INTERVAL" &
            sleeper=$!
            wait "$sleeper" || true
            sleeper=""
        done
    ) &
    price_sync_pid=$!
}
cleanup() {
    # Supervisor or an operator may send TERM again while a durable operation
    # drains. Keep ownership of every child until it has actually exited.
    trap '' TERM INT
    trap - EXIT
    if [ -n "$monitor_sleep" ]; then
        kill -TERM "$monitor_sleep" 2>/dev/null || true
        wait "$monitor_sleep" 2>/dev/null || true
    fi
    [ -z "$virtual_pid" ] || kill -TERM "$virtual_pid" 2>/dev/null || true
    [ -z "$price_sync_pid" ] || kill -TERM "$price_sync_pid" 2>/dev/null || true
    for pid in $pids; do kill -TERM "$pid" 2>/dev/null || true; done
    for pid in $pids; do wait "$pid" 2>/dev/null || true; done
    [ -z "$virtual_pid" ] || wait "$virtual_pid" 2>/dev/null || true
    [ -z "$price_sync_pid" ] || wait "$price_sync_pid" 2>/dev/null || true
    if [ "$(cat "$PID_FILE" 2>/dev/null || true)" = "$$" ]; then rm -f "$PID_FILE"; fi
}
trap 'exit 143' TERM
trap 'exit 130' INT
trap cleanup EXIT

# Only these four consumers read the PPT policy. A source change drains
# the active lease before exit 75. Unexpected failures still retire the group.
start_ppt_consumer() {
    case "$1" in
        result)
            AIGC_PPT_WATCH=1 "$PHP_BIN" "$SERVER_DIR/think" ai:task-worker --worker=result --sleep=1 --lease=90 --batch=20 >> "$LOG_FILE" 2>&1 &
            result_pid=$! ;;
        agent)
            AIGC_PPT_WATCH=1 AGENT_PHP_BIN="$PHP_BIN" sh "$SERVER_DIR/scripts/home-agent-php.sh" "$SERVER_DIR/think" home-agent:worker >> "$LOG_FILE" 2>&1 &
            agent_pid=$! ;;
        1|2)
            AIGC_PPT_WATCH=1 PPT_LIVE_SLOT="$1" "$PHP_BIN" "$SERVER_DIR/think" ai:task-worker --worker=result --ppt-live --sleep=1 --batch=1 >> "$LOG_FILE" 2>&1 &
            if [ "$1" = 1 ]; then live_one=$!; else live_two=$!; fi ;;
    esac
    pids="$pids $!"
}
start_ppt_consumer result
start_ppt_consumer 1
start_ppt_consumer 2
"$PHP_BIN" "$SERVER_DIR/think" short-drama:episode-worker >> "$LOG_FILE" 2>&1 &
pids="$pids $!"
"$PHP_BIN" "$SERVER_DIR/think" short-drama:planning-worker >> "$LOG_FILE" 2>&1 &
pids="$pids $!"
"$PHP_BIN" "$SERVER_DIR/think" short-drama:canvas-agent-worker --sleep=2 >> "$LOG_FILE" 2>&1 &
pids="$pids $!"
start_ppt_consumer agent
AGENT_PHP_BIN="$PHP_BIN" sh "$SERVER_DIR/scripts/home-agent-php.sh" "$SERVER_DIR/think" product-video:worker >> "$LOG_FILE" 2>&1 &
pids="$pids $!"
AGENT_PHP_BIN="$PHP_BIN" sh "$SERVER_DIR/scripts/home-agent-php.sh" "$SERVER_DIR/think" product-video:worker --replication >> "$LOG_FILE" 2>&1 &
pids="$pids $!"
if [ -f "$SERVER_DIR/scripts/start-depth-replication-worker.sh" ]; then
    PHP_BIN="$PHP_BIN" sh "$SERVER_DIR/scripts/start-depth-replication-worker.sh" >> "$LOG_FILE" 2>&1 &
else
    AGENT_PHP_BIN="$PHP_BIN" sh "$SERVER_DIR/scripts/home-agent-php.sh" "$SERVER_DIR/think" depth-replication:worker >> "$LOG_FILE" 2>&1 &
fi
pids="$pids $!"
if [ -f "$SERVER_DIR/scripts/start-product-detail-worker.sh" ]; then
    PHP_BIN="$PHP_BIN" sh "$SERVER_DIR/scripts/start-product-detail-worker.sh" >> "$LOG_FILE" 2>&1 &
else
    AGENT_PHP_BIN="$PHP_BIN" sh "$SERVER_DIR/scripts/home-agent-php.sh" "$SERVER_DIR/think" product-detail:worker >> "$LOG_FILE" 2>&1 &
fi
pids="$pids $!"
"$PHP_BIN" "$SERVER_DIR/think" decoration:agent-worker --sleep=2 >> "$LOG_FILE" 2>&1 &
pids="$pids $!"
"$PHP_BIN" "$SERVER_DIR/think" brand:worker --sleep=3 >> "$LOG_FILE" 2>&1 &
pids="$pids $!"
"$PHP_BIN" "$SERVER_DIR/think" copywriting:worker >> "$LOG_FILE" 2>&1 &
pids="$pids $!"
"$PHP_BIN" "$SERVER_DIR/think" aigc-motion:agent-worker >> "$LOG_FILE" 2>&1 &
pids="$pids $!"
start_virtual_maintenance
start_price_sync_maintenance
log_startup "started workers: $pids; virtual maintenance: $virtual_pid; price sync: $price_sync_pid"
# POSIX sh (including dash and older Bash in sh mode) has no wait -n.
# If a critical queue consumer stops, retain the existing group restart policy.
while :; do
    if ! kill -0 "$virtual_pid" 2>/dev/null; then
        wait "$virtual_pid" 2>/dev/null || true
        log_startup "virtual maintenance loop exited; restarting only payment reconciliation"
        start_virtual_maintenance
    fi
    if ! kill -0 "$price_sync_pid" 2>/dev/null; then
        wait "$price_sync_pid" 2>/dev/null || true
        log_startup "price sync maintenance loop exited; restarting only upstream price sync"
        start_price_sync_maintenance
    fi
    for pid in $pids; do
        if ! kill -0 "$pid" 2>/dev/null; then
            status=0
            wait "$pid" || status=$?
            if [ "$status" -eq 75 ]; then
                case "$pid" in
                    "$result_pid") slot=result ;;
                    "$agent_pid") slot=agent ;;
                    "$live_one") slot=1 ;;
                    "$live_two") slot=2 ;;
                    *) slot="" ;;
                esac
                if [ -n "$slot" ]; then
                    keep=""
                    for child in $pids; do
                        if [ "$child" != "$pid" ]; then keep="$keep $child"; fi
                    done
                    pids="$keep"
                    log_startup "PPT source updated; reloading consumer $slot after drain"
                    start_ppt_consumer "$slot"
                    continue
                fi
            fi
            log_startup "ERROR: worker pid=$pid exited status=$status; restarting group"
            exit 1
        fi
    done
    sleep 1 &
    monitor_sleep=$!
    wait "$monitor_sleep" || true
    monitor_sleep=""
done
