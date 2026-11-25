#!/bin/bash
# El hosting (Spaceship) solo ejecuta crons cada 5 minutos. Este script se lanza cada
# 5 minutos y corre `schedule:run` al inicio de cada minuto durante ese lapso, para que
# las tareas "cada minuto" (sonda de fuentes, bandeja de novedades) sigan siendo por minuto.
# Un candado evita dos instancias simultáneas.
set -u
PHP=${PHP:-/usr/local/bin/php}
APP="$(cd "$(dirname "$0")/.." && pwd)"

exec 9>"$APP/storage/framework/cache/cron-cada-minuto.lock"
flock -n 9 || exit 0

for i in 1 2 3 4 5; do
    # En segundo plano: una sonda lenta (hasta 40 s) no debe correr el minuto siguiente.
    "$PHP" "$APP/artisan" schedule:run >> /dev/null 2>&1 &
    if [ "$i" -lt 5 ]; then
        sleep $((60 - 10#$(date +%S)))
    fi
done
wait
