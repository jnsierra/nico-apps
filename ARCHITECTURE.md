# Arquitectura

## Visión general

Nico Apps es un solo sitio Laravel que aloja varias apps personales. Todo vive detrás de un inicio de sesión
con un único usuario; cada app es un **módulo** que aporta sus tablas, sus pantallas del panel y, si lo
necesita, alguna página pública. Hoy hay un módulo: **Viajes**.

| Pieza | Versión / elección | Por qué |
|---|---|---|
| Framework | Laravel 13 (13.46) | El mismo de `quantico`; PHP 8.3–8.5 |
| PHP | 8.4 | El de Sail y el de Hostinger; `composer.json` fija la plataforma en 8.4 |
| Base de datos | MariaDB 11 | Es lo que da el hosting compartido de Hostinger (su "MySQL") |
| Panel | Filament 5.12 (Livewire 4) | Login, tablas y formularios sin escribirlos; CSS/JS ya compilados, sin Node |
| Vistas propias | Blade + CSS plano | Hostinger compartido no ejecuta Node: no hay paso de compilación |
| Local | Laravel Sail (Docker) + Mailpit | Nada instalado en el Mac |

## Estructura

```
app/
  Modules/Trips/                         módulo de viajes (namespace App\Modules\Trips)
    Models/Trip.php                      viaje; settlement(), categoryTotals(), enlace de solo lectura
    Models/Participant.php               nombre + peso ("personas") dentro de un viaje; un solo "soy yo"
    Models/Expense.php                   gasto; calcula base_amount; saveWithShares() guarda gasto y reparto
    Models/ExpenseShare.php              peso de un participante en un gasto con reparto propio
    Models/Payment.php                   plata que un participante le dio a otro
    Models/PlannedTransfer.php           línea de "quién le paga a quién" ajustada a mano (acuerdo, no pago)
    Models/Proposal.php                  gasto o pago enviado por un participante, por aprobar
    Enums/{ExpenseCategory,PaymentMethod}.php  valores en inglés, etiquetas en español
    Enums/{ProposalKind,ProposalStatus}.php    gasto | pago · por aprobar | aprobado | rechazado
    Support/Settlement.php               el cálculo: cuotas, saldos y transferencias (puro, sin BD)
    Support/Split.php                    repartir una suma a mano: leer valores, repartir el resto, proponer un abono
    Support/TripSummary.php              lo que muestran la liquidación y la página pública, ya formateado
    Enums/SplitMode.php                  cómo se lee el reparto de un gasto: personas, valores o porcentajes
    Filament/Support/SplitEditor.php     el "repartidor": una casilla por persona, cuánto falta y "Repartir el resto"
    Support/ParticipantStatement.php     lo que muestra la página de un participante, ya formateado
    Http/TripShareController.php         GET /v/{token}
    Http/ParticipantStatementController.php  /p/{token}: la cuenta de un participante y lo que envía
    Filament/Resources/Trips/
      TripResource.php                   /viajes: lista, formulario del viaje y las dos pestañas de un viaje
      Pages/TripSettlement.php           /viajes/{id}: liquidación, pagos, ajustes, abono, tabla, fondo, enlace
      Pages/EditTrip.php                 /viajes/{id}/datos: gastos, pagos, participantes y datos del viaje
      Pages/{ListTrips,CreateTrip}.php
      RelationManagers/{Expenses,Payments,Participants,Proposals}RelationManager.php
  Support/Money.php                      dinero en centavos enteros: leer, convertir, mostrar (compartido)
  Providers/Filament/AppPanelProvider.php  el panel, en la raíz del sitio; registra los módulos
  Filament/Support/InitialAvatarProvider.php  avatar sin servicios externos
  Console/Commands/CreateAdmin.php       app:create-admin
  Models/User.php                        el único usuario (FilamentUser)
database/
  migrations/0001_*                      tablas de Laravel (users, cache, jobs)
  migrations/2026_12_11_000001_*         tablas del módulo de viajes
  migrations/2026_12_11_000002_*         trip_planned_transfers (ajustes manuales de la liquidación)
  migrations/2026_12_12_000001_*         split_mode en gastos, reparto con montos, is_fund en participantes
  migrations/2026_12_12_000002_*         access_token en participantes y trip_proposals
  seeders/PaipaSeeder.php                viaje de ejemplo, solo local (make seed) y base de las pruebas
resources/views/trips/
  settlement.blade.php                   liquidación dentro del panel
  share.blade.php                        página pública de solo lectura
  statement.blade.php                    página de un participante: su cuenta y sus formularios
  _expenses.blade.php                    lista de gastos (la comparten las dos páginas públicas)
  _summary.blade.php                     totales, transferencias, saldos y categorías (lo comparten ambas)
public/trips.css                         estilos de esas tres vistas
public/{css,js,fonts}/filament/          assets del panel, generados por filament:assets (van en git)
lang/es/{validation,auth}.php            mensajes en español (Laravel solo trae inglés)
routes/web.php                           solo las rutas públicas de los módulos
compose.yaml, Makefile                   entorno local
tests/Unit/{Money,Settlement,Split}Test.php    aritmética; los números del Excel de Paipa como referencia
tests/Feature/TripsTest.php              acceso, liquidación desde la BD, formularios del panel, enlace público
```

## Módulos

Una app nueva es una carpeta nueva en `app/Modules/`, con el mismo esqueleto que `Trips`:

- **Tablas** con prefijo propio (`trip_participants`, `trip_expenses`…), en `database/migrations/`.
- **Pantallas** como recursos de Filament dentro del módulo; `AppPanelProvider` las descubre con un
  `discoverResources()` por módulo.
- **Páginas públicas**, si las hay, en `routes/web.php`. Todo lo demás exige sesión.
- **Código compartido** en `app/Support/`. Un módulo no importa clases de otro.

Todos los módulos comparten el usuario, la base de datos y el despliegue. Es deliberado: en un hosting
compartido, varias instalaciones de Laravel serían varios `vendor/`, varias bases y varios despliegues para
el mismo usuario.

## Rutas

| Ruta | Qué es | Acceso |
|---|---|---|
| `/login` | Inicio de sesión de Filament (bloquea tras 5 intentos por minuto por IP) | Público |
| `/` | Inicio del panel | Sesión |
| `/viajes` | Lista de viajes con participantes y total | Sesión |
| `/viajes/nuevo` | Crear un viaje | Sesión |
| `/viajes/{id}` | **Liquidación** del viaje | Sesión |
| `/viajes/{id}/datos` | Pestañas Gastos · Pagos entre participantes · Participantes · Por aprobar · Datos del viaje | Sesión |
| `/v/{token}` | Resumen del viaje, solo lectura | Quien tenga el enlace |
| `/p/{token}` | Cuenta de un participante y resumen del viaje | Quien tenga el enlace de esa persona |
| `POST /p/{token}/gastos`, `/pagos`, `/retirar/{id}` | Enviar un gasto o un aviso de pago por aprobar, o retirarlo | Ídem (sin CSRF, 10/min por enlace) |
| `/up` | Estado de la app (Laravel) | Público |

## Viajes

Reemplaza la hoja de cálculo con la que se llevaban los gastos de un viaje compartido: quién pagó cada cosa,
cuánto le corresponde a cada uno y quién le debe a quién.

### Modelo de datos

```mermaid
erDiagram
  trips {
    string name
    date start_date "nullable"
    date end_date "nullable"
    char base_currency "COP por defecto; no cambia si ya hay gastos"
    string share_token "nullable, único; null = enlace apagado"
    text notes "nullable"
  }
  trip_participants {
    bigint trip_id FK
    string name
    decimal weight "personas por las que paga: 1, 2, 2.25…"
    bool is_me "uno solo por viaje"
    bool is_fund "el fondo común: uno por viaje, peso 0"
    string access_token "nullable, único; enlace personal"
    int sort_order
  }
  trip_expenses {
    bigint trip_id FK
    date spent_on
    string description
    string category "ExpenseCategory"
    bigint paid_by_id FK "participante que pagó"
    string payment_method "nullable, PaymentMethod"
    text notes "nullable"
    decimal amount "en la moneda del gasto"
    char currency
    decimal exchange_rate "1 unidad de currency en base_currency"
    decimal base_amount "amount x exchange_rate; lo calcula el modelo"
    string split_mode "weights | amounts | percent (SplitMode)"
  }
  trip_expense_shares {
    bigint expense_id FK
    bigint participant_id FK
    decimal weight "personas, valor o porcentaje, según split_mode"
  }
  trip_payments {
    bigint trip_id FK
    date paid_on
    bigint from_participant_id FK
    bigint to_participant_id FK
    decimal amount "siempre en base_currency"
    text notes "nullable"
  }
  trip_planned_transfers {
    bigint trip_id FK
    bigint from_participant_id FK
    bigint to_participant_id FK
    decimal amount "en base_currency; acuerdo pendiente, no plata entregada"
  }
  trip_proposals {
    bigint trip_id FK
    bigint participant_id FK "quién lo envió"
    string kind "expense | payment (ProposalKind)"
    string status "pending | approved | rejected (ProposalStatus)"
    date happened_on
    string description "nullable; gastos"
    string category "nullable; gastos"
    bigint from_participant_id FK "quién pagó"
    bigint to_participant_id FK "nullable; pagos: quién recibió"
    decimal amount "en base_currency"
    json split "nullable; gastos: id → personas por las que paga en ese gasto. null = todos con las del viaje"
    text notes "nullable"
    string review_note "nullable; motivo del rechazo"
    string nonce "único: un formulario enviado dos veces crea una fila"
  }
  trips ||--o{ trip_proposals : ""
  trip_participants ||--o{ trip_proposals : "participant_id"
  trips ||--o{ trip_planned_transfers : ""
  trips ||--o{ trip_participants : ""
  trips ||--o{ trip_expenses : ""
  trips ||--o{ trip_payments : ""
  trip_participants ||--o{ trip_expenses : "paid_by_id"
  trip_expenses ||--o{ trip_expense_shares : ""
  trip_participants ||--o{ trip_expense_shares : ""
```

- **Peso ("personas").** Cada participante puede representar a varias personas: una pareja pesa 2; una
  pareja con un niño que cuenta el 25 %, 2,25. Los gastos se reparten en proporción al peso.
- **Reparto de un gasto.** Sin filas en `trip_expense_shares`, el gasto se reparte entre **todos** los
  participantes con su peso actual: si después se corrige un peso o entra alguien nuevo, la liquidación se
  recalcula, como en el Excel. Con filas, el gasto es solo de esos participantes y `split_mode` dice qué
  es el número de cada fila: **personas** (`weights`), **valor exacto** en la moneda del gasto (`amounts`,
  deben sumar el gasto) o **porcentaje** (`percent`, deben sumar 100). Para el cálculo los tres son lo
  mismo: el gasto se divide en proporción a esos números, así que `Settlement` no distingue modos.
- **Fondo común.** Es un participante más con `is_fund` y peso 0 ("Fondo común"), no una contabilidad
  aparte. Aportar es un pago de una persona al fondo; un gasto puede figurar como pagado por el fondo; el
  fondo nunca tiene cuota de un gasto. Con eso la liquidación de siempre dice cuánto devuelve el fondo a
  cada uno o cuánto le falta poner. Lo que hay en caja es el saldo del fondo con el signo cambiado.
  `Trip::people()` son los participantes sin el fondo; úsalo donde se cuenten o listen personas.
- **Pagos ≠ gastos.** Un pago mueve saldos entre dos participantes y no cambia el total del viaje. La
  plata que alguien le pasa a otro para que pague una reserva es un pago; contarla además como gasto la
  duplicaría.
- **Monedas.** Cada gasto guarda su moneda y la tasa con la que de verdad se pagó; los saldos se llevan en
  la moneda del viaje (`base_amount`). No hay tasas automáticas ni servicios externos.
- **Borrado.** Un participante con gastos, repartos o pagos no se puede borrar (la BD lo impide con
  `RESTRICT` y el panel no ofrece el botón). Al borrar un viaje, el modelo borra primero pagos y gastos y
  luego participantes.
- `category` y `payment_method` son `string` con enum de PHP: un valor nuevo no necesita migración.

### Cálculo de la liquidación

`Settlement::compute()` recibe participantes, gastos y pagos como arreglos y devuelve cuotas, saldos y
transferencias. No toca la base de datos y nada de lo que calcula se guarda.

```mermaid
flowchart LR
  E[Gastos en moneda base] --> G[Agrupar por reparto]
  G --> C[Cuota de cada uno<br>total del grupo x peso / suma de pesos]
  E --> P[Pagado por cada uno]
  Y[Pagos entre participantes] --> S
  C --> S[Saldo = pagado - cuota + pagos hechos - pagos recibidos]
  P --> S
  S --> T[Transferencias: deudores contra acreedores]
```

1. **Centavos enteros.** Los `DECIMAL` de la BD se leen como texto y se pasan a centavos (`Money`); no hay
   `float` en ningún paso. La suma de los saldos siempre es exactamente 0.
2. **Cuotas.** Los gastos con el mismo reparto se suman y se dividen una sola vez, como hacía el Excel
   (total × personas ÷ total de personas). Cada parte se redondea hacia abajo y los centavos que sobran
   van a los mayores residuos; en empate, al orden de los participantes.
3. **Saldo.** Positivo: le deben. Negativo: debe.
4. **Transferencias.** Se emparejan deudores y acreedores en orden: primero el participante marcado
   "soy yo", después el de mayor monto y, en empate, el orden de la lista. Cada deudor paga al primer
   acreedor que aún espera plata. No busca el mínimo absoluto de transferencias: busca que el resultado
   sea estable y fácil de seguir.
5. **Ajustes a mano.** Una línea de "quién le paga a quién" se puede fijar con otro pagador, otro receptor
   u otro valor (`trip_planned_transfers`). Un ajuste es un acuerdo: **no cambia saldos**. Para sugerir el
   resto, cada línea fija se descuenta como si ya estuviera pagada y las automáticas reparten lo que
   queda con la regla del punto 4. Si un ajuste hace que alguien reciba de más, aparece la línea de vuelta
   que lo compensa: hechas todas las transferencias, fijas y automáticas, todos quedan en 0. Ejemplo:
   fijar Carol → Nelson en 640.968,75 deja Nicolás → Diana 405.250, Eliana → Diana 640.968,75 y agrega
   Nelson → Diana 41.337,50.
6. **Un pago gasta el ajuste.** Al crear un pago entre dos personas que tenían una línea ajustada, el
   ajuste baja en lo pagado y desaparece cuando queda cubierto (`Payment::booted`). Borrar ese pago
   después no lo restaura.
7. **Un ajuste no sigue a los gastos nuevos.** Una línea fija se queda con su valor aunque los saldos
   cambien; las automáticas compensan la diferencia hasta que se edite o se vuelva a automático.

**Referencia: Paipa 2026** (3 gastos de hospedaje, 4.102.200 en total, 8 personas → 512.775 por persona).

| Participante | Personas | Pagó | Le corresponde | Saldo |
|---|---|---|---|---|
| Nicolás | 2 | 620.300 | 1.025.550 | −405.250 |
| Diana | 2,25 | 2.241.300 | 1.153.743,75 | +1.087.556,25 |
| Nelson | 1,25 | 1.240.600 | 640.968,75 | +599.631,25 |
| Eliana | 1,25 | 0 | 640.968,75 | −640.968,75 |
| Carol | 1,25 | 0 | 640.968,75 | −640.968,75 |

Transferencias: Nicolás → Diana 405.250 · Eliana → Diana 640.968,75 · Carol → Diana 41.337,50 ·
Carol → Nelson 599.631,25 (1.687.187,50 en total). Son los mismos números de la hoja de cálculo;
`SettlementTest` y `TripsTest` los exigen.

Pendiente de confirmar: `PaipaSeeder` copia la hoja tal cual, incluida la fila "Pago ajuste de reservación
Nelson" (620.300, transferencia de Nicolás a Nelson) como **gasto**. Si esa plata hacía parte de los
1.240.600 que pagó Nelson, en la app debería ser un pago y el total real del viaje sería 3.481.900.

### Pantallas

- **Liquidación** (`TripSettlement`, primera pantalla de un viaje): totales, quién le paga a quién, saldo de
  cada uno y gasto por categoría. Cada transferencia sugerida tiene "Registrar pago", que abre el formulario
  con quién paga, quién recibe y el valor ya puestos, y "Ajustar", que la fija con otros datos. Las
  ajustadas llevan la etiqueta "Ajustado" y los botones "Editar" y "Volver a automático"; al registrar su
  pago, el ajuste baja en lo pagado. La página pública las muestra igual que las demás, sin etiqueta ni
  botones. Además:
  - **Editar tabla**: toda la liquidación a la vez, un bloque por quien debe y una casilla por quien
    recibe, con lo que falta o sobra en vivo. Guardar fija **solo las casillas que se cambiaron**; las que
    quedan como la app las propuso siguen siendo automáticas (así no se quedan viejas cuando entran más
    gastos), y vaciar una casilla fija la devuelve a la app. Un ajuste entre dos personas que no son "deudor → acreedor" no
    tiene casilla: se conserva y la tabla lo descuenta. **Todo automático** quita todos los ajustes.
  - **Registrar abono**: alguien entrega una suma para varios. `Split::amongCreditors()` propone el
    reparto siguiendo las líneas de la liquidación de quien paga y luego a quien aún le deban; se guarda
    un pago por cada persona que recibe.
  - **Crear fondo común / Aportar al fondo**: con un total a recoger, propone el aporte de cada uno
    según sus personas; guarda un pago al fondo por cada aporte. La tarjeta "Fondo común" muestra lo que
    hay en caja, lo gastado desde el fondo y lo aportado por cada uno (también en la página pública).
- **Gastos y datos** (`EditTrip`): una pestaña por cosa que se escribe. Los gastos piden descripción, fecha,
  categoría, valor, moneda (y tasa si no es la del viaje), quién pagó, método de pago, notas y reparto:
  entre todos, por personas, por valores o por porcentajes.
- **El repartidor** (`SplitEditor`): la pieza que comparten el reparto de un gasto, el abono y los aportes
  al fondo. Una casilla por persona, una línea "Repartido X de Y · faltan Z" que se actualiza al salir de
  cada casilla, y "Repartir el resto", que reparte lo que falta entre las casillas vacías. Si la suma no
  cuadra, el formulario no guarda y dice por cuánto. La aritmética está en `Split` (pura, con pruebas).
- Un botón dibujado directo en Blade (`{{ $this->xAction }}`) **no respeta su `visible()`**: la condición va
  también en la vista con un `@if`.
- Las vistas propias (`resources/views/trips/`) usan clases `trip-*` de `public/trips.css`, no las de
  Filament: su CSS viene compilado y solo trae las clases que el propio Filament usa.

### Enlace de solo lectura

- Se activa desde la liquidación. Genera un token aleatorio de 40 caracteres (`trips.share_token`);
  "Cambiar el enlace" lo reemplaza y "Apagar enlace" lo deja en `null`. El enlace anterior deja de servir
  en ambos casos.
- `/v/{token}` muestra el mismo resumen de la liquidación más la lista de gastos, sin botones. No hay
  cuentas para los participantes: el token es la única llave, así que quien lo tenga puede reenviarlo.
- No se indexa (`X-Robots-Tag` y `<meta name="robots">` con `noindex`, `robots.txt` cierra todo el sitio), no
  se guarda en caché (`Cache-Control: no-store`) y no envía `Referer`. Límite: 30 peticiones por minuto por IP.

### Enlace personal y movimientos por aprobar

- Cada participante (menos el fondo) puede tener su enlace: `trip_participants.access_token`, 40 caracteres.
  Se crea, cambia o apaga en la pestaña **Participantes** ("Enlace" por fila, "Crear enlaces" para todos).
  Es independiente del enlace de solo lectura del viaje.
- `/p/{token}` muestra su saldo, las líneas de la liquidación que le tocan, lo que pagó y los pagos que hizo
  o recibió, y debajo el mismo resumen del viaje de `/v/{token}`. No muestra las notas que el dueño escribe
  en gastos y pagos. Sin JavaScript: los formularios van dentro de `<details>`.
- Desde ahí envía **gastos** (quién pagó: él, otro participante o el fondo; entre quiénes: un número de
  personas por cada uno, que arranca en las del viaje y se puede cambiar, p. ej. 1,5; 0 o vacío = no
  participa) y **avisos de pago** ("Ya pagué" en una línea que le toca pagar). Cada envío es una fila de
  `trip_proposals` y **no está en ninguna cuenta**: `Settlement`, `TripSummary` y los totales no leen esa
  tabla. Puede retirar lo suyo mientras siga pendiente.
- **Aprobar** (`Proposal::approve()`, pestaña **Por aprobar**) crea el gasto o pago real por el camino de
  siempre (`Expense::saveWithShares()`, `Payment::create()`), con las correcciones que el dueño haga en el
  formulario. **Rechazar** guarda un motivo que el participante ve. Aprobar o rechazar dos veces no hace nada.
- Cuidados del formulario público, todos con prueba:
  - El valor se lee con `Money::parseLocal()`: `120.000` son ciento veinte mil. (`Money::toCents()` lo
    leería como 120; no usarlo para texto escrito por una persona.)
  - Quien envía sale del token, nunca del formulario. Pagador y receptor deben ser del viaje; el fondo no
    entra a un reparto.
  - Un solo aviso de pago pendiente por línea (de A hacia B). La línea lo marca en la página del
    participante y en la liquidación del panel, para no registrar el mismo pago dos veces.
  - `nonce` único por formulario: doble toque o recarga no duplican.
  - Los `POST` de `p/*` están exentos de CSRF (`bootstrap/app.php`): el token del enlace ya es el secreto y
    la página se queda abierta por horas. El límite es por enlace (`trip-statement` en `AppServiceProvider`),
    no por IP, porque un grupo en el mismo wifi comparte IP.
  - Máximo 20 pendientes por participante (`Proposal::MAX_PENDING`).
  - Si al aprobar ya no queda nadie del reparto con más de 0 personas, falla con mensaje en vez de repartir entre todos.
- Un participante con algo pendiente (enviado por él, o donde figura) no se puede borrar.
- No hay correo ni avisos: el dueño ve el número pendiente en el menú ("Viajes"), en la pestaña y en un
  aviso sobre la liquidación.

## Acceso

Un solo usuario en `users`, sin registro, roles ni recuperación de contraseña: se crea o se le cambia la
contraseña con `php artisan app:create-admin`. `User::canAccessPanel()` devuelve `true` (obligatorio fuera
de `local`). El panel no carga nada de fuera del sitio: fuente Inter incluida en los assets y avatar
dibujado en línea en vez del `ui-avatars.com` que Filament usa por defecto.

## Entorno local

- `compose.yaml` (Sail): `laravel.test` (PHP 8.4, puerto **8090**), `mariadb` (11, puerto 3307, volumen con
  nombre `sail-mariadb` que sobrevive a reinicios) y `mailpit` (correo de prueba en `:8026`). Los puertos
  evitan chocar con quantico y con otros proyectos del Mac; se cambian en `.env` (`APP_PORT`, `FORWARD_*`).
- Al crear el volumen, Sail crea también la BD `testing`; `phpunit.xml` apunta a ella, así que `make test`
  no toca los datos de desarrollo de la BD `nico_apps`.
- `make up` instala `vendor/` con la imagen `composer:2` si no existe (sin scripts: esa imagen no trae la
  extensión `intl` que pide Filament; los scripts corren después dentro de Sail), crea `.env` y su clave,
  levanta los contenedores y migra.
- Contraseñas locales en `.env` (fuera de git); referencia en `.env.example`.

## Producción (Hostinger compartido)

`https://apps.quanticoautodetailing.net`, en la misma cuenta de Hostinger de quantico. Operación y montaje:
[docs/despliegue.md](docs/despliegue.md).

- Clon del repo en `~/nico-apps-app`, fuera de la web. Hostinger crea la carpeta de un subdominio dentro del
  `public_html` del dominio principal, que en esta cuenta es un enlace a `~/quantico-app/public`: por eso la
  web del subdominio es `~/quantico-app/public/apps`, un enlace a `~/nico-apps-app/public` que el clon de
  quantico ignora (`.git/info/exclude`).
- Una **deploy key propia de este repo**, de solo lectura: GitHub no permite reutilizar la de quantico, así
  que el servidor tiene una segunda llave y el alias `github-nico-apps`.
- Publicar es `git push` + `./deploy.sh`: `git pull --ff-only`, `composer install --no-dev --no-scripts`,
  `artisan package:discover`, `migrate --force`, `optimize`.
- Límites que condicionan el código: sin Node ni procesos permanentes; el PHP del hosting desactiva
  `proc_open`, `exec` y `symlink` (por eso los assets de Filament van en git y nada puede depender de
  scripts de Composer); cola `sync` o cron.
- Base MariaDB `u807371466_nicoapps`. Arranca vacía: las migraciones crean las tablas y el usuario se crea
  con `./deploy.sh admin`. `PaipaSeeder` no corre en producción.

## Decisiones

- **Una instalación para todas las apps**, con módulos, en vez de un proyecto por app (ver "Módulos").
- **Filament como interfaz**, no solo como panel de administración: el usuario es uno y lo que hace es
  registrar y consultar datos. El costo es un `vendor/` grande y que el diseño es el de Filament.
- **Sin paso de compilación.** No hay `package.json`; lo propio es Blade y un CSS plano.
- **La liquidación se calcula, no se guarda.** Con decenas de gastos por viaje el cálculo es inmediato y no
  hay saldos guardados que puedan quedar desfasados de los gastos. Lo único que se guarda son los ajustes
  hechos a mano, y solo como condición del cálculo.
- **Dinero en centavos enteros.** Las cuotas salen con decimales (41.337,50) y sumadas con `float` dejarían
  de cuadrar.
- **Todo reparto es proporcional.** Personas, valores exactos y porcentajes se guardan como un número por
  participante y se calculan igual; lo único que cambia es qué exige el formulario que sumen.
- **El fondo común es un participante**, no otra tabla: reutiliza pagos, gastos y liquidación sin tocar
  el cálculo. El costo es recordar excluirlo donde se cuentan personas (`Trip::people()`).
- **Los ajustes de la liquidación no tienen que cuadrar.** Si alguien queda pagando de más o de menos, la
  app completa con líneas automáticas en vez de rechazar el ajuste.
- **Participantes sin cuenta + enlace de solo lectura.** Que cada uno registre sus gastos pediría registro,
  invitaciones y permisos; hoy uno solo lleva las cuentas y los demás solo necesitan ver cuánto deben.
- **MariaDB en local**, no MySQL, para igualar al hosting. **Zona horaria `America/Bogota`** (Colombia no
  tiene horario de verano): fechas guardadas en hora local.
