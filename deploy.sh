#!/bin/bash
# Despliega Nico Apps en apps.quanticoautodetailing.net (Hostinger, misma cuenta de quantico) con git por SSH.
# El servidor tiene un clon del repo en ~/nico-apps-app y el public_html del subdominio es un enlace a
# ~/nico-apps-app/public. Paso a paso y montaje inicial: docs/despliegue.md.
# Publicar = "git push" desde el Mac + "./deploy.sh": el servidor hace git pull desde GitHub
# (con una deploy key de solo lectura), composer install, migraciones y cachés.
#
#   ./deploy.sh plan          muestra qué commits y archivos llegarían al servidor (no cambia nada)
#   ./deploy.sh               publica origin/main en el servidor (pide confirmación)
#   DEPLOY_YES=1 ./deploy.sh  lo mismo sin preguntar (sin terminal interactiva)
#   ./deploy.sh migrate       muestra migrate:status y aplica las pendientes (pide confirmación)
#   ./deploy.sh admin         crea el administrador del panel o le cambia la contraseña (interactivo)
#   ./deploy.sh artisan "..."  ejecuta un comando de artisan en el servidor
#   ./deploy.sh logs [N]      últimas N líneas (por defecto 80) del log de Laravel del servidor
#   ./deploy.sh env ARCHIVO   sube ARCHIVO como .env del servidor (pide confirmación)
#   ./deploy.sh dbpass        guarda la contraseña de la BD en el .env del servidor (la pide sin mostrarla)
#   ./deploy.sh ssh           abre una terminal en ~/nico-apps-app
#
# Conexión: alias "quantico-hostinger" de ~/.ssh/config (la cuenta de Hostinger es la misma de quantico).
# Solo se despliega lo que está en GitHub: nunca cambios sin commit ni sin push.
set -euo pipefail

SSH_HOST="${SSH_HOST:-quantico-hostinger}"
APP_DIR="nico-apps-app"
SITE="apps.quanticoautodetailing.net"
BRANCH="main"
# Misma versión que la página (hPanel → Configuración PHP) y que Sail; vendor/ exige 8.4.
PHP="/opt/alt/php84/usr/bin/php"
COMPOSER="$PHP /usr/local/bin/composer"
SRC="$(cd "$(dirname "$0")" && pwd)"

# DEPLOY_YES=1 responde "s" a las confirmaciones: para publicar sin terminal interactiva (un agente al que
# el usuario ya le pidió publicar). No se puede responder por una tubería: el ssh del plan se come la entrada.
confirm() {
  if [ "${DEPLOY_YES:-}" = "1" ]; then echo "$1 [s/N] s (DEPLOY_YES=1)"; return 0; fi
  read -r -p "$1 [s/N] " a; [ "$a" = "s" ] || [ "$a" = "S" ] || { echo "Cancelado."; exit 1; }
}
# Ejecuta un script de bash en ~/nico-apps-app del servidor. $1 = opciones extra de ssh (p. ej. -t).
remote() { ssh $1 "$SSH_HOST" "cd ~/$APP_DIR && set -euo pipefail && $2"; }

# Lo local tiene que estar en GitHub: el servidor solo ve lo que se subió con git push.
check_pushed() {
  git -C "$SRC" fetch -q origin "$BRANCH"
  [ -z "$(git -C "$SRC" status --porcelain)" ] || echo "  Aviso: hay cambios sin commit; no se publican."
  local ahead
  ahead=$(git -C "$SRC" rev-list --count "origin/$BRANCH..$BRANCH")
  [ "$ahead" = "0" ] || echo "  Aviso: $BRANCH tiene $ahead commit(s) sin push; no se publican (git push primero)."
}

# Qué cambiaría en el servidor: commits y archivos entre lo desplegado y origin/main.
show_plan() {
  remote "" "
    git fetch -q origin $BRANCH
    echo \"→ En el servidor: \$(git log -1 --format='%h %s' HEAD)\"
    echo \"→ En GitHub:      \$(git log -1 --format='%h %s' origin/$BRANCH)\"
    [ -z \"\$(git status --porcelain)\" ] || { echo '  ¡Hay archivos modificados en el servidor!'; git status --short; }
    if [ \"\$(git rev-parse HEAD)\" = \"\$(git rev-parse origin/$BRANCH)\" ]; then echo 'Nada nuevo que publicar.'; exit 0; fi
    echo; echo 'Commits:'; git log --format='  %h %s' HEAD..origin/$BRANCH
    echo; echo 'Archivos:'; git diff --stat HEAD origin/$BRANCH | sed 's/^/  /'
    git diff --quiet HEAD origin/$BRANCH -- composer.lock || echo '  · composer.lock cambió: se instalarán paquetes'
    git diff --quiet HEAD origin/$BRANCH -- database/migrations || echo '  · hay migraciones nuevas: se aplicarán'"
}

case "${1:-}" in
  plan)
    check_pushed
    show_plan ;;
  "")
    check_pushed
    show_plan
    confirm "¿Publicar origin/$BRANCH en $SITE?"
    # --ff-only: si alguien reescribió la historia o tocó archivos en el servidor, se detiene en vez de mezclar.
    # Mientras corre composer la página muestra el aviso de mantenimiento (unos segundos).
    remote "" "
      $PHP artisan down --retry=15 || true
      trap '$PHP artisan up' EXIT
      echo '[1/4] git pull'; git pull -q --ff-only origin $BRANCH
      # El PHP del hosting desactiva proc_open, así que los scripts de Composer (@php artisan ...) fallan:
      # --no-scripts y package:discover a mano. filament:upgrade sobra: sus assets ya vienen en git.
      echo '[2/4] composer install'; $COMPOSER install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet --no-scripts
      $PHP artisan package:discover -q
      echo '[3/4] migraciones'; $PHP artisan migrate --force
      echo '[4/4] cachés'; $PHP artisan optimize
      git status --porcelain | grep -q . && { echo 'Aviso: quedaron archivos modificados en el servidor:'; git status --short; } || true
      echo \"Listo: \$(git log -1 --format='%h %s')\"" ;;
  migrate)
    remote "" "$PHP artisan migrate:status || echo '  (Base de datos vacía: se crearán todas las tablas.)'"
    confirm "¿Aplicar las migraciones pendientes en la base de datos de producción?"
    remote "" "$PHP artisan migrate --force" ;;
  admin)
    # Laravel Prompts necesita proc_open (desactivado en el PHP del hosting): se reactiva solo para este
    # comando de terminal; la página sigue con la configuración de hPanel.
    remote "-t" "$PHP -d disable_functions= artisan app:create-admin" ;;
  artisan)
    remote "-t" "$PHP artisan ${2:?Uso: ./deploy.sh artisan \"comando\"}" ;;
  logs)
    remote "" "tail -n ${2:-80} storage/logs/laravel.log 2>/dev/null || echo 'Sin log todavía.'" ;;
  env)
    f="${2:?Uso: ./deploy.sh env ARCHIVO}"
    [ -f "$f" ] || { echo "No existe $f"; exit 1; }
    confirm "¿Subir $f como $APP_DIR/.env del servidor (reemplaza el actual)?"
    remote "" "[ ! -f .env ] || cp -p .env .env.backup"
    scp -q "$f" "$SSH_HOST:$APP_DIR/.env"
    remote "" "chmod 600 .env && $PHP artisan config:clear >/dev/null && echo 'Listo: .env (el anterior quedó en .env.backup)'" ;;
  dbpass)
    # La contraseña viaja por la entrada estándar de ssh: no queda en pantalla, historial ni argumentos.
    read -rsp "Contraseña de la base de datos del servidor (no se muestra): " p; echo
    [ -n "$p" ] || { echo "Vacía: cancelado."; exit 1; }
    [[ "$p" != *"'"* && "$p" != *$'\n'* ]] || { echo "La contraseña no puede tener comillas simples ('): cámbiala en hPanel."; exit 1; }
    # Entre comillas simples el .env la toma literal (sin interpretar $ ni \).
    code='$p = stream_get_contents(STDIN); $e = file_get_contents(".env");
      $line = "DB_PASSWORD=\x27".$p."\x27";
      $e = preg_replace_callback("/^DB_PASSWORD=.*$/m", fn () => $line, $e, 1, $n);
      if (! $n) { $e = rtrim($e)."\n".$line."\n"; }
      file_put_contents(".env", $e);'
    printf '%s' "$p" | remote "" "$PHP -r $(printf '%q' "$code") && $PHP artisan config:clear -q &&
      $PHP artisan db:show >/dev/null && echo 'Listo: conexión a la base de datos correcta.'" ;;
  ssh)
    ssh -t "$SSH_HOST" "cd ~/$APP_DIR && exec \$SHELL -l" ;;
  *)
    sed -n '2,19p' "$0"; exit 1 ;;
esac
