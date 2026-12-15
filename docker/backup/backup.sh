#!/bin/bash
set -euo pipefail
if [ "$(id -u)" = 0 ]; then
    source /opt/sigae/prepare-secrets.sh
    install -d -o mysql -g mysql -m 0700 /backups
    exec gosu mysql bash "$0" "$@"
fi
export SIGAE_DB_USER=sigae_backup SIGAE_CLIENT_PASSWORD_FILE=/run/sigae/backup_password
[[ "${MYSQL_DATABASE:-}" =~ ^sigae_[a-z0-9_]+$ ]] || exit 1
[[ "${DB_HOST:-}" = db || "${DB_HOST:-}" = db-test ]] || exit 1
umask 077
backup_once() {
    exec 9>/backups/.lock
    flock -n 9 || { echo 'Another SIGAE backup is active.' >&2; return 1; }
    local stamp target partial weekly
    stamp=$(date +%Y%m%dT%H%M%S%N%z)
    target="/backups/sigae-${MYSQL_DATABASE}-${stamp}.sql.gz"
    partial="${target}.partial"
    if ! /opt/sigae/client.sh mysqldump --single-transaction --quick --skip-lock-tables \
        --no-tablespaces --set-gtid-purged=OFF --column-statistics=0 --routines --events --triggers \
        "$MYSQL_DATABASE" | gzip -c > "$partial"; then
        rm -f "$partial"
        return 1
    fi
    if ! gzip -t "$partial" || [ ! -s "$partial" ]; then
        rm -f "$partial"
        return 1
    fi
    mv "$partial" "$target" || return 1
    (cd /backups && sha256sum "$(basename "$target")") > "${target}.sha256" || return 1
    printf 'database=%s\ncreated=%s\nclient=%s\n' "$MYSQL_DATABASE" "$stamp" "$(mysqldump --version)" > "${target}.manifest" || return 1
    if [ "$(date +%u)" = 7 ]; then
        weekly="/backups/weekly-${MYSQL_DATABASE}-${stamp}.sql.gz"
        cp "$target" "$weekly" || return 1
        (cd /backups && sha256sum "$(basename "$weekly")") > "${weekly}.sha256" || return 1
        cp "${target}.manifest" "${weekly}.manifest" || return 1
    fi
    # Solo se aplica la retención a respaldos completos de este servicio.
    find /backups -maxdepth 1 -type f -name "sigae-${MYSQL_DATABASE}-*.sql.gz*" ! -name '*.partial' -mmin +10080 -delete || return 1
    find /backups -maxdepth 1 -type f -name "weekly-${MYSQL_DATABASE}-*.sql.gz*" -mmin +40320 -delete || return 1
    sync || return 1
    printf '%s\n' "$stamp" > /backups/last-success || return 1
    echo "SIGAE backup completed: $(basename "$target"). Copy off-volume and verify restoration."
    flock -u 9
}
case "${1:-daemon}" in
    once) backup_once ;;
    daemon)
        trap 'exit 0' TERM INT
        while :; do
            # Ejecuta una vez al día después de la hora configurada (23:00 de Lima por defecto).
            hour=${SIGAE_BACKUP_HOUR:-23}
            [[ "$hour" =~ ^([01][0-9]|2[0-3])$ ]] || exit 1
            last=$(cat /backups/last-success 2>/dev/null || true)
            if [[ "$(date +%H)" = "$hour" && "$last" < "$(date +%Y%m%d)T${hour}0000" ]]; then
                backup_once || echo 'SIGAE backup failed; last valid copy retained.' >&2
            fi
            sleep 60 & wait $!
        done ;;
    *) echo 'Use daemon or once.' >&2; exit 2 ;;
esac
