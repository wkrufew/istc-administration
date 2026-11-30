<?php

namespace App\Http\Controllers\Administration;

use App\Http\Controllers\Controller;
use App\Models\NormasAprobada;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;

class NormasAprobadasController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return view('administracion.normas-aprobadas.index');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('administracion.normas-aprobadas.create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validatedData = $request->all();
        $validatedData['is_active'] = $request->has('is_active');

        $validated = validator($validatedData, [
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'file' => 'required|mimes:pdf|max:10240',
            'is_active' => 'boolean',
        ])->validate();

        //dd($validated);

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $slug = Str::slug($request->title); // convierte título a slug
            $validated['file'] = \App\Support\ArchivoSeguro::guardar($file, 'normas-aprobadas', 'public', $slug, 'file');
        }

        NormasAprobada::create($validated);

        $notificacion = "El documento {$request->title} se ha creado correctamente";
        return redirect()->route('administracion.administrativa.normas-aprobadas.index')->with('notificacion', $notificacion);
    }

    public function edit(NormasAprobada $document)
    {
        return view('administracion.normas-aprobadas.edit', compact('document'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, NormasAprobada $document)
    {
        $validatedData = $request->all();
        $validatedData['is_active'] = $request->has('is_active');

        $validated = validator($validatedData, [
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'file' => 'nullable|mimes:pdf|max:10240',
            'is_active' => 'boolean',
        ])->validate();

        if ($request->hasFile('file')) {
            // Primero el nuevo; el anterior se borra solo si el nuevo se guardó
            $anterior = $document->file;
            $validated['file'] = \App\Support\ArchivoSeguro::guardar($request->file('file'), 'normas-aprobadas', 'public', Str::slug($request->title), 'file');
            if ($anterior) Storage::disk('public')->delete($anterior);
        }

        $document->update($validated);

        $notificacion = "El documento {$request->title} se ha actualizado correctamente";
        return redirect()->route('administracion.administrativa.normas-aprobadas.index')->with('notificacion', $notificacion);
    }
}
