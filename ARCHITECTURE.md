# Arquitectura

## Visión general

Nico Apps es un solo sitio Laravel que aloja varias apps personales. Todo vive detrás de un inicio de sesión
con un único usuario; cada app es un **módulo** que aporta sus tablas, sus pantallas del panel y, si lo
necesita, alguna página pública. Hoy hay cuatro módulos: **Viajes**, **Restaurante**, **Presupuesto** y **Cruces**.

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
    Support/AccountAsOf.php              las cuentas del viaje a una fecha, ya formateadas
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
  Modules/Dining/                        módulo de restaurante (namespace App\Modules\Dining)
    Models/{Bill,Diner,Cover}.php        la cuenta, quién está en la mesa y "X cubre un % de la cuenta de Y"
    Models/Item.php                      una línea de la factura y de quién es (cuentas por ítems)
    Enums/BillKind.php                   even («Americano») | itemized («Factura por ítems»)
    Models/Payment.php                   plata que se movió: al restaurante o de un comensal a otro
    Support/BillSplit.php                el cálculo: cuánto le toca a cada comensal (puro, sin BD)
    Support/BillAccounts.php             el cálculo: saldo de cada uno y quién le paga a quién (puro, sin BD)
    Support/BillSummary.php              lo que muestra la pantalla del reparto, ya formateado
    Filament/Resources/Bills/            /cuentas: lista, formulario con los comensales y las dos pestañas
      Pages/BillSplitPage.php            /cuentas/{id}: cuentas de cada uno, pagos, quién le paga a quién
      Pages/{ListBills,CreateBill,EditBill}.php
      RelationManagers/ItemsRelationManager.php  los ítems de la factura, bajo «Datos de la cuenta»
  Modules/Budget/                        módulo de presupuesto (namespace App\Modules\Budget)
    Models/{Person,Income,Category,Item,Expense}.php  personas, sus ingresos, categorías, ítems del presupuesto, gastos
    Enums/ItemKind.php                   fijo | variable | provisión | ahorro
    Support/MonthReport.php              el cálculo: un mes contra el presupuesto (puro, sin BD)
    Support/MemberShares.php             cuánto del mes fue por cada familiar (puro, sin BD)
    Models/{Member,Proposal}.php         familiares que se marcan en un gasto; gasto enviado desde un enlace, por aprobar
    Http/HouseholdLinkController.php     /h/{token}: el mes para una persona del hogar y su formulario de gastos
    Support/MonthSummary.php             lee la BD y deja el mes listo para mostrar
    Support/Period.php                   el mes como etiqueta "2026-06": validar, mover, nombrar, proponer
    Support/PasteImport.php              lee filas pegadas desde Excel (puro); Importer.php las guarda
    Filament/Pages/MonthPage.php         /presupuesto: resumen del mes
    Filament/Resources/{Expenses,Proposals,Items,Categories,People,Members}/  una tabla con formulario en ventana cada una
    Filament/Support/OwnerField.php      el campo y el filtro "De quién es" (una persona o todos)
    Filament/Support/ImportAction.php    el botón «Importar» de gastos y de presupuesto
  Modules/Crossings/                     cruce de cuentas entre eventos (namespace App\Modules\Crossings)
    Models/{Crossing,CrossingEvent}.php  un cruce y sus eventos; closeIfSettled(), reopen()
    Models/{Choice,Payment}.php          a quién le paga alguien (sin valor); plata que se movió
    Support/CrossingPlan.php             quién le paga a quién, con las menos transferencias (puro, sin BD)
    Support/CrossingAccounts.php         saldos de un cruce, leídos de sus eventos
    Support/PersonAccounts.php           la cuenta general de una persona; implementa GeneralAccounts
    Support/Mapping.php                  unir con la lista de personas lo de antes de que existiera
    Http/PersonLinkController.php        /g/{token}
    Filament/Pages/MappingPage.php       /cruces/participantes
    Filament/Resources/{Crossings,People}/  cruces; personas, su saldo y su enlace
  Models/Person.php                      la lista de personas de la app: de ahí eligen viajes, eventos y cuentas
  Filament/Support/PersonSelect.php      el campo para elegir una persona de la lista
  Models/PaymentProposal.php             pago de un restaurante o cruce enviado desde un enlace, por aprobar
  Filament/Support/ReviewsPayments.php   aprobar o rechazar esos pagos en la página de la cuenta o del cruce
  Support/Receipts.php                   comprobantes de pago: guardar, borrar, entregar (archivos privados)
  Support/Accounts/                      cómo se hablan Cruces y los módulos con eventos (interfaces y datos)
  Support/Money.php                      dinero en centavos enteros: leer, convertir, mostrar (compartido)
  Support/Allocation.php                 dividir una suma por pesos con suma exacta (compartido)
  Support/PayerLinks.php                 una persona pone la plata de otras: quién trata con quién (compartido)
  Providers/Filament/AppPanelProvider.php  el panel, en la raíz del sitio; registra los módulos
  Filament/Support/InitialAvatarProvider.php  avatar sin servicios externos
  Filament/Support/MoneyInput.php        el campo de dinero de todos los módulos: signo, miles al escribir
  Filament/Support/MoneyStateCast.php    lo que muestra el campo ("1.087.556,25") ⇄ lo que ve el formulario
  Console/Commands/CreateAdmin.php       app:create-admin
  Models/User.php                        el único usuario (FilamentUser)
database/
  migrations/0001_*                      tablas de Laravel (users, cache, jobs)
  migrations/2026_12_11_000001_*         tablas del módulo de viajes
  migrations/2026_12_11_000002_*         trip_planned_transfers (ajustes manuales de la liquidación)
  migrations/2026_12_12_000001_*         split_mode en gastos, reparto con montos, is_fund en participantes
  migrations/2026_12_12_000002_*         access_token en participantes y trip_proposals
  migrations/2026_12_23_000001_*         trip_expense_payers y payers en trip_proposals
  migrations/2026_12_29_000001_*         kind en trips (viaje o evento)
  migrations/2026_12_29_000002_*         paid_by_id en participantes y comensales (quién paga por quién)
  migrations/2026_12_12_000003_*         tablas del módulo de restaurante (dining_…)
  migrations/2026_12_12_000004_*         tablas del módulo de presupuesto (budget_…)
  migrations/2026_12_12_000005_*         dining_payments; quita la marca has_paid de los comensales
  migrations/2026_12_12_000006_*         tipo de cuenta, valor fijo por comensal, dining_items y de quién es cada ítem
  migrations/2026_12_12_000007_*         budget_incomes; quita monthly_income de las personas (lo pasa a un ingreso)
  migrations/2026_12_12_000008_*         budget_members y su cruce con gastos, access_token en personas, budget_proposals
  migrations/2026_12_30_000001_*         payment_proposals y el comprobante (receipt) de los pagos
  seeders/PaipaSeeder.php                viaje de ejemplo, solo local (make seed) y base de las pruebas
  seeders/BudgetSeeder.php               presupuesto de un hogar inventado: ídem
resources/views/trips/
  settlement.blade.php                   liquidación dentro del panel
  share.blade.php                        página pública de solo lectura
  statement.blade.php                    página de un participante: su cuenta y sus formularios
  _expenses.blade.php                    lista de gastos (la comparten las dos páginas públicas)
  _summary.blade.php                     totales, transferencias, saldos y categorías (lo comparten ambas)
resources/views/dining/split.blade.php   reparto de una cuenta dentro del panel
resources/views/budget/month.blade.php   resumen del mes dentro del panel
resources/views/budget/link.blade.php    página de una persona del hogar: el mes y su formulario de gastos
resources/views/budget/_summary.blade.php  el resumen del mes (lo comparten el panel y el enlace)
public/trips.css                         estilos de las vistas propias de todos los módulos (clases trip-*)
public/{css,js,fonts}/filament/          assets del panel, generados por filament:assets (van en git)
lang/es/{validation,auth}.php            mensajes en español (Laravel solo trae inglés)
routes/web.php                           solo las rutas públicas de los módulos
compose.yaml, Makefile                   entorno local
tests/Unit/{Money,Settlement,Split}Test.php    aritmética; los números del Excel de Paipa como referencia
tests/Feature/TripsTest.php              acceso, liquidación desde la BD, formularios del panel, enlace público
tests/Unit/PayerLinksTest.php            enlaces válidos, saldos por responsable, la nota de cada fila
tests/Unit/BillSplitTest.php             reparto: cupos, valor fijo, ítems, quien no paga, coberturas, descuadre
tests/Unit/BillAccountsTest.php          saldos y pagos sugeridos: abono, resto, devolución, pago de más
tests/Feature/DiningTest.php             acceso, los dos tipos de cuenta, ítems, editar comensal, cubrir, pagos
tests/Unit/{MonthReport,PasteImport,MemberShares}Test.php   el mes contra el presupuesto; filas pegadas desde Excel; reparto por familiar
tests/Feature/BudgetTest.php             acceso, resumen del mes, gastos, presupuesto, importar, familiares, enlace personal y aprobación
```

## Módulos

Una app nueva es una carpeta nueva en `app/Modules/`, con el mismo esqueleto que `Trips`:

- **Tablas** con prefijo propio (`trip_participants`, `trip_expenses`…), en `database/migrations/`.
- **Pantallas** como recursos de Filament dentro del módulo; `AppPanelProvider` las descubre con un
  `discoverResources()` por módulo.
- **Páginas públicas**, si las hay, en `routes/web.php`. Todo lo demás exige sesión.
- **Código compartido** en `app/Support/`. Un módulo no importa clases de otro.
- **Menú**: una app de una sola pantalla va directo (Viajes, Restaurante); una con varias, en su grupo
  (Presupuesto).
- **Lo calculado no se guarda.** Cada módulo tiene una clase pura que hace las cuentas en centavos enteros
  (`Settlement`, `BillSplit`, `MonthReport`) y otra que lee la BD y deja el resultado listo para la vista.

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
| `/cuentas`, `/cuentas/nueva` | Cuentas de restaurante; crear una con sus comensales | Sesión |
| `/cuentas/{id}` | **Reparto** de la cuenta | Sesión |
| `/cuentas/{id}/datos` | Valor, propina y comensales | Sesión |
| `/presupuesto?mes=2026-06` | **Resumen del mes** (sin `mes`: el mes en curso) | Sesión |
| `/presupuesto/gastos` | Gastos, filtrados por mes | Sesión |
| `/presupuesto/items` | El presupuesto mensual, línea por línea | Sesión |
| `/presupuesto/categorias`, `/presupuesto/personas` | Categorías; personas e ingresos | Sesión |
| `/presupuesto/familiares` | Familiares que se marcan en un gasto | Sesión |
| `/presupuesto/por-aprobar` | Gastos enviados desde un enlace personal: aprobar o no | Sesión |
| `/h/{token}?mes=2026-06` | Resumen del mes del hogar y sus gastos, solo lectura | Quien tenga el enlace de esa persona |
| `POST /h/{token}/gastos`, `/retirar/{id}` | Enviar un gasto por aprobar, o retirarlo | Ídem (sin CSRF, 10/min por enlace) |
| `/cruces`, `/cruces/{id}/cuentas` | Cruces; quién le paga a quién en uno | Sesión |
| `/personas` | La lista de personas de la app, su saldo general y su enlace | Sesión |
| `/cruces/participantes` | Unir o corregir quién es quién en cada evento | Sesión |
| `/g/{token}` | Cuenta general de una persona | Quien tenga el enlace de esa persona |
| `POST /g/{token}/pagos`, `/retirar/{clave}` (y `/p/{token}/general/…`) | Enviar un pago por aprobar, o retirarlo | Ídem (sin CSRF, 10/min por enlace) |
| `/p/{token}/comprobantes/{archivo}`, `/g/{token}/comprobantes/{archivo}` | Comprobante de un pago que esa persona hizo o recibió | Ídem |
| `/comprobantes/{archivo}` | Cualquier comprobante | Sesión |
| `/up` | Estado de la app (Laravel) | Público |

## Viajes

Reemplaza la hoja de cálculo con la que se llevaban los gastos de un viaje compartido: quién pagó cada cosa,
cuánto le corresponde a cada uno y quién le debe a quién.

### Modelo de datos

```mermaid
erDiagram
  trips {
    string name
    string kind "trip | event"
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
    bigint paid_by_id FK "nullable; quién pone la plata por esta persona"
  }
  trip_expenses {
    bigint trip_id FK
    date spent_on
    string description
    string category "ExpenseCategory"
    bigint paid_by_id FK "quien pagó; con varios, quien más puso"
    string payment_method "nullable, PaymentMethod"
    text notes "nullable"
    decimal amount "en la moneda del gasto"
    char currency
    decimal exchange_rate "1 unidad de currency en base_currency"
    decimal base_amount "amount x exchange_rate; lo calcula el modelo"
    string split_mode "weights | amounts | percent (SplitMode)"
  }
  trip_expense_payers {
    bigint expense_id FK
    bigint participant_id FK
    decimal amount "lo que puso, en la moneda del gasto"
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
    json payers "nullable; gastos: id → cuánto puso. null = todo lo pagó from_participant_id"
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
  trip_expenses ||--o{ trip_expense_payers : ""
  trip_participants ||--o{ trip_expense_payers : ""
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
- **Viaje o evento.** `trips.kind` (`TripKind`) dice de qué son las cuentas. Cambia las palabras («Total del
  evento»), las categorías que se ofrecen y las fechas (un evento tiene una sola: al guardarlo, `end_date` queda
  nulo). El cálculo es el mismo. El tipo se puede cambiar después: `Trip::categoryOptions()` ofrece también las
  categorías que ya estén en uso, para que un gasto viejo se pueda seguir editando.
- **Quién pagó un gasto.** Sin filas en `trip_expense_payers`, todo lo pagó `paid_by_id`. Con filas (dos o
  más, deben sumar el gasto) cada quien puso lo suyo, y `paid_by_id` queda en quien más puso.
  `Expense::paidCents()` da lo de cada uno en la moneda del viaje, y es lo que recibe `Settlement`.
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
8. **Una persona paga por otras** (`trip_participants.paid_by_id`, `PayerLinks`). Si Nicolás paga por Diana,
   los demás le pagan o le cobran solo a él, por la suma de los dos saldos, y Diana arregla solo con él.
   **No cambia cuotas ni saldos**, solo las transferencias; las líneas entre los dos van al final. Si a
   Diana le deben, la plata la recibe Nicolás y se la pasa. Cada persona tiene un solo responsable, no hay
   cadenas (un enlace que no cumple se ignora) y el fondo no se enlaza. Los ajustes a mano se descuentan
   antes, así que se respetan aunque nombren a la persona enlazada.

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
    tiene casilla: se conserva y la tabla lo descuenta. Quien está enlazado tampoco: responde quien paga por
    él, y las líneas entre los dos se dicen aparte. **Todo automático** quita todos los ajustes.
  - **Registrar abono**: alguien entrega una suma para varios. `Split::amongCreditors()` propone el
    reparto siguiendo las líneas de la liquidación de quien paga y luego a quien aún le deban; se guarda
    un pago por cada persona que recibe.
  - **Crear fondo común / Aportar al fondo**: con un total a recoger, propone el aporte de cada uno
    según sus personas; guarda un pago al fondo por cada aporte. La tarjeta "Fondo común" muestra lo que
    hay en caja, lo gastado desde el fondo y lo aportado por cada uno (también en la página pública).
  - **Estado de cuenta por fecha** (`AccountAsOf`): con la fecha que se escriba (abre en la de inicio del
    viaje), quién estaba al día y quién debía. Es la foto de ese día: `Trip::settlement($until)` solo cuenta
    gastos (`spent_on`) y pagos (`paid_on`) hasta esa fecha, incluida. Deja fuera los ajustes a mano, que son
    acuerdos de hoy, y usa las personas y los enlaces de pago que cada uno tiene hoy. Un pago hecho después no la cambia.
- **Gastos y datos** (`EditTrip`): una pestaña por cosa que se escribe. Los gastos piden descripción, fecha,
  categoría, valor, moneda (y tasa si no es la del viaje), quién pagó (o varios, con lo que puso cada uno: `PayersField`), método de pago, notas y reparto:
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
- «Tu cuenta por fecha» (`?corte=2026-12-20`) dice si esa persona estaba al día en la fecha que ponga; solo lo
  suyo. El enlace de solo lectura no lo tiene.
- Desde ahí envía **gastos** (quién pagó: él, otro participante, el fondo, o varios con lo que puso cada uno; entre quiénes: un número de
  personas por cada uno, que arranca en las del viaje y se puede cambiar, p. ej. 1,5; 0 o vacío = no
  participa) y **avisos de pago** («Registrar un pago» en una línea que le toca pagar). Cada envío es una fila de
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

## Restaurante

Reparte la cuenta de un restaurante y lleva sus cuentas: quién está en la mesa, cuánto le toca a cada uno,
quién puso la plata (la reserva, el resto) y quién le debe a quién.

### Modelo de datos

```mermaid
erDiagram
  dining_bills {
    string name "restaurante u ocasión"
    date eaten_on
    decimal amount "la cuenta"
    string kind "even | itemized (BillKind)"
    decimal tip "propina; se suma y se reparte igual"
    text notes "nullable"
  }
  dining_diners {
    bigint bill_id FK
    string name
    bool pays "si no paga, no tiene parte de la cuenta"
    decimal seats "cupos: 1, 2, 0.5…"
    decimal fixed_amount "nullable; valor fijo en vez de cupos"
    int sort_order
    bigint paid_by_id FK "nullable; quién pone la plata por este comensal"
  }
  dining_covers {
    bigint bill_id FK
    bigint payer_id FK "quién cubre"
    bigint diner_id FK "a quién"
    decimal percent "de la cuenta de ese comensal"
  }
  dining_payments {
    bigint bill_id FK
    bigint diner_id FK "quién puso la plata"
    bigint to_diner_id FK "nullable; null = al restaurante"
    decimal amount
    date paid_on
    string note "nullable; Reserva, resto de la cuenta…"
  }
  dining_items {
    bigint bill_id FK
    string description
    decimal amount
    bool is_common "impuesto, servicio: partes iguales entre los que pagan"
    int sort_order
  }
  dining_item_diner {
    bigint item_id FK
    bigint diner_id FK "de quién es; varios = partes iguales"
  }
  dining_bills ||--o{ dining_items : ""
  dining_items ||--o{ dining_item_diner : ""
  dining_diners ||--o{ dining_item_diner : ""
  dining_bills ||--o{ dining_diners : ""
  dining_bills ||--o{ dining_covers : ""
  dining_bills ||--o{ dining_payments : ""
  dining_diners ||--o{ dining_payments : "diner_id, to_diner_id"
  dining_diners ||--o{ dining_covers : "payer_id, diner_id"
```

### Cálculo del reparto

`BillSplit::compute()` recibe el total (cuenta + propina), los comensales, las coberturas y, si la cuenta es
por ítems, sus líneas. Devuelve lo que le toca a cada uno. No toca la base de datos y nada se guarda.
Son tres pasos; solo el primero depende del **tipo de cuenta** (`dining_bills.kind`).

1. **La parte de cada comensal.**
   - **Americano** (`even`): cada uno paga por **cupos** o un **valor fijo** (`fixed_amount`, propina
     incluida). Lo que se reparte por cupos es `total − suma de valores fijos`, con `Allocation::byWeight`.
     Ej.: $ 705.000, uno con valor fijo $ 125.000 y cuatro cupos → $ 145.000 cada cupo.
   - **Factura por ítems** (`itemized`): la suma de sus ítems. Un ítem de varios se divide en partes
     iguales. Los ítems «comunes» (impuesto, servicio) y la propina se dividen en **partes iguales entre
     los que pagan**. Cupos y valores fijos no aplican.
2. **Los que no pagan.** Su parte la paga quien se haya elegido (una cobertura que apunta a ellos; uno o
   varios, con porcentajes) y lo que nadie tomó, **todos los que pagan** (Americano: por cupos, sin tocar
   a los de valor fijo; por ítems: partes iguales). En Americano, un invitado por el que nadie en
   particular paga no tiene parte: la cuenta se divide entre los demás, como siempre. En cuanto alguien
   paga por él, cuenta con su cupo o su valor.
3. **Coberturas entre los que pagan.** "X paga el P % de la cuenta de Y" mueve ese porcentaje de la parte
   de Y (la del paso 1) a X. No se encadenan: si A cubre a B y B cubre a C, B sigue pagando lo de C.

- **Si no cuadra, se dice; no se bloquea.** `unassigned` = total − lo repartido: positivo falta, negativo
  sobra. Pasa cuando los valores fijos no suman la cuenta y nadie paga por cupos, o cuando los ítems no
  suman la factura o alguno no tiene dueño. La pantalla muestra «Repartido X de Y» y el motivo. Los saldos
  se calculan con lo realmente repartido, así el descuadre se ve en un solo sitio.
- **Lo que no aplica se ignora**, no se borra: una cobertura cuyo pagador ya no paga aparece «Sin efecto».
- **Redondeo.** Si nada en la cuenta tiene centavos, se reparte en pesos enteros; el peso que no se puede
  dividir va al mayor residuo.

Ejemplos con prueba (`BillSplitTest`, `DiningTest`): $ 330.000 entre Ana, Beto y Caro y Dani invitado →
$ 110.000 cada uno; si Ana y Beto pagan lo de Dani por mitades, Dani cuenta como un cupo más ($ 82.500):
Ana y Beto $ 123.750, Caro $ 82.500.

### Pagos y saldos

Lo que le toca a cada uno no dice quién puso la plata. Eso son los **pagos** (`dining_payments`), lo único
que se guarda además de las coberturas:

- **Al restaurante** (`to_diner_id` nulo): el abono de la reserva, el resto de la cuenta. Uno por persona
  que pagó. Lo puede hacer cualquiera de la mesa, también alguien marcado «No paga».
- **Entre comensales**: quien le devuelve plata a quien puso de más. No cambia lo que le toca a nadie.

`BillAccounts::compute()` (puro) cruza lo que le toca a cada uno con los pagos:

1. **Saldo** = pagado al restaurante − lo que le toca + lo que entregó a otros − lo que recibió.
   Positivo: le deben. Negativo: debe. Cero: a paz y salvo.
2. **Quién le paga a quién.** Deudores contra acreedores, de mayor a menor (en empate, el orden de la
   mesa). Lo que aún se le debe al restaurante es un acreedor más, el último: primero se le devuelve a
   quien puso plata de más y el resto va al restaurante. Así cada peso pendiente tiene destino.
3. **Pago de más.** Si los pagos al restaurante superan la cuenta, se avisa en vez de bloquear: puede ser
   un error de digitación o una propina que falta subir.

Ejemplo (`DiningTest`, `BillAccountsTest`): $ 330.000, Ana, Beto y Caro a $ 110.000. Ana abona $ 100.000
de reserva y Beto paga los $ 230.000 restantes → Ana debe $ 10.000, a Beto le deben $ 120.000, Caro debe
$ 110.000; sugerido: Caro → Beto $ 110.000 y Ana → Beto $ 10.000. Caro le devuelve a Beto → queda solo
Ana → Beto $ 10.000.

**Una persona paga por otras** (`dining_diners.paid_by_id`, `PayerLinks`). Quien paga trata con el restaurante
y con los demás por la suma de los saldos; el enlazado arregla solo con él. No cambia lo que le toca a nadie ni
su saldo. Ejemplo: $ 400.000, Nicolás y Diana de a un cupo y Carol con dos; Nicolás paga por Diana → Nicolás →
restaurante $ 200.000, Carol → restaurante $ 200.000, Diana → Nicolás $ 100.000. No es una **cobertura**: cubrir
es invitar (a la persona le tocan $ 0); enlazar es adelantar la plata. Solo entre comensales que pagan, sin
cadenas; si uno deja de pagar, el enlace aparece «Sin efecto».

Un comensal con pagos no se puede quitar de la cuenta (`RESTRICT`; `EditBill` lo dice antes de guardar):
hay que quitar primero sus pagos o dejarlo con «Paga» apagado. Al borrar una cuenta, el modelo borra
primero sus pagos.

### Pantallas

- **Crear / Datos de la cuenta**: tipo de cuenta, valor, propina (el botón de la casilla pone el 10 %) y
  los comensales: nombre, «Paga» y, en Americano, «Cómo paga» (por cupos o valor fijo). Una cuenta
  Americano abre el reparto al guardar. Una por ítems abre «Ítems de la factura» (primera pestaña de
  «Datos de la cuenta»): descripción, valor, de quién es (uno o varios) o «común».
- **Reparto** (`BillSplitPage`):
  - totales: a repartir, valor de un cupo, «Repartido X de Y» (en rojo y con aviso si no cuadra), pagado
    al restaurante y lo que falta pagarle;
  - **Cuentas de cada uno**: lo que le toca y de dónde sale (su cupo, su valor fijo o sus ítems y lo
    común; lo que cubre, lo que le cubren), lo que ya puso y su saldo («Debe», «Le deben», «A paz y
    salvo»). Cada fila tiene «Editar» (nombre, si paga y cómo) y, si no paga, «Quién paga su cuenta»;
  - en una cuenta por ítems, la factura con el dueño de cada línea;
  - **Pagos**: la lista de movimientos con «Quitar», y los botones «Pago al restaurante» (propone lo que
    falta) y «Pago entre comensales»;
  - **Quién le paga a quién**: cada línea con «Registrar pago», que abre el formulario ya lleno;
  - **Quién paga por quién**: los enlaces, con «Enlazar» (quién paga y por quiénes) y «Quitar»;
  - **Quién cubre a quién** y el texto para copiar al chat del grupo, que con pagos incluye cómo queda
    cada uno y lo pendiente.
- El reparto se comparte copiando el texto. Un comensal ve su saldo en el enlace general de su persona (ver "Cruces").

## Presupuesto

Reemplaza el Excel del presupuesto mensual del hogar: qué se espera gastar en un mes, qué se gastó de verdad
y cómo queda cada persona.

### Modelo de datos

```mermaid
erDiagram
  budget_people {
    string name "único"
    string access_token "nullable, único; enlace personal"
    int sort_order
  }
  budget_members {
    string name "único"
    bool is_active "apagado, no sale en gastos nuevos"
    int sort_order
  }
  budget_expense_member {
    bigint expense_id FK
    bigint member_id FK
  }
  budget_proposals {
    bigint person_id FK "quién lo envió: sale del enlace"
    date spent_on
    char period
    string description
    bigint category_id FK "nullable"
    decimal amount
    json member_ids "nullable"
    string status "pending | approved | rejected (ProposalStatus)"
    string review_note "nullable"
    bigint expense_id FK "nullable; el gasto en que quedó"
    string nonce "único"
  }
  budget_incomes {
    bigint person_id FK
    string description "Contrato, Arriendo…"
    decimal amount "en su moneda"
    char currency "COP por defecto; USD, EUR"
    decimal exchange_rate "pesos por 1 de la moneda; 1 en pesos"
    decimal base_amount "amount x exchange_rate; lo calcula el modelo"
    int sort_order
  }
  budget_categories {
    string name "único; las palabras del usuario (Hogar, Mia…)"
    int sort_order
  }
  budget_items {
    string description
    decimal units "veces al mes"
    decimal unit_amount
    decimal amount "units x unit_amount; lo calcula el modelo"
    string kind "fixed | variable | provision | savings (ItemKind)"
    bigint person_id FK "nullable; null = de todos (Ambos)"
    bigint category_id FK
    bool is_active "apagado, no cuenta en el presupuesto"
    int sort_order
  }
  budget_expenses {
    date spent_on
    char period "2026-06: el mes al que se carga"
    string description
    bigint category_id FK
    decimal amount
    string kind "ItemKind"
    bigint person_id FK "nullable; null = de todos"
    bigint budget_item_id FK "nullable; el ítem que paga"
    text notes "nullable"
  }
  budget_people ||--o{ budget_incomes : ""
  budget_people ||--o{ budget_items : ""
  budget_people ||--o{ budget_expenses : ""
  budget_categories ||--o{ budget_items : ""
  budget_categories ||--o{ budget_expenses : ""
  budget_items ||--o{ budget_expenses : "budget_item_id"
  budget_expenses ||--o{ budget_expense_member : ""
  budget_members ||--o{ budget_expense_member : ""
  budget_people ||--o{ budget_proposals : "quién lo envió"
```

- **Un solo presupuesto.** Los ítems valen para todos los meses, como la hoja «Presupuesto» del Excel. Cambiar
  un ítem cambia también la comparación de los meses pasados; para sacar uno sin perder su historia se apaga
  (`is_active`).
- **El mes es una etiqueta.** `period` se elige en cada gasto y no sale de la fecha: en el Excel la hoja de
  junio empieza el 25 de mayo, con la quincena. Un gasto nuevo propone el mes más reciente en uso, o el del
  calendario si es posterior (`Period::default()`): el primer gasto del "mes siguiente" se cambia a mano y
  los demás lo siguen.
- **Dueño.** Una persona, o nadie en particular (`person_id` nulo), que se muestra como «Ambos» con dos
  personas y «Todos» con otra cantidad. En los formularios es la opción 0 (`OwnerField`); los modelos la
  guardan como nulo. Lo compartido se divide entre las personas **por partes iguales**.
- **Categorías y personas son filas**, no enums: son palabras del usuario. El tipo de gasto sí es un enum.
- **Ingresos.** Una persona tiene uno o varios (`budget_incomes`): un contrato, un arriendo. Cada uno en su
  moneda y con su tasa a pesos, escrita a mano. El ingreso de la persona es la suma de los `base_amount`
  (`Person::incomeCents()`); el presupuesto y los gastos siguen en pesos. Hay **una sola tasa** por ingreso,
  no una por mes: cambiarla cambia el ingreso de todos los meses, también los pasados.
- **Ahorro** es un tipo más (`ItemKind::Savings`): se ve aparte en «Por tipo», pero un aporte al ahorro
  cuenta en «Gastado» y en el balance de cada persona como cualquier línea.
- **Borrado.** Una categoría o persona en uso no se puede borrar (`RESTRICT`; el panel no ofrece el botón).
  Borrar un ítem conserva sus gastos, ya sin ítem (`nullOnDelete`).

### Cálculo del mes

`MonthReport::compute()` recibe personas, categorías, los ítems activos y los gastos de un mes, y devuelve
totales, el cruce por categoría, por tipo y por dueño, el estado de cada ítem y el balance de cada persona.

- Todo son sumas sobre las mismas dos listas, así que los tres cruces suman siempre el mismo presupuesto y
  el mismo gasto (hay prueba). El Excel no lo garantizaba: sus fórmulas dejaban categorías y provisiones por
  fuera de algunos totales.
- **Pagado / pendiente.** Un ítem queda pagado en un mes cuando un gasto de ese mes apunta a él (la regla
  del Excel, pero por enlace y no por nombre). Un ítem de varias unidades muestra cuántas van («1 de 2»).
- **Balance por persona.** Ingreso − lo propio − su parte de lo compartido, dos veces: con el presupuesto
  («le queda según el presupuesto») y con lo gastado («según lo gastado»).
- Lo gastado sin ítem se informa aparte; no es un error.

### Pantallas

- **Resumen del mes** (`MonthPage`, `/presupuesto`): totales; barra de gastado contra presupuesto por
  categoría (en rojo si se pasa); los ítems con los pendientes primero y «Registrar», que abre el gasto ya
  lleno con ese ítem; balance por persona; por dueño y por tipo. Flechas al mes anterior y al siguiente.
- **Gastos**: tabla filtrada por mes (abre en el mes en curso) con su total. En el formulario, elegir el
  ítem del presupuesto llena categoría, tipo y dueño.
- **Presupuesto mensual**: los ítems, con unidades × valor, total, y un interruptor «Activo». Se ordenan
  arrastrando.
- **Categorías**, **Familiares** y **Personas e ingresos**: tablas cortas. Una persona se edita con la lista de sus
  ingresos; la tasa es un campo de dinero (`4.000` es cuatro mil), no un número plano.

### Familiares: quiénes estaban

- `budget_members` es la lista de la familia (nombre, activo, orden); `budget_expense_member` dice quiénes
  estaban en cada gasto. **No son `budget_people`**: no tienen ingreso ni presupuesto, y no entran en el
  reparto de lo compartido.
- En el formulario de un gasto es una lista de casillas (`member_ids`), que no es una columna: la guarda
  `Expense::record()`, el único camino para crear o editar un gasto desde un formulario (lista de gastos,
  resumen del mes y aprobación).
- `MemberShares::compute()` divide cada gasto **en partes iguales** entre los marcados
  (`Allocation::byWeight()`; el centavo indivisible va al primero de la lista) y deja aparte lo que no
  tiene a nadie. El resumen lo muestra en «Por familiar». Lo marcado + lo sin marcar = lo gastado.
- Un familiar con gastos no se borra (`RESTRICT`): se apaga, y deja de salir en gastos nuevos.

### Enlace personal y gastos por aprobar

- Cada persona del hogar puede tener un enlace (`budget_people.access_token`, 40 caracteres), que el dueño
  crea, cambia o apaga en «Personas e ingresos». `/h/{token}` muestra el mismo resumen del mes que el panel
  (ingresos y balances incluidos), la lista de gastos del mes **sin notas**, y un formulario.
- Lo que se envía por el formulario es una fila de `budget_proposals`, nunca un gasto. Quién lo envía sale
  del token; el monto se lee con `Money::parseLocal()`; un `nonce` evita el doble envío; hay tope de
  pendientes por persona (`Proposal::MAX_PENDING`).
- El dueño lo ve en «Por aprobar» (con contador en el menú). **Aprobar** abre el formulario de gasto ya
  lleno (dueño «de todos», tipo Variable, el mes en uso) para completarlo; al guardar, `Proposal::approve()`
  crea el gasto y la propuesta recuerda cuál fue. **No aprobar** guarda un motivo opcional que el remitente
  ve en su enlace. Mientras espera, el remitente puede retirarlo.

### Importar desde Excel

No se sube el archivo: se **copian las filas en Excel y se pegan** en «Importar» (gastos o presupuesto). Así no
hace falta ninguna librería ni guardar archivos en el servidor.

- Columnas, en el orden de las hojas del Excel. Presupuesto: Descripción, Unidades, Valor unidad, Total, Tipo,
  Dueño, Categoría. Gastos: Fecha, Descripción, Categoría, Monto, Tipo, Dueño, Ítem del presupuesto; todos
  los gastos pegados van al mes que se elija en el formulario.
- `PasteImport` (puro) lee: salta el encabezado, la fila de total y una primera columna vacía; montos con
  `Money::parseLocal()`; fechas con el día primero (`25/05/2026`). Una fecha sin año (`25/05`, como las
  muestra el Excel) toma el año que la deja más cerca del mes elegido. `Importer` guarda en una transacción y crea
  las categorías y personas que no existan; el ítem de un gasto se busca por su descripción.
- **Todo o nada**: si una fila no se entiende, no se importa ninguna y el formulario dice cuáles y por qué.
- Pegar dos veces duplica: no hay forma segura de reconocer un gasto repetido.

## Cruces

Salda varios eventos (viajes, eventos y cuentas de restaurante) a la vez: los saldos de cada persona se suman
entre todos y cada quien hace, si se puede, una sola transferencia a una sola persona.

### Quién es quién

`people` es una sola lista para toda la app. `trip_participants.person_id` y `dining_diners.person_id` dicen quién es cada
uno; en los formularios solo se elige de la lista y nadie está dos veces en un evento. El `name` de cada fila es una
copia del de la persona: la pone el modelo al guardar, y al renombrar a la persona cambia en todos sus eventos. Una
persona que está en un evento no se puede borrar (`RESTRICT`).

Lo creado antes de la lista tiene `person_id` nulo y sigue funcionando; se une en `/cruces/participantes`, a mano o con
«Mapear por nombre» (sin distinguir tildes ni mayúsculas). No lo hace la migración, porque el mismo nombre no prueba
que sea la misma persona. En el fondo común, `person_id` es quien guarda la plata: se pone ahí mismo, nunca solo.

### Cómo se hablan los módulos

`EventSource` es lo que un módulo con eventos ofrece: sus saldos (`EventAccount`), escribir los pagos que dejan un
evento en ceros y quitarlos. `GeneralAccounts` es lo que un módulo puede preguntar: la cuenta general de un
participante y si un evento está en un cruce abierto. `AppServiceProvider` conecta las clases.

### Un cruce

1. **Qué entra:** eventos que no estén en ceros, en la misma moneda y que no estén en otro cruce abierto. Una cuenta de
   restaurante entra cuando cuadra y el restaurante ya está pago: antes, parte de la deuda es con el restaurante.
2. **Abierto:** no cambia nada en los eventos. Los saldos se leen de ellos en cada carga, así que un gasto nuevo
   mueve el cruce. Si un participante con saldo no está mapeado, no se sugiere ningún pago hasta resolverlo.
3. **Quién le paga a quién** (`CrossingPlan`): quien tiene una elección (`crossing_choices`) le da a esa persona todo lo que
   debe, y si es de más ella pasa el resto. Los demás, de mayor a menor deuda, le pagan a quien le deban el valor
   más cercano que alcance; solo si a nadie le deben tanto se parte la deuda.
4. **Pagos:** la plata real se registra en `crossing_payments`, y pesa en la cuenta general desde ese momento.
5. **Cierre:** con el último pago (o con un botón, si los saldos se cancelan solos) cada evento recibe los pagos de su
   propia liquidación, marcados con `crossing_id`, y queda en ceros con la fecha del último pago. No se pueden
   editar ni borrar desde el evento. «Reabrir» los quita todos y conserva los pagos del cruce; los ajustes a mano
   de un viaje que se gastaron al cerrar no vuelven.
6. **Cerrado:** muestra lo que se saldó, leído de esos pagos: lo que pase después en un evento no lo cambia.

«Una persona paga por otras» no se aplica en un cruce: cada quien responde por su propio saldo. Si uno va a poner la
plata de otro, se dice con «Cambiar a quién».

### Enlaces

- `/p/{token}` agrega «Tu cuenta general»: el total, a quién le paga en los cruces abiertos y su saldo en los otros
  eventos. Solo sale si ese participante está mapeado. Mientras el viaje esté en un cruce, sus líneas no ofrecen
  «Registrar un pago»: se registra en la cuenta general, para que nadie pague dos veces.
- `/g/{token}` (`people.access_token`) es lo mismo para una persona, con todos sus eventos, y sirve para quien
  solo ha estado en restaurantes. Mismas reglas de los demás enlaces.

### Pagos enviados desde un enlace

- Cada línea que la persona debe pagar, de un cruce o de un evento que no está en ninguno, tiene «Registrar un pago»: valor,
  fecha, nota y comprobante. El formulario solo nombra la línea; el servidor la busca entre las que esa persona debe hoy.
- Lo enviado **no cambia ninguna cuenta**. El de un viaje entra a `trip_proposals` (pestaña «Por aprobar»); el de un
  restaurante o un cruce, a `payment_proposals`, y se aprueba o rechaza en la página de esa cuenta o cruce («Pagos por
  aprobar»). El menú muestra cuántos hay. Al aprobar se crea el pago real; si era el último de un cruce, el cruce cierra.
- Un solo aviso pendiente por línea. Quien lo envió puede retirarlo, y si se rechaza ve el motivo.
- **Comprobante** (opcional; JPG, PNG, WebP o PDF, 10 MB): se guarda en `storage/app/private/receipts` con un nombre al azar y
  pasa del aviso al pago (`receipt`). Quien recibe lo ve desde que está por aprobar; los demás del viaje, nunca. Se borra al
  retirar el aviso; si se borra el pago o el evento, el archivo queda en el disco pero ningún enlace lo entrega.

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
  con `./deploy.sh admin`. Los seeders no corren en producción.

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
- **Restaurante: un invitado solo tiene parte cuando alguien en particular paga por él** (o cuando la
  cuenta es por ítems). Sin eso, la cuenta se divide entre los que pagan: el caso común no pide ningún dato
  de más. Quién paga por quién es siempre una cobertura, sea el otro invitado o no.
- **Restaurante: una cuenta que no cuadra se guarda y se avisa.** En la mesa los valores se van escribiendo
  de a uno; bloquear hasta que sumen obligaría a hacer la cuenta por fuera, que es justo lo que la app evita.
- **Presupuesto: un solo presupuesto y el mes como etiqueta**, igual que el Excel que reemplaza. Un
  presupuesto por mes y un día de corte configurable quedaron por fuera hasta que hagan falta.
- **Importar pegando**, no subiendo el `.xlsx`: sin librerías, sin archivos en el servidor, y sirve para
  cualquier hoja que tenga esas columnas.
- **Un reparto, un solo algoritmo.** `Allocation::byWeight()` vive en `app/Support/` y lo usan los tres
  módulos; `Settlement::allocate()` solo delega.
- **Los campos de dinero muestran una cosa y entregan otra.** `MoneyInput` tiene en el navegador el valor
  como se escribe aquí (`1.087.556,25`, con la máscara `$money` de Alpine que trae Livewire) y
  `MoneyStateCast` le da al formulario el decimal plano, pasando por centavos enteros. Así las reglas, los
  campos en vivo y el guardado no cambiaron. Tres dígitos después de un punto son miles
  (`Money::parseLocal()`), igual que en las páginas públicas.
- **Cruces: los eventos quedan en ceros cuando todos pagan**, no al crear el cruce, y nadie hace de puente: cada
  quien le paga directo a alguien a quien le deben.
- **MariaDB en local**, no MySQL, para igualar al hosting. **Zona horaria `America/Bogota`** (Colombia no
  tiene horario de verano): fechas guardadas en hora local.
