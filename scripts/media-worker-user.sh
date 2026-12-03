# Shared by both launchers while running under the site supervisor.
resolve_media_worker_user() {
    if [ -L "$site/runtime" ]; then
        echo 'Site runtime directory must not be a symbolic link' >&2
        return 1
    fi

    ownership=$(stat -c '%u:%g' "$site/runtime") || return 1
    worker_uid=${ownership%:*}
    worker_gid=${ownership#*:}
    media_worker_user=${AIGC_MEDIA_WORKER_USER:-}
    if [ -z "$media_worker_user" ] && [ "$worker_uid" -eq 0 ]; then
        case "$php" in
            /www/server/php/*/bin/php) media_worker_user=www ;;
        esac
    fi
    if [ -n "$media_worker_user" ]; then
        worker_uid=$(id -u "$media_worker_user") && worker_gid=$(id -g "$media_worker_user") || return 1
    fi
    if [ "$worker_uid" -eq 0 ]; then
        echo 'Set AIGC_MEDIA_WORKER_USER to the site PHP-FPM account for a root-owned runtime' >&2
        return 1
    fi
}
