#!/bin/bash
# Se ejecuta como root antes de reducir privilegios; no exporta los secretos como valores.
set -euo pipefail
if [ "$(id -u)" = 0 ]; then
    install -d -o mysql -g mysql -m 0700 /run/sigae
    for sigae_secret in db_password backup_password root_password; do
        if [ -f "/run/secrets/$sigae_secret" ]; then
            install -o mysql -g mysql -m 0400 "/run/secrets/$sigae_secret" "/run/sigae/$sigae_secret"
        fi
    done
fi
export SIGAE_DB_PASSWORD_FILE=/run/sigae/db_password
export SIGAE_BACKUP_PASSWORD_FILE=/run/sigae/backup_password
if [ -f /run/sigae/root_password ]; then
    export MYSQL_ROOT_PASSWORD_FILE=/run/sigae/root_password
fi
