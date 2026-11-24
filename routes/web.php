<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\CuentaController;
use App\Http\Controllers\Plataforma\OrganizacionesController;
use App\Http\Controllers\CasosController;
use App\Http\Controllers\ImportacionController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/dashboard', function () {
    return view('dashboard');
})->middleware(['auth', 'verified', 'organizacion.activa'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::middleware(['auth', 'organizacion.activa'])->prefix('casos')->name('casos.')->group(function () {
    Route::get('/', [CasosController::class, 'index'])->name('index');
    Route::get('/create', [CasosController::class, 'create'])->name('create');
    Route::post('/', [CasosController::class, 'store'])->name('store');
    // {seguimiento} se resuelve con la consulta con alcance (OrganizacionScope): otro tenant => 404.
    Route::get('/{seguimiento}', [CasosController::class, 'show'])->name('show');
    Route::post('/{seguimiento}/asignaciones', [CasosController::class, 'asignar'])->name('asignaciones.store');
});

Route::middleware(['auth', 'organizacion.activa'])->prefix('importacion')->name('importacion.')->group(function () {
    Route::get('/', [ImportacionController::class, 'create'])->name('create');
    Route::post('/', [ImportacionController::class, 'store'])->name('store');
});

Route::middleware('auth')->get('/cuenta/estado', [CuentaController::class, 'estado'])->name('cuenta.estado');

Route::middleware(['auth', 'superadmin'])->prefix('plataforma')->name('plataforma.')->group(function () {
    Route::get('/organizaciones', [OrganizacionesController::class, 'index'])->name('organizaciones.index');
    Route::get('/organizaciones/crear', [OrganizacionesController::class, 'create'])->name('organizaciones.create');
    Route::post('/organizaciones', [OrganizacionesController::class, 'store'])->name('organizaciones.store');
    Route::post('/organizaciones/{organizacion}/aprobar', [OrganizacionesController::class, 'aprobar'])->name('organizaciones.aprobar');
    Route::post('/organizaciones/{organizacion}/rechazar', [OrganizacionesController::class, 'rechazar'])->name('organizaciones.rechazar');
    Route::post('/organizaciones/{organizacion}/suspender', [OrganizacionesController::class, 'suspender'])->name('organizaciones.suspender');
});

require __DIR__.'/auth.php';
