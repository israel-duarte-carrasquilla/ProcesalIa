<?php

use App\Http\Controllers\CasosController;
use App\Http\Controllers\ContactoController;
use App\Http\Controllers\CuentaController;
use App\Http\Controllers\ImportacionController;
use App\Http\Controllers\JuzgadosController;
use App\Http\Controllers\Plataforma\OrganizacionesController;
use App\Http\Controllers\Plataforma\RecolectorController;
use App\Http\Controllers\Plataforma\UsuariosOrganizacionController;
use App\Http\Controllers\Plataforma\UsuariosPlataformaController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicoController;
use App\Http\Controllers\UsuariosController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PublicoController::class, 'inicio'])->name('inicio');
Route::get('/terminos', [PublicoController::class, 'terminos'])->name('terminos');
Route::get('/privacidad', [PublicoController::class, 'privacidad'])->name('privacidad');
Route::post('/contacto', [ContactoController::class, 'store'])->middleware('throttle:5,10,contacto')->name('contacto.store');

Route::get('/dashboard', function () {
    return view('dashboard');
})->middleware(['auth', 'verified', 'organizacion.activa'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::middleware(['auth', 'verified', 'organizacion.activa'])->prefix('casos')->name('casos.')->group(function () {
    Route::get('/', [CasosController::class, 'index'])->name('index');
    Route::get('/create', [CasosController::class, 'create'])->name('create');
    Route::post('/', [CasosController::class, 'store'])->name('store');
    // Listas en cascada del registro (JSON desde catalogo_despachos activo; antes de /{seguimiento}).
    // 60 por minuto por usuario.
    Route::prefix('juzgados')->name('juzgados.')->middleware('throttle:60,1,juzgados')->controller(JuzgadosController::class)->group(function () {
        Route::get('/departamentos', 'departamentos')->name('departamentos');
        Route::get('/municipios', 'municipios')->name('municipios');
        Route::get('/entidades', 'entidades')->name('entidades');
        Route::get('/especialidades', 'especialidades')->name('especialidades');
        Route::get('/despachos', 'despachos')->name('despachos');
        Route::get('/codigo/{codigo}', 'codigo')->where('codigo', '[0-9A-Za-z_]+')->name('codigo');
    });
    // {seguimiento} se resuelve con la consulta con alcance (OrganizacionScope): otro tenant => 404.
    Route::get('/{seguimiento}', [CasosController::class, 'show'])->name('show');
    // {instancia} debe estar en Seguimiento::instancias() (terminación seguida); si no, 404.
    Route::get('/{seguimiento}/publicaciones-sin-asignar', [CasosController::class, 'sinAsignar'])->name('publicaciones.sin-asignar');
    Route::get('/{seguimiento}/instancias/{instancia}', [CasosController::class, 'instancia'])->whereNumber('instancia')->name('instancias.show');
    Route::post('/{seguimiento}/asignaciones', [CasosController::class, 'asignar'])->name('asignaciones.store');
});

Route::middleware(['auth', 'verified', 'organizacion.activa'])->prefix('importacion')->name('importacion.')->group(function () {
    Route::get('/', [ImportacionController::class, 'create'])->name('create');
    // Importación síncrona y pesada (hasta 1.000 filas): pocas por usuario.
    Route::post('/', [ImportacionController::class, 'store'])->middleware('throttle:5,10,importacion')->name('store');
});

Route::middleware(['auth', 'verified', 'organizacion.activa'])->prefix('usuarios')->name('usuarios.')->group(function () {
    Route::get('/', [UsuariosController::class, 'index'])->name('index');
    Route::get('/invitar', [UsuariosController::class, 'create'])->name('create');
    Route::post('/', [UsuariosController::class, 'store'])->name('store');
    // {usuario} se resuelve en el controlador, acotado a la organización del actor: otra organización => 404.
    Route::patch('/{usuario}/rol', [UsuariosController::class, 'rol'])->whereNumber('usuario')->name('rol');
    Route::post('/{usuario}/desactivar', [UsuariosController::class, 'desactivar'])->whereNumber('usuario')->name('desactivar');
    Route::post('/{usuario}/reactivar', [UsuariosController::class, 'reactivar'])->whereNumber('usuario')->name('reactivar');
    Route::post('/{usuario}/reenviar', [UsuariosController::class, 'reenviar'])->whereNumber('usuario')->name('reenviar');
});

Route::middleware('auth')->get('/cuenta/estado', [CuentaController::class, 'estado'])->name('cuenta.estado');
Route::middleware('auth')->post('/cuenta/facturacion', [CuentaController::class, 'facturacion'])->name('cuenta.facturacion');

Route::middleware(['auth', 'verified', 'superadmin'])->prefix('plataforma')->name('plataforma.')->group(function () {
    Route::get('/recolector', [RecolectorController::class, 'index'])->name('recolector');
    Route::get('/organizaciones', [OrganizacionesController::class, 'index'])->name('organizaciones.index');
    Route::get('/organizaciones/crear', [OrganizacionesController::class, 'create'])->name('organizaciones.create');
    Route::post('/organizaciones', [OrganizacionesController::class, 'store'])->name('organizaciones.store');
    // Organizacion no tiene OrganizacionScope: el superadmin resuelve cualquier organización.
    Route::get('/organizaciones/{organizacion}/editar', [OrganizacionesController::class, 'edit'])->whereNumber('organizacion')->name('organizaciones.edit');
    Route::put('/organizaciones/{organizacion}', [OrganizacionesController::class, 'update'])->whereNumber('organizacion')->name('organizaciones.update');
    Route::post('/organizaciones/{organizacion}/aprobar', [OrganizacionesController::class, 'aprobar'])->name('organizaciones.aprobar');
    Route::post('/organizaciones/{organizacion}/rechazar', [OrganizacionesController::class, 'rechazar'])->name('organizaciones.rechazar');
    Route::post('/organizaciones/{organizacion}/suspender', [OrganizacionesController::class, 'suspender'])->name('organizaciones.suspender');

    // Usuarios de una organización; {usuario} debe pertenecer a {organizacion} (si no, 404).
    Route::prefix('/organizaciones/{organizacion}/usuarios')->name('organizaciones.usuarios.')->group(function () {
        Route::get('/', [UsuariosOrganizacionController::class, 'index'])->name('index');
        Route::post('/', [UsuariosOrganizacionController::class, 'store'])->name('store');
        Route::patch('/{usuario}/rol', [UsuariosOrganizacionController::class, 'rol'])->whereNumber('usuario')->name('rol');
        Route::post('/{usuario}/desactivar', [UsuariosOrganizacionController::class, 'desactivar'])->whereNumber('usuario')->name('desactivar');
        Route::post('/{usuario}/reactivar', [UsuariosOrganizacionController::class, 'reactivar'])->whereNumber('usuario')->name('reactivar');
        Route::post('/{usuario}/reenviar', [UsuariosOrganizacionController::class, 'reenviar'])->whereNumber('usuario')->name('reenviar');
    });

    Route::prefix('/usuarios')->name('usuarios.')->group(function () {
        Route::get('/', [UsuariosPlataformaController::class, 'index'])->name('index');
        Route::post('/', [UsuariosPlataformaController::class, 'store'])->name('store');
        Route::post('/{usuario}/desactivar', [UsuariosPlataformaController::class, 'desactivar'])->whereNumber('usuario')->name('desactivar');
        Route::post('/{usuario}/reactivar', [UsuariosPlataformaController::class, 'reactivar'])->whereNumber('usuario')->name('reactivar');
        Route::post('/{usuario}/reenviar', [UsuariosPlataformaController::class, 'reenviar'])->whereNumber('usuario')->name('reenviar');
    });
});

require __DIR__.'/auth.php';
