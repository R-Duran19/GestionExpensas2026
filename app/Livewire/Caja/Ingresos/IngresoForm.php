<?php

namespace App\Livewire\Caja\Ingresos;

use App\Models\Ingreso;
use App\Models\CategoriaIngreso;
use App\Models\Unidad;
use App\Models\Propietario;
use App\Models\Inquilino;
use App\Models\Expensa;
use App\Models\SaldoAFavor;
use App\Models\PagoQr;
use App\Models\User;
use App\Services\IngresoService;
use App\Services\PagoExpensaService;
use App\Services\QrBanco\PagoQrService;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\Attributes\Validate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

class IngresoForm extends Component
{

    use AuthorizesRequests;
    use WithFileUploads;

    public $ingreso_id = null;
    public $numero_recibo = '';
    public $numero_manual = false;

    #[Validate('required|date')]
    public $fecha = '';

    #[Validate('required|exists:categorias_ingresos,id')]
    public $categoria_ingreso_id = '';

    #[Validate('required|numeric|min:0')]
    public $importe = 0;

    #[Validate('required|in:efectivo,transferencia,qr,otro')]
    public $metodo_pago = 'efectivo';

    #[Validate('nullable|string|max:255')]
    public $descripcion = '';

    // [SEGURIDAD-09 / Fase 1.3] Validar tipo MIME y tamaño al subir comprobante.
    // nullable (no required): pagos en efectivo no requieren comprobante (ver mostrarConfirmacion()).
    #[Validate('nullable|image|mimes:jpg,jpeg,png,webp|max:4096')]
    public $comprobante_foto = null;
    public $comprobante_foto_actual = null;

    #[Validate('nullable|string|max:100')]
    public $referencia_bancaria = '';

    public $unidad_id = null;

    #[Validate('nullable|string')]
    public $observaciones = '';

    // Unidad pre-seleccionada (cuando viene del detalle de unidad)
    public $unidad_preseleccionada_id = null;

    // Para crear categoría rápida
    public $mostrarModalCategoria = false;
    public $nombre_categoria_nueva = '';
    public $color_categoria_nueva = '#10B981';

    // Para confirmación de guardado
    public $mostrarModalConfirmacion = false;

    public $categorias = [];
    public $unidades = [];

    // === SISTEMA DE PAGO DE EXPENSAS ===

    // Constante para categoría de expensas
    const CATEGORIA_EXPENSAS_ID = 1;

    // Estado del formulario
    public $esCategoriaExpensas = false;

    // Búsqueda híbrida (propietario/unidad)
    public $busqueda = '';
    public $resultadosBusqueda = [];
    public $propietarioSeleccionado = null;
    public $unidadesPropietario = [];

    // Deudas encontradas
    public $deudasPendientes = [];
    public $totalDeuda = 0;
    public $saldoFavorDisponible = 0;
    public $saldoFavorGenerado = 0;  // Saldo a favor que se generará con este pago
    public $totalAPagar = 0;

    // Campos del formulario para expensas
    #[Validate('nullable|string')]
    public $nombre_propietario = '';

    // === [CAJA QR] Cobro con QR bancario en oficina ===
    // El admin genera el QR con la distribución elegida; el pagador escanea
    // con su app bancaria y la acreditación es automática (webhook/polling)
    // por el MISMO pipeline idempotente del portal. El ingreso NUNCA se
    // registra manualmente en este flujo.
    //
    // qrModo (opción explícita del admin):
    // - 'generar':  genera el QR bancario y lo verifica en vivo.
    // - 'registrar': el pago YA se hizo por otro QR (genérico/estático):
    //                solo se registra manualmente con comprobante.
    public string $qrModo = 'generar';

    #[Locked]
    public ?int $qrActivoId = null;

    public bool $mostrarModalQr = false;
    public bool $qrPagado = false;
    public ?int $qrIngresoId = null;
    public ?string $qrNumeroRecibo = null;

    /** Banner de re-enganche: QR de caja pendiente cuando el admin se salió. */
    public ?array $qrPendienteBanner = null;

    protected $messages = [
        'categoria_ingreso_id.required' => 'La categoría es obligatoria',
        'categoria_ingreso_id.exists' => 'La categoría seleccionada no es válida',
        'importe.required' => 'El importe es obligatorio',
        'importe.numeric' => 'El importe debe ser un número',
        'importe.min' => 'El importe debe ser mayor a 0',
        'metodo_pago.required' => 'El método de pago es obligatorio',
        'metodo_pago.in' => 'El método de pago seleccionado no es válido',
        'fecha.required' => 'La fecha es obligatoria',
        'fecha.date' => 'La fecha debe ser válida',
    ];

    public function mount($ingreso = null, $unidad = null)
    {
        $this->categorias = CategoriaIngreso::activas()->orderBy('nombre')->get();
        $this->unidades = Unidad::orderByRaw(Unidad::ordenPorTipoUnidadRaw('tipo_unidad'))
            ->orderByRaw(Unidad::ordenPorCodigoRaw('codigo', 'ASC'))
            ->get();
        $this->fecha = now()->format('Y-m-d');

        // Si viene unidad (desde ruta de expensas), pre-seleccionar
        if ($unidad && !$ingreso) {
            $this->unidad_preseleccionada_id = $unidad;
            $this->preseleccionarUnidad($unidad);
        }

        if ($ingreso) {
            // Si viene como string (ID), buscar el modelo
            if (is_string($ingreso) || is_numeric($ingreso)) {
                $ingreso = Ingreso::with(['detalles.expensa.periodo', 'detalles.expensa.unidad'])
                    ->findOrFail($ingreso);
            }

            $this->ingreso_id = $ingreso->id;
            $this->numero_recibo = $ingreso->numero_recibo;
            $this->fecha = $ingreso->fecha->format('Y-m-d');
            $this->categoria_ingreso_id = $ingreso->categoria_ingreso_id;
            $this->importe = $ingreso->importe;
            $this->metodo_pago = $ingreso->metodo_pago;
            $this->descripcion = $ingreso->descripcion;
            $this->comprobante_foto_actual = $ingreso->comprobante_foto;
            $this->referencia_bancaria = $ingreso->referencia_bancaria;
            $this->unidad_id = $ingreso->unidad_id;
            $this->observaciones = $ingreso->observaciones;

            // Si es categoría expensas, cargar detalles para edición
            if ($this->categoria_ingreso_id == self::CATEGORIA_EXPENSAS_ID) {
                $this->esCategoriaExpensas = true;
                $this->cargarDetallesIngresoExpensas($ingreso);
            }
        }

        // [CAJA QR] Re-enganche: si hay un QR de caja pendiente (el admin se
        // salió del formulario mientras esperaba el pago), avisar al volver.
        $this->cargarQrPendienteCaja();
    }

    /**
     * Cargar los detalles del ingreso de expensas para edición
     */
    protected function cargarDetallesIngresoExpensas($ingreso)
    {
        // Obtener el propietario basándose en las unidades de las expensas
        $primerDetalle = $ingreso->detalles->first();
        if ($primerDetalle && $primerDetalle->expensa) {
            $unidad = $primerDetalle->expensa->unidad;
            if ($unidad && $unidad->propietarioActual) {
                $propietario = $unidad->propietarioActual;

                $this->propietarioSeleccionado = $propietario;
                $this->nombre_propietario = $propietario->nombre_completo;
                $this->unidadesPropietario = $propietario->unidadesActuales()->where('activo', true)->get();

                // Cargar deudas del propietario
                $this->cargarDeudasPropietario();

                // Sobrescribir con los detalles del ingreso actual
                $this->restaurarDetallesDesdeIngreso($ingreso);
            }
        }
    }

    /**
     * Restaurar los detalles desde un ingreso existente
     */
    protected function restaurarDetallesDesdeIngreso($ingreso)
    {
        // Primero, desmarcar todas las deudas
        foreach ($this->deudasPendientes as &$periodoData) {
            foreach ($periodoData['expensas'] as &$expensa) {
                $expensa['pagar_expensa'] = false;
                $expensa['pagar_agua'] = false;
                $expensa['monto_expensa'] = 0;
                $expensa['monto_agua'] = 0;
            }
        }

        // Luego, marcar las que están en el ingreso
        foreach ($ingreso->detalles as $detalle) {
            if (!$detalle->expensa) continue;

            $expensaId = $detalle->expensa->id;

            // Buscar la expensa en deudasPendientes
            foreach ($this->deudasPendientes as &$periodoData) {
                foreach ($periodoData['expensas'] as &$expensa) {
                    if ($expensa['expensa_id'] == $expensaId) {
                        // Configurar según el concepto
                        switch ($detalle->concepto) {
                            case 'expensa':
                                $expensa['pagar_expensa'] = true;
                                $expensa['monto_expensa'] = $detalle->monto_expensa_aplicado;
                                break;
                            case 'agua':
                                $expensa['pagar_agua'] = true;
                                $expensa['monto_agua'] = $detalle->monto_agua_aplicado;
                                break;
                            case 'ambos':
                                $expensa['pagar_expensa'] = true;
                                $expensa['pagar_agua'] = true;
                                $expensa['monto_expensa'] = $detalle->monto_expensa_aplicado;
                                $expensa['monto_agua'] = $detalle->monto_agua_aplicado;
                                break;
                        }
                        break 2; // Salir de ambos loops
                    }
                }
            }
        }

        // Recalcular totales
        $this->calcularTotales();
    }

    /**
     * Actualizar estado cuando cambia la categoría
     */
    public function updatedCategoriaIngresoId($value)
    {
        $this->esCategoriaExpensas = ($value == self::CATEGORIA_EXPENSAS_ID);

        if ($this->esCategoriaExpensas) {
            // Limpiar datos cuando se selecciona expensas
            $this->importe = 0;
            $this->unidad_id = null;
            $this->limpiarBusqueda();
        } else {
            // Limpiar datos específicos de expensas
            $this->limpiarBusqueda();
        }
    }

    /**
     * Limpiar búsqueda y selección
     */
    public function limpiarBusqueda()
    {
        $this->busqueda = '';
        $this->resultadosBusqueda = [];
        $this->propietarioSeleccionado = null;
        $this->unidadesPropietario = [];
        $this->deudasPendientes = [];
        $this->totalDeuda = 0;
        $this->saldoFavorDisponible = 0;
        $this->saldoFavorGenerado = 0;
        $this->totalAPagar = 0;
        $this->nombre_propietario = '';
    }

    /**
     * Realizar búsqueda híbrida (propietario, inquilino o unidad)
     * Usa los scopes optimizados de los modelos para búsquedas precisas
     */
    public function buscarDeudas()
    {
        $this->validate(['busqueda' => 'required|string|min:2']);

        $termino = trim($this->busqueda);
        $this->resultadosBusqueda = [];

        // 1. Buscar PROPIETARIOS
        $propietarios = Propietario::buscar($termino)
            ->with(['unidadesActuales' => function($query) {
                $query->where('activo', true);
            }])
            ->limit(10)
            ->get();

        foreach ($propietarios as $propietario) {
            // Obtener unidades ACTUALES del propietario (es_propietario_actual = true)
            // Excluir las que tienen inquilino actual (esas aparecen vía el inquilino)
            $unidadesActivas = $propietario->unidadesActuales()->where('activo', true)->get()
                ->filter(fn($u) => !$u->tieneInquilinoActual());

            if ($unidadesActivas->count() > 0) {
                $this->resultadosBusqueda[] = [
                    'tipo' => 'propietario',
                    'id' => $propietario->id,
                    'nombre' => $propietario->nombre_completo,
                    'ci' => $propietario->ci,
                    'unidades' => $unidadesActivas->map(fn($u) => [
                        'id' => $u->id,
                        'codigo' => $u->codigo,
                        'tipo' => $u->tipo_unidad->getLabel(),
                    ])->toArray(),
                ];
            }
        }

        // 2. Buscar INQUILINOS
        $inquilinos = Inquilino::buscar($termino)
            ->with(['unidadesActuales' => function($query) {
                $query->where('activo', true);
            }])
            ->limit(10)
            ->get();

        foreach ($inquilinos as $inquilino) {
            // Obtener unidades ACTUALES del inquilino (es_inquilino_actual = true)
            $unidadesActivas = $inquilino->unidadesActuales()->where('activo', true)->get();

            if ($unidadesActivas->count() > 0) {
                $this->resultadosBusqueda[] = [
                    'tipo' => 'inquilino',
                    'id' => $inquilino->id,
                    'nombre' => $inquilino->nombre_completo,
                    'ci' => $inquilino->ci,
                    'unidades' => $unidadesActivas->map(fn($u) => [
                        'id' => $u->id,
                        'codigo' => $u->codigo,
                        'tipo' => $u->tipo_unidad->getLabel(),
                        'es_inquilino' => true,
                    ])->toArray(),
                ];
            }
        }

        // 3. Buscar por UNIDAD (ya actualizado para buscar inquilino también)
        $unidades = Unidad::buscar($termino)
            ->where('activo', true)
            ->with(['propietarioActual', 'inquilinoActual'])
            ->limit(10)
            ->get();

        foreach ($unidades as $unidad) {
            // Si la unidad tiene inquilino actual, mostrarlo
            if ($unidad->tieneInquilinoActual()) {
                $inquilinoActual = $unidad->inquilinoActual;

                if ($inquilinoActual && !$this->resultadoYaExiste($inquilinoActual->id, 'inquilino')) {
                    // Obtener unidades ACTUALES del inquilino (es_inquilino_actual = true)
                    $unidadesDelInquilino = $inquilinoActual->unidadesActuales()
                        ->where('activo', true)
                        ->get();

                    $this->resultadosBusqueda[] = [
                        'tipo' => 'inquilino',
                        'id' => $inquilinoActual->id,
                        'nombre' => $inquilinoActual->nombre_completo,
                        'ci' => $inquilinoActual->ci,
                        'unidades_buscadas' => [$unidad->codigo],
                        'unidades' => $unidadesDelInquilino->map(fn($u) => [
                            'id' => $u->id,
                            'codigo' => $u->codigo,
                            'tipo' => $u->tipo_unidad->getLabel(),
                            'es_inquilino' => true,
                        ])->toArray(),
                    ];
                }
            }

            // Mostrar SIEMPRE el propietario actual de la unidad (incluso si tiene inquilino)
            // así el usuario puede cobrarle a cualquiera de los dos
            $propietarioActual = $unidad->propietarioActual;
            if ($propietarioActual && !$this->resultadoYaExiste($propietarioActual->id, 'propietario')) {
                // Obtener unidades ACTUALES del propietario (es_propietario_actual = true)
                // Si la unidad tiene inquilino, igual incluirla para que el propietario pueda pagar
                $unidadesDelPropietario = $propietarioActual->unidadesActuales()
                    ->where('activo', true)
                    ->get();

                if ($unidadesDelPropietario->count() > 0) {
                    $this->resultadosBusqueda[] = [
                        'tipo' => 'propietario',
                        'id' => $propietarioActual->id,
                        'nombre' => $propietarioActual->nombre_completo,
                        'ci' => $propietarioActual->ci,
                        'unidades_buscadas' => [$unidad->codigo],
                        'unidades' => $unidadesDelPropietario->map(fn($u) => [
                            'id' => $u->id,
                            'codigo' => $u->codigo,
                            'tipo' => $u->tipo_unidad->getLabel(),
                        ])->toArray(),
                    ];
                }
            }
        }
    }

    /**
     * Verificar si un resultado ya existe en la lista
     */
    private function resultadoYaExiste($id, $tipo = null)
    {
        return collect($this->resultadosBusqueda)->contains(function ($resultado) use ($id, $tipo) {
            if ($tipo && $resultado['tipo'] !== $tipo) {
                return false;
            }
            return $resultado['id'] === $id;
        });
    }

    /**
     * Seleccionar propietario o inquilino y cargar sus deudas
     */
    public function seleccionarPropietario($propietarioId, $tipo = 'propietario')
    {
        if ($tipo === 'inquilino') {
            // Cargar inquilino con sus unidades ACTUALES
            $inquilino = Inquilino::with(['unidadesActuales' => function($query) {
                $query->where('activo', true);
            }])->findOrFail($propietarioId);

            $this->propietarioSeleccionado = $inquilino;
            $this->nombre_propietario = $inquilino->nombre_completo;
            $this->unidadesPropietario = $inquilino->unidadesActuales;
        } else {
            // Cargar propietario con sus unidades ACTUALES
            $propietario = Propietario::with(['unidadesActuales' => function($query) {
                $query->where('activo', true);
            }])->findOrFail($propietarioId);

            $this->propietarioSeleccionado = $propietario;
            $this->nombre_propietario = $propietario->nombre_completo;
            $this->unidadesPropietario = $propietario->unidadesActuales;
        }

        // Cargar deudas de todas las unidades
        $this->cargarDeudasPropietario();

        // Limpiar resultados de búsqueda
        $this->resultadosBusqueda = [];
        $this->busqueda = '';
    }

    /**
     * Cargar deudas del propietario seleccionado
     */
    protected function cargarDeudasPropietario()
    {
        $this->deudasPendientes = [];
        $unidadIds = $this->unidadesPropietario->pluck('id');

        // Obtener expensas con deuda de todas las unidades
        $expensas = Expensa::whereIn('unidad_id', $unidadIds)
            ->where(function($query) {
                $query->where('expensa_pendiente', '>', 0)
                    ->orWhere('agua_pendiente', '>', 0);
            })
            ->with(['periodo', 'unidad'])
            ->orderBy('periodo_id', 'desc')
            ->get();

        // Agrupar por período
        $agrupadas = [];
        foreach ($expensas as $expensa) {
            $periodoNombre = $expensa->periodo->nombre_periodo;

            if (!isset($agrupadas[$periodoNombre])) {
                $agrupadas[$periodoNombre] = [];
            }

            // Determinar si la unidad tiene medidor de agua
            $tieneMedidor = $expensa->unidad->tiene_medidor ?? false;

            $agrupadas[$periodoNombre][] = [
                'expensa_id' => $expensa->id,
                'unidad_id' => $expensa->unidad_id,
                'unidad_codigo' => $expensa->unidad->codigo,
                'periodo' => $periodoNombre,
                'periodo_cerrado' => $expensa->periodo->estado === 'cerrado',
                'tiene_medidor' => $tieneMedidor,
                'deuda_expensa' => $expensa->expensa_pendiente,
                'deuda_agua' => $tieneMedidor ? $expensa->agua_pendiente : 0,
                'deuda_total' => $expensa->expensa_pendiente + ($tieneMedidor ? $expensa->agua_pendiente : 0),
                'pagar_expensa' => false,
                'pagar_agua' => false,
                'monto_expensa' => 0,
                'monto_agua' => 0,
            ];
        }

        // Convertir a array indexado manteniendo nombres de períodos
        $this->deudasPendientes = [];
        foreach ($agrupadas as $periodoNombre => $expensas) {
            $this->deudasPendientes[] = [
                'periodo_nombre' => $periodoNombre,
                'expensas' => $expensas,
            ];
        }

        // Calcular totales
        $this->calcularTotales();
    }

    /**
     * Pre-seleccionar unidad cuando viene del detalle de unidad
     * Carga automáticamente la categoría Expensas, busca el propietario y carga todas sus deudas
     */
    protected function preseleccionarUnidad($unidadId)
    {
        try {
            $unidad = Unidad::with(['propietarioActual', 'inquilinoActual'])->findOrFail($unidadId);

            // Determinar si es inquilino o propietario
            $esInquilino = $unidad->tieneInquilinoActual();

            if (!$esInquilino && !$unidad->propietarioActual) {
                // Si la unidad no tiene propietario ni inquilino, no se puede pre-seleccionar
                return;
            }

            // Pre-seleccionar categoría Expensas
            $this->categoria_ingreso_id = self::CATEGORIA_EXPENSAS_ID;
            $this->esCategoriaExpensas = true;

            // Guardar la unidad pre-seleccionada para poder resaltarla en la vista
            $this->unidad_preseleccionada_id = $unidadId;

            if ($esInquilino) {
                // Seleccionar el inquilino automáticamente
                $this->propietarioSeleccionado = $unidad->inquilinoActual;
                $this->nombre_propietario = $unidad->inquilinoActual->nombre_completo;
                $this->unidadesPropietario = $unidad->inquilinoActual->unidadesActuales()->where('activo', true)->get();
            } else {
                // Seleccionar el propietario automáticamente
                $this->propietarioSeleccionado = $unidad->propietarioActual;
                $this->nombre_propietario = $unidad->propietarioActual->nombre_completo;
                $this->unidadesPropietario = $unidad->propietarioActual->unidadesActuales()->where('activo', true)->get();
            }

            // Cargar deudas de todas las unidades
            $this->cargarDeudasPropietario();

        } catch (\Exception $e) {
            // Si hay error, loguear pero no interrumpir
            \Log::warning('Error al pre-seleccionar unidad: ' . $e->getMessage());
        }
    }

    /**
     * Calcular totales de deuda y saldos a favor
     */
    protected function calcularTotales()
    {
        // Total deuda de todas las expensas
        $this->totalDeuda = collect($this->deudasPendientes)
            ->pluck('expensas')
            ->flatten(1)
            ->sum('deuda_total');

        // Calcular total que el usuario está pagando (sin importar la deuda)
        $this->totalAPagar = collect($this->deudasPendientes)
            ->pluck('expensas')
            ->flatten(1)
            ->sum(function($expensa) {
                $total = 0;
                if ($expensa['pagar_expensa']) {
                    $total += floatval($expensa['monto_expensa'] ?? 0);
                }
                if ($expensa['pagar_agua']) {
                    $total += floatval($expensa['monto_agua'] ?? 0);
                }
                return $total;
            });

        // Calcular el saldo a favor que se generará con este pago
        // (si el usuario paga más de lo que debe)
        $deudaTotalPagar = collect($this->deudasPendientes)
            ->pluck('expensas')
            ->flatten(1)
            ->sum(function($expensa) {
                $total = 0;
                if ($expensa['pagar_expensa']) {
                    $total += floatval($expensa['deuda_expensa'] ?? 0);
                }
                if ($expensa['pagar_agua']) {
                    $total += floatval($expensa['deuda_agua'] ?? 0);
                }
                return $total;
            });

        // Saldo a favor generado = lo que paga - lo que debe
        $this->saldoFavorGenerado = max(0, $this->totalAPagar - $deudaTotalPagar);

        // Buscar saldos a favor disponibles del propietario (de la base de datos)
        if ($this->propietarioSeleccionado) {
            $this->saldoFavorDisponible = SaldoAFavor::whereHas('ingreso', function($query) {
                $query->where('tipo_ingreso', 'expensa');
            })
            ->where('estado', 'disponible')
            ->whereHas('ingreso', function($query) {
                // Verificar que el ingreso esté asociado a unidades del propietario
                $query->whereHas('detalles', function($q) {
                    $unidadIds = $this->unidadesPropietario->pluck('id');
                    $q->whereIn('expensa_id', function($query) use ($unidadIds) {
                        $query->select('id')
                            ->from('expensas')
                            ->whereIn('unidad_id', $unidadIds);
                    });
                });
            })
            ->sum('monto_saldo');
        } else {
            $this->saldoFavorDisponible = 0;
        }

        // Actualizar importe del formulario
        // El importe es lo que realmente se debe pagar en efectivo/transferencia
        // Total a pagar - saldos disponibles (no incluye el saldo a favor generado)
        $this->importe = max(0, $this->totalAPagar - $this->saldoFavorDisponible);
    }

    /**
     * Seleccionar todas las deudas
     */
    public function seleccionarTodasDeudas()
    {
        foreach ($this->deudasPendientes as &$periodoData) {
            foreach ($periodoData['expensas'] as &$expensa) {
                $expensa['pagar_expensa'] = $expensa['deuda_expensa'] > 0;
                $expensa['pagar_agua'] = $expensa['deuda_agua'] > 0;
                $expensa['monto_expensa'] = $expensa['deuda_expensa'];
                $expensa['monto_agua'] = $expensa['deuda_agua'];
            }
        }
        $this->calcularTotales();
    }

    /**
     * Deseleccionar todas las deudas
     */
    public function deseleccionarTodasDeudas()
    {
        foreach ($this->deudasPendientes as &$periodoData) {
            foreach ($periodoData['expensas'] as &$expensa) {
                $expensa['pagar_expensa'] = false;
                $expensa['pagar_agua'] = false;
                $expensa['monto_expensa'] = 0;
                $expensa['monto_agua'] = 0;
            }
        }
        $this->calcularTotales();
    }

    /**
     * Seleccionar todas las deudas de un período específico
     */
    public function seleccionarPeriodo($periodoIndex)
    {
        if (!isset($this->deudasPendientes[$periodoIndex])) {
            return;
        }

        foreach ($this->deudasPendientes[$periodoIndex]['expensas'] as &$expensa) {
            $expensa['pagar_expensa'] = $expensa['deuda_expensa'] > 0;
            $expensa['pagar_agua'] = $expensa['deuda_agua'] > 0;
            $expensa['monto_expensa'] = $expensa['deuda_expensa'];
            $expensa['monto_agua'] = $expensa['deuda_agua'];
        }
        $this->calcularTotales();
    }

    /**
     * Deseleccionar todas las deudas de un período específico
     */
    public function deseleccionarPeriodo($periodoIndex)
    {
        if (!isset($this->deudasPendientes[$periodoIndex])) {
            return;
        }

        foreach ($this->deudasPendientes[$periodoIndex]['expensas'] as &$expensa) {
            $expensa['pagar_expensa'] = false;
            $expensa['pagar_agua'] = false;
            $expensa['monto_expensa'] = 0;
            $expensa['monto_agua'] = 0;
        }
        $this->calcularTotales();
    }

    /**
     * Actualizar monto de expensa cuando cambia checkbox
     */
    public function actualizarMontoExpensa($periodoIndex, $expensaIndex)
    {
        if (!isset($this->deudasPendientes[$periodoIndex]['expensas'][$expensaIndex])) {
            return;
        }

        $expensa = &$this->deudasPendientes[$periodoIndex]['expensas'][$expensaIndex];

        // Sincronizar: si se marca el checkbox, poner el monto de la deuda
        // Si se desmarca, poner el monto en 0
        if ($expensa['pagar_expensa']) {
            $monto = floatval($expensa['monto_expensa'] ?? 0);
            if ($monto == 0) {
                $expensa['monto_expensa'] = $expensa['deuda_expensa'];
            }
        } else {
            $expensa['monto_expensa'] = 0;
        }

        $this->calcularTotales();
    }

    /**
     * Actualizar monto de agua cuando cambia checkbox
     */
    public function actualizarMontoAgua($periodoIndex, $expensaIndex)
    {
        if (!isset($this->deudasPendientes[$periodoIndex]['expensas'][$expensaIndex])) {
            return;
        }

        $expensa = &$this->deudasPendientes[$periodoIndex]['expensas'][$expensaIndex];

        // Sincronizar: si se marca el checkbox, poner el monto de la deuda
        // Si se desmarca, poner el monto en 0
        if ($expensa['pagar_agua']) {
            $monto = floatval($expensa['monto_agua'] ?? 0);
            if ($monto == 0) {
                $expensa['monto_agua'] = $expensa['deuda_agua'];
            }
        } else {
            $expensa['monto_agua'] = 0;
        }

        $this->calcularTotales();
    }

    /**
     * Cuando el monto de expensa cambia manualmente (desde el input)
     */
    public function actualizarDesdeInputExpensa($periodoIndex, $expensaIndex)
    {
        if (!isset($this->deudasPendientes[$periodoIndex]['expensas'][$expensaIndex])) {
            return;
        }

        $expensa = &$this->deudasPendientes[$periodoIndex]['expensas'][$expensaIndex];
        $monto = floatval($expensa['monto_expensa'] ?? 0);

        // Si el monto es 0, desmarcar el checkbox
        if ($monto == 0) {
            $expensa['pagar_expensa'] = false;
        } else {
            // Si el monto es mayor a 0, marcar el checkbox
            $expensa['pagar_expensa'] = true;
        }

        $this->calcularTotales();
    }

    /**
     * Cuando el monto de agua cambia manualmente (desde el input)
     */
    public function actualizarDesdeInputAgua($periodoIndex, $expensaIndex)
    {
        if (!isset($this->deudasPendientes[$periodoIndex]['expensas'][$expensaIndex])) {
            return;
        }

        $expensa = &$this->deudasPendientes[$periodoIndex]['expensas'][$expensaIndex];
        $monto = floatval($expensa['monto_agua'] ?? 0);

        // Si el monto es 0, desmarcar el checkbox
        if ($monto == 0) {
            $expensa['pagar_agua'] = false;
        } else {
            // Si el monto es mayor a 0, marcar el checkbox
            $expensa['pagar_agua'] = true;
        }

        $this->calcularTotales();
    }

    /**
     * Watcher para recalcular totales cuando cambia deudasPendientes
     */
    public function updatedDeudasPendientes()
    {
        $this->calcularTotales();
    }

    /**
     * Verificar si un período tiene items seleccionados
     */
    public function periodoTieneSeleccionados($periodoIndex)
    {
        if (!isset($this->deudasPendientes[$periodoIndex])) {
            return false;
        }

        foreach ($this->deudasPendientes[$periodoIndex]['expensas'] as $expensa) {
            if (($expensa['pagar_expensa'] && floatval($expensa['monto_expensa'] ?? 0) > 0) ||
                ($expensa['pagar_agua'] && floatval($expensa['monto_agua'] ?? 0) > 0)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Obtener lista de expensas a pagar para el servicio
     */
    protected function obtenerExpensasAPagar()
    {
        $expensasAProcesar = [];

        foreach ($this->deudasPendientes as $periodoData) {
            foreach ($periodoData['expensas'] as $expensa) {
                $tieneExpensa = $expensa['pagar_expensa'] && floatval($expensa['monto_expensa'] ?? 0) > 0;
                $tieneAgua = $expensa['pagar_agua'] && floatval($expensa['monto_agua'] ?? 0) > 0;

                if ($tieneExpensa || $tieneAgua) {
                    // Determinar el concepto
                    if ($tieneExpensa && $tieneAgua) {
                        $concepto = 'ambos';
                        $montoTotal = floatval($expensa['monto_expensa']) + floatval($expensa['monto_agua']);
                    } elseif ($tieneExpensa) {
                        $concepto = 'expensa';
                        $montoTotal = floatval($expensa['monto_expensa']);
                    } else {
                        $concepto = 'agua';
                        $montoTotal = floatval($expensa['monto_agua']);
                    }

                    $expensasAProcesar[] = [
                        'expensa_id' => $expensa['expensa_id'],
                        'monto_aplicar' => $montoTotal,
                        'concepto' => $concepto,
                        'monto_expensa' => floatval($expensa['monto_expensa'] ?? 0),
                        'monto_agua' => floatval($expensa['monto_agua'] ?? 0),
                    ];
                }
            }
        }

        return $expensasAProcesar;
    }

    /*
    |--------------------------------------------------------------------------
    | [CAJA QR] Generación y verificación de QR bancario en caja
    |--------------------------------------------------------------------------
    */

    #[Computed]
    public function qrActivo(): ?PagoQr
    {
        if (!$this->qrActivoId) {
            return null;
        }

        return PagoQr::find($this->qrActivoId);
    }

    /**
     * [CAJA QR — RE-ENGANCHE] Detectar un QR de caja pendiente al entrar al
     * formulario. Cubre el accidente "el admin se salió / cerró el formulario
     * mientras esperaba el pago": el QR sigue vivo en el banco y el webhook lo
     * acreditará igual; el banner permite retomarlo (y ver el éxito si ya se
     * pagó) en vez de generarlo de nuevo o registrarlo a mano por duplicado.
     */
    protected function cargarQrPendienteCaja(): void
    {
        $qr = PagoQr::pendientes()
            ->where('origen', PagoQr::ORIGEN_CAJA)
            ->orderByDesc('id')
            ->first();

        if (!$qr) {
            $this->qrPendienteBanner = null;
            return;
        }

        $persona = null;
        if ($qr->pagador_tipo === 'inquilino') {
            $persona = \App\Models\Inquilino::find($qr->pagador_id);
        } else {
            $persona = \App\Models\Propietario::find($qr->pagador_id);
        }

        $this->qrPendienteBanner = [
            'id' => $qr->id,
            'alias' => $qr->alias,
            'monto' => (float) $qr->monto,
            'vence' => $qr->fecha_vencimiento->format('H:i'),
            'pagador' => $persona?->nombre_completo ?? ($persona ? "{$persona->nombre} {$persona->apellido}" : "{$qr->pagador_tipo} #{$qr->pagador_id}"),
        ];
    }

    /**
     * Retomar el QR pendiente desde el banner: reabre el modal de verificación.
     * Si ya fue pagado (webhook lo acreditó mientras el admin estaba fuera),
     * muestra directamente la pantalla de éxito.
     */
    public function verQrPendiente(int $id): void
    {
        $qr = PagoQr::find($id);

        if (!$qr) {
            $this->qrPendienteBanner = null;
            return;
        }

        $this->qrActivoId = $qr->id;
        $this->mostrarModalQr = true;

        if ($qr->estado === PagoQr::ESTADO_PAGADO) {
            // Ya acreditado mientras tanto: éxito directo
            $this->sincronizarEstadoQr($qr);
        } else {
            $this->qrPagado = false;
            $this->qrIngresoId = null;
            $this->qrNumeroRecibo = null;
        }
    }

    /**
     * Distribución exacta elegida en caja, con unidad_codigo (como el portal).
     */
    protected function obtenerSeleccionQr(): ?array
    {
        $distribucion = $this->obtenerExpensasAPagar();

        if (empty($distribucion)) {
            return null;
        }

        // Mapa expensa_id => unidad_codigo desde las filas del selector
        $codigosPorExpensa = [];
        foreach ($this->deudasPendientes as $periodoData) {
            foreach ($periodoData['expensas'] as $fila) {
                $codigosPorExpensa[$fila['expensa_id']] = $fila['unidad_codigo'];
            }
        }

        $distribucion = array_map(function ($fila) use ($codigosPorExpensa) {
            $fila['unidad_codigo'] = $codigosPorExpensa[$fila['expensa_id']] ?? 'N/D';
            return $fila;
        }, $distribucion);

        $unidades = collect($distribucion)->pluck('unidad_codigo')->unique()->values()->all();
        $monto = round(collect($distribucion)->sum('monto_aplicar'), 2);
        $glosa = count($unidades) > 1
            ? 'Expensas ' . count($unidades) . ' unidades'
            : 'Expensas unidad ' . ($unidades[0] ?? 'N/D');

        return [
            'glosa' => $glosa,
            'unidades' => $unidades,
            'distribucion' => $distribucion,
            'monto' => $monto,
        ];
    }

    /**
     * Generar el QR bancario con la selección actual (pago presencial en caja).
     */
    public function generarQrCaja(): void
    {
        $this->authorize('create', \App\Models\Ingreso::class);

        $seleccion = $this->obtenerSeleccionQr();

        if (!$seleccion) {
            $this->dispatch('alerta', [
                'tipo' => 'warning',
                'titulo' => 'Atención',
                'mensaje' => 'Debe seleccionar al menos una deuda para pagar',
            ]);
            return;
        }

        // Pagador real (el propietario/inquilino presente en caja)
        if (!$this->propietarioSeleccionado) {
            $this->dispatch('alerta', [
                'tipo' => 'warning',
                'titulo' => 'Atención',
                'mensaje' => 'Debe seleccionar el propietario o inquilino que paga',
            ]);
            return;
        }

        try {
            $pagadorTipo = $this->propietarioSeleccionado instanceof Inquilino
                ? 'inquilino'
                : 'propietario';
            $pagadorId = $this->propietarioSeleccionado->id;

            // Usuario de portal del pagador (para trazabilidad user_id).
            // Si no tiene cuenta de portal, el QR queda a nombre del admin
            // (FK obligatoria) pero pagador_* conserva a la persona real.
            $userPagador = User::where('tipo', $pagadorTipo)
                ->where('persona_id', $pagadorId)
                ->first() ?? auth()->user();

            // Unidad de referencia = la del primer ítem de la distribución
            $primeraUnidadId = Expensa::find($seleccion['distribucion'][0]['expensa_id'])?->unidad_id
                ?? $this->unidadesPropietario->first()?->id;

            $qr = app(PagoQrService::class)->crearIntencion(
                $userPagador,
                (int) $primeraUnidadId,
                $seleccion['monto'],
                array_intersect_key($seleccion, ['glosa' => 1, 'unidades' => 1, 'distribucion' => 1]),
                [
                    'pagador_tipo' => $pagadorTipo,
                    'pagador_id' => $pagadorId,
                    'origen' => PagoQr::ORIGEN_CAJA,
                    'generado_por_id' => auth()->id(),
                ]
            );

            $this->qrActivoId = $qr->id;
            $this->mostrarModalQr = true;
            $this->qrPagado = false;
            $this->qrIngresoId = null;
            $this->qrNumeroRecibo = null;

            $this->dispatch('alerta', [
                'tipo' => 'success',
                'titulo' => 'QR generado',
                'mensaje' => 'Pide al pagador que escanee el QR con su app bancaria.',
            ]);
        } catch (\Throwable $e) {
            report($e);
            $this->dispatch('alerta', [
                'tipo' => 'error',
                'titulo' => 'Error',
                'mensaje' => 'No se pudo generar el QR: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * Verificar estado del QR en el banco (polling automático + botón manual).
     * Idéntico al pipeline del portal: verificarYAcreditar es idempotente,
     * el webhook del banco puede acreditarlo en paralelo sin conflicto.
     */
    public function verificarQrCaja(bool $forzar = false): void
    {
        $qr = $this->qrActivo;

        if (!$qr) {
            return;
        }

        if (!$qr->estaPendiente()) {
            $this->sincronizarEstadoQr($qr);
            return;
        }

        // Guarda anti-apilamiento (igual que el portal): el polling, el botón
        // manual y el webhook compiten por el lock del QR.
        $claveEnCurso = "qr_verif_en_curso_{$qr->id}";
        if (Cache::has($claveEnCurso)) {
            return;
        }
        Cache::put($claveEnCurso, true, now()->addSeconds(10));

        try {
            try {
                $this->serviceQr()->verificarYAcreditar($qr, $forzar);
            } catch (\Throwable $e) {
                report($e);
                // Banco caído: el QR sigue activo; solo el click manual avisa.
                if ($forzar) {
                    $this->dispatch('alerta', [
                        'tipo' => 'error',
                        'titulo' => 'No se pudo verificar',
                        'mensaje' => 'El banco no respondió. El QR sigue activo; intenta de nuevo en unos segundos.',
                    ]);
                }
                return;
            }

            $this->sincronizarEstadoQr($qr, $forzar);
        } finally {
            Cache::forget($claveEnCurso);
        }
    }

    /**
     * Reflejar el estado del QR en la UI tras una verificación.
     */
    protected function sincronizarEstadoQr(PagoQr $qr, bool $forzar = false): void
    {
        $qr->refresh();

        if ($qr->estado === PagoQr::ESTADO_PAGADO) {
            $this->qrPagado = true;
            $this->qrIngresoId = $qr->ingreso_id;
            $this->qrNumeroRecibo = $qr->ingreso?->numero_recibo;

            if ($forzar) {
                $this->dispatch('alerta', [
                    'tipo' => 'success',
                    'titulo' => '¡Pago confirmado!',
                    'mensaje' => 'El pago fue acreditado. Recibo: ' . ($this->qrNumeroRecibo ?? 'generado'),
                ]);
            }
            return;
        }

        if (!$forzar) {
            return; // el polling en silencio no spamea diálogos
        }

        $mensajes = [
            PagoQr::ESTADO_PENDIENTE => ['info', 'Aún no pagado', 'El banco reporta que el QR todavía no fue pagado.'],
            PagoQr::ESTADO_DIVERGENTE => ['warning', 'Monto divergente', 'El banco reportó un monto distinto al del QR. Revísalo en Pagos QR.'],
            PagoQr::ESTADO_EXPIRADO => ['warning', 'QR vencido', 'El QR venció sin recibir el pago. Genera uno nuevo.'],
            PagoQr::ESTADO_CANCELADO => ['warning', 'QR cancelado', 'Este QR fue cancelado.'],
        ];

        [$tipo, $titulo, $mensaje] = $mensajes[$qr->estado] ?? ['info', 'Sin cambios', 'El estado del QR no ha cambiado.'];

        $this->dispatch('alerta', ['tipo' => $tipo, 'titulo' => $titulo, 'mensaje' => $mensaje]);
    }

    /**
     * Cancelar el QR activo y cerrar el modal.
     */
    public function cancelarQrCaja(): void
    {
        $qr = $this->qrActivo;

        if ($qr && $qr->estaPendiente()) {
            $this->serviceQr()->cancelar($qr);

            $this->dispatch('alerta', [
                'tipo' => 'success',
                'titulo' => 'QR cancelado',
                'mensaje' => 'El QR fue inhabilitado y nadie podrá pagarlo.',
            ]);
        }

        $this->qrPendienteBanner = null;
        $this->cerrarModalQr();
    }

    /**
     * Cerrar el modal tras el éxito y limpiar el formulario para el siguiente pago.
     */
    public function cerrarModalQr(): void
    {
        $this->mostrarModalQr = false;
        $this->qrActivoId = null;
        $this->qrPagado = false;
        $this->qrIngresoId = null;
        $this->qrNumeroRecibo = null;
    }

    /**
     * Éxito confirmado: limpiar el formulario (el ingreso ya fue creado por
     * la acreditación automática) y cerrar el modal.
     */
    public function finalizarQrCaja(): void
    {
        if ($this->qrPagado) {
            $this->limpiarFormulario();
        }

        $this->qrPendienteBanner = null;
        $this->cerrarModalQr();
    }

    protected function serviceQr(): PagoQrService
    {
        return app(PagoQrService::class);
    }

    public function updatedMetodoPago($value)
    {
        // Si es efectivo, limpiar referencia bancaria
        if ($value === 'efectivo') {
            $this->referencia_bancaria = '';
        }
    }

    public function mostrarConfirmacion()
    {
        // Validaciones básicas primero
        try {
            $this->validate();

            // Validación adicional: si numero_manual está activo, numero_recibo es requerido
            if ($this->numero_manual && empty($this->numero_recibo)) {
                $this->dispatch('alerta', [
                    'tipo' => 'warning',
                    'titulo' => 'Atención',
                    'mensaje' => 'Debe ingresar el número de recibo manual',
                ]);
                return;
            }
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Dejar que Livewire maneje los errores de validación
            throw $e;
        }

        // [CAJA QR] Solo si el admin eligió GENERAR: se crea el QR bancario y
        // se verifica en vivo; el ingreso se registra solo cuando el banco
        // confirma (pipeline idempotente del portal). Si eligió 'registrar'
        // (ya pagó por otro QR genérico), continúa el flujo manual de abajo.
        if ($this->esCategoriaExpensas && !$this->ingreso_id
            && $this->metodo_pago === 'qr' && $this->qrModo === 'generar') {
            $this->generarQrCaja();
            return;
        }

        // Si es categoría expensas, validar que haya deudas seleccionadas
        if ($this->esCategoriaExpensas) {
            $expensasAPagar = $this->obtenerExpensasAPagar();

            if (empty($expensasAPagar)) {
                $this->dispatch('alerta', [
                    'tipo' => 'warning',
                    'titulo' => 'Atención',
                    'mensaje' => 'Debe seleccionar al menos una deuda para pagar',
                ]);
                return;
            }
        }

        // Validar que se suba comprobante si NO es efectivo
        if ($this->metodo_pago !== 'efectivo' && !$this->comprobante_foto && !$this->comprobante_foto_actual) {
            $this->dispatch('alerta', [
                'tipo' => 'warning',
                'titulo' => 'Atención',
                'mensaje' => 'Para pagos con transferencia o QR es necesario adjuntar el comprobante',
            ]);
            return;
        }

        // Si todo está validado, mostrar modal de confirmación
        $this->mostrarModalConfirmacion = true;
    }

    public function cancelarConfirmacion()
    {
        $this->mostrarModalConfirmacion = false;
    }

    public function confirmarGuardado()
    {
        $this->authorize('create', \App\Models\Ingreso::class);

        // [REMEDIACIÓN-2.6] El write path real no puede depender del paso de
        // UI: los #[Validate] sólo corren en updates de props (el modal), y
        // una llamada directa a esta acción saltaba la validación completa.
        $this->validate();

        // Cerrar modal y proceder con el guardado
        $this->mostrarModalConfirmacion = false;

        try {
            $service = app(IngresoService::class);

            $datos = [
                'fecha' => $this->fecha,
                'categoria_ingreso_id' => $this->categoria_ingreso_id,
                'importe' => $this->importe,
                'metodo_pago' => $this->metodo_pago,
                'descripcion' => $this->descripcion ?: 'Pago de expensas',
                'referencia_bancaria' => $this->referencia_bancaria,
                'unidad_id' => $this->unidad_id,
                'observaciones' => $this->observaciones,
            ];

            // Agregar número manual si está activo
            if ($this->numero_manual && !empty($this->numero_recibo)) {
                $datos['numero_recibo'] = $this->numero_recibo;
            }

            if ($this->esCategoriaExpensas) {
                // Preparar datos para el servicio de pago de expensas
                $datosPago = [
                    'expensas' => $this->obtenerExpensasAPagar(),
                    'fecha_pago' => $this->fecha,
                    'metodo_pago' => $this->metodo_pago,
                    'descripcion' => $this->descripcion ?: ('Pago de expensas - ' . $this->propietarioSeleccionado->nombre_completo),
                    'referencia_bancaria' => $this->referencia_bancaria,
                    'observaciones' => $this->observaciones,
                ];

                // Registrar quién pagó (propietario o inquilino)
                // El tipo se detecta con instanceof sobre el modelo ya seleccionado por el usuario
                if ($this->propietarioSeleccionado) {
                    $datosPago['pagador_tipo'] = $this->propietarioSeleccionado instanceof Inquilino
                        ? 'inquilino'
                        : 'propietario';
                    $datosPago['pagador_id'] = $this->propietarioSeleccionado->id;
                }

                // Agregar número manual si está activo
                if ($this->numero_manual && !empty($this->numero_recibo)) {
                    $datosPago['numero_recibo'] = $this->numero_recibo;
                }

                // Usar el servicio de pago de expensas
                $pagoService = app(PagoExpensaService::class);

                if ($this->ingreso_id) {
                    // Actualizar ingreso existente
                    $ingreso = Ingreso::findOrFail($this->ingreso_id);
                    $resultado = $pagoService->actualizarRecibo($ingreso, $datosPago, $this->comprobante_foto);
                } else {
                    // Crear nuevo ingreso
                    $resultado = $pagoService->procesarRecibo($datosPago, $this->comprobante_foto);
                }

                $ingreso = $resultado['ingreso'];
            } else {
                if ($this->ingreso_id) {
                    // Actualizar
                    $ingreso = Ingreso::findOrFail($this->ingreso_id);
                    $service->actualizar($ingreso, $datos, $this->comprobante_foto);
                } else {
                    // Crear
                    $ingreso = $service->crear($datos, $this->comprobante_foto);
                }
            }

            $mensaje = $this->ingreso_id ? 'Ingreso actualizado correctamente' : 'Ingreso creado correctamente';
            $evento = $this->ingreso_id ? 'ingreso-actualizado' : 'ingreso-creado';

            // Limpiar formulario solo si es creación nueva
            if (!$this->ingreso_id) {
                $this->limpiarFormulario();
            } else {
                // Si es edición, recargar los datos actualizados
                if ($this->esCategoriaExpensas) {
                    $this->cargarDetallesIngresoExpensas($ingreso);
                }
            }

            $this->dispatch($evento);
            $this->dispatch('alerta', [
                'tipo' => 'success',
                'titulo' => 'Éxito',
                'mensaje' => $mensaje,
            ]);

            // Redirigir al listado después de la alerta
            $this->dispatch('redirect-to', route('caja.ingresos.index'));

        } catch (\Exception $e) {
            $this->dispatch('alerta', [
                'tipo' => 'error',
                'titulo' => 'Error',
                'mensaje' => 'Error al guardar el ingreso: ' . $e->getMessage(),
            ]);
        }
    }

    public function limpiarComprobante()
    {
        $this->comprobante_foto = null;
        $this->comprobante_foto_actual = null;
    }

    /**
     * Cancelar el formulario: borra el archivo temporal subido (si existe) y vuelve al listado.
     * Evita acumular temporales huérfanos en livewire-tmp cuando se cancela sin guardar.
     */
    public function cancelar()
    {
        if ($this->comprobante_foto) {
            try {
                $this->comprobante_foto->delete();
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::warning('No se pudo borrar el temporal al cancelar ingreso', [
                    'error' => $e->getMessage(),
                ]);
            }
            $this->comprobante_foto = null;
        }

        return $this->redirect(route('caja.ingresos.index'), navigate: true);
    }

    public function abrirModalCategoria()
    {
        $this->mostrarModalCategoria = true;
    }

    public function cerrarModalCategoria()
    {
        $this->mostrarModalCategoria = false;
        $this->nombre_categoria_nueva = '';
        $this->color_categoria_nueva = '#10B981';
    }

    public function crearCategoriaRapida()
    {
        $this->authorize('create', \App\Models\CategoriaIngreso::class);
        $this->validate([
            'nombre_categoria_nueva' => 'required|string|max:100',
            'color_categoria_nueva' => 'required|string|max:7',
        ]);

        try {
            $service = app(\App\Services\CategoriaIngresoService::class);
            $categoria = $service->crear([
                'nombre' => $this->nombre_categoria_nueva,
                'color' => $this->color_categoria_nueva,
                'descripcion' => '',
                'icono' => 'dollar-sign',
            ]);

            // Asignar automáticamente al ingreso actual
            $this->categoria_ingreso_id = $categoria->id;

            // Recargar categorías
            $this->categorias = CategoriaIngreso::activas()->orderBy('nombre')->get();

            // Cerrar modal y limpiar
            $this->cerrarModalCategoria();

            $this->dispatch('alerta', [
                'tipo' => 'success',
                'titulo' => 'Éxito',
                'mensaje' => 'Categoría creada correctamente',
            ]);

        } catch (\Exception $e) {
            $this->dispatch('alerta', [
                'tipo' => 'error',
                'titulo' => 'Error',
                'mensaje' => 'Error al crear la categoría: ' . $e->getMessage(),
            ]);
        }
    }

    protected function limpiarFormulario()
    {
        $this->ingreso_id = null;
        $this->numero_recibo = '';
        $this->numero_manual = false;
        $this->fecha = now()->format('Y-m-d');
        $this->categoria_ingreso_id = '';
        $this->importe = 0;
        $this->metodo_pago = 'efectivo';
        $this->descripcion = '';
        $this->comprobante_foto = null;
        $this->comprobante_foto_actual = null;
        $this->referencia_bancaria = '';
        $this->unidad_id = null;
        $this->observaciones = '';
        $this->qrActivoId = null;
        $this->qrPagado = false;
        $this->qrIngresoId = null;
        $this->qrNumeroRecibo = null;
        $this->limpiarBusqueda();
    }

    public function render()
    {
        return view('livewire.caja.ingresos.ingreso-form')
            ->layout('layouts.app');
    }
}
