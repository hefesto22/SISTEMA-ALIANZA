#!/usr/bin/env bash
#
# Monta https://pruebas-hozana-alianza.hozana.cloud en prod02: el entorno de
# PRUEBAS del sistema, ahora que alianza.hozana.cloud y hosana.hozana.cloud
# pasan a ser los de producción (2026-12-06, pedido del cliente).
#
# Es el mismo sistema montado como los otros dos (carpeta con git, usuario
# propio, pool de PHP 8.5, nginx, Let's Encrypt, base Postgres propia y su
# script de actualizar), con APP_ENV=staging (ahí sí corren los datos de
# prueba, demo:historial y datos:empezar-de-cero) y una COPIA de la base de
# alianza tal como está hoy: usuarios con su contraseña, bodegas, catálogo,
# precios, clientes, rutas, CAI, pedidos, facturas, kárdex… Lo que se haga
# en pruebas no toca a alianza ni a hosana.
#
# Se corre UNA vez en prod02, como el usuario deploy (pide sudo donde hace
# falta), DESPUÉS de actualizar alianza (para que las dos estén en la misma
# versión y este script ya esté en el servidor):
#
#   ~/actualizar-alianza-pruebas.sh
#   bash /var/www/pruebas-alianza-hozana/deploy/montar-pruebas.sh
#
# Antes, en el DNS de hozana.cloud: registro A "pruebas-hozana-alianza" →
# 2.24.87.163. Si el DNS todavía no llega, monta todo menos el certificado y
# dice cómo sacarlo después.
#
# Después, para actualizarlo tras cada git push: ~/actualizar-pruebas.sh
#
set -euo pipefail

DOMINIO=pruebas-hozana-alianza.hozana.cloud
CARPETA=/var/www/pruebas-hozana-alianza
APP_USER=app_pruebas_ha
BD=pruebas_ha
NOMBRE="Hozana Alianza"
IP_SERVIDOR=2.24.87.163

ALIANZA=/var/www/pruebas-alianza-hozana
ALIANZA_BD=alianza_pruebas
ALIANZA_APP_USER=app_alianza_pruebas
ALIANZA_POOL=/etc/php/8.5/fpm/pool.d/alianza_pruebas.conf
ALIANZA_ACTUALIZAR=$HOME/actualizar-alianza-pruebas.sh

POOL=/etc/php/8.5/fpm/pool.d/$BD.conf
NGINX=/etc/nginx/sites-available/$BD.conf
ACTUALIZAR=$HOME/actualizar-pruebas.sh
COPIA=/tmp/$BD-copia-de-alianza.dump

paso() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }
aviso() { printf '\033[1;33m%s\033[0m\n' "$*"; }
falla() { printf '\n\033[1;31mERROR: %s\033[0m\n' "$*" >&2; exit 1; }
como_postgres() { (cd /tmp && sudo -u postgres "$@"); }
artisan() { (cd "$CARPETA" && sudo -u "$APP_USER" php artisan "$@"); }

# ---------------------------------------------------------------------------
paso "Revisando"

[ "$(id -u)" -ne 0 ] || falla "Córralo como el usuario deploy, no como root (usa sudo donde hace falta)."
[ -d "$ALIANZA/.git" ] || falla "No encuentro alianza en $ALIANZA."
[ -f "$ALIANZA_POOL" ] || falla "No encuentro el pool de PHP de alianza ($ALIANZA_POOL)."
[ -f "$ALIANZA_ACTUALIZAR" ] || falla "No encuentro $ALIANZA_ACTUALIZAR."
[ ! -e "$CARPETA" ] || falla "$CARPETA ya existe: pruebas ya está montado (para actualizarlo: $ACTUALIZAR)."
[ ! -e "$POOL" ] || falla "$POOL ya existe."
[ ! -e "$NGINX" ] || falla "$NGINX ya existe."
[ ! -e "$ACTUALIZAR" ] || falla "$ACTUALIZAR ya existe."
if como_postgres psql -tAc "SELECT 1 FROM pg_roles WHERE rolname = '$BD'" | grep -q 1; then
    falla "En Postgres ya existe el usuario $BD."
fi
if como_postgres psql -tAc "SELECT 1 FROM pg_database WHERE datname = '$BD'" | grep -q 1; then
    falla "En Postgres ya existe la base $BD."
fi
sudo -v

# El pool de PHP y el script de actualizar salen de los de alianza, con los
# nombres de pruebas: rutas, usuario, base, dominio y, al final, cualquier
# otro "alianza" (así nada de lo copiado puede tocar a alianza). Primero van
# a marcas (@@…@@) porque la carpeta, el dominio y el nombre de pruebas
# también dicen "alianza".
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"; sudo rm -f "$COPIA"' EXIT

a_pruebas() {
    sed -e "s#$ALIANZA#@@CARPETA@@#g" \
        -e "s/$ALIANZA_APP_USER/@@APP_USER@@/g" \
        -e "s/$ALIANZA_BD/@@BD@@/g" \
        -e "s/alianza\.hozana\.cloud/@@DOMINIO@@/g" \
        -e "s/[Aa]lianza [Hh]ozana/@@NOMBRE@@/g" \
        -e "s/alianza/@@BD@@/g" -e "s/Alianza/@@NOMBRE@@/g" \
        -e "s#@@CARPETA@@#$CARPETA#g" \
        -e "s/@@APP_USER@@/$APP_USER/g" \
        -e "s/@@BD@@/$BD/g" \
        -e "s/@@DOMINIO@@/$DOMINIO/g" \
        -e "s/@@NOMBRE@@/$NOMBRE/g" "$@"
}

a_pruebas "$ALIANZA_POOL" | sed 's/^\(env\[APP_ENV\][[:space:]]*=[[:space:]]*\).*/\1staging/' > "$TMP/pool.conf"
a_pruebas "$ALIANZA_ACTUALIZAR" > "$TMP/actualizar.sh"

# Nada de lo copiado puede apuntar a alianza.
# (El dominio de pruebas también termina en "alianza.hozana.cloud": ese sí puede estar.)
if grep -n -E "$ALIANZA([^-a-z]|$)|$ALIANZA_APP_USER|$ALIANZA_BD|(^|[^-])alianza\.hozana\.cloud" "$TMP/pool.conf" "$TMP/actualizar.sh"; then
    falla "El pool o el script de actualizar todavía apuntan a alianza (arriba, dónde)."
fi

# ---------------------------------------------------------------------------
paso "Usuario de la app: $APP_USER"

if ! id "$APP_USER" >/dev/null 2>&1; then
    sudo useradd --system --user-group --no-create-home --shell /usr/sbin/nologin "$APP_USER"
fi

# ---------------------------------------------------------------------------
paso "Código (la misma rama de GitHub que alianza)"

REPO=$(git -C "$ALIANZA" remote get-url origin)
sudo mkdir -p "$CARPETA"
sudo chown "$USER:$APP_USER" "$CARPETA"
sudo chmod 2775 "$CARPETA"
git clone --quiet "$REPO" "$CARPETA"

if [ "$(git -C "$CARPETA" rev-parse HEAD)" != "$(git -C "$ALIANZA" rev-parse HEAD)" ]; then
    falla "Alianza no está en la última versión de GitHub. Corra primero $ALIANZA_ACTUALIZAR y vuelva a correr este (antes borre $CARPETA: sudo rm -rf $CARPETA)."
fi

# ---------------------------------------------------------------------------
paso "Base de datos: $BD, copia de la de alianza ($ALIANZA_BD)"

CLAVE=$(openssl rand -hex 24)
como_postgres psql -v ON_ERROR_STOP=1 -q \
    -c "CREATE ROLE $BD LOGIN PASSWORD '$CLAVE'" \
    -c "CREATE DATABASE $BD OWNER $BD"

# Todo (estructura y datos) como está hoy en alianza. Se restaura como el
# usuario de pruebas: las tablas quedan suyas, no de postgres.
como_postgres pg_dump --format=custom --no-owner --no-privileges --file="$COPIA" "$ALIANZA_BD"
como_postgres pg_restore --no-owner --no-privileges --role="$BD" --exit-on-error --dbname="$BD" "$COPIA" \
    || falla "No se pudo copiar la base de alianza."
sudo rm -f "$COPIA"

# Las sesiones y la caché de alianza no son de aquí.
como_postgres psql -v ON_ERROR_STOP=1 -q -d "$BD" -c "SET ROLE $BD" \
    -c "DO \$\$ BEGIN IF to_regclass('public.sessions') IS NOT NULL THEN DELETE FROM public.sessions; END IF; IF to_regclass('public.cache') IS NOT NULL THEN DELETE FROM public.cache; END IF; IF to_regclass('public.cache_locks') IS NOT NULL THEN DELETE FROM public.cache_locks; END IF; END \$\$"

# ---------------------------------------------------------------------------
paso ".env (el de alianza, con lo de pruebas)"

ENV=$CARPETA/.env
# shellcheck disable=SC2024 # sudo solo para leer el de alianza; el nuevo es de este usuario.
sudo cat "$ALIANZA/.env" > "$ENV"
chmod 600 "$ENV"

pon() {
    if grep -q "^$1=" "$ENV"; then
        sed -i "s|^$1=.*|$1=$2|" "$ENV"
    else
        printf '%s=%s\n' "$1" "$2" >> "$ENV"
    fi
}

# Lo que diga alianza en cookies, prefijos o dominios pasa a ser de pruebas.
sed -i -e "s/$ALIANZA_APP_USER/$APP_USER/g" -e "s/$ALIANZA_BD/$BD/g" -e "s/alianza\.hozana\.cloud/$DOMINIO/g" "$ENV"

pon APP_NAME "\"$NOMBRE PRUEBAS\""
pon APP_ENV staging
pon APP_DEBUG false
pon APP_URL "https://$DOMINIO"
pon APP_KEY "base64:$(openssl rand -base64 32)"
pon DB_DATABASE "$BD"
pon DB_USERNAME "$BD"
pon DB_PASSWORD "$CLAVE"
if grep -q '^APP_BRAND_NAME=' "$ENV"; then pon APP_BRAND_NAME "\"$NOMBRE PRUEBAS\""; fi
if grep -q '^APP_SLUG=' "$ENV"; then pon APP_SLUG "$BD"; fi

sudo chgrp "$APP_USER" "$ENV"
chmod 640 "$ENV"

# ---------------------------------------------------------------------------
paso "PHP 8.5: pool $BD (copia del de alianza)"

sudo install -m 644 "$TMP/pool.conf" "$POOL"
sudo php-fpm8.5 -t
sudo systemctl reload php8.5-fpm

# ---------------------------------------------------------------------------
paso "Archivos subidos (logo y demás): los de alianza"

if sudo test -d "$ALIANZA/storage/app/public"; then
    mkdir -p "$CARPETA/storage/app/public"
    sudo cp -a "$ALIANZA/storage/app/public/." "$CARPETA/storage/app/public/"
    sudo chown -R "$USER:$APP_USER" "$CARPETA/storage/app/public"
fi

# ---------------------------------------------------------------------------
paso "Permisos (como alianza: deploy:$APP_USER, con setgid)"

sudo chgrp -R "$APP_USER" "$CARPETA"
sudo find "$CARPETA" -path "$CARPETA/.git" -prune -o -type d -exec chmod g+s {} +
sudo chmod -R g+rwX "$CARPETA/storage" "$CARPETA/bootstrap/cache"

# ---------------------------------------------------------------------------
paso "Script de actualizar: $ACTUALIZAR (el de alianza, con lo de pruebas)"

install -m 750 "$TMP/actualizar.sh" "$ACTUALIZAR"

# ---------------------------------------------------------------------------
paso "Instalando (con el script de actualizar: composer, npm, migraciones, optimize)"

"$ACTUALIZAR"

artisan permission:cache-reset
(cd "$CARPETA" && [ -e public/storage ] || php artisan storage:link)
artisan optimize
artisan filament:optimize

# ---------------------------------------------------------------------------
paso "nginx: $DOMINIO"

sudo tee "$NGINX" >/dev/null <<'NGINX'
server {
    listen 80;
    listen [::]:80;
    server_name __DOMINIO__;
    root __CARPETA__/public;
    index index.php;
    charset utf-8;
    client_max_body_size 20M;

    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Robots-Tag "noindex, nofollow" always;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_page 404 /index.php;

    location ~ ^/index\.php(/|$) {
        fastcgi_pass unix:/run/php/__BD__.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
NGINX
sudo sed -i -e "s#__DOMINIO__#$DOMINIO#g" -e "s#__CARPETA__#$CARPETA#g" -e "s#__BD__#$BD#g" "$NGINX"
sudo ln -sf "$NGINX" "/etc/nginx/sites-enabled/$BD.conf"
sudo nginx -t
sudo systemctl reload nginx

# ---------------------------------------------------------------------------
paso "Certificado (Let's Encrypt)"

RESUELVE=$(getent ahostsv4 "$DOMINIO" | awk 'NR == 1 { print $1 }' || true)
CERTIFICADO=no

if [ "$RESUELVE" = "$IP_SERVIDOR" ]; then
    sudo certbot --nginx -d "$DOMINIO" --non-interactive --agree-tos --redirect
    CERTIFICADO=si
else
    aviso "El DNS de $DOMINIO todavía no apunta a $IP_SERVIDOR (dice: ${RESUELVE:-nada})."
    aviso "Cuando llegue, saque el certificado con:"
    aviso "  sudo certbot --nginx -d $DOMINIO --non-interactive --agree-tos --redirect"
fi

# ---------------------------------------------------------------------------
USUARIOS=$(como_postgres psql -tAc "SELECT COUNT(*) FROM users WHERE deleted_at IS NULL" -d "$BD")
PRODUCTOS=$(como_postgres psql -tAc "SELECT COUNT(*) FROM productos" -d "$BD")
PEDIDOS=$(como_postgres psql -tAc "SELECT COUNT(*) FROM pedidos" -d "$BD")

paso "Listo"
echo "  https://$DOMINIO  (certificado: $CERTIFICADO)"
echo "  Copia de alianza de hoy: $USUARIOS usuarios (entran con la misma contraseña), $PRODUCTOS productos y $PEDIDOS pedidos."
echo "  Lo que se haga aquí no toca a alianza ni a hosana."
echo "  Para actualizar después de un git push: $ACTUALIZAR"
