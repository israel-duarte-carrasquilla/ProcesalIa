#!/usr/bin/env bash
# Respaldo diario de la base de datos de ProcesalIA.
# Lee las credenciales de .env sin imprimirlas. Guarda en ~/backups y conserva N días (14 por defecto).
# Cron sugerido: 15 3 * * * bash ~/procesalia/scripts/respaldar-bd.sh
# Límites del lector de .env: una variable por línea; admite CRLF, prefijo "export ", comillas
# simples/dobles que rodean todo el valor (se quitan ambas o ninguna) y comentario " # ..." solo en
# valores SIN comillas. No expande ${VAR}, ni multilínea, ni escapes dentro de comillas.
set -euo pipefail
umask 077

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DESTINO="${DESTINO:-$HOME/backups}"
RETENCION_DIAS="${RETENCION_DIAS:-14}"
case "$RETENCION_DIAS" in ''|*[!0-9]*) RETENCION_DIAS=14 ;; esac
ENV_FILE="$APP_DIR/.env"

[ -f "$ENV_FILE" ] || { echo "ERROR: falta $ENV_FILE" >&2; exit 1; }

leer() {
  local linea v
  linea="$(grep -E "^[[:space:]]*(export[[:space:]]+)?$1[[:space:]]*=" "$ENV_FILE" | tail -n 1 || true)"
  linea="${linea%$'\r'}"
  v="${linea#*=}"
  v="${v#"${v%%[![:space:]]*}"}"
  if [[ "$v" =~ ^\"(.*)\"[[:space:]]*(#.*)?$ ]]; then
    v="${BASH_REMATCH[1]}"
  elif [[ "$v" =~ ^\'(.*)\'[[:space:]]*(#.*)?$ ]]; then
    v="${BASH_REMATCH[1]}"
  else
    v="${v%%[[:space:]]#*}"
    v="${v%"${v##*[![:space:]]}"}"
  fi
  printf '%s' "$v"
}

DB_HOST="$(leer DB_HOST)"
DB_PORT="$(leer DB_PORT)"
DB_SOCKET="$(leer DB_SOCKET)"
DB_DATABASE="$(leer DB_DATABASE)"
DB_USERNAME="$(leer DB_USERNAME)"
DB_PASSWORD="$(leer DB_PASSWORD)"

[ -n "$DB_DATABASE" ] && [ -n "$DB_USERNAME" ] || { echo "ERROR: faltan datos de BD en .env" >&2; exit 1; }

mkdir -p "$DESTINO"
chmod 700 "$DESTINO"
archivo="$DESTINO/procesalia-$(date +%Y%m%d-%H%M%S).sql.gz"

# Escapa \ y " para el archivo de opciones de MySQL.
esc() { local s="${1//\\/\\\\}"; printf '%s' "${s//\"/\\\"}"; }

# La contraseña va por archivo de opciones temporal (no aparece en la lista de procesos).
opciones="$(mktemp)"
trap 'rm -f "$opciones"' EXIT
{
  echo "[client]"
  if [ -n "$DB_SOCKET" ]; then
    echo "socket=\"$(esc "$DB_SOCKET")\""
  else
    echo "host=\"$(esc "${DB_HOST:-127.0.0.1}")\""
    echo "port=${DB_PORT:-3306}"
  fi
  echo "user=\"$(esc "$DB_USERNAME")\""
  echo "password=\"$(esc "$DB_PASSWORD")\""
} > "$opciones"

if ! mysqldump --defaults-extra-file="$opciones" --single-transaction --no-tablespaces "$DB_DATABASE" | gzip > "$archivo"; then
  rm -f "$archivo"
  echo "ERROR: falló el respaldo." >&2
  exit 1
fi

find "$DESTINO" -maxdepth 1 -name 'procesalia-*.sql.gz' -type f -mtime "+$RETENCION_DIAS" -delete
echo "Respaldo creado: $archivo"
