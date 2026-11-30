#!/usr/bin/env bash
#
# Monta https://hosana.hozana.cloud en prod02: el mismo sistema que
# alianza.hozana.cloud y montado de la misma manera (carpeta con git, usuario
# propio, pool de PHP 8.5, nginx, Let's Encrypt, base Postgres propia y el
# mismo script de actualizar), pero con la base VACÍA: solo los usuarios de
# alianza (los mismos, con su contraseña, sus roles y su bodega). Sin
# catálogo, clientes, rutas, CAI ni movimientos.
#
# Va en producción (APP_ENV=production): ahí no corren los datos de prueba
# ni demo:historial, que borran pedidos y facturas.
#
# Se corre UNA vez en prod02, como el usuario deploy (pide sudo donde hace
# falta), DESPUÉS de actualizar alianza, para que las dos estén en la misma
# versión:
#
#   ~/actualizar-alianza-pruebas.sh
#   bash /var/www/pruebas-alianza-hozana/deploy/montar-hosana.sh
#
# Antes, en el DNS de hozana.cloud: registro A "hosana" → 2.24.87.163.
# Si el DNS todavía no llega, monta todo menos el certificado y dice cómo
# sacarlo después.
#
set -euo pipefail

DOMINIO=hosana.hozana.cloud
CARPETA=/var/www/hosana-hozana
APP_USER=app_hosana
BD=hosana
NOMBRE=Hosana
IP_SERVIDOR=2.24.87.163

ALIANZA=/var/www/pruebas-alianza-hozana
ALIANZA_BD=alianza_pruebas
ALIANZA_APP_USER=app_alianza_pruebas
ALIANZA_POOL=/etc/php/8.5/fpm/pool.d/alianza_pruebas.conf
ALIANZA_ACTUALIZAR=$HOME/actualizar-alianza-pruebas.sh

POOL=/etc/php/8.5/fpm/pool.d/$BD.conf
NGINX=/etc/nginx/sites-available/$BD.conf
ACTUALIZAR=$HOME/actualizar-hosana.sh

# Lo que se copia de alianza (además de los usuarios: lo que necesitan para entrar).
TABLAS=(departamentos municipios permissions roles role_has_permissions model_has_permissions model_has_roles bodegas users)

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
[ ! -e "$CARPETA" ] || falla "$CARPETA ya existe: hosana ya está montado (para actualizarlo: $ACTUALIZAR)."
[ ! -e "$POOL" ] || falla "$POOL ya existe."
[ ! -e "$NGINX" ] || falla "$NGINX ya existe."
if como_postgres psql -tAc "SELECT 1 FROM pg_roles WHERE rolname = '$BD'" | grep -q 1; then
    falla "En Postgres ya existe el usuario $BD."
fi
sudo -v

# El pool de PHP y el script de actualizar salen de los de alianza, con los
# nombres de hosana: rutas, usuario, base, dominio y, al final, cualquier
# otro "alianza" (así nada de lo copiado puede tocar a alianza).
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT

a_hosana() {
    sed -e "s#$ALIANZA#$CARPETA#g" \
        -e "s/$ALIANZA_APP_USER/$APP_USER/g" \
        -e "s/$ALIANZA_BD/$BD/g" \
        -e "s/alianza\.hozana\.cloud/$DOMINIO/g" \
        -e "s/[Aa]lianza [Hh]ozana/$NOMBRE/g" \
        -e "s/alianza/$BD/g" -e "s/Alianza/$NOMBRE/g" "$@"
}

a_hosana "$ALIANZA_POOL" | sed 's/^\(env\[APP_ENV\][[:space:]]*=[[:space:]]*\).*/\1production/' > "$TMP/pool.conf"
a_hosana "$ALIANZA_ACTUALIZAR" > "$TMP/actualizar.sh"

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
paso "Base de datos: $BD (Postgres)"

CLAVE=$(openssl rand -hex 24)
como_postgres psql -v ON_ERROR_STOP=1 -q \
    -c "CREATE ROLE $BD LOGIN PASSWORD '$CLAVE'" \
    -c "CREATE DATABASE $BD OWNER $BD"

# ---------------------------------------------------------------------------
paso ".env (el de alianza, con lo de hosana)"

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

# Lo que diga alianza en cookies, prefijos o dominios pasa a ser de hosana.
sed -i -e "s/$ALIANZA_APP_USER/$APP_USER/g" -e "s/$ALIANZA_BD/$BD/g" -e "s/alianza\.hozana\.cloud/$DOMINIO/g" "$ENV"

pon APP_NAME "\"$NOMBRE\""
pon APP_ENV production
pon APP_DEBUG false
pon APP_URL "https://$DOMINIO"
pon APP_KEY "base64:$(openssl rand -base64 32)"
pon DB_DATABASE "$BD"
pon DB_USERNAME "$BD"
pon DB_PASSWORD "$CLAVE"
if grep -q '^APP_BRAND_NAME=' "$ENV"; then pon APP_BRAND_NAME "\"$NOMBRE\""; fi
if grep -q '^APP_SLUG=' "$ENV"; then pon APP_SLUG "$BD"; fi

sudo chgrp "$APP_USER" "$ENV"
chmod 640 "$ENV"

# ---------------------------------------------------------------------------
paso "PHP 8.5: pool $BD (copia del de alianza)"

sudo install -m 644 "$TMP/pool.conf" "$POOL"
sudo php-fpm8.5 -t
sudo systemctl reload php8.5-fpm

# ---------------------------------------------------------------------------
paso "Permisos (como alianza: deploy:$APP_USER, con setgid)"

sudo chgrp -R "$APP_USER" "$CARPETA"
sudo find "$CARPETA" -path "$CARPETA/.git" -prune -o -type d -exec chmod g+s {} +
sudo chmod -R g+rwX "$CARPETA/storage" "$CARPETA/bootstrap/cache"

# ---------------------------------------------------------------------------
paso "Script de actualizar: $ACTUALIZAR (el de alianza, con lo de hosana)"

install -m 750 "$TMP/actualizar.sh" "$ACTUALIZAR"

# ---------------------------------------------------------------------------
paso "Instalando (con el script de actualizar: composer, npm, migraciones, optimize)"

"$ACTUALIZAR"

# ---------------------------------------------------------------------------
paso "Usuarios de alianza: los mismos, con sus roles y sus bodegas"

DUMP=()
for t in "${TABLAS[@]}"; do DUMP+=(-t "public.$t"); done

# (pg_dump avisa que users tiene llaves circulares: por eso --disable-triggers.)
como_postgres pg_dump --data-only --disable-triggers --no-owner --no-privileges "${DUMP[@]}" "$ALIANZA_BD" 2>"$TMP/pg_dump.txt" \
    | como_postgres psql -v ON_ERROR_STOP=1 -q -d "$BD" >/dev/null \
    || { cat "$TMP/pg_dump.txt" >&2; falla "No se pudieron copiar los usuarios de alianza."; }

# Los consecutivos siguen después de lo copiado.
for t in "${TABLAS[@]}"; do
    como_postgres psql -v ON_ERROR_STOP=1 -q -d "$BD" -c \
        "SELECT setval(s::regclass, COALESCE((SELECT MAX(id) FROM public.$t), 1), EXISTS (SELECT 1 FROM public.$t)) FROM pg_get_serial_sequence('public.$t', 'id') AS s WHERE s IS NOT NULL" >/dev/null 2>&1 || true
done

# Los permisos de cada rol, al día con esta versión; la marca, de fábrica.
artisan db:seed --class=RoleSeeder --force
artisan db:seed --class=RolesSistemaSeeder --force
artisan db:seed --class=BrandingSettingSeeder --force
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
BODEGAS=$(como_postgres psql -tAc "SELECT COUNT(*) FROM bodegas" -d "$BD")

paso "Listo"
echo "  https://$DOMINIO  (certificado: $CERTIFICADO)"
echo "  $USUARIOS usuarios y $BODEGAS bodegas copiados de alianza; entran con la misma contraseña."
echo "  Vacío: sin productos, clientes, rutas, CAI ni movimientos."
echo "  Para actualizar después de un git push: $ACTUALIZAR"
