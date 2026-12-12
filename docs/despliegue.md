# Despliegue en apps.quanticoautodetailing.net (git + SSH)

Nico Apps se publica en la **misma cuenta de Hostinger de quantico**, en un subdominio propio, con el mismo
método: el servidor tiene un clon del repo y `./deploy.sh` le pide que haga `git pull`. La guía completa
del método, las llaves del Mac y las particularidades del hosting están en
`../quantico/docs/despliegue.md`; aquí va solo lo propio de este proyecto.

## Uso diario

```bash
git push            # solo lo que está en origin/main llega al servidor
./deploy.sh plan    # qué commits y archivos llegarían; no cambia nada
./deploy.sh         # publica (pide confirmación)
```

Sin terminal interactiva (un agente al que ya se le pidió publicar): `DEPLOY_YES=1 ./deploy.sh`. No sirve
responder con una tubería (`echo s | ./deploy.sh`): el `ssh` que muestra el plan se come la entrada.

`./deploy.sh` hace en el servidor: modo mantenimiento → `git pull --ff-only` → `composer install --no-dev
--no-scripts` + `artisan package:discover` → `migrate --force` → `artisan optimize` → fin del mantenimiento.

| Comando | Para qué |
|---|---|
| `./deploy.sh migrate` | Ver `migrate:status` y aplicar migraciones pendientes |
| `./deploy.sh admin` | Crear el usuario del panel o cambiarle la contraseña |
| `./deploy.sh logs [N]` | Últimas N líneas del log de Laravel del servidor |
| `./deploy.sh artisan "cache:clear"` | Cualquier comando de artisan en el servidor |
| `./deploy.sh dbpass` | Guardar la contraseña de la BD en el `.env` del servidor (la pide sin mostrarla; ejecutar en la app Terminal) |
| `./deploy.sh env ARCHIVO` | Reemplazar el `.env` del servidor (deja `.env.backup`) |
| `./deploy.sh ssh` | Terminal en `~/nico-apps-app` |

Reglas (las mismas de quantico):

- **Nunca editar archivos a mano en el servidor**: `git pull --ff-only` se detiene si encuentra cambios.
- **No reescribir la historia de `main` después del push** (rebase, amend, force push).
- Los assets de Filament (`public/css|js|fonts/filament`) van en git; el servidor no los puede generar.
- Los seeders (`PaipaSeeder`, `BudgetSeeder`) no se corren en producción: los datos reales se escriben en el panel.

## Piezas y dónde están

| Qué | Dónde |
|---|---|
| Conexión del Mac al servidor | Alias `quantico-hostinger` de `~/.ssh/config` (el de quantico: misma cuenta `u807371466`) |
| Remoto del repo | `origin = git@github-personal:jnsierra/nico-apps.git` |
| Clon en el servidor | `~/nico-apps-app/` (con `vendor/` y `.env` de permisos 600, fuera de git) |
| Llave del servidor para GitHub | `~/.ssh/id_ed25519_github_nico_apps`, alias `github-nico-apps` en el `~/.ssh/config` del servidor |
| Deploy key en GitHub | Repo `jnsierra/nico-apps` → Settings → Deploy keys → "Hostinger nico-apps" (**solo lectura**) |
| Web del subdominio | `~/quantico-app/public/apps` → enlace a `~/nico-apps-app/public` (ver abajo) |
| Base de datos | MariaDB `u807371466_nicoapps` (usuario con el mismo nombre) en `localhost` |
| PHP | 8.4 (`/opt/alt/php84/usr/bin/php`), igual que Sail |

GitHub no deja usar la misma deploy key en dos repositorios. Por eso el servidor tiene dos llaves y este
clon usa el alias: `git clone git@github-nico-apps:jnsierra/nico-apps.git`. La de quantico sigue en
`Host github.com`.

## La carpeta del subdominio vive dentro de quantico

Hostinger crea la carpeta de un subdominio en `~/domains/quanticoautodetailing.net/public_html/apps`, y ese
`public_html` es un enlace a `~/quantico-app/public`. Así que la web de este proyecto es
`~/quantico-app/public/apps`, que es un **enlace** a `~/nico-apps-app/public`.

- El clon de quantico la ignora con una línea `/public/apps` en su `.git/info/exclude` (solo en el servidor).
- No crear en quantico una ruta ni una carpeta `public/apps`: chocaría con este enlace.
- La app responde también en `quanticoautodetailing.net/apps/`; no se usa ni se enlaza.
- Volver atrás: `rm ~/quantico-app/public/apps` (borra solo el enlace) y, si se quiere, borrar el
  subdominio en hPanel.

## Cómo se montó

1. **hPanel:** crear el subdominio `apps` de `quanticoautodetailing.net`, y la base de datos
   `u807371466_nicoapps` con su usuario (Bases de datos → Administración).
2. **Deploy key:** `ssh-keygen` en el servidor, alias `github-nico-apps` en su `~/.ssh/config`, y el `.pub`
   pegado en el repo → Settings → Deploy keys, sin "Allow write access".
3. **Clonar e instalar:** `git clone git@github-nico-apps:jnsierra/nico-apps.git ~/nico-apps-app`, luego
   `composer install --no-dev --optimize-autoloader --no-scripts` y `php artisan package:discover`.
4. **`.env`:** a partir de `.env.example` con `APP_ENV=production`, `APP_DEBUG=false`,
   `APP_URL=https://apps.quanticoautodetailing.net`, `DB_HOST=localhost` y los datos de la base;
   `php artisan key:generate --force`, `chmod 600 .env` y la contraseña con `./deploy.sh dbpass`.
5. **Tablas y usuario:** `./deploy.sh migrate` y `./deploy.sh admin`.
6. **Publicar:** reemplazar la carpeta del subdominio (`~/quantico-app/public/apps`, que solo traía el
   `default.php` de Hostinger) por un enlace a `~/nico-apps-app/public`, y agregar `/public/apps` al
   `.git/info/exclude` del clon de quantico. Comprobar que `/.env`, `/vendor/…` y
   `/storage/…` no se puedan abrir.
