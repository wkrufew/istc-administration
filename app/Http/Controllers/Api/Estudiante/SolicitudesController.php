<?php

namespace App\Http\Controllers\Api\Estudiante;

use App\Http\Controllers\Controller;
use App\Models\Solicitud;
use App\Models\TipoSolicitud;
use App\Support\ArchivoSeguro;
use App\Support\Dinero;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SolicitudesController extends Controller
{
    public function tipos()
    {
        $tipos = TipoSolicitud::where('is_active', true)
            ->orderBy('nombre')
            ->get()
            ->map(fn($t) => [
                'id'                 => $t->id,
                'nombre'             => $t->nombre,
                'descripcion'        => $t->descripcion,
                'precio'             => Dinero::api($t->precio),
                'requiere_documento' => (bool) $t->requiere_documento,
            ]);

        return response()->json(['success' => true, 'data' => $tipos]);
    }

    public function index(Request $request)
    {
        $userId = $request->user()->id;

        $solicitudes = Solicitud::with(['tipoSolicitud', 'obligacion'])
            ->where('estudiante_id', $userId)
            ->when($request->estado, fn($q) => $q->where('estado', $request->estado))
            ->latest()
            ->paginate(10);

        return response()->json([
            'success' => true,
            'data' => $solicitudes->map(fn($s) => [
                'id'               => $s->id,
                'tipo'             => $s->tipoSolicitud?->nombre,
                'descripcion'      => $s->descripcion,
                'estado'           => $s->estado,
                'precio_aplicado'  => Dinero::api($s->precio_aplicado),
                'tiene_obligacion' => $s->obligacion !== null,
                'created_at'       => $s->created_at->format('d/m/Y'),
                // Documento que adjuntó: enlace firmado que vence en 1 hora (null si no adjuntó)
                'documento_url'    => \App\Support\ArchivoPrivado::url($s->documento_path),
            ]),
            'meta' => [
                'current_page' => $solicitudes->currentPage(),
                'last_page'    => $solicitudes->lastPage(),
                'total'        => $solicitudes->total(),
            ],
        ]);
    }

    public function store(Request $request)
    {
        // Solo tipos activos: uno desactivado por secretaría ya no se puede solicitar
        $tipo = TipoSolicitud::where('is_active', true)->find((int) $request->tipo_solicitud_id);

        $rules = [
            'tipo_solicitud_id' => ['required', 'integer', Rule::exists('tipos_solicitudes', 'id')->where('is_active', true)],
            'descripcion'       => 'required|string|min:10|max:1000',
        ];

        if ($tipo?->requiere_documento) {
            $rules['documento'] = 'required|file|mimes:pdf,jpg,jpeg,png|max:5120';
        }

        $request->validate($rules, [
            'tipo_solicitud_id.required' => 'Seleccione el tipo de solicitud.',
            'tipo_solicitud_id.exists'   => 'Este tipo de solicitud no está disponible.',
            'descripcion.required'       => 'Describa el motivo de su solicitud.',
            'descripcion.min'            => 'La descripción debe tener al menos 10 caracteres.',
            'documento.required'         => 'Este tipo de solicitud requiere adjuntar un documento.',
            'documento.mimes'            => 'El documento debe ser PDF, JPG o PNG.',
            'documento.max'              => 'El documento no puede superar los 5 MB.',
        ]);

        $user = $request->user();

        $documentoPath = null;
        if ($tipo?->requiere_documento && $request->hasFile('documento')) {
            $documentoPath = ArchivoSeguro::guardar($request->file('documento'), 'solicitudes-documentos/' . $user->id, \App\Support\ArchivoPrivado::DISCO, 'solicitud', 'documento');
        }

        $solicitud = Solicitud::create([
            'estudiante_id'     => $user->id,
            'tipo_solicitud_id' => $tipo->id,
            'descripcion'       => trim($request->descripcion),
            'documento_path'    => $documentoPath,
            'estado'            => 'pendiente',
            'precio_aplicado'   => Dinero::api($tipo->precio),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Solicitud enviada correctamente. La secretaría la revisará pronto.',
            'data'    => [
                'id'     => $solicitud->id,
                'estado' => $solicitud->estado,
            ],
        ], 201);
    }
}
