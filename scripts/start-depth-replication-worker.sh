#!/bin/sh
# Run only the depth queue in this child of the existing site supervisor.
set -eu
umask 027

site=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
worker="$site/app/apps/aigc_depth_replication/worker"
runtime="$site/runtime/depth-models"
php=${PHP_BIN:-/www/server/php/82/bin/php}
model_source=4f5ae23172ba60fd7bc11ef671cca678842c7072
model_revision=256875362cff76724b920335dfb4b29dd611f66e
source_sha=c6b168840ef9c3bea586eb60cda474d01b840843cc68dee58eee36e11ab6c087
weights_sha=13379300b739e659f076a59d52e9801bd8d38c541a7e71f73bbca4dcfb013609

python_ready() {
    command -v python3.11 >/dev/null 2>&1 &&
        python3.11 -IB -c 'import ensurepip, venv' >/dev/null 2>&1
}

install_host() {
    media_missing=$1
    install_python=$2
    set --
    if command -v apt-get >/dev/null 2>&1; then
        if [ "$media_missing" = yes ]; then set -- ffmpeg; fi
        if [ "$install_python" = yes ]; then set -- "$@" python3.11-venv; fi
        [ "$#" -gt 0 ] || return 0
        export DEBIAN_FRONTEND=noninteractive
        timeout -k 10 240 apt-get update &&
            timeout -k 10 240 apt-get install -y --no-install-recommends "$@"
    elif command -v dnf >/dev/null 2>&1; then
        if [ "$install_python" = yes ]; then
            timeout -k 10 240 dnf -y install python3.11 python3.11-pip || return 1
        fi
        if [ "$media_missing" = yes ]; then
            timeout -k 10 240 dnf -y install ffmpeg-free || timeout -k 10 240 dnf -y install ffmpeg
        fi
    else
        return 1
    fi
}

select_model() {
    model_home=${DEPTH_MODEL_HOME:-/opt/likeadmin-depth}
    model_python=${DEPTH_PYTHON:-$model_home/venv/bin/python}
    managed=no
    if [ -z "${DEPTH_MODEL_HOME:-}${DEPTH_PYTHON:-}" ] &&
        { [ ! -x "$model_python" ] || [ ! -r "$model_home/small.pth" ] ||
          [ ! -r "$model_home/model/video_depth_anything/video_depth.py" ]; }; then
        managed=yes
        fingerprint=$( { printf '%s\n' "$source_sha" "$weights_sha"; cat "$worker/requirements.txt"; } | sha256sum)
        model_home="$runtime/${fingerprint%% *}"
        model_python="$model_home/venv/bin/python"
    fi
}

download() {
    curl --fail --silent --show-error --location --proto '=https' --proto-redir '=https' \
        --connect-timeout 20 --max-time 300 --max-filesize 160000000 --retry 2 --retry-max-time 420 -o "$1" "$2"
    printf '%s  %s\n' "$3" "$1" | sha256sum -c -
}

prepare_model() (
    install -d -m 0700 "$runtime"
    exec 9>"$runtime/setup.lock"
    flock -w 300 9 || exit 1
    if [ -f "$model_home/.ready" ]; then exit 0; fi
    stage=$(mktemp -d "$runtime/.prepare.XXXXXXXX")
    trap 'rm -rf -- "$stage"' EXIT
    mkdir "$stage/model"
    download "$stage/source.tar.gz" "https://codeload.github.com/DepthAnything/Video-Depth-Anything/tar.gz/$model_source" "$source_sha"
    tar -xf "$stage/source.tar.gz" -C "$stage/model" --strip-components=1 --no-same-owner --no-same-permissions
    rm -- "$stage/source.tar.gz"
    download "$stage/small.pth" "https://huggingface.co/depth-anything/Video-Depth-Anything-Small/resolve/$model_revision/video_depth_anything_vits.pth" "$weights_sha"
    python3.11 -Im venv "$stage/venv"
    timeout -k 10 600 "$stage/venv/bin/python" -Im pip --isolated --disable-pip-version-check install \
        --index-url https://download.pytorch.org/whl/cpu --only-binary=:all: --no-cache-dir --timeout 30 --retries 2 \
        --no-deps torch==2.5.1 torchvision==0.20.1
    timeout -k 10 600 "$stage/venv/bin/python" -Im pip --isolated --disable-pip-version-check install \
        --index-url https://pypi.org/simple --only-binary=:all: --no-cache-dir --timeout 30 --retries 2 \
        -r "$worker/requirements.txt"
    DEPTH_MODEL_HOME="$stage" timeout -k 5 180 "$stage/venv/bin/python" -IB "$worker/pipeline.py" check-model
    touch "$stage/.ready"
    # The model directory and venv become visible together after verification.
    mv -T -- "$stage" "$model_home"
)

if [ "${1:-}" = --prepare-model ]; then
    select_model
    if [ "$managed" = yes ]; then prepare_model; fi
    exit
fi
if [ "${1:-}" = --install-host ]; then
    [ "$(id -u)" -eq 0 ] || exit 1
    install_host "$2" "$3"
    exit
fi

worker_uid=$(id -u)
if [ "$worker_uid" -eq 0 ]; then
    [ ! -L "$site/runtime" ] || { echo 'Depth runtime must not be a symbolic link' >&2; exit 1; }
    actual_php=$("$php" -r 'echo PHP_BINARY;')
    php=$actual_php
    ownership=$(stat -c '%u:%g' "$site/runtime")
    worker_uid=${ownership%:*}
    worker_gid=${ownership#*:}
    [ "$worker_uid" -ne 0 ] || { echo 'Depth runtime must be owned by the site PHP user' >&2; exit 1; }
    set -- setpriv --reuid="$worker_uid" --regid="$worker_gid" --init-groups
else
    set --
fi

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

while [ "$stopping" -eq 0 ]; do
    if run_child "$@" "$php" "$site/think" depth-replication:worker --check-installation; then
        select_model
        install_python=no
        if [ "$managed" = yes ] && ! python_ready && [ ! -f "$model_home/.ready" ]; then install_python=yes; fi
        media_missing=no
        if ! run_child "$@" "$php" "$site/think" depth-replication:worker --check-media; then media_missing=yes; fi
        if [ "$media_missing" = yes ] || [ "$install_python" = yes ]; then
            if [ "$#" -eq 0 ] || ! run_child sh "$0" --install-host "$media_missing" "$install_python"; then
                echo 'Depth host dependencies unavailable. Retrying in 120 seconds.' >&2
                run_child sleep 120 || true
                continue
            fi
        fi
        cache="$site/runtime/depth_replication"
        if [ "$#" -gt 0 ] && [ ! -L "$cache" ] && [ -d "$cache" ] && [ -x /usr/bin/python3 ]; then
            /usr/bin/python3 -IB "$site/scripts/runtime-directory-owner.py" "$cache" "$worker_uid" "$worker_gid"
        fi
        if [ "$stopping" -ne 0 ]; then break; fi
        if run_child "$@" sh "$0" --prepare-model; then
            if [ "$stopping" -ne 0 ]; then break; fi
            if run_child "$@" env DEPTH_MODEL_HOME="$model_home" DEPTH_PYTHON="$model_python" AGENT_PHP_BIN="$php" \
                sh "$site/scripts/home-agent-php.sh" "$site/think" depth-replication:worker; then
                if [ "$stopping" -eq 0 ]; then run_child sleep 3 || true; fi
                continue
            fi
        else
            echo 'Depth model installation unavailable. Retrying in 120 seconds.' >&2
        fi
    else
        status=$?
        if [ "$status" -ne 3 ]; then echo 'Depth application status unavailable. Retrying in 120 seconds.' >&2; fi
    fi
    if [ "$stopping" -eq 0 ]; then run_child sleep 120 || true; fi
done
