<?php

namespace Tests\Feature\Caja;

use App\Models\Expensa;
use App\Models\Ingreso;
use App\Models\PeriodoExpensa;
use App\Models\Propietario;
use App\Models\PagoQr;
use App\Models\Unidad;
use App\Models\User;
use App\Services\QrBanco\PagoQrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * [CAJA QR 2026-12-16] QR bancario generado por el admin en oficina.
 *
 * Escenarios:
 * - Caja genera QR con origen 'caja' y pagador REAL (propietario/inquilino
 *   presente en oficina) aunque su cuenta de portal sea otra o no exista.
 * - El QR de caja cancela TODO QR pendiente del mismo pagador (incluido el
 *   portal) para evitar doble pago.
 * - El webhook del banco acredita el QR de caja por el mismo pipeline y crea
 *   el ingreso automáticamente.
 * - El comportamiento del portal (1 QR por usuario) no cambia.
 */
class PagoQrCajaTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETO_WEBHOOK = 'secreto-test-hmac-0123456789abcdef';

    protected User $admin;
    protected Propietario $propietario;
    protected User $userPagador;
    protected Unidad $unidad;
    protected PeriodoExpensa $periodo;
    protected Expensa $expensa;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.qr_banco.webhook_secret' => self::SECRETO_WEBHOOK]);

        foreach (['admin', 'propietario', 'inquilino'] as $rol) {
            Role::firstOrCreate(['name' => $rol, 'guard_name' => 'web']);
        }

        $this->admin = User::create([
            'name' => 'Admin Caja',
            'password' => 'password',
            'tipo' => 'admin',
            'activo' => true,
        ]);
        $this->admin->assignRole('admin');

        $this->propietario = Propietario::create([
            'nombre' => 'Oficina', 'apellido' => 'Caja', 'ci' => '5556667',
        ]);

        $this->unidad = Unidad::create([
            'codigo' => 'DEP-CAJA-1',
            'tipo_unidad' => 'departamento',
            'piso' => 3,
            'metros_cuadrados' => 80,
            'categoria_unidad' => 'domiciliaria',
            'tiene_medidor' => false,
            'activo' => true,
        ]);

        $this->unidad->propietarios()->attach($this->propietario->id, [
            'fecha_inicio' => now()->subYear(),
            'es_propietario_actual' => true,
        ]);

        $this->periodo = PeriodoExpensa::create([
            'mes' => 11, 'año' => 2026,
            'fecha_apertura' => now()->subMonth(),
            'estado' => 'cerrado',
        ]);

        $this->expensa = Expensa::create([
            'periodo_id' => $this->periodo->id,
            'unidad_id' => $this->unidad->id,
            'monto_expensa' => 200, 'monto_agua' => 0,
            'expensa_pendiente' => 200, 'agua_pendiente' => 0,
            'periodo_cerrado' => true, 'monto_total' => 200,
        ]);

        // El pagador SÍ tiene cuenta de portal (caso común)
        $this->userPagador = User::create([
            'name' => 'Oficina Caja',
            'password' => 'password',
            'tipo' => 'propietario',
            'persona_id' => $this->propietario->id,
            'ci_hash' => \App\Helpers\Pii::hash('5556667'),
            'activo' => true,
        ]);
        $this->userPagador->assignRole('propietario');
    }

    private function service(): PagoQrService
    {
        return new PagoQrService(
            new \App\Services\QrBanco\FakeQrDriver(),
            app(\App\Services\PagoExpensaService::class)
        );
    }

    private function generarQrCaja(?User $userPagador = null): PagoQr
    {
        return $this->service()->crearIntencion(
            $userPagador ?? $this->userPagador,
            $this->unidad->id,
            200,
            [
                'glosa' => 'Expensas unidad DEP-CAJA-1',
                'unidades' => ['DEP-CAJA-1'],
                'distribucion' => [[
                    'expensa_id' => $this->expensa->id,
                    'unidad_codigo' => 'DEP-CAJA-1',
                    'monto_aplicar' => 200,
                    'concepto' => 'expensa',
                    'monto_expensa' => 200,
                    'monto_agua' => 0,
                ]],
            ],
            [
                'pagador_tipo' => 'propietario',
                'pagador_id' => $this->propietario->id,
                'origen' => PagoQr::ORIGEN_CAJA,
                'generado_por_id' => $this->admin->id,
            ]
        );
    }

    private function postWebhook(array $payload): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/webhook/qr', $payload, [
            'X-Signature' => hash_hmac('sha256', json_encode($payload), self::SECRETO_WEBHOOK),
        ]);
    }

    public function test_caja_genera_qr_con_origen_caja_y_auditoria(): void
    {
        $qr = $this->generarQrCaja();

        $this->assertEquals(PagoQr::ORIGEN_CAJA, $qr->origen);
        $this->assertEquals($this->admin->id, $qr->generado_por_id);
        $this->assertEquals('propietario', $qr->pagador_tipo);
        $this->assertEquals($this->propietario->id, $qr->pagador_id);
        $this->assertEquals(PagoQr::ESTADO_PENDIENTE, $qr->estado);
        $this->assertNotNull($qr->imagen_qr);
    }

    public function test_caja_qr_sin_usuario_de_portal_usa_al_admin_como_portador(): void
    {
        // Pagador sin cuenta de portal: el QR va a nombre del admin (FK
        // obligatoria) pero pagador_* conserva a la persona real.
        $qr = $this->service()->crearIntencion(
            $this->admin,
            $this->unidad->id,
            200,
            ['glosa' => 'Expensas unidad DEP-CAJA-1'],
            [
                'pagador_tipo' => 'propietario',
                'pagador_id' => $this->propietario->id,
                'origen' => PagoQr::ORIGEN_CAJA,
                'generado_por_id' => $this->admin->id,
            ]
        );

        $this->assertEquals($this->admin->id, $qr->user_id);
        $this->assertEquals($this->propietario->id, $qr->pagador_id);
    }

    public function test_caja_qr_cancela_qr_portal_pendiente_del_mismo_pagador(): void
    {
        // El pagador tenía un QR abierto desde el portal
        $qrPortal = $this->service()->crearIntencion(
            $this->userPagador,
            $this->unidad->id,
            200,
            ['glosa' => 'Expensas unidad DEP-CAJA-1']
        );
        $this->assertEquals(PagoQr::ESTADO_PENDIENTE, $qrPortal->estado);

        // En caja se genera otro QR para el MISMO pagador
        $qrCaja = $this->generarQrCaja();

        // El QR de portal queda cancelado (evita doble pago de la misma persona)
        $qrPortal->refresh();
        $this->assertEquals(PagoQr::ESTADO_CANCELADO, $qrPortal->estado);
        $this->assertEquals(PagoQr::ESTADO_PENDIENTE, $qrCaja->estado);
    }

    public function test_cajas_distintas_no_se_cancelan_entre_si(): void
    {
        // Dos QR de caja para PAGADORES DISTINTOS coexisten (una caja atiende
        // varios pagadores en secuencia sin matarse los QR entre ellos).
        $otroPropietario = Propietario::create([
            'nombre' => 'Otro', 'apellido' => 'Pagador', 'ci' => '9998887',
        ]);
        $otraUnidad = Unidad::create([
            'codigo' => 'DEP-CAJA-2',
            'tipo_unidad' => 'departamento',
            'piso' => 4,
            'metros_cuadrados' => 90,
            'categoria_unidad' => 'domiciliaria',
            'tiene_medidor' => false,
            'activo' => true,
        ]);
        $otraUnidad->propietarios()->attach($otroPropietario->id, [
            'fecha_inicio' => now()->subYear(),
            'es_propietario_actual' => true,
        ]);
        $otraExpensa = Expensa::create([
            'periodo_id' => $this->periodo->id,
            'unidad_id' => $otraUnidad->id,
            'monto_expensa' => 100, 'monto_agua' => 0,
            'expensa_pendiente' => 100, 'agua_pendiente' => 0,
            'periodo_cerrado' => true, 'monto_total' => 100,
        ]);

        $qr1 = $this->generarQrCaja();

        $qr2 = $this->service()->crearIntencion(
            $this->admin, // sin usuario de portal: el admin es el portador
            $otraUnidad->id,
            100,
            ['glosa' => 'Expensas unidad DEP-CAJA-2'],
            [
                'pagador_tipo' => 'propietario',
                'pagador_id' => $otroPropietario->id,
                'origen' => PagoQr::ORIGEN_CAJA,
                'generado_por_id' => $this->admin->id,
            ]
        );

        $qr1->refresh();
        $this->assertEquals(PagoQr::ESTADO_PENDIENTE, $qr1->estado);
        $this->assertEquals(PagoQr::ESTADO_PENDIENTE, $qr2->estado);
    }

    public function test_webhook_acredita_qr_caja_y_crea_ingreso(): void
    {
        $qr = $this->generarQrCaja();

        $payload = [
            'alias' => $qr->alias,
            'monto' => 200,
            'numeroOrdenOriginante' => 'ORD-CAJA-1',
            'nombreCliente' => 'Oficina Caja',
            'documentoCliente' => '5556667',
        ];

        $respuesta = $this->postWebhook($payload);
        $respuesta->assertOk();

        $qr->refresh();

        $this->assertEquals(PagoQr::ESTADO_PAGADO, $qr->estado);
        $this->assertNotNull($qr->ingreso_id);

        $ingreso = Ingreso::find($qr->ingreso_id);
        $this->assertNotNull($ingreso);
        $this->assertEquals('qr', $ingreso->metodo_pago);
        $this->assertEquals(200, (float) $ingreso->importe);
        $this->assertEquals('propietario', $ingreso->pagador_tipo);
        $this->assertEquals($this->propietario->id, $ingreso->pagador_id);

        // La expensa quedó pagada
        $this->expensa->refresh();
        $this->assertEquals(0, (float) $this->expensa->expensa_pendiente);
    }

    public function test_portal_mantiene_regla_un_qr_por_usuario(): void
    {
        // El comportamiento del portal NO cambia: 1 QR activo por USUARIO.
        $qr1 = $this->service()->crearIntencion(
            $this->userPagador,
            $this->unidad->id,
            200,
            ['glosa' => 'Expensas unidad DEP-CAJA-1']
        );

        $qr2 = $this->service()->crearIntencion(
            $this->userPagador,
            $this->unidad->id,
            200,
            ['glosa' => 'Expensas unidad DEP-CAJA-1']
        );

        $qr1->refresh();
        $this->assertEquals(PagoQr::ESTADO_CANCELADO, $qr1->estado);
        $this->assertEquals(PagoQr::ORIGEN_PORTAL, $qr2->origen);
    }
}
