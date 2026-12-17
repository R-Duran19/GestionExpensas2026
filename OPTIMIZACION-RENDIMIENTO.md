# Plan de Optimización de Rendimiento — GestionExpensas2026

> Creado: 2026-12-17 · Estado: **PUNTOS 1, 2, 3, 5 Y 6 COMPLETADOS — PENDIENTE DEPLOY · PUNTO 4 PENDIENTE**
> Orden acordado: **1 → 2 → 3 → 5 → 6 → 4** · ⚠️ Los puntos 5 y 6 están en LOCAL, sin deployar (freeze de producción por presentación)

## Contexto

- Generación/recálculo de expensas: **~30s para 329 unidades** (aceptado por el
  cliente; optimización posterior puede bajarlo a <5s).
- "Algunos botones tardan en reaccionar": mezcla de arquitectura Livewire
  (round-trip al VPS por cada acción, ~200-300ms de latencia de red de piso) +
  problemas concretos del código listados abajo.

## Estado de avances previos (ya desplegados)

| Trabajo | Resultado |
|---|---|
| Cálculo por lotes (25 unid.) + modal de progreso en vivo | 30s visibles y sin expiración de petición |
| Optimización SQL de `ExpensaService` (deuda histórica 1 query agregada, memo período/lecturas, log liviano) | ~20 → 8.1 queries/unidad, ~3x más rápido (11.7ms/unidad en bench) |
| Modal instantáneo (sin primer lote síncrono) | El progreso aparece al instante |

---

## Punto 1 — Doble instancia de Alpine ✅

**Problema:** `resources/js/app.js` importa `alpinejs` de npm y llama
`Alpine.start()`. Además, Livewire auto-inyecta `livewire.js`, que SIEMPRE
sobrescribe `window.Alpine` con su instancia bundled y arranca la suya
(la advertencia "Detected multiple instances of Alpine running" sale de ahí).
Dos instancias escaneando/morphing el mismo DOM → clicks que no responden al
primer intento, carreras de morph, sensación de lentitud global.

**Solución:** app.js deja de arrancar Alpine propio. El plugin `collapse` se
registra en el evento `alpine:init` de la instancia de Livewire (única).

**Archivos:** `resources/js/app.js`.

**Riesgo:** bajo — no se re-bundla Livewire (el experimento de 2026-10-29 que
rompió los `wire:` NO se repite: no se importa `livewire.esm`).

## Punto 2 — Debounce en búsquedas ✅

**Problema:** `wire:model.live` en buscadores dispara una petición por tecla.

**Solución:** `.debounce.300ms` en inputs de búsqueda
(`ExpensaList::$search`, `IngresoForm::$busqueda`, demás filtros live de
texto). Los selects/filtros discretos no requieren cambio.

**Archivos:** blades de `ExpensaList`, `IngresoForm`, otros inputs live de texto.

## Punto 3 — Cachear estadísticas de ExpensaList ✅

**Problema:** `#[Computed] estadisticas()` ejecuta varias queries de agregado
en CADA render (cada filtro/acción/poll).

**Solución:** `Cache::remember("expensas.stats.{periodoId}", 120s, ...)`.
Invalidación explícita al generar/recalcular/cerrar/reabrir período y al
pagar (acciones de la misma página); para pagos desde otros componentes el
staleness máximo es 2 minutos.

**Archivos:** `app/Livewire/Expensas/ExpensaList.php`.

## Punto 5 — Verificar opcache + optimize en producción ✅ VERIFICADO (sin cambios)

**Resultado del chequeo en el contenedor (2026-12-17):**
- [x] `opcache.enable=On`, `validate_timestamps=Off`, `memory_consumption=256`,
      `max_accelerated_files=20000` — óptimo
- [x] Config/Routes/Views **CACHED** (el entrypoint ejecuta `artisan optimize`)
- [x] `APP_DEBUG=false`
- No se requirió ningún cambio; se mantiene como verificación periódica.

## Punto 6 — Generación set-based (Fase 3) ✅ COMPLETADO EN LOCAL (sin deploy)

**Resultado medido (329 unidades, 12 meses de historia, BD local):**

| Camino | Tiempo | Queries |
|---|---|---|
| Por lotes (25) | 4659 ms | 2648 |
| **Set-based** | **315 ms** | **10** |

**14.8x más rápido · Paridad de filas IDÉNTICA verificada por test.**

**Implementación (`ExpensaService::generarExpensasSetBased`):**
1. INSERT ... SELECT: expensa base de unidades activas sin expensa
   (factor de prorrateo vigente por categoría resuelto en SQL con COALESCE +
   fallback 2.1/3.5; agua = consumo × factor del período).
2. UPDATE ... JOIN para expensas existentes (montos solo de unidades activas)
   + pendientes recomputados desde `ingreso_detalles` en un agregado.
3. Flujo unitario completo solo para unidades con saldo a favor disponible
   (consumo + pago automático de la nueva expensa).
4. Conteo honesto de exitosas: unidades activas con expensa tras el proceso.

**Integración:** `procesarSiguienteLote()` de `ExpensaList` y
`Periodos\CalcularExpensas` ejecuta la pasada set-based en el primer tick del
poll — el modal muestra el estado y cierra con el total real (~1-2s totales).

**Tests:** 4 nuevos en `ExpensaLotesTest` (paridad filas lotes vs set-based,
agua con/sin lectura, pagos parciales en regeneración, saldos a favor) +
suite completa verde: **132 tests / 379 aserciones**.

## Punto 4 — Reducir payloads de Livewire ⬜ DEFERIDO (hallazgo técnico)

**Hallazgo (2026-12-17):** el atributo `#[Session]` de Livewire v3 en esta
versión (`SupportSession/BaseSession.php`) SOLO persiste la propiedad en
sesión entre recargas completas (`mount` lee / `dehydrate` escribe sesión) —
**NO excluye la propiedad del payload JSON** de cada petición. No sirve para
el objetivo de este punto.

**Problema real (sin resolver):** `IngresoForm::$deudasPendientes` (cientos
de filas × ~12 campos) viaja en el payload de cada interacción del
formulario de pagos.

**Solución real (deferida — refactor medio/alto):** mover la selección de
deudas a un componente cliente (Alpine `x-data` con seed JSON, igual que
hace `PagarExpensas` del portal con `seleccion.distribucion`): el servidor
renderiza las filas, el cliente acumula la selección y solo envía la
distribución final. Elimina el payload del array completo.

**Decisión:** deferido hasta después de la presentación — no se toca el
formulario de pagos sin pruebas exhaustivas de flujo completo (pago,
imputación, saldos).

---

## No planeado (fuera de alcance actual)

- SPA/islas Vue para páginas muy interactivas (Wayfinder ya está en el
  stack) — decisión arquitectónica mayor, no agendada.
- Colas/async para el cálculo (el modal en vivo resolvió la UX; async
  complicaría el feedback).
