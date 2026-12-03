#!/bin/sh
# Managed by the existing site supervisor. Child setup and reloads are local to A+.
set -eu

site=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
worker="$site/app/apps/aigc_product_detail/worker"
runtime="$site/runtime/product-detail-environment"
php=${PHP_BIN:-/www/server/php/82/bin/php}

python_host() {
    for interpreter in python3.11 python3; do
        if command -v "$interpreter" >/dev/null 2>&1 && "$interpreter" -c 'import ensurepip, sys; sys.exit(sys.version_info < (3, 10))'; then
            command -v "$interpreter"
            return 0
        fi
    done
    return 1
}

host_ready() {
    interpreter=$(python_host) || return 1
    "$interpreter" -B "$worker/prepare-fonts.py" --system-fonts >/dev/null 2>&1 &&
        "$interpreter" -B -c 'import ctypes; ctypes.CDLL("libfribidi.so.0")' >/dev/null 2>&1
}

install_host() {
    if host_ready; then return 0; fi
    if command -v apt-get >/dev/null 2>&1; then
        export DEBIAN_FRONTEND=noninteractive
        timeout -k 10 240 apt-get update || return 1
        timeout -k 10 240 apt-get install -y --no-install-recommends \
            python3-venv libfribidi0 fonts-noto-core fonts-noto-cjk || return 1
    elif command -v dnf >/dev/null 2>&1; then
        timeout -k 10 240 dnf -y install python3.11 python3.11-pip fribidi google-noto-sans-cjk-ttc-fonts \
            google-noto-sans-fonts google-noto-sans-arabic-fonts google-noto-sans-devanagari-fonts google-noto-sans-thai-fonts || return 1
    else
        return 1
    fi
    host_ready
}

verify() {
    [ -x "$AIGC_PRODUCT_DETAIL_PYTHON" ] && [ -d "$AIGC_PRODUCT_DETAIL_FONTS" ] &&
        "$AIGC_PRODUCT_DETAIL_PYTHON" -IB "$worker/prepare-fonts.py" --check
}

prepare() {
    if [ -n "${AIGC_PRODUCT_DETAIL_PYTHON:-}${AIGC_PRODUCT_DETAIL_FONTS:-}" ]; then
        [ -n "${AIGC_PRODUCT_DETAIL_PYTHON:-}" ] && [ -n "${AIGC_PRODUCT_DETAIL_FONTS:-}" ] && verify
        return $?
    fi
    interpreter=$(python_host) || return 1
    fingerprint=$(cat "$worker/requirements.txt" "$worker/prepare-fonts.py" | sha256sum)
    prefix="$runtime/${fingerprint%% *}"
    export AIGC_PRODUCT_DETAIL_PYTHON="$prefix/bin/python" AIGC_PRODUCT_DETAIL_FONTS="$prefix/fonts"
    if verify >/dev/null 2>&1; then return 0; fi
    mkdir -p "$runtime" || return 1
    (
        flock -w 300 9 || exit 1
        if verify >/dev/null 2>&1; then exit 0; fi
        stage=$(mktemp -d "$runtime/.prepare.XXXXXXXX") || exit 1
        trap 'rm -rf -- "$stage"' EXIT
        "$interpreter" -Im venv "$stage" || exit 1
        timeout -k 5 240 "$stage/bin/python" -Im pip --isolated --disable-pip-version-check install \
            --index-url https://pypi.org/simple --only-binary=:all: --no-cache-dir --timeout 15 --retries 2 \
            --no-deps -r "$worker/requirements.txt" || exit 1
        AIGC_PRODUCT_DETAIL_FONTS="$stage/fonts" "$stage/bin/python" -IB "$worker/prepare-fonts.py" || exit 1
        if [ -e "$prefix" ]; then
            # Keep the previous directory if verification or publication fails.
            previous=$(mktemp -d "$runtime/.previous.XXXXXXXX") || exit 1
            mv -- "$prefix" "$previous/runtime" || exit 1
        fi
        if ! mv -- "$stage" "$prefix"; then
            if [ -n "${previous:-}" ]; then mv -- "$previous/runtime" "$prefix"; fi
            exit 1
        fi
        if ! verify; then
            mv -- "$prefix" "$stage"
            if [ -n "${previous:-}" ]; then mv -- "$previous/runtime" "$prefix"; fi
            exit 1
        fi
        if [ -n "${previous:-}" ]; then rm -rf -- "$previous"; fi
    ) 9> "$runtime/setup.lock"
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
    # Resolve the actual interpreter before dropping privileges. Some existing sites use a PHP launcher.
    actual_php=$("$php" -r 'echo PHP_BINARY;')
    [ ! -L "$site/runtime" ] || { echo 'Site runtime directory must not be a symbolic link' >&2; exit 1; }
    ownership=$(stat -c '%u:%g' "$site/runtime")
    worker_uid=${ownership%:*}
    worker_gid=${ownership#*:}
    [ "$worker_uid" -ne 0 ] || { echo 'A+ requires runtime to be owned by the site PHP user' >&2; exit 1; }
    while [ "$stopping" -eq 0 ] && [ -z "${AIGC_PRODUCT_DETAIL_PYTHON:-}${AIGC_PRODUCT_DETAIL_FONTS:-}" ]; do
        if run_child sh "$0" --install-host; then break; fi
        echo 'A+ host dependencies are unavailable. Retrying in 120 seconds.' >&2
        run_child sleep 120 || true
    done
    [ "$stopping" -eq 0 ] || exit 0
    output="$site/runtime/aigc-product-detail"
    [ ! -L "$output" ] || { echo 'A+ runtime directory must not be a symbolic link' >&2; exit 1; }
    if [ ! -d "$output" ]; then install -d -m 0700 -o "$worker_uid" -g "$worker_gid" "$output"; fi
    # Older root workers published private files. Preserve those files and their access modes.
    # Run ownership repair with system Python, never a tenant-configured executable.
    if [ -x /usr/bin/python3 ]; then
        /usr/bin/python3 -IB "$site/scripts/runtime-directory-owner.py" "$output" "$worker_uid" "$worker_gid"
    fi
    [ "$stopping" -eq 0 ] || exit 0
    exec setpriv --reuid="$worker_uid" --regid="$worker_gid" --init-groups env PHP_BIN="$actual_php" sh "$0" --site-user
fi

if [ "${1:-}" = --prepare ]; then prepare; exit; fi

mkdir -p "$runtime"
exec 8> "$runtime/worker.lock"
while [ "$stopping" -eq 0 ] && ! flock -n 8; do
    run_child sleep 3 || true
done

start_worker() {
    if [ -z "${AIGC_PRODUCT_DETAIL_PYTHON:-}${AIGC_PRODUCT_DETAIL_FONTS:-}" ]; then
        fingerprint=$(cat "$worker/requirements.txt" "$worker/prepare-fonts.py" | sha256sum)
        prefix="$runtime/${fingerprint%% *}"
        export AIGC_PRODUCT_DETAIL_PYTHON="$prefix/bin/python" AIGC_PRODUCT_DETAIL_FONTS="$prefix/fonts"
    fi
    mkdir -p "$runtime/log" "$site/runtime/aigc-product-detail"
    [ -w "$site/runtime/aigc-product-detail" ] || { echo 'A+ output directory is not writable by the site PHP user' >&2; return 1; }
    echo 'A+ rendering environment verified.'
    export AGENT_PHP_BIN="$php" AIGC_PRODUCT_DETAIL_LOG_DIR="$runtime/log"
    exec sh "$site/scripts/home-agent-php.sh" "$site/think" product-detail:worker
}

while [ "$stopping" -eq 0 ]; do
    if run_child sh "$0" --prepare; then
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
