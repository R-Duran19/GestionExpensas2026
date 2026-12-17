# Plan de Optimización de Rendimiento — GestionExpensas2026

> Creado: 2026-12-17 · Estado: **EN PROGRESO**
> Orden acordado: **1 → 2 → 3 → 5 → 6 → 4**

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

## Punto 5 — Verificar opcache + optimize en producción ⬜

**Checklist:**
- [ ] `php -i` del contenedor: `opcache.enable=1`, `validate_timestamps=0`,
      `memory_consumption>=128`
- [ ] Entrypoint ejecuta `php artisan optimize` (config:cache + route:cache +
      view:cache) — verificar que view:cache no cachea blades viejos tras
      rebuild (el rebuild copia el código nuevo ANTES del optimize del
      entrypoint, OK)
- [ ] `APP_DEBUG=false` y `LOG_LEVEL` adecuado en producción

**Archivos:** `Dockerfile`, `docker/entrypoint.sh` (o equivalente).

## Punto 6 — Generación set-based (Fase 3) ⬜

**Objetivo:** 329 unidades en <5s (vs ~30s actuales).

**Diseño:**
1. INSERT ... SELECT crea las expensas base de TODAS las unidades activas
   sin expensa en el período (m² × `factor_prorrateo`; agua = consumo ×
   factor según categoría, LEFT JOIN lecturas) — 1 query.
2. UPDATE ... JOIN recalcula montos de expensas YA existentes, con
   pendientes recomputados desde `ingreso_detalles` (agregado LEFT JOIN) —
   1-2 queries.
3. El flujo unitario completo (`generarExpensaUnidad`) SOLO para unidades
   con saldos a favor disponibles > 0 (minoría): consumo de saldos contra
   deuda histórica + pago automático de la nueva expensa.
4. Paridad garantizada por tests: mismos datos por ambos caminos => filas
   idénticas (tests `ExpensaLotesTest` extendidos).

**Riesgo:** ALTO — toca la lógica de negocio. No desplegar sin tests de
paridad verdes + smoke test en producción con un período de prueba.

**Archivos:** `app/Services/ExpensaService.php`, tests.

## Punto 4 — Reducir payloads de Livewire ⬜

**Problema:** arrays públicos enormes (`IngresoForm::$deudasPendientes`,
cientos de filas × 12 campos) se serializan en CADA petición/respuesta
(payloads de cientos de KB → cada click viaja lento).

**Solución:** atributo `#[Session]` de Livewire v3 (disponible en esta
versión: `vendor/livewire/livewire/src/Attributes/Session.php`) sobre los
arrays grandes — viven en sesión server-side, las bindings `wire:model`
siguen funcionando, el payload viaja liviano.

**Riesgo:** medio — estado entre pestañas compartido vía sesión; revisar
que `IngresoForm` no dependa de dos instancias simultáneas.

**Archivos:** `app/Livewire/Caja/Ingresos/IngresoForm.php` (primero),
evaluar otros tras medir.

---

## No planeado (fuera de alcance actual)

- SPA/islas Vue para páginas muy interactivas (Wayfinder ya está en el
  stack) — decisión arquitectónica mayor, no agendada.
- Colas/async para el cálculo (el modal en vivo resolvió la UX; async
  complicaría el feedback).
