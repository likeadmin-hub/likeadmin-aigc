#!/bin/sh
# Managed by the existing site supervisor. Child setup and reloads are local to A+.
set -eu

site=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
worker="$site/app/apps/aigc_product_detail/worker"
runtime="$site/runtime/product-detail-environment"
php=${PHP_BIN:-/www/server/php/82/bin/php}

check_host() {
    "$php" "$worker/render.php" --check >/dev/null 2>&1
}

install_host() {
    if check_host; then return 0; fi
    if command -v apt-get >/dev/null 2>&1; then
        export DEBIAN_FRONTEND=noninteractive
        timeout -k 10 240 apt-get update || return 1
        timeout -k 10 240 apt-get install -y --no-install-recommends \
            imagemagick pango1.0-tools fontconfig fonts-noto-core fonts-noto-cjk || return 1
    elif command -v dnf >/dev/null 2>&1; then
        timeout -k 10 240 dnf -y install ImageMagick pango fontconfig \
            google-noto-sans-cjk-ttc-fonts google-noto-sans-fonts google-noto-sans-arabic-fonts \
            google-noto-sans-devanagari-fonts google-noto-sans-thai-fonts || return 1
    else
        return 1
    fi
    check_host
}

if [ "${1:-}" = --install-host ]; then install_host; exit; fi

umask 077
stopping=0
child=''
stop() {
    stopping=1
    if [ -n "$child" ]; then kill -TERM "$child" 2>/dev/null || true; fi
}
trap stop TERM INT

run_child() {
    "$@" &
    child=$!
    if [ "$stopping" -ne 0 ]; then kill -TERM "$child" 2>/dev/null || true; fi
    while :; do
        wait "$child" && status=0 || status=$?
        kill -0 "$child" 2>/dev/null || break
    done
    child=''
    return "$status"
}

if [ "$(id -u)" = 0 ] && [ "${1:-}" != --site-user ]; then
    . "$site/scripts/media-worker-user.sh"
    resolve_media_worker_user
    # Resolve the actual interpreter before dropping privileges. Some existing sites use a PHP launcher.
    actual_php=$("$php" -r 'echo PHP_BINARY;')
    while [ "$stopping" -eq 0 ]; do
        if run_child sh "$0" --install-host; then break; fi
        echo 'A+ host dependencies are unavailable. Retrying in 120 seconds.' >&2
        run_child sleep 120 || true
    done
    [ "$stopping" -eq 0 ] || exit 0
    output="$site/runtime/aigc-product-detail"
    [ ! -L "$output" ] || { echo 'A+ runtime directory must not be a symbolic link' >&2; exit 1; }
    if [ ! -d "$output" ]; then install -d -m 0700 -o "$worker_uid" -g "$worker_gid" "$output"; fi
    # Repair old private artifacts without following links or crossing mounts.
    PATH=/usr/sbin:/usr/bin:/sbin:/bin find -P "$output" -xdev -ignore_readdir_race -uid 0 \
        \( -type d -o \( -type f -links 1 \) \) \
        -execdir chown -h --from=0 -- "$worker_uid:$worker_gid" '{}' +
    [ "$stopping" -eq 0 ] || exit 0
    exec setpriv --reuid="$worker_uid" --regid="$worker_gid" --init-groups env PHP_BIN="$actual_php" sh "$0" --site-user
fi

mkdir -p "$runtime"
exec 8> "$runtime/worker.lock"
while [ "$stopping" -eq 0 ] && ! flock -n 8; do
    run_child sleep 3 || true
done

start_worker() {
    mkdir -p "$runtime/log" "$site/runtime/aigc-product-detail"
    [ -w "$site/runtime/aigc-product-detail" ] || { echo 'A+ output directory is not writable by the site PHP user' >&2; return 1; }
    echo 'A+ rendering environment verified.'
    export AGENT_PHP_BIN="$php" AIGC_PRODUCT_DETAIL_LOG_DIR="$runtime/log"
    exec sh "$site/scripts/home-agent-php.sh" "$site/think" product-detail:worker
}

while [ "$stopping" -eq 0 ]; do
    if check_host; then
        if [ "$stopping" -eq 0 ]; then
            if ! run_child start_worker && [ "$stopping" -eq 0 ]; then
                run_child sleep 120 || true
            fi
        fi
    else
        echo 'A+ rendering dependency check failed. Work remains queued. Retrying in 120 seconds.' >&2
        run_child sleep 120 || true
        continue
    fi
    if [ "$stopping" -eq 0 ]; then run_child sleep 3 || true; fi
done
