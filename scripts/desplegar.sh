#!/usr/bin/env bash
# Despliegue de ProcesalIA en el servidor (Spaceship / cPanel).
# Uso:  bash ~/procesalia/scripts/desplegar.sh [rama-o-commit] [--solo-dependencias]
#   - Sin argumento despliega la rama "main". Con un SHA/rama/etiqueta despliega esa referencia (revertir).
#   - --solo-dependencias: actualiza código y ejecuta solo "composer install"; no toca la app
#     ni la BD. Se usa en la primera instalación, antes de "php artisan key:generate".
# AVISO: el clon del servidor es solo para desplegar. Cualquier cambio local se DESCARTA (git reset --hard).
# Fallos: la app se pone en mantenimiento (down) al inicio. Si el script falla ANTES de empezar las
# migraciones, se vuelve a levantar. Si falla una vez iniciadas (incluso a medias), queda en
# mantenimiento: corrija y vuelva a ejecutar el script (es idempotente).
# Si el hosting mata "npm ci/build" por memoria: compile los assets en otro equipo/CI y suba
# public/build, o ajuste NODE_OPTIONS (por defecto --max-old-space-size=512).
set -euo pipefail

REF="main"
SOLO_DEPS=0
for a in "$@"; do
  case "$a" in
    --solo-dependencias) SOLO_DEPS=1 ;;
    -*) echo "Opción desconocida: $a" >&2; exit 2 ;;
    *) REF="$a" ;;
  esac
done

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"
COMPOSER="$HOME/bin/composer.phar"
if [ -z "${PHP_BIN:-}" ]; then
  if [ -x /usr/local/bin/php ]; then PHP_BIN=/usr/local/bin/php; else PHP_BIN=php; fi
fi
export NODE_OPTIONS="${NODE_OPTIONS:---max-old-space-size=512}"

cd "$APP_DIR"

if [ ! -f .env ]; then
  echo "ERROR: falta .env en $APP_DIR. Cree el archivo (ver docs/runbook.md) antes de desplegar." >&2
  exit 1
fi
if [ "$(git rev-parse --show-toplevel 2>/dev/null)" != "$APP_DIR" ]; then
  echo "ERROR: $APP_DIR no es la raíz de un repositorio git." >&2
  exit 1
fi

# Bloqueo contra despliegues concurrentes.
LOCK_DIR=""
if command -v flock >/dev/null 2>&1; then
  exec 9>"$HOME/.procesalia-deploy.lock"
  flock -n 9 || { echo "ERROR: ya hay un despliegue en curso." >&2; exit 1; }
else
  LOCK_DIR="$HOME/.procesalia-deploy.lock.d"
  mkdir "$LOCK_DIR" 2>/dev/null || { echo "ERROR: ya hay un despliegue en curso (o borre $LOCK_DIR si quedó huérfano)." >&2; exit 1; }
fi

EN_MANTENIMIENTO=0
MIGRACIONES_INICIADAS=0
limpiar() {
  rc=$?
  if [ "$rc" -ne 0 ]; then
    echo "ERROR: el despliegue falló (código $rc)." >&2
    if [ "$EN_MANTENIMIENTO" -eq 1 ]; then
      if [ "$MIGRACIONES_INICIADAS" -eq 0 ]; then
        echo "Las migraciones no se iniciaron: se vuelve a levantar la aplicación." >&2
        "$PHP_BIN" artisan up || true
      else
        echo "La aplicación queda en MANTENIMIENTO (las migraciones se iniciaron). Corrija y vuelva a ejecutar este script." >&2
      fi
    fi
  fi
  if [ -n "$LOCK_DIR" ]; then rmdir "$LOCK_DIR" 2>/dev/null || true; fi
}
trap limpiar EXIT

echo "==> Actualizando código ($REF)"
git fetch --depth 50 origin "$REF"
git reset --hard FETCH_HEAD
echo "Commit desplegado: $(git rev-parse --short HEAD)"

echo "==> Composer"
mkdir -p "$HOME/bin"
if [ ! -f "$COMPOSER" ]; then
  tmp="$(mktemp -d)"
  "$PHP_BIN" -r "copy('https://getcomposer.org/installer', '$tmp/composer-setup.php');"
  esperado="$("$PHP_BIN" -r "echo trim(file_get_contents('https://composer.github.io/installer.sig'));")"
  real="$("$PHP_BIN" -r "echo hash_file('sha384', '$tmp/composer-setup.php');")"
  if [ -z "$esperado" ] || [ "$esperado" != "$real" ]; then
    rm -rf "$tmp"
    echo "ERROR: la firma SHA-384 del instalador de Composer no coincide. Abortando." >&2
    exit 1
  fi
  "$PHP_BIN" "$tmp/composer-setup.php" --quiet --install-dir="$HOME/bin" --filename=composer.phar
  rm -rf "$tmp"
fi

if [ "$SOLO_DEPS" -eq 1 ]; then
  "$PHP_BIN" "$COMPOSER" install --no-dev --optimize-autoloader --no-interaction
  echo "==> Dependencias instaladas. Siga con key:generate y luego el despliegue completo."
  exit 0
fi

echo "==> Modo mantenimiento"
if "$PHP_BIN" artisan down --retry=60; then
  EN_MANTENIMIENTO=1
else
  echo "Aviso: no se pudo activar el modo mantenimiento; se continúa." >&2
fi

"$PHP_BIN" "$COMPOSER" install --no-dev --optimize-autoloader --no-interaction

echo "==> Recursos del frontend"
npm ci
npm run build

echo "==> Base de datos y cachés"
"$PHP_BIN" artisan config:clear
MIGRACIONES_INICIADAS=1
"$PHP_BIN" artisan migrate --force
"$PHP_BIN" artisan config:cache
"$PHP_BIN" artisan route:cache
"$PHP_BIN" artisan view:cache
"$PHP_BIN" artisan up
EN_MANTENIMIENTO=0

echo "==> Despliegue terminado: $(git rev-parse --short HEAD)"
