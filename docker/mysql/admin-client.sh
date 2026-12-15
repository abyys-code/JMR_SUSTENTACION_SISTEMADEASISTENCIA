#!/bin/bash
set -euo pipefail
# Solo un administrador autorizado dentro del contenedor de base de datos puede usar esta cuenta local.
export SIGAE_CLIENT_ADMIN=1
exec /opt/sigae/client.sh mysql "$@"
