import './bootstrap';

// [REVERT 2026-10-29] Vuelta al estado conocido-bueno: livewire.js CLÁSICO
// inyectado por Livewire (trae $wire) + Alpine standalone para UI pura.
// El experimento de bundlear livewire.esm rompió TODOS los wire: del panel
// admin ($persist redefine + doble Livewire). NO re-bundlear Livewire aquí.
//
// [FIX 2026-12-17 — PUNTO 1 PLAN OPTIMIZACIÓN] Una sola instancia de Alpine.
// Antes: importábamos alpinejs de npm + Alpine.start(), y luego livewire.js
// (auto-inyectado) SOBREESCRIBÍA window.Alpine con su instancia bundled y
// arrancaba la suya también → "Detected multiple instances of Alpine
// running" → doble escaneo del DOM, morphs con carreras y clicks que no
// respondían al primer intento.
// Ahora: NO arrancamos Alpine propio. Livewire expone SU instancia en
// window.Alpine antes de arrancarla; registramos el plugin collapse en
// 'alpine:init' (dispara justo antes de inicializar los componentes).
import Swal from 'sweetalert2';
import collapse from '@alpinejs/collapse';

window.Swal = Swal;

document.addEventListener('alpine:init', () => {
    window.Alpine.plugin(collapse);
});

// Escuchar alertas de Livewire (window.Livewire lo provee livewire.js inyectado;
// livewire:init garantiza registrarlo cuando esté disponible)
document.addEventListener('livewire:init', () => {
    Livewire.on('alerta', (data) => {
        let tipo, titulo, mensaje;

        // Manejar diferentes formatos de datos
        if (Array.isArray(data)) {
            if (data.length === 1 && typeof data[0] === 'object') {
                // Formato: [{tipo, titulo, mensaje}]
                tipo = data[0].tipo;
                titulo = data[0].titulo;
                mensaje = data[0].mensaje;
            } else if (data.length === 3) {
                // Formato: [tipo, titulo, mensaje]
                tipo = data[0];
                titulo = data[1];
                mensaje = data[2];
            }
        } else if (typeof data === 'object') {
            // Formato: {tipo, titulo, mensaje}
            tipo = data.tipo;
            titulo = data.titulo;
            mensaje = data.mensaje;
        }

        const tipos = {
            success: 'success',
            error: 'error',
            warning: 'warning',
            info: 'info'
        };

        Swal.fire({
            icon: tipos[tipo] || 'info',
            title: titulo,
            text: mensaje,
            timer: 3000,
            timerProgressBar: true,
            showConfirmButton: true,
            confirmButtonColor: '#4F46E5',
            background: '#fff',
            color: '#1f2937'
        }).then(() => {
            // Después de cerrar la alerta, redirigir si es una alerta de éxito
            if (tipo === 'success' && window.livewireCurrentUrl) {
                window.location.href = window.livewireCurrentUrl;
                window.livewireCurrentUrl = null;
            }
        });
    });

    // Escuchar redirecciones de Livewire
    Livewire.on('redirect-to', (url) => {
        console.log('Redirect-to:', url);
        window.livewireCurrentUrl = url;
    });
});
