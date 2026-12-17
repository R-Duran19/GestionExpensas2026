<?php

namespace App\Livewire\Periodos;

use App\Models\PeriodoExpensa;
use App\Models\Expensa;
use App\Services\ExpensaService;
use App\Services\PeriodoService;
use Livewire\Component;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\Log;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

class CalcularExpensas extends Component
{

    use AuthorizesRequests;
    public $periodoId;
    public $mostrarConfirmacion = false;
    public $modo = 'todas'; // 'todas' o 'individual'
    public $unidadIdSeleccionada = null;
    public $calculando = false;
    public $resultados = null;

    // === [PROGRESO] Cálculo por lotes con barra en vivo ===
    // El cálculo total de ~331 unidades tarda varios minutos en una sola
    // petición (sin feedback y expirando). Se procesa en LOTES de 25: cada
    // tick del wire:poll procesa un lote y actualiza la barra en vivo.
    public array $unidadIdsPendientes = [];
    public int $progresoTotal = 0;
    public int $progresoProcesadas = 0;
    public int $progresoExitosas = 0;
    public array $erroresAcumulados = [];
    public array $detallesAcumulados = [];
    public string $operacionActual = 'calculo'; // 'calculo' | 'recalculo'

    const TAMANO_LOTE = 25;

    protected ExpensaService $expensaService;
    protected PeriodoService $periodoService;

    public function boot(ExpensaService $expensaService, PeriodoService $periodoService)
    {
        $this->expensaService = $expensaService;
        $this->periodoService = $periodoService;
    }

    public function mount(int $periodoId)
    {
        $this->periodoId = $periodoId;
    }

    /**
     * Validar período antes de calcular
     */
    #[Computed]
    public function validacion()
    {
        return $this->expensaService->validarPeriodoCompleto($this->periodoId);
    }

    /**
     * Verificar si ya hay expensas calculadas
     */
    #[Computed]
    public function expensasExistentes()
    {
        return Expensa::where('periodo_id', $this->periodoId)->count();
    }

    /**
     * Mostrar confirmación
     */
    public function confirmarCalculo()
    {
        $this->mostrarConfirmacion = true;
    }

    /**
     * Cancelar cálculo
     */
    public function cancelarCalculo()
    {
        $this->mostrarConfirmacion = false;
        $this->resultados = null;
    }

    /**
     * Ejecutar cálculo de expensas
     */
    public function calcularExpensas()
    {
        $this->authorize('create', \App\Models\Expensa::class);

        // Cálculo individual: una unidad, rápido, flujo directo
        if ($this->modo === 'individual') {
            $this->calcularIndividual();
            return;
        }

        try {
            // Preparar: validar período y factores, listar unidades
            $this->unidadIdsPendientes = $this->expensaService->prepararCalculoExpensas($this->periodoId);

            // Guard: sin unidades activas no hay nada que procesar (evita
            // un modal trabado en 0% esperando el poll)
            if (empty($this->unidadIdsPendientes)) {
                $this->dispatch('alerta',
                    tipo: 'warning',
                    titulo: 'Nada que calcular',
                    mensaje: 'No hay unidades activas para calcular.',
                );
                return;
            }

            $this->iniciarProgreso('calculo');
            // [UX] Modal instantáneo: el wire:poll procesa los lotes (~500ms)
        } catch (\Exception $e) {
            $this->calculando = false;
            Log::error('Error preparando cálculo de expensas', [
                'periodo_id' => $this->periodoId,
                'error' => $e->getMessage(),
            ]);
            $this->dispatch('alerta',
                tipo: 'error',
                titulo: 'Error al calcular',
                mensaje: $e->getMessage(),
            );
        }
    }

    /**
     * Recalcular expensas (eliminar y crear nuevamente) por lotes
     */
    public function recalcularExpensas()
    {
        $this->authorize('recalcular', \App\Models\Expensa::class);

        try {
            $this->unidadIdsPendientes = $this->expensaService->prepararRecalculoExpensas($this->periodoId);

            // Guard: sin unidades activas no hay nada que procesar
            if (empty($this->unidadIdsPendientes)) {
                $this->dispatch('alerta',
                    tipo: 'warning',
                    titulo: 'Nada que recalcular',
                    mensaje: 'No hay unidades activas para recalcular.',
                );
                return;
            }

            $this->iniciarProgreso('recalculo');
            // [UX] Modal instantáneo: el wire:poll procesa los lotes (~500ms)
        } catch (\Exception $e) {
            $this->calculando = false;
            Log::error('Error preparando recálculo de expensas', [
                'periodo_id' => $this->periodoId,
                'error' => $e->getMessage(),
            ]);
            $this->dispatch('alerta',
                tipo: 'error',
                titulo: 'Error al recalcular',
                mensaje: $e->getMessage(),
            );
        }
    }

    /**
     * [PROGRESO] Estado inicial común del cálculo por lotes
     */
    protected function iniciarProgreso(string $operacion): void
    {
        $this->operacionActual = $operacion;
        $this->progresoTotal = count($this->unidadIdsPendientes);
        $this->progresoProcesadas = 0;
        $this->progresoExitosas = 0;
        $this->erroresAcumulados = [];
        $this->detallesAcumulados = [];
        $this->resultados = null;
        $this->mostrarConfirmacion = false;
        $this->calculando = true;
    }

    /**
     * [FASE 3 — SET-BASED] Procesar el cálculo (invocado por wire:poll
     * mientras calculando). Una sola pasada SQL para todas las unidades.
     */
    public function procesarSiguienteLote(): void
    {
        if (!$this->calculando) {
            return;
        }

        try {
            $resultado = $this->expensaService->generarExpensasSetBased($this->periodoId);
            $this->progresoExitosas = $resultado['exitosas'];
            $this->erroresAcumulados = $resultado['errores'];
        } catch (\Exception $e) {
            Log::error('Cálculo set-based falló', [
                'periodo_id' => $this->periodoId,
                'error' => $e->getMessage(),
            ]);
            $this->erroresAcumulados[] = [
                'unidad' => 'Cálculo',
                'error' => $e->getMessage(),
            ];
        }

        $this->progresoProcesadas = $this->progresoTotal;
        $this->unidadIdsPendientes = [];
        $this->finalizarCalculo();
    }

    /**
     * [PROGRESO] Fin del cálculo: armar resultados y notificar
     */
    protected function finalizarCalculo(): void
    {
        $this->calculando = false;

        app(\App\Services\ReporteService::class)->invalidarCacheReportes();

        $esRecalculo = $this->operacionActual === 'recalculo';

        $this->resultados = [
            'tipo' => $esRecalculo ? 'recalculo' : 'todas',
            'exitosas' => $this->progresoExitosas,
            'errores' => $this->erroresAcumulados,
            'detalles' => array_slice($this->detallesAcumulados, 0, 10),
        ];

        Log::info($esRecalculo ? 'Expensas recalculadas' : 'Expensas calculadas', [
            'periodo_id' => $this->periodoId,
            'usuario' => auth()->user()?->id,
            'exitosas' => $this->progresoExitosas,
            'errores' => count($this->erroresAcumulados),
        ]);

        $this->dispatch('expensas-calculadas');

        $mensaje = ($esRecalculo ? 'Se recalcularon ' : 'Se calcularon ')
            . $this->progresoExitosas . ' expensas correctamente';

        if (count($this->erroresAcumulados) > 0) {
            $mensaje .= ' (' . count($this->erroresAcumulados) . ' unidad(es) con error)';
        }

        $this->dispatch('alerta',
            tipo: count($this->erroresAcumulados) > 0 ? 'warning' : 'success',
            titulo: $esRecalculo ? 'Expensas recalculadas' : 'Expensas calculadas',
            mensaje: $mensaje,
        );
    }

    /**
     * Cálculo individual (una unidad, flujo directo sin lotes)
     */
    protected function calcularIndividual(): void
    {
        $this->calculando = true;

        try {
            // Validar período
            $validacion = $this->expensaService->validarPeriodoCompleto($this->periodoId);

            if (!$validacion['valido']) {
                throw new \Exception(implode('. ', $validacion['errores']));
            }

            if (!$this->unidadIdSeleccionada) {
                throw new \Exception('Debe seleccionar una unidad para el cálculo individual');
            }

            $unidad = \App\Models\Unidad::findOrFail($this->unidadIdSeleccionada);
            $expensa = $this->expensaService->generarExpensaUnidad(
                $this->periodoId,
                $unidad
            );

            $this->resultados = [
                'tipo' => 'individual',
                'unidad' => $unidad->nombre_completo,
                'monto_total' => $expensa->monto_total,
            ];

            $this->dispatch('expensas-calculadas');

            $this->dispatch('alerta',
                tipo: 'success',
                titulo: 'Expensa calculada',
                mensaje: "Expensa de {$this->resultados['unidad']} calculada: {$this->resultados['monto_total']} Bs",
            );

            $this->mostrarConfirmacion = false;
        } catch (\Exception $e) {
            Log::error('Error calculando expensa individual', [
                'periodo_id' => $this->periodoId,
                'error' => $e->getMessage(),
            ]);

            $this->dispatch('alerta',
                tipo: 'error',
                titulo: 'Error al calcular',
                mensaje: $e->getMessage(),
            );
        } finally {
            $this->calculando = false;
        }
    }

    public function render()
    {
        $periodo = PeriodoExpensa::findOrFail($this->periodoId);

        return view('livewire.periodos.calcular-expensas', [
            'periodo' => $periodo,
        ])->layout('layouts.app');
    }
}
