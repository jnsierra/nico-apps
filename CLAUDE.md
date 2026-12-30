# Nico Apps

Apps personales para el día a día, todas dentro de **una sola instalación de Laravel 13**: un login, una
base de datos, un despliegue. Hoy son cuatro: **Viajes** (gastos compartidos y liquidación, al estilo
Splitwise), **Restaurante** (repartir una cuenta entre comensales), **Presupuesto** (presupuesto mensual del
hogar y gastos reales) y **Cruces** (saldar varios viajes, eventos y cuentas juntos).
Detalle técnico (estructura, datos, cálculo, despliegue, decisiones): [ARCHITECTURE.md](ARCHITECTURE.md).

Se monta igual que el proyecto hermano `../quantico` (Laravel + Filament + Sail en local, Hostinger compartido
en producción). Cuando falte un patrón aquí, mirar primero cómo se resolvió allá.

## Estado

- **Fase 1 (hecha, 2026-12-11):** base en Docker, panel con un solo usuario y módulo de viajes: participantes
  con peso ("personas"), gastos, pagos entre participantes, liquidación y enlace de solo lectura.
- **Fase 2 (hecha, 2026-12-11), "repartir platas":** liquidación ajustable (línea por línea o toda la tabla),
  gastos por valores o porcentajes, abono repartido entre varios y fondo común.
- **Fase 3 (hecha, 2026-12-11), enlaces personales:** cada participante tiene su enlace con su estado de
  cuenta; desde ahí envía gastos y avisos de pago que entran a las cuentas solo cuando el dueño los aprueba.
- **Publicado (2026-12-12)** en https://apps.quanticoautodetailing.net (misma cuenta de Hostinger de
  quantico). Se publica con `git push` + `./deploy.sh`; ver [docs/despliegue.md](docs/despliegue.md).
- **Restaurante y Presupuesto (hechos y publicados, 2026-12-12):**
  - *Restaurante* (`/cuentas`): una cuenta de tipo «Americano» (por cupos, o valor fijo por comensal) o
    «Factura por ítems» (cada ítem con su dueño; lo común, en partes iguales entre los que pagan), sus
    comensales marcados "paga / no paga" y "X cubre un % de la cuenta de Y", también para quien no paga. También lleva los pagos: quién
    le pagó al restaurante (reserva, resto), quién le devolvió a quién, saldo de cada uno y quién le paga a
    quién.
  - *Presupuesto* (`/presupuesto`): personas con sus ingresos (varios por persona, en pesos o en otra moneda con su tasa), categorías, ítems del presupuesto mensual, gastos
    por mes y el resumen del mes (presupuesto contra gastado, pagado/pendiente, balance por persona). Reemplaza
    el Excel `Presupuesto_Mensual.xlsx`; los datos se pegan desde Excel con «Importar».
- **Presupuesto, segunda tanda (hecha y publicada):** varios ingresos por persona
  en pesos o en otra moneda con su tasa, tipo «Ahorro», familiares que se marcan en cada gasto («quiénes
  estaban», con el reparto «Por familiar» en el resumen) y enlace personal `/h/{token}` desde el que una
  persona del hogar ve el mes y envía gastos que el dueño aprueba en «Por aprobar».
- **Viajes, pagos y fechas:** un gasto pagado entre varios (hecho y publicado, 2026-12-24) y estado de cuenta a
  una fecha, en la liquidación y en el enlace personal (hecho y publicado, 2026-12-24).
- **Viajes y eventos (hecho y publicado, 2026-12-29):** el mismo módulo lleva un evento (una cena, una
  fiesta): tipo Viaje / Evento, una sola fecha y categorías propias.
- **Una persona paga por otras, en Viajes y Restaurante (hecho y publicado, 2026-12-29):** cada quien
  conserva lo que le toca, pero uno pone la plata de varios.
- **Cruce de cuentas (hecho y publicado, 2026-12-29):** cruces de varios eventos con las menos transferencias posibles, y la cuenta general
  de cada persona en su enlace `/p/{token}` y en uno propio, `/g/{token}`.
- **Una sola lista de personas (hecho y publicado, 2026-12-29):** `/personas`; viajes, eventos y cuentas eligen
  de ahí, nadie escribe nombres.
- **Pagos desde los enlaces, con comprobante (hecho, 2026-12-30, sin publicar):** «Registrar un pago» en `/p/{token}` y
  `/g/{token}`, también para cruces y restaurantes; el dueño lo aprueba y solo entonces cambian las cuentas.
- **Pendiente, en este orden:**
  1. Planeación del viaje: itinerario por día, hospedaje, trayectos y presupuesto (lo que hoy está en el
     Excel `Planeacion.xlsx`).
  2. Importar a Viajes un Excel existente.
- Trabajar una fase a la vez y esperar aprobación antes de empezar la siguiente.

## Entorno: todo en Docker

- **No instalar PHP, Composer, MySQL/MariaDB ni nada en el Mac.** Todo corre con Laravel Sail.
  Ignorar cualquier guía que diga lo contrario (p. ej. "instala PHP con php.new").
- Si Docker no responde, pedir al usuario que abra Docker Desktop.
- Comandos (ver `Makefile`): `make up`, `make down`, `make test`, `make migrate`, `make fresh`, `make seed`,
  `make shell`, `make logs`, `make artisan c="..."`, `make composer c="..."`.
- `make up` sirve también la primera vez: instala `vendor/` (imagen `composer:2`, sin scripts), crea `.env` con
  su clave y migra.
- Puertos locales: app **http://localhost:8090**, MariaDB `3307`, Mailpit http://localhost:8026. Son distintos a
  los de quantico (80, 3306, 8025) y a otros proyectos del Mac (el 8080 está ocupado): no cambiarlos a los
  valores por defecto.
- Usuario del panel: `make artisan c="app:create-admin"`. Datos de ejemplo (viaje Paipa 2026 y un
  presupuesto inventado): `make seed`.
- Las pruebas usan la BD `testing`, separada de la de desarrollo (`nico_apps`).

## Convenciones

- Textos de la interfaz en español; código, tablas, columnas y commits en inglés.
- **Cada app es un módulo** en `app/Modules/<Nombre>/` (namespace `App\Modules\<Nombre>`) con sus
  `Models/`, `Enums/`, `Support/`, `Http/` y `Filament/Resources/`. Sus tablas llevan prefijo (`trip_…`),
  sus vistas van en `resources/views/<módulo>/` y sus migraciones en `database/migrations/`.
  Lo que sirve a varios módulos va en `app/Support/` (hoy: `Money`, `Allocation`, `PayerLinks` y `Accounts/`). Un módulo no importa
  clases de otro.
- Módulos y prefijos: `Trips` (`trip_…`, `/viajes`), `Dining` (`dining_…`, `/cuentas`), `Budget`
  (`budget_…`, `/presupuesto`), `Crossings` (`crossing_…`, `/cruces`).
- Una app nueva se registra en `AppPanelProvider` con su propio `discoverResources(...)` (y `discoverPages`
  si tiene páginas sueltas). Una app de una sola pantalla va directo en el menú; una con varias, en su
  `navigationGroup` (hoy: «Presupuesto»).
- **Dinero:** columnas `DECIMAL`, cálculos en **centavos enteros** con `App\Support\Money`. Nunca `float`
  ni `round()` sobre montos. Para mostrar, `Money::format()` (`$ 1.087.556,25`).
- **Un valor en un formulario del panel es `App\Filament\Support\MoneyInput::make()`**, no un
  `TextInput` numérico: pone el signo, separa los miles al escribir y entrega al resto del formulario el
  decimal de siempre. Un campo así siempre debe llegar al navegador ya con formato (lo hace solo al llenar
  el formulario; hay pruebas): su máscara leería `125000.00` como 12.500.000.
- Pendiente: las casillas por persona de Viajes (`SplitEditor` y «Editar tabla») siguen siendo números
  planos. Se leen en grupo (`Split::parse($get('split'))`), así que pasarlas a `MoneyInput` pide cambiar
  también esas lecturas; no hacerlo a medias.
- La liquidación no se guarda: se calcula al vuelo con `Settlement` (clase pura, sin BD). Si cambia la regla,
  las pruebas de `SettlementTest` con los números del Excel de Paipa deben seguir pasando. Lo único guardado
  son las líneas ajustadas a mano (`trip_planned_transfers`): acuerdos que no mueven saldos; la plata
  entregada siempre es un pago (`trip_payments`).
- Dividir una suma por pesos siempre es `App\Support\Allocation::byWeight()` (resto mayor, suma exacta):
  no escribir otro reparto. Dentro de Viajes, repartir a mano pasa por `Split` (aritmética pura) y
  `SplitEditor` (las casillas del formulario).
- Lo calculado no se guarda en ningún módulo: el reparto de una cuenta es `BillSplit`, sus saldos son
  `BillAccounts` y el resumen de un mes es `MonthReport`, clases puras con pruebas, igual que `Settlement`.
- Restaurante: una cuenta que no cuadra (valores fijos o ítems que no suman) se guarda y se avisa
  («Repartido X de Y»); nunca se bloquea el formulario por eso.
- Restaurante: la plata que se movió siempre es un pago (`dining_payments`; `to_diner_id` nulo = al
  restaurante). No hay marcas de "ya pagó": el saldo sale de los pagos.
- «Nicolás paga por Diana» es `paid_by_id` (Viajes y Restaurante) y se lee siempre con `payerLinks()`, que
  descarta lo que no vale; nunca directo de la columna para calcular. Solo cambia quién le paga a quién
  (`PayerLinks`), nunca cuotas ni saldos. No es una cobertura (`dining_covers`), que sí mueve lo que le toca.
- Cruces lee los eventos solo por `App\Support\Accounts\EventSource` (`TripEvents`, `DiningEvents`), y Viajes y
  Restaurante le preguntan solo por `GeneralAccounts`; las clases se conectan en `AppServiceProvider`. Un módulo
  nuevo con saldos entre personas entra al cruce implementando `EventSource`.
- Quién va a un viaje, evento o cuenta se elige siempre con `App\Filament\Support\PersonSelect` de la lista de la
  app (`App\Models\Person`, tabla `people`), nunca con un campo de texto. `person_id` en participantes y comensales
  dice quién es; su `name` es una copia que pone el modelo y que cambia con la persona. `person_id` nulo solo
  queda en lo de antes de la lista (se une en `/cruces/participantes`) y en el fondo común, donde dice
  quién guarda la plata. No son las personas ni los familiares de Presupuesto.
- Cruces: mientras un cruce está abierto no escribe nada en sus eventos; al pagarse todo, `closeIfSettled()`
  escribe en cada uno los pagos que lo dejan en ceros, con `crossing_id`. Esos pagos no son plata que se movió
  (la real está en `crossing_payments`) y solo se deshacen con «Reabrir», nunca uno por uno.
- Cruces: «a quién le paga» (`crossing_choices`) se guarda sin valor; cuánto lo calcula `CrossingPlan` (puro).
- Presupuesto: el ingreso de una persona es la suma de sus `budget_incomes` (`Person::incomeCents()`), cada
  uno en su moneda y pasado a pesos con su tasa (`base_amount`). La tasa se escribe a mano en un
  `MoneyInput` y es una sola para todos los meses. «Ahorro» es un tipo de ítem (`ItemKind::Savings`), no
  una resta del ingreso.
- Presupuesto: los familiares (`budget_members`) son nombres que se marcan en un gasto («quiénes
  estaban»), no `budget_people`. Un gasto se crea o edita desde un formulario siempre con
  `Expense::record()`, que guarda también esa lista; el reparto por familiar es `MemberShares` (puro).
- Presupuesto: el mes de un gasto es su `period` (`2026-06`), no el mes de su fecha (el mes del hogar
  arranca con la quincena). El dueño «Ambos» es `person_id` nulo. Hay un solo presupuesto para todos los
  meses.
- Un gasto de Viajes lo pueden pagar varios (`trip_expense_payers`, en la moneda del gasto; sin filas, todo lo
  pagó `paid_by_id`). Quién pagó y cuánto se lee siempre con `Expense::paidCents()` o `payersLabel()`, nunca
  directo de `paid_by_id`: con varios, ahí solo está quien más puso.
- Un evento es un `Trip` con `kind = event` (`TripKind`), no otro módulo: solo cambian palabras, fechas y
  categorías, nunca el cálculo. Un texto que diga «viaje» usa `$trip->kind->noun()`; las categorías se ofrecen con
  `Trip::categoryOptions()` y se nombran con `$trip->kind->categoryLabel()`, no con `ExpenseCategory::getLabel()`.
- El fondo común es un participante con `is_fund` y peso 0. Donde se cuenten o listen personas, usar
  `Trip::people()`, no `participants()`.
- Los estados y categorías son `string` en la BD con un enum de PHP (no `ENUM` de MariaDB): agregar un
  valor no necesita migración.
- Usar siempre `asset()`, `url()` o `route()`, nunca rutas absolutas.
- Zona horaria de la app: `America/Bogota` (las fechas se guardan en hora local).
- Sin Vite, Tailwind ni paso de compilación (no hay `package.json` a propósito). Lo que Filament no trae va
  en Blade + CSS plano: `public/trips.css` (subir `AppPanelProvider::TRIPS_CSS_VERSION` si cambia). Es la
  hoja de las vistas propias de **todos** los módulos; las clases se llaman `trip-*` por historia.
- Panel (`/`, Filament 5): un solo usuario, sin registro, roles ni recuperación de contraseña. Nada de temas
  propios ni plugins que pidan `npm`. No debe pedir nada a servicios externos (por eso el avatar es
  `InitialAvatarProvider`).
- `public/css/filament`, `public/js/filament` y `public/fonts/filament` los genera `filament:assets`
  (corre solo tras `composer install/update` en local) y **van en git**: el servidor no puede generarlos.
  No editarlos a mano; tras actualizar Filament, commitear lo que cambie ahí.
- Lo único público es lo que un módulo enruta en `routes/web.php`. Hoy: `/v/{token}` (resumen de un viaje,
  solo lectura), `/p/{token}` (cuenta de un participante, con formularios), `/g/{token}` (cuenta general de una
  persona, con formulario de pagos) y `/h/{token}` (el mes del
  presupuesto para una persona del hogar, con formulario de gastos). Llevan `noindex`, no muestran
  las notas que el dueño escribe en el panel, y **nunca escriben en las cuentas**: lo que llega por un
  formulario público es una fila de `trip_proposals`, `payment_proposals` o `budget_proposals` hasta que el dueño la aprueba.
- Un monto escrito a mano en una página pública se lee con `Money::parseLocal()` (`120.000` = ciento veinte
  mil), no con `Money::toCents()`. En un formulario público, quién envía sale del token de la URL, no del
  formulario.
- Un pago enviado desde un enlace espera donde vive la cuenta: el de un viaje en `trip_proposals`; el de una cuenta de
  restaurante o un cruce en `payment_proposals` (`App\Models\PaymentProposal`, se revisa con el trait `ReviewsPayments`).
- El comprobante de un pago es un archivo privado (`App\Support\Receipts`, `storage/app/private/receipts`), nunca en
  `public/`. Lo abren solo el dueño, quien pagó y quien recibió: un enlace sirve únicamente los que su propia página muestra.
- Los participantes de un viaje son nombres, no usuarios: nunca inician sesión (su enlace personal es su
  única llave).
- `PaipaSeeder` y `BudgetSeeder` (un hogar inventado) son datos de ejemplo locales y base de las pruebas.
  Los datos reales no van en seeders, migraciones ni pruebas: el presupuesto real se pega en el panel.
- Hosting compartido: sin colas con worker, websockets ni Node en el servidor. Cola `sync` o cron.

## Git, secretos y despliegue

- El repo usa la **cuenta personal** de GitHub: remoto `git@github-personal:jnsierra/nico-apps.git` e identidad
  local del repo. Nunca cambiar el remoto a `https://github.com/…` ni tocar la config global de git: son de
  la cuenta de la empresa.
- **No tocar `.github/`**: es una carpeta protegida (ver su `LEEME.txt`).
- No hacer commit ni push sin que el usuario lo pida.
- Nunca commitear `.env`, `.env.*` (salvo `.env.example`) ni contraseñas.
- **Nunca publicar sin que el usuario lo pida**, y explicar antes qué se publica (`./deploy.sh plan` lo
  muestra). Si lo pidió y no hay terminal interactiva, `DEPLOY_YES=1 ./deploy.sh` responde la confirmación. El método es el de quantico (git + SSH; ver `docs/despliegue.md`) y hereda sus límites: el PHP del hosting
  desactiva `proc_open`/`exec`, así que nada puede lanzar procesos en el servidor (scripts de Composer,
  `artisan db`, Laravel Prompts sin `-d disable_functions=`).
