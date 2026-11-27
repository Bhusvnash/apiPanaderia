#!/usr/bin/env bash
set -euo pipefail

RAIZ="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENV_FILE="${RAIZ}/.env.testing"

if [ ! -f "${ENV_FILE}" ]; then
    ENV_FILE="${RAIZ}/.env.testing.example"
fi

set -a
# shellcheck disable=SC1090
source "${ENV_FILE}"
set +a

MYSQL_ARGS=(-h"${DB_HOST:-127.0.0.1}" -P"${DB_PORT:-3306}" -u"${DB_USER:-root}")
if [ -n "${DB_PASS:-}" ]; then
    MYSQL_ARGS+=(-p"${DB_PASS}")
fi

mysql "${MYSQL_ARGS[@]}" -e "DROP DATABASE IF EXISTS \`${DB_NAME}\`; CREATE DATABASE \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql "${MYSQL_ARGS[@]}" "${DB_NAME}" < "${RAIZ}/database/esquema_panaderia.sql"

echo "Base de pruebas '${DB_NAME}' recreada con esquema limpio."
