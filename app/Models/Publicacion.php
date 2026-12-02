<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Publicación del portal (solo metadatos y enlaces; hechos globales). Dato público compartido.
 * Identidad: portal_file_entry_id (documento PDF) o portal_asset_entry_id (artículo de contenido
 * web, sin PDF: se enlaza url_vista); exactamente una.
 */
class Publicacion extends Model
{
    protected $table = 'publicaciones';

    protected $fillable = [
        'portal_file_entry_id',
        'portal_asset_entry_id',
        'titulo',
        'tipo',
        'numero_estado',
        'fecha_fijacion',
        'subida_at',
        'subida_por',
        'url_vista',
        'url_pdf',
        'url_pdf_intentos',
        'url_pdf_intentado_at',
        'extracto',
        'vista_primera_vez_at',
        'estado_incompleto',
        'estado_leido_at',
        'lectura_fallida_at',
        'estado_texto',
        'estado_lectura_parcial',
    ];

    /** Texto del PDF: solo para leer filas (textoEstado()); nunca sale en el JSON. */
    protected $hidden = ['estado_texto'];

    /** Tope del texto guardado (comprimido); uno mayor no se guarda y se vuelve a descargar. */
    public const TEXTO_MAX_BYTES = 1024 * 1024;

    /** Tope al descomprimir (un texto guardado nunca pasa de lo que TextoPdf deja decodificar). */
    private const TEXTO_MAX_INFLADO = 16 * 1024 * 1024;

    protected function casts(): array
    {
        return [
            'fecha_fijacion' => 'date',
            'subida_at' => 'datetime',
            'vista_primera_vez_at' => 'datetime',
            'url_pdf_intentado_at' => 'datetime',
            'estado_incompleto' => 'boolean',
            'estado_leido_at' => 'datetime',
            'lectura_fallida_at' => 'datetime',
            'estado_lectura_parcial' => 'boolean',
        ];
    }

    /**
     * Texto de un estado listo para estado_texto (gzdeflate, binario), o null si no se guarda:
     * ESTADO_TEXTO_GUARDAR apagado o texto comprimido por encima del tope (se vuelve a descargar).
     */
    public static function comprimirTexto(string $texto): ?string
    {
        if (! config('fuentes.estados.texto_guardar', true)) {
            return null;
        }
        $comprimido = gzdeflate($texto, 9);

        return $comprimido !== false && strlen($comprimido) <= self::TEXTO_MAX_BYTES ? $comprimido : null;
    }

    /** Texto del PDF del estado guardado al leerlo; null si no se guardó, se purgó o está dañado. */
    public function textoEstado(): ?string
    {
        $guardado = $this->estado_texto;
        if (! is_string($guardado) || $guardado === '') {
            return null;
        }
        $texto = @gzinflate($guardado, self::TEXTO_MAX_INFLADO);

        return $texto === false ? null : $texto;
    }

    /**
     * Purga diaria (decisión del dueño, Task 11): el texto se conserva mientras el caso siga abierto,
     * es decir, mientras algún caso_publicacion lo ligue a un caso con un seguimiento activo
     * (activo_hasta null o desde hoy, fecha de Bogotá). Se borra el de las publicaciones sin ningún
     * vínculo así (si un caso lo necesita después, se descarga otra vez). Devuelve cuántos se purgaron.
     */
    public static function purgarTextosViejos(): int
    {
        $hoy = now((string) config('app.display_timezone', 'America/Bogota'))->toDateString();

        return self::query()->whereNotNull('estado_texto')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('caso_publicacion')
                ->join('seguimientos', 'seguimientos.caso_id', '=', 'caso_publicacion.caso_id')
                ->whereColumn('caso_publicacion.publicacion_id', 'publicaciones.id')
                ->where(fn ($a) => $a->whereNull('seguimientos.activo_hasta')->orWhereDate('seguimientos.activo_hasta', '>=', $hoy)))
            ->toBase()->update(['estado_texto' => null]);
    }

    /** Casos en los que aparece (un estado lista varios), con su instancia y asignación por caso. */
    public function casos(): BelongsToMany
    {
        return $this->belongsToMany(Caso::class, 'caso_publicacion', 'publicacion_id', 'caso_id')
            ->withPivot('instancia_id', 'asignacion')
            ->withTimestamps();
    }

    public function actuaciones(): BelongsToMany
    {
        return $this->belongsToMany(Actuacion::class, 'actuacion_publicacion', 'publicacion_id', 'actuacion_id')
            ->withPivot('confianza')
            ->withTimestamps();
    }
}
