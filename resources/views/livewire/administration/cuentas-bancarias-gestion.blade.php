@php
    $input = 'w-full rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 text-sm text-gray-800 dark:text-gray-100 px-3 py-2.5 focus:border-blue-500 focus:ring-blue-500';
    $label = 'block text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400 mb-1.5';
@endphp

<div class="bg-white dark:bg-gray-900 rounded-2xl border border-gray-200 dark:border-gray-700 shadow-sm p-6 space-y-5">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 border-b border-gray-100 dark:border-gray-700 pb-3">
        <div>
            <h3 class="text-base font-bold text-gray-800 dark:text-gray-100">Cuentas bancarias</h3>
            <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                Donde transfieren o depositan los estudiantes. Las marcadas "Mostrar a los estudiantes" aparecen, en este orden,
                arriba del formulario de pago del portal web y de la app. Cada cambio queda en la auditoría.
            </p>
        </div>
        @unless ($mostrarFormulario)
            <button wire:click="nueva" type="button"
                class="inline-flex items-center justify-center gap-2 bg-blue-600 text-white px-4 py-2 rounded-xl hover:bg-blue-700 transition text-sm font-semibold">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                Agregar cuenta
            </button>
        @endunless
    </div>

    {{-- Formulario --}}
    @if ($mostrarFormulario)
        <form wire:submit="guardar" class="rounded-xl border border-blue-200 dark:border-blue-900 bg-blue-50/40 dark:bg-blue-900/10 p-4 space-y-4">
            <p class="text-sm font-semibold text-gray-800 dark:text-gray-100">{{ $editandoId ? 'Editar cuenta' : 'Nueva cuenta' }}</p>
            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="{{ $label }}" for="cb-banco">Banco o cooperativa</label>
                    <input id="cb-banco" type="text" wire:model="banco" maxlength="100" placeholder="Banco Pichincha" class="{{ $input }}">
                    @error('banco') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="{{ $label }}" for="cb-tipo">Tipo de cuenta</label>
                    <select id="cb-tipo" wire:model="tipo_cuenta" class="{{ $input }}">
                        @foreach (\App\Models\CuentaBancaria::TIPOS as $t)
                            <option value="{{ $t }}">{{ $t }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="{{ $label }}" for="cb-numero">Número de cuenta</label>
                    <input id="cb-numero" type="text" inputmode="numeric" wire:model="numero" maxlength="40" placeholder="2201234567" class="{{ $input }} font-mono tabular-nums">
                    @error('numero') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="{{ $label }}" for="cb-titular">Titular</label>
                    <input id="cb-titular" type="text" wire:model="titular" maxlength="150" placeholder="Instituto Superior Tecnológico Cumandá" class="{{ $input }}">
                    @error('titular') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="{{ $label }}" for="cb-ident">RUC o cédula del titular <span class="normal-case font-normal text-gray-400">(opcional)</span></label>
                    <input id="cb-ident" type="text" inputmode="numeric" wire:model="identificacion" maxlength="13" class="{{ $input }} font-mono tabular-nums">
                    @error('identificacion') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="{{ $label }}" for="cb-nota">Nota para el estudiante <span class="normal-case font-normal text-gray-400">(opcional)</span></label>
                    <input id="cb-nota" type="text" wire:model="nota" maxlength="200" placeholder="Solo transferencias desde el mismo banco" class="{{ $input }}">
                    @error('nota') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
            </div>
            <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200 cursor-pointer">
                <input type="checkbox" wire:model="visible" class="rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                Mostrar a los estudiantes
            </label>
            <div class="flex gap-2 justify-end">
                <button type="button" wire:click="cancelar" class="px-4 py-2 rounded-xl text-sm font-semibold text-gray-600 hover:bg-gray-100 dark:hover:bg-gray-800">Cancelar</button>
                <button type="submit" class="px-4 py-2 rounded-xl text-sm font-semibold bg-blue-600 text-white hover:bg-blue-700">Guardar</button>
            </div>
        </form>
    @endif

    {{-- Lista --}}
    <div class="space-y-2">
        @forelse ($this->cuentas as $c)
            <div class="flex flex-col sm:flex-row sm:items-center gap-3 rounded-xl border px-4 py-3
                        {{ $c->visible ? 'border-green-200 dark:border-green-900 bg-green-50/40 dark:bg-green-900/10' : 'border-gray-200 dark:border-gray-700' }}">
                <div class="flex sm:flex-col gap-1">
                    <button type="button" wire:click="mover({{ $c->id }}, -1)" @disabled($loop->first) aria-label="Subir"
                        class="p-1 rounded text-gray-400 hover:text-gray-700 disabled:opacity-30">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 15l7-7 7 7"/></svg>
                    </button>
                    <button type="button" wire:click="mover({{ $c->id }}, 1)" @disabled($loop->last) aria-label="Bajar"
                        class="p-1 rounded text-gray-400 hover:text-gray-700 disabled:opacity-30">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                    </button>
                </div>
                <div class="min-w-0 flex-1 text-sm">
                    <p class="font-semibold text-gray-800 dark:text-gray-100">{{ $c->banco }} <span class="font-normal text-gray-500">· {{ $c->tipo_cuenta }}</span></p>
                    <p class="font-mono font-bold text-gray-900 dark:text-gray-100 tabular-nums">{{ $c->numero }}</p>
                    <p class="text-xs text-gray-500 truncate">{{ $c->titular }}@if ($c->identificacion) · {{ $c->identificacion }}@endif</p>
                    @if ($c->nota) <p class="text-xs text-amber-700 dark:text-amber-400">{{ $c->nota }}</p> @endif
                </div>
                <div class="flex items-center gap-2 flex-wrap">
                    <button type="button" wire:click="alternarVisible({{ $c->id }})" role="switch" aria-checked="{{ $c->visible ? 'true' : 'false' }}"
                        class="inline-flex items-center gap-2 text-xs font-semibold px-3 py-1.5 rounded-lg
                               {{ $c->visible ? 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300' : 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300' }}">
                        <span class="w-2 h-2 rounded-full {{ $c->visible ? 'bg-green-600' : 'bg-gray-400' }}"></span>
                        {{ $c->visible ? 'Visible para estudiantes' : 'Oculta' }}
                    </button>
                    <button type="button" wire:click="editar({{ $c->id }})"
                        class="text-xs px-3 py-1.5 rounded-lg bg-indigo-50 dark:bg-indigo-900/30 text-indigo-700 dark:text-indigo-300 hover:bg-indigo-100">Editar</button>
                    <button type="button" wire:click="eliminar({{ $c->id }})" wire:confirm="¿Eliminar la cuenta {{ $c->banco }} {{ $c->numero }}? Si solo quieres que no la vean, ocúltala."
                        class="text-xs px-3 py-1.5 rounded-lg bg-red-50 dark:bg-red-900/30 text-red-700 dark:text-red-300 hover:bg-red-100">Eliminar</button>
                </div>
            </div>
        @empty
            <p class="text-sm text-gray-400 py-6 text-center">No hay cuentas registradas. Los estudiantes no verán datos bancarios al pagar.</p>
        @endforelse
    </div>
</div>
