#!/usr/bin/env bash
# Empaqueta la API para subirla por scp.
# Excluye lo que el host no necesita. .env se queda fuera: el del servidor no se pisa.
# Si PANADERIA_SCP_DESTINO está definido (usuario@host:ruta/), también hace el scp.
set -euo pipefail

raiz="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
tar_salida="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/panaderia.tar.gz"
scp_destino="${PANADERIA_SCP_DESTINO:-}"

rm -f "$tar_salida"

tar -czf "$tar_salida" \
    --exclude='./.git' \
    --exclude='./.agents' \
    --exclude='./database' \
    --exclude='./vendor' \
    --exclude='./tests' \
    --exclude='./realeze' \
    --exclude='./.env' \
    --exclude='./.env.testing' \
    --exclude='./.env.local' \
    --exclude='./.env.backup' \
    --exclude='./storage/logs/*' \
    --exclude='./composer.phar' \
    --exclude='./composer-setup.php' \
    --exclude='./.phpunit.cache' \
    --exclude='./.phpunit.result.cache' \
    -C "$raiz" \
    .

if [[ -n "$scp_destino" ]]; then
    scp "$tar_salida" "$scp_destino"
fi

echo "Listo: $tar_salida"
