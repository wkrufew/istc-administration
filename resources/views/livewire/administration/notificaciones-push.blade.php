@php
    use App\Models\Notificacion;
    use App\Services\Push\AudienciaPush;
    use App\Services\Push\PushAutomatico;
    use App\Services\Push\PushService;

    $estados = [
        'programada' => ['Programada', 'bg-sky-100 text-sky-700 dark:bg-sky-900/40 dark:text-sky-300'],
        'pendiente'  => ['En cola', 'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300'],
        'enviando'   => ['Enviando', 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300'],
        'enviada'    => ['Enviada', 'bg-lime-100 text-lime-700 dark:bg-lime-900/40 dark:text-lime-300'],
        'fallida'    => ['Fallida', 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300'],
        'cancelada'  => ['Cancelada', 'bg-gray-100 text-gray-400 line-through dark:bg-gray-800 dark:text-gray-500'],
    ];
    $tipos = [
        'novedad'        => 'bg-violet-100 text-violet-700 dark:bg-violet-900/40 dark:text-violet-300',
        'dirigida'       => 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300',
        'aviso_docente'  => 'bg-blue-100 text-blue-700 dark:bg-blue-900/40 dark:text-blue-300',
        'nota'           => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300',
        'dia_no_lectivo' => 'bg-orange-100 text-orange-700 dark:bg-orange-900/40 dark:text-orange-300',
        'noticia_sitio'  => 'bg-teal-100 text-teal-700 dark:bg-teal-900/40 dark:text-teal-300',
        'pago'           => 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
    ];
    $pct = fn($parte, $total) => $total ? round($parte * 100 / $total) . '%' : '—';
    $input = 'w-full rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 text-sm text-gray-800 dark:text-gray-100 px-3 py-2.5 focus:border-lime-500 focus:ring-lime-500';
    $label = 'block text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400 mb-1.5';
@endphp

<div>
<div class="max-w-7xl mx-auto space-y-5 mb-6">

    {{-- ── Encabezado ─────────────────────────────────────────────── --}}
    <div class="bg-white dark:bg-gray-900 shadow-sm border border-gray-200 dark:border-gray-700 rounded-2xl p-4">
        <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
            <div>
                <h2 class="text-2xl font-bold text-gray-800 dark:text-gray-100">Notificaciones de la app</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">Novedades del instituto, avisos a estudiantes y envíos automáticos</p>
            </div>
            <dl class="grid grid-cols-3 sm:grid-cols-5 gap-2 text-center">
                @foreach ([
                    ['Con la app', $this->resumen['con_app'], 'estudiantes'],
                    ['Enviadas', $this->resumen['enviadas'], 'últimos 30 días'],
                    ['Tocadas', $this->resumen['tocadas'] !== null ? $this->resumen['tocadas'] . '%' : '—', 'de las recibidas'],
                    ['Leídas', $this->resumen['leidas'] !== null ? $this->resumen['leidas'] . '%' : '—', 'de las recibidas'],
                    ['Programadas', $this->resumen['programadas'], 'por salir'],
                ] as [$t, $v, $s])
                    <div class="px-3 py-2 rounded-xl bg-gray-50 dark:bg-gray-800/60 min-w-[88px]">
                        <dd class="text-lg font-bold text-gray-800 dark:text-gray-100 tabular-nums">{{ $v }}</dd>
                        <dt class="text-[11px] font-medium text-gray-500 dark:text-gray-400 leading-tight">{{ $t }}<br><span class="text-gray-400 dark:text-gray-500">{{ $s }}</span></dt>
                    </div>
                @endforeach
            </dl>
        </div>

        {{-- Pestañas --}}
        <nav class="mt-4 flex gap-1 border-b border-gray-200 dark:border-gray-700 overflow-x-auto">
            @foreach (['enviar' => 'Enviar', 'historial' => 'Historial e indicadores', 'automaticos' => 'Envíos automáticos'] as $clave => $nombre)
                <button type="button" wire:click="$set('pestana', '{{ $clave }}')"
                    class="px-4 py-2.5 text-sm font-medium whitespace-nowrap border-b-2 -mb-px transition
                           {{ $pestana === $clave ? 'border-lime-600 text-lime-700 dark:text-lime-400' : 'border-transparent text-gray-500 hover:text-gray-700 dark:hover:text-gray-300' }}">
                    {{ $nombre }}
                    @if ($clave === 'historial' && $this->resumen['fallidas'])
                        <span class="ml-1 px-1.5 py-0.5 rounded-full text-[10px] bg-red-100 text-red-700">{{ $this->resumen['fallidas'] }}</span>
                    @endif
                </button>
            @endforeach
        </nav>
    </div>

    {{-- ════════════════════════════════════════════════════════════════
         PESTAÑA: ENVIAR
         ════════════════════════════════════════════════════════════════ --}}
    @if ($pestana === 'enviar')
    <div class="grid lg:grid-cols-5 gap-5 items-start">

        {{-- Formulario --}}
        <form wire:submit="enviar"
              wire:confirm="{{ $cuando === 'ahora' ? '¿Enviar ahora? Una vez enviada no se puede retirar de los celulares.' : '¿Programar esta notificación?' }}"
              class="lg:col-span-3 bg-white dark:bg-gray-900 shadow-sm border border-gray-200 dark:border-gray-700 rounded-2xl p-5 space-y-5">

            @if ($editandoId)
                <div class="flex items-center justify-between gap-3 px-4 py-3 rounded-xl bg-sky-50 dark:bg-sky-900/20 border border-sky-200 dark:border-sky-800 text-sm text-sky-800 dark:text-sky-200">
                    <span>Editando una notificación programada.</span>
                    <button type="button" wire:click="cancelarEdicion" class="font-semibold hover:underline">Dejar de editar</button>
                </div>
            @endif

            {{-- Tipo --}}
            <div>
                <span class="{{ $label }}">Qué vas a enviar</span>
                <div class="grid sm:grid-cols-2 gap-3">
                    @foreach ([
                        'novedad'  => ['Novedad del instituto', 'Pública: sale 7 días en el inicio de la app (máximo 3) y le llega a todos los que tienen la app.'],
                        'dirigida' => ['Notificación a estudiantes', 'Privada: solo a una carrera, un período, un curso o un estudiante. No sale en el inicio.'],
                    ] as $valor => [$t, $d])
                        <label class="relative flex gap-3 p-3.5 rounded-xl border cursor-pointer transition
                                      {{ $tipo === $valor ? 'border-lime-500 bg-lime-50/60 dark:bg-lime-900/10 ring-1 ring-lime-500' : 'border-gray-200 dark:border-gray-700 hover:border-gray-300' }}">
                            <input type="radio" wire:model.live="tipo" value="{{ $valor }}" class="mt-0.5 text-lime-600 focus:ring-lime-500">
                            <span>
                                <span class="block text-sm font-semibold text-gray-800 dark:text-gray-100">{{ $t }}</span>
                                <span class="block text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ $d }}</span>
                            </span>
                        </label>
                    @endforeach
                </div>
            </div>

            {{-- A quién (dirigida) --}}
            @if ($tipo === 'dirigida')
                <div class="space-y-3">
                    <div>
                        <label class="{{ $label }}" for="np-audiencia">A quién le llega</label>
                        <select id="np-audiencia" wire:model.live="audiencia" class="{{ $input }}">
                            @foreach (AudienciaPush::TIPOS as $valor => $nombre)
                                <option value="{{ $valor }}">{{ $nombre }}</option>
                            @endforeach
                        </select>
                    </div>

                    @if ($audiencia === 'carrera')
                        <div>
                            <select wire:model.live="carrera_id" class="{{ $input }}">
                                <option value="">Elige la carrera…</option>
                                @foreach ($this->carreras as $c)
                                    <option value="{{ $c->id }}">{{ $c->name }}</option>
                                @endforeach
                            </select>
                            @error('carrera_id') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                        </div>
                    @elseif ($audiencia === 'periodo' || $audiencia === 'curso')
                        <div class="grid sm:grid-cols-2 gap-3">
                            <div class="{{ $audiencia === 'periodo' ? 'sm:col-span-2' : '' }}">
                                <select wire:model.live="periodo_id" class="{{ $input }}">
                                    <option value="">Elige el período…</option>
                                    @foreach ($this->periodos as $p)
                                        <option value="{{ $p->id }}">{{ $p->code }} — {{ $p->description }}</option>
                                    @endforeach
                                </select>
                                @error('periodo_id') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                            </div>
                            @if ($audiencia === 'curso')
                                <select wire:model.live="filtro_carrera_curso" class="{{ $input }}">
                                    <option value="">Todas las carreras</option>
                                    @foreach ($this->carreras as $c)
                                        <option value="{{ $c->id }}">{{ $c->name }}</option>
                                    @endforeach
                                </select>
                                <div class="sm:col-span-2">
                                    <select wire:model.live="asignacion_id" class="{{ $input }}" @disabled(! $periodo_id)>
                                        <option value="">{{ $this->asignaciones->isEmpty() ? 'No hay cursos en este período' : 'Elige el curso (materia, paralelo y docente)…' }}</option>
                                        @foreach ($this->asignaciones as $a)
                                            <option value="{{ $a->id }}">{{ $a->materia?->name }} — {{ $a->paralelo?->name }} · {{ $a->docente?->nombre_completo }}</option>
                                        @endforeach
                                    </select>
                                    @error('asignacion_id') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                                </div>
                            @endif
                        </div>
                    @elseif ($audiencia === 'estudiante')
                        <div>
                            @if ($this->estudianteElegido)
                                <div class="flex items-center justify-between gap-3 px-3 py-2.5 rounded-xl border border-lime-300 bg-lime-50/60 dark:bg-lime-900/10 dark:border-lime-800">
                                    <span class="text-sm text-gray-800 dark:text-gray-100">
                                        <strong>{{ $this->estudianteElegido->nombre_completo }}</strong>
                                        <span class="text-gray-500 tabular-nums">· {{ $this->estudianteElegido->cedula }}</span>
                                    </span>
                                    <button type="button" wire:click="$set('estudiante_id', null)" class="text-xs font-semibold text-gray-500 hover:text-red-600">Cambiar</button>
                                </div>
                            @else
                                <div class="relative">
                                    <input type="search" wire:model.live.debounce.350ms="buscarEstudiante" placeholder="Busca por cédula, nombre o apellido (mínimo 3 letras)" class="{{ $input }}" autocomplete="off">
                                    @if ($this->estudiantesEncontrados->isNotEmpty())
                                        <ul class="absolute z-20 mt-1 w-full bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl shadow-lg overflow-hidden">
                                            @foreach ($this->estudiantesEncontrados as $e)
                                                <li>
                                                    <button type="button" wire:click="elegirEstudiante({{ $e->id }})" class="w-full text-left px-3 py-2 text-sm hover:bg-lime-50 dark:hover:bg-gray-700">
                                                        {{ $e->nombre_completo }} <span class="text-gray-400 tabular-nums">· {{ $e->cedula }}</span>
                                                    </button>
                                                </li>
                                            @endforeach
                                        </ul>
                                    @elseif (mb_strlen(trim($buscarEstudiante)) >= 3)
                                        <p class="text-xs text-gray-500 mt-1">No se encontraron estudiantes.</p>
                                    @endif
                                </div>
                            @endif
                            @error('estudiante_id') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                        </div>
                    @endif
                </div>
            @endif

            {{-- Título y detalle --}}
            <div x-data>
                <div class="flex justify-between items-baseline">
                    <label class="{{ $label }}" for="np-titulo">Título</label>
                    <span class="text-[11px] tabular-nums text-gray-400" x-text="($wire.titulo || '').length + ' / {{ \App\Livewire\Administration\NotificacionesPush::MAX_TITULO }}'"></span>
                </div>
                <input id="np-titulo" type="text" wire:model="titulo" maxlength="{{ \App\Livewire\Administration\NotificacionesPush::MAX_TITULO }}"
                       placeholder="Ej.: Inscripciones abiertas para el período 2027-I" class="{{ $input }}">
                @error('titulo') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
            </div>

            <div x-data>
                <div class="flex justify-between items-baseline">
                    <label class="{{ $label }}" for="np-detalle">Detalle</label>
                    <span class="text-[11px] tabular-nums text-gray-400" x-text="($wire.detalle || '').length + ' / {{ \App\Livewire\Administration\NotificacionesPush::MAX_DETALLE }}'"></span>
                </div>
                <textarea id="np-detalle" wire:model="detalle" rows="6" maxlength="{{ \App\Livewire\Administration\NotificacionesPush::MAX_DETALLE }}"
                          placeholder="El texto completo. En la notificación se ven las primeras líneas; al tocarla se abre todo en la app."
                          class="{{ $input }} resize-y"></textarea>
                @error('detalle') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
            </div>

            {{-- Imagen --}}
            <div>
                <span class="{{ $label }}">Imagen <span class="normal-case font-normal text-gray-400">(opcional · se recorta a 2:1, 1200×600)</span></span>
                @if ($this->vistaPrevia)
                    <div class="relative rounded-xl overflow-hidden border border-gray-200 dark:border-gray-700 aspect-[2/1] bg-gray-100 dark:bg-gray-800">
                        <img src="{{ $this->vistaPrevia }}" alt="Vista previa" class="w-full h-full object-cover">
                        <button type="button" wire:click="quitarImagen" class="absolute top-2 right-2 px-3 py-1.5 rounded-lg bg-black/60 text-white text-xs font-semibold hover:bg-black/80">Quitar</button>
                    </div>
                @else
                    <label class="flex flex-col items-center justify-center gap-1.5 aspect-[4/1] rounded-xl border-2 border-dashed border-gray-300 dark:border-gray-700 text-gray-500 cursor-pointer hover:border-lime-500 hover:text-lime-700 transition">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M2.25 15.75l5.159-5.159a2.25 2.25 0 013.182 0l5.159 5.159m-1.5-1.5l1.409-1.409a2.25 2.25 0 013.182 0l2.909 2.909M3.75 21h16.5A2.25 2.25 0 0022.5 18.75V5.25A2.25 2.25 0 0020.25 3H3.75A2.25 2.25 0 001.5 5.25v13.5A2.25 2.25 0 003.75 21z"/></svg>
                        <span class="text-sm font-medium">Elegir imagen</span>
                        <span class="text-[11px] text-gray-400">JPG, PNG o WebP · máximo 5 MB</span>
                        <input type="file" wire:model="imagen" accept="image/jpeg,image/png,image/webp" class="sr-only">
                    </label>
                @endif
                <div wire:loading wire:target="imagen" class="text-xs text-gray-500 mt-1">Subiendo imagen…</div>
                @error('imagen') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
            </div>

            {{-- Cuándo --}}
            <div>
                <span class="{{ $label }}">Cuándo</span>
                <div class="flex flex-wrap gap-2">
                    @foreach (['ahora' => 'Enviar ahora', 'programar' => 'Programar fecha y hora'] as $valor => $nombre)
                        <label class="inline-flex items-center gap-2 px-3.5 py-2 rounded-xl border text-sm cursor-pointer
                                      {{ $cuando === $valor ? 'border-lime-500 bg-lime-50/60 dark:bg-lime-900/10 text-lime-800 dark:text-lime-300 font-semibold' : 'border-gray-200 dark:border-gray-700 text-gray-600 dark:text-gray-300' }}">
                            <input type="radio" wire:model.live="cuando" value="{{ $valor }}" class="text-lime-600 focus:ring-lime-500">
                            {{ $nombre }}
                        </label>
                    @endforeach
                </div>
                @if ($cuando === 'programar')
                    <input type="datetime-local" wire:model="programada_para" min="{{ now()->addMinutes(2)->format('Y-m-d\TH:i') }}"
                           max="{{ now()->addDays(\App\Livewire\Administration\NotificacionesPush::MAX_DIAS_PROGRAMAR)->format('Y-m-d\TH:i') }}"
                           class="{{ $input }} mt-2 sm:max-w-xs">
                    @error('programada_para') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                @endif
            </div>

            {{-- Alcance y botón --}}
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 pt-4 border-t border-gray-100 dark:border-gray-800">
                <p class="text-sm text-gray-600 dark:text-gray-300">
                    @if ($tipo === 'novedad')
                        Llega a <strong>todos los que tienen la app</strong>
                        @if ($this->alcance)<span class="text-gray-400">({{ $this->alcance['con_app'] }} estudiantes con sesión, más quienes la usan sin sesión)</span>@endif
                    @elseif ($this->alcance)
                        Llega a <strong class="tabular-nums">{{ $this->alcance['estudiantes'] }}</strong> {{ $this->alcance['estudiantes'] === 1 ? 'estudiante' : 'estudiantes' }};
                        <strong class="tabular-nums">{{ $this->alcance['con_app'] }}</strong> {{ $this->alcance['con_app'] === 1 ? 'tiene' : 'tienen' }} la app
                        @if ($audiencia !== 'todos' && $this->alcance['estudiantes'] > $this->alcance['con_app'])
                            <span class="block text-xs text-gray-400">Los demás la verán en su bandeja si instalan la app en los próximos 30 días.</span>
                        @endif
                    @else
                        <span class="text-gray-400">Elige a quién le llega.</span>
                    @endif
                </p>
                <button type="submit" wire:loading.attr="disabled" wire:target="enviar,imagen"
                        class="inline-flex items-center justify-center gap-2 bg-lime-600 text-white px-5 py-2.5 rounded-xl hover:bg-lime-700 transition font-semibold shadow-sm disabled:opacity-60">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 12L3.269 3.126A59.768 59.768 0 0121.485 12 59.77 59.77 0 013.27 20.876L5.999 12zm0 0h7.5"/></svg>
                    <span wire:loading.remove wire:target="enviar">{{ $editandoId ? 'Guardar cambios' : ($cuando === 'ahora' ? ($tipo === 'novedad' ? 'Publicar y enviar' : 'Enviar') : 'Programar') }}</span>
                    <span wire:loading wire:target="enviar">Procesando…</span>
                </button>
            </div>
        </form>

        {{-- Columna derecha --}}
        <div class="lg:col-span-2 space-y-5">

            {{-- Vista previa en el celular --}}
            <section class="bg-white dark:bg-gray-900 shadow-sm border border-gray-200 dark:border-gray-700 rounded-2xl p-5" x-data>
                <h3 class="text-sm font-bold text-gray-800 dark:text-gray-100 mb-3">Así llega al celular</h3>
                <div class="rounded-2xl bg-gray-100 dark:bg-gray-800 p-3">
                    <div class="rounded-xl bg-white dark:bg-gray-900 shadow-sm p-3">
                        <div class="flex items-center gap-2 text-[11px] text-gray-500 dark:text-gray-400">
                            <span class="w-4 h-4 rounded bg-lime-600"></span> ISTC · ahora
                        </div>
                        <p class="mt-1.5 text-sm font-semibold text-gray-900 dark:text-gray-100 line-clamp-1" x-text="$wire.titulo || 'Título de la notificación'"></p>
                        <p class="text-sm text-gray-600 dark:text-gray-300 line-clamp-2" x-text="$wire.detalle || 'Las primeras líneas del detalle.'"></p>
                        @if ($this->vistaPrevia)
                            <img src="{{ $this->vistaPrevia }}" alt="" class="mt-2 w-full aspect-[2/1] object-cover rounded-lg">
                        @endif
                    </div>
                </div>
                <p class="text-[11px] text-gray-400 mt-2">La imagen se ve al desplegar la notificación. Al tocarla se abre {{ $tipo === 'novedad' ? 'la novedad completa' : 'el detalle' }} en la app.</p>
            </section>

            {{-- En el inicio de la app ahora --}}
            <section class="bg-white dark:bg-gray-900 shadow-sm border border-gray-200 dark:border-gray-700 rounded-2xl p-5">
                <div class="flex items-baseline justify-between mb-3">
                    <h3 class="text-sm font-bold text-gray-800 dark:text-gray-100">En el inicio de la app ahora</h3>
                    <span class="text-xs text-gray-400 tabular-nums">{{ $this->carrusel->count() }} / {{ PushService::MAX_CARRUSEL }}</span>
                </div>
                @forelse ($this->carrusel as $n)
                    <div class="flex gap-3 py-2.5 {{ ! $loop->first ? 'border-t border-gray-100 dark:border-gray-800' : '' }}">
                        @if ($n->imagen_url)
                            <img src="{{ $n->imagen_url }}" alt="" class="w-20 aspect-[2/1] object-cover rounded-lg flex-shrink-0">
                        @else
                            <div class="w-20 aspect-[2/1] rounded-lg bg-violet-100 dark:bg-violet-900/30 flex-shrink-0"></div>
                        @endif
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-semibold text-gray-800 dark:text-gray-100 truncate">{{ $n->titulo }}</p>
                            <p class="text-xs text-gray-500">Sale del inicio el {{ $n->mostrar_hasta->format('d/m \a \l\a\s H:i') }}</p>
                        </div>
                        <button type="button" wire:click="quitarDelCarrusel({{ $n->id }})" wire:confirm="¿Quitar esta novedad del inicio de la app? Seguirá en el historial."
                                class="self-center text-xs px-2.5 py-1.5 rounded-lg bg-gray-100 dark:bg-gray-800 text-gray-600 dark:text-gray-300 hover:bg-red-50 hover:text-red-700">Quitar</button>
                    </div>
                @empty
                    <p class="text-sm text-gray-400">No hay novedades vigentes: el inicio de la app empieza en Noticias.</p>
                @endforelse
                <p class="text-[11px] text-gray-400 mt-2">Cada novedad dura {{ PushService::DIAS_NOVEDAD }} días. Al publicar una cuarta, sale la más antigua.</p>
            </section>

            {{-- Programadas --}}
            @if ($this->programadas->isNotEmpty())
                <section class="bg-white dark:bg-gray-900 shadow-sm border border-gray-200 dark:border-gray-700 rounded-2xl p-5">
                    <h3 class="text-sm font-bold text-gray-800 dark:text-gray-100 mb-3">Programadas</h3>
                    @foreach ($this->programadas as $n)
                        <div class="flex items-center gap-3 py-2.5 {{ ! $loop->first ? 'border-t border-gray-100 dark:border-gray-800' : '' }}">
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-semibold text-gray-800 dark:text-gray-100 truncate">{{ $n->titulo }}</p>
                                <p class="text-xs text-gray-500">
                                    <span class="tabular-nums">{{ $n->programada_para->format('d/m/Y H:i') }}</span> · {{ $n->tipo_label }}
                                </p>
                            </div>
                            <button type="button" wire:click="editar({{ $n->id }})" class="text-xs px-2.5 py-1.5 rounded-lg bg-indigo-50 dark:bg-indigo-900/30 text-indigo-700 dark:text-indigo-300 hover:bg-indigo-100">Editar</button>
                            <button type="button" wire:click="cancelar({{ $n->id }})" wire:confirm="¿Cancelar esta notificación programada?" class="text-xs px-2.5 py-1.5 rounded-lg bg-red-50 dark:bg-red-900/30 text-red-700 dark:text-red-300 hover:bg-red-100">Cancelar</button>
                        </div>
                    @endforeach
                </section>
            @endif
        </div>
    </div>
    @endif

    {{-- ════════════════════════════════════════════════════════════════
         PESTAÑA: HISTORIAL
         ════════════════════════════════════════════════════════════════ --}}
    @if ($pestana === 'historial')
    <div class="bg-white dark:bg-gray-900 shadow-sm border border-gray-200 dark:border-gray-700 rounded-2xl p-4">
        @if ($this->resumen['fallidas'] && $filtroEstado !== 'fallida')
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-4 px-4 py-3 rounded-xl bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 text-sm text-red-700 dark:text-red-300">
                <span>{{ $this->resumen['fallidas'] }} {{ $this->resumen['fallidas'] === 1 ? 'notificación no se pudo enviar' : 'notificaciones no se pudieron enviar' }} en los últimos 30 días (incluye automáticas).</span>
                <button type="button" wire:click="verFallidas" class="font-semibold hover:underline whitespace-nowrap">Ver fallidas</button>
            </div>
        @endif
        <div class="grid sm:grid-cols-3 gap-3 mb-4">
            <input type="search" wire:model.live.debounce.400ms="buscar" placeholder="Buscar por título" class="{{ $input }}">
            <select wire:model.live="filtroTipo" class="{{ $input }}">
                <option value="">Novedades y notificaciones a estudiantes</option>
                <option value="todos">Todos (también automáticas)</option>
                @foreach (Notificacion::TIPOS as $valor => $nombre)
                    <option value="{{ $valor }}">{{ $nombre }}</option>
                @endforeach
            </select>
            <select wire:model.live="filtroEstado" class="{{ $input }}">
                <option value="">Todos los estados</option>
                @foreach ($estados as $valor => [$nombre])
                    <option value="{{ $valor }}">{{ $nombre }}</option>
                @endforeach
            </select>
        </div>

        <div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-gray-800">
            <table class="min-w-full text-sm">
                <thead>
                    <tr class="bg-gray-900 dark:bg-black text-white text-xs uppercase tracking-wide">
                        <th class="px-4 py-3 text-left">Fecha</th>
                        <th class="px-4 py-3 text-left">Notificación</th>
                        <th class="px-4 py-3 text-left">A quién</th>
                        <th class="px-4 py-3 text-center">Estado</th>
                        <th class="px-3 py-3 text-right" title="Estudiantes con la notificación en su bandeja">Destinat.</th>
                        <th class="px-3 py-3 text-right" title="Tenían la app (se intentó enviar)">Intentados</th>
                        <th class="px-3 py-3 text-right" title="Google aceptó el envío">Aceptados</th>
                        <th class="px-3 py-3 text-right" title="La tocaron en el celular">Tocados</th>
                        <th class="px-3 py-3 text-right" title="La leyeron en la app">Leídos</th>
                        <th class="px-3 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                    @forelse ($this->historial as $n)
                        @php $fecha = $n->enviada_at ?? $n->programada_para ?? $n->created_at; @endphp
                        <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/50 transition">
                            <td class="px-4 py-3 whitespace-nowrap text-gray-700 dark:text-gray-300 tabular-nums">
                                {{ $fecha->format('d/m/Y') }}
                                <div class="text-xs text-gray-400">{{ $fecha->format('H:i') }}</div>
                            </td>
                            <td class="px-4 py-3 max-w-xs">
                                <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $tipos[$n->tipo] ?? 'bg-gray-100 text-gray-600' }}">{{ $n->tipo_label }}</span>
                                <p class="mt-1 font-medium text-gray-800 dark:text-gray-100 truncate">{{ $n->titulo }}</p>
                                @if ($n->creadaPor)<p class="text-xs text-gray-400 truncate">por {{ $n->creadaPor->nombre_completo }}</p>@endif
                            </td>
                            <td class="px-4 py-3 text-xs text-gray-600 dark:text-gray-400 max-w-[200px]">{{ $n->audiencia['etiqueta'] ?? '—' }}</td>
                            <td class="px-4 py-3 text-center">
                                <span class="px-2 py-0.5 rounded-full text-xs font-semibold whitespace-nowrap {{ $estados[$n->estado][1] ?? '' }}">{{ $estados[$n->estado][0] ?? $n->estado }}</span>
                            </td>
                            <td class="px-3 py-3 text-right tabular-nums text-gray-700 dark:text-gray-300">{{ $n->total_destinatarios }}</td>
                            <td class="px-3 py-3 text-right tabular-nums text-gray-700 dark:text-gray-300">{{ $n->total_intentados }}</td>
                            <td class="px-3 py-3 text-right tabular-nums text-gray-700 dark:text-gray-300">{{ $n->total_aceptados }}</td>
                            <td class="px-3 py-3 text-right tabular-nums">
                                {{ $n->total_tocados }} <span class="block text-[11px] text-gray-400">{{ $pct($n->total_tocados, $n->total_aceptados) }}</span>
                            </td>
                            <td class="px-3 py-3 text-right tabular-nums">
                                {{ $n->total_leidos }} <span class="block text-[11px] text-gray-400">{{ $pct($n->total_leidos, $n->total_aceptados) }}</span>
                            </td>
                            <td class="px-3 py-3 text-right whitespace-nowrap">
                                <button type="button" wire:click="verDetalle({{ $n->id }})" class="text-xs px-3 py-1.5 rounded-lg bg-indigo-50 dark:bg-indigo-900/30 text-indigo-700 dark:text-indigo-300 hover:bg-indigo-100">Ver</button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="px-4 py-12 text-center text-gray-400 text-sm">Todavía no hay notificaciones.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $this->historial->links() }}</div>
        <p class="text-[11px] text-gray-400 mt-2">Tocados y leídos se cuentan sobre los aceptados. En las novedades y noticias públicas solo se cuentan los estudiantes con sesión en la app. El detalle por estudiante se guarda {{ PushService::DIAS_BANDEJA }} días; los totales quedan siempre.</p>
    </div>
    @endif

    {{-- ════════════════════════════════════════════════════════════════
         PESTAÑA: ENVÍOS AUTOMÁTICOS
         ════════════════════════════════════════════════════════════════ --}}
    @if ($pestana === 'automaticos')
    <div class="bg-white dark:bg-gray-900 shadow-sm border border-gray-200 dark:border-gray-700 rounded-2xl p-5">
        <p class="text-sm text-gray-500 dark:text-gray-400 mb-4">Notificaciones que Ohana envía sola cuando pasa algo. Lo que ocurra con un switch apagado no se envía, tampoco después al encenderlo. Los envíos manuales no dependen de estos switches.</p>
        <div class="grid md:grid-cols-2 gap-3">
            @foreach (PushAutomatico::SWITCHES as $clave => [$nombre, $descripcion])
                @php $encendido = PushAutomatico::activo($clave); @endphp
                <div class="flex items-start justify-between gap-4 p-4 rounded-xl border {{ $encendido ? 'border-lime-200 dark:border-lime-900 bg-lime-50/40 dark:bg-lime-900/10' : 'border-gray-200 dark:border-gray-700' }}">
                    <div>
                        <p class="text-sm font-semibold text-gray-800 dark:text-gray-100">{{ $nombre }}</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ $descripcion }}</p>
                        <p class="text-[11px] mt-1.5 font-semibold {{ $encendido ? 'text-lime-700 dark:text-lime-400' : 'text-gray-400' }}">{{ $encendido ? 'Encendido' : 'Apagado' }}</p>
                    </div>
                    <button type="button" role="switch" aria-checked="{{ $encendido ? 'true' : 'false' }}" aria-label="{{ $nombre }}"
                            wire:click="cambiarSwitch('{{ $clave }}')" wire:loading.attr="disabled"
                            class="relative inline-flex h-6 w-11 flex-shrink-0 rounded-full transition focus:outline-none focus:ring-2 focus:ring-lime-500 focus:ring-offset-2 dark:focus:ring-offset-gray-900 {{ $encendido ? 'bg-lime-600' : 'bg-gray-300 dark:bg-gray-600' }}">
                        <span class="inline-block h-5 w-5 mt-0.5 rounded-full bg-white shadow transform transition {{ $encendido ? 'translate-x-5' : 'translate-x-0.5' }}"></span>
                    </button>
                </div>
            @endforeach
        </div>
    </div>
    @endif
</div>

{{-- ════════════════════════════════════════════════════════════════
     MODAL: DETALLE DE UNA NOTIFICACIÓN
     ════════════════════════════════════════════════════════════════ --}}
@if ($this->detalleVisto)
    @php $d = $this->detalleVisto; @endphp
    <div class="fixed inset-0 z-50 flex items-center justify-center p-4" x-data x-on:keydown.escape.window="$wire.cerrarDetalle()">
        <div class="absolute inset-0 bg-black/60 backdrop-blur-sm" wire:click="cerrarDetalle"></div>
        <div class="relative z-10 w-full max-w-3xl max-h-[90vh] overflow-y-auto bg-white dark:bg-gray-900 rounded-2xl shadow-2xl">
            <div class="flex items-start justify-between gap-4 px-6 py-4 border-b border-gray-200 dark:border-gray-700">
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $tipos[$d->tipo] ?? '' }}">{{ $d->tipo_label }}</span>
                        <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $estados[$d->estado][1] ?? '' }}">{{ $estados[$d->estado][0] ?? $d->estado }}</span>
                    </div>
                    <h3 class="mt-1.5 text-lg font-bold text-gray-800 dark:text-gray-100">{{ $d->titulo }}</h3>
                    <p class="text-xs text-gray-500">
                        {{ $d->audiencia['etiqueta'] ?? '—' }}
                        @if ($d->enviada_at) · enviada el {{ $d->enviada_at->format('d/m/Y H:i') }} @elseif ($d->programada_para) · programada para el {{ $d->programada_para->format('d/m/Y H:i') }} @endif
                        @if ($d->creadaPor) · por {{ $d->creadaPor->nombre_completo }} @endif
                    </p>
                </div>
                <button type="button" wire:click="cerrarDetalle" class="p-1.5 rounded-lg text-gray-400 hover:text-gray-700 hover:bg-gray-100 dark:hover:bg-gray-800" aria-label="Cerrar">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>

            <div class="p-6 space-y-5">
                @if ($d->error)
                    <div class="px-4 py-3 rounded-xl bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 text-sm text-red-700 dark:text-red-300">
                        <strong>Motivo del fallo:</strong> {{ $d->error }}
                    </div>
                @endif

                <div class="grid md:grid-cols-2 gap-5">
                    <div class="space-y-3">
                        @if ($d->imagen_url)
                            <img src="{{ $d->imagen_url }}" alt="" class="w-full aspect-[2/1] object-cover rounded-xl">
                        @endif
                        <p class="text-sm text-gray-700 dark:text-gray-300 whitespace-pre-line">{{ $d->detalle ?: $d->cuerpo }}</p>
                    </div>

                    {{-- Embudo de indicadores --}}
                    <div class="space-y-2.5">
                        @php $base = max(1, $d->total_destinatarios); @endphp
                        @foreach ([
                            ['Destinatarios', $d->total_destinatarios, 'en su bandeja de la app', 'bg-gray-400'],
                            ['Intentados', $d->total_intentados, 'tenían la app', 'bg-indigo-400'],
                            ['Aceptados por Google', $d->total_aceptados, 'salió hacia el celular', 'bg-sky-500'],
                            ['Tocados', $d->total_tocados, 'la abrieron desde la notificación', 'bg-lime-500'],
                            ['Leídos', $d->total_leidos, 'la vieron en la app', 'bg-emerald-600'],
                        ] as [$t, $v, $s, $color])
                            <div>
                                <div class="flex justify-between text-xs">
                                    <span class="font-semibold text-gray-700 dark:text-gray-200">{{ $t }} <span class="font-normal text-gray-400">· {{ $s }}</span></span>
                                    <span class="tabular-nums font-semibold text-gray-800 dark:text-gray-100">{{ $v }}</span>
                                </div>
                                <div class="h-2 mt-1 rounded-full bg-gray-100 dark:bg-gray-800 overflow-hidden">
                                    <div class="h-full rounded-full {{ $color }}" style="width: {{ min(100, round($v * 100 / $base)) }}%"></div>
                                </div>
                            </div>
                        @endforeach
                        @if ($d->tema)
                            <p class="text-[11px] text-gray-400 pt-1">Es pública: también llegó a quienes usan la app sin sesión, que no se pueden contar.</p>
                        @endif
                    </div>
                </div>

                <div class="flex flex-wrap gap-2">
                    @if ($d->es_programada)
                        <button type="button" wire:click="editar({{ $d->id }})" x-on:click="$wire.cerrarDetalle()" class="text-xs px-3 py-1.5 rounded-lg bg-indigo-50 text-indigo-700 hover:bg-indigo-100">Editar</button>
                        <button type="button" wire:click="cancelar({{ $d->id }})" wire:confirm="¿Cancelar esta notificación programada?" class="text-xs px-3 py-1.5 rounded-lg bg-red-50 text-red-700 hover:bg-red-100">Cancelar</button>
                    @endif
                    @if ($d->estado === 'fallida')
                        <button type="button" wire:click="reintentar({{ $d->id }})" class="text-xs px-3 py-1.5 rounded-lg bg-amber-50 text-amber-700 hover:bg-amber-100">Reintentar</button>
                    @endif
                    @if ($d->tipo === 'novedad' && $d->mostrar_hasta?->isFuture() && ! $d->es_programada)
                        <button type="button" wire:click="quitarDelCarrusel({{ $d->id }})" wire:confirm="¿Quitar esta novedad del inicio de la app?" class="text-xs px-3 py-1.5 rounded-lg bg-gray-100 text-gray-700 hover:bg-gray-200">Quitar del inicio</button>
                    @endif
                </div>

                {{-- Detalle por estudiante (30 días) --}}
                @if ($this->destinatariosVistos && $this->destinatariosVistos->total())
                    <div>
                        <h4 class="text-sm font-bold text-gray-800 dark:text-gray-100 mb-2">Por estudiante</h4>
                        <div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-gray-800">
                            <table class="min-w-full text-xs">
                                <thead class="bg-gray-50 dark:bg-gray-800 text-gray-500 uppercase tracking-wide">
                                    <tr>
                                        <th class="px-3 py-2 text-left">Estudiante</th>
                                        <th class="px-3 py-2 text-left">Estado</th>
                                        <th class="px-3 py-2 text-right">Cuándo</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                    @foreach ($this->destinatariosVistos as $fila)
                                        @php
                                            [$estadoFila, $claseFila, $cuandoFila] = match (true) {
                                                (bool) $fila->tocada_at   => ['La tocó', 'text-lime-700 dark:text-lime-400', $fila->tocada_at],
                                                (bool) $fila->leida_at    => ['La leyó en la app', 'text-emerald-700 dark:text-emerald-400', $fila->leida_at],
                                                (bool) $fila->aceptada_at => ['Enviada a su celular', 'text-sky-700 dark:text-sky-400', $fila->aceptada_at],
                                                $fila->intentado          => ['No se pudo entregar', 'text-red-600', null],
                                                default                   => ['Sin la app', 'text-gray-400', null],
                                            };
                                        @endphp
                                        <tr>
                                            <td class="px-3 py-2 text-gray-700 dark:text-gray-300">{{ $fila->user?->nombre_completo ?? 'Usuario eliminado' }} <span class="text-gray-400 tabular-nums">{{ $fila->user?->cedula }}</span></td>
                                            <td class="px-3 py-2 font-semibold {{ $claseFila }}">{{ $estadoFila }}</td>
                                            <td class="px-3 py-2 text-right text-gray-500 tabular-nums">{{ $cuandoFila?->format('d/m H:i') ?? '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <div class="mt-3">{{ $this->destinatariosVistos->links() }}</div>
                    </div>
                @elseif (! $d->es_programada && $d->created_at->lt(now()->subDays(PushService::DIAS_BANDEJA)))
                    <p class="text-xs text-gray-400">El detalle por estudiante se borró a los {{ PushService::DIAS_BANDEJA }} días; los totales se conservan.</p>
                @endif
            </div>
        </div>
    </div>
@endif
</div>
