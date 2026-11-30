{{-- Cuadre de carrera de un estudiante (CuadreCarreraService::enCarrera). --}}
@props(['cuadre'])

@php
    $usd = fn($v) => '$' . number_format((float) $v, 2);
    $tono = fn(string $estado) => match ($estado) {
        'cobro_de_mas' => 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300',
        'falta_cobrar' => 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
        'en_curso'     => 'bg-sky-100 text-sky-700 dark:bg-sky-900/40 dark:text-sky-300',
        default        => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300',
    };
    $estados = \App\Services\CuadreCarreraService::ESTADOS;
    $m = $cuadre['matricula'];
    $c = $cuadre['colegiatura'];
@endphp

<div {{ $attributes->merge(['class' => 'rounded-xl border border-gray-200 dark:border-slate-700/60 bg-white dark:bg-slate-900 p-4']) }}>
    <div class="flex items-start justify-between gap-3 flex-wrap mb-3">
        <div>
            <h4 class="text-sm font-semibold text-gray-800 dark:text-gray-100">Cuadre de carrera · {{ $cuadre['carrera'] }}</h4>
            <p class="text-xs text-gray-500 dark:text-gray-400">
                {{ $cuadre['proceso'] }}
                @if ($cuadre['exonerados'] > 0)
                    · exoneró {{ $cuadre['exonerados'] }} {{ $cuadre['exonerados'] === 1 ? 'semestre' : 'semestres' }}
                @endif
                · cursa {{ $cuadre['semestres'] }} · {{ $cuadre['matriculas'] }} {{ $cuadre['matriculas'] === 1 ? 'matrícula generada' : 'matrículas generadas' }}
            </p>
        </div>
        <span class="px-2.5 py-1 rounded-full text-xs font-semibold {{ $tono($cuadre['estado']) }}">{{ $cuadre['estado_texto'] }}</span>
    </div>

    <div class="overflow-x-auto">
        <table class="min-w-full text-xs tabular-nums">
            <thead>
                <tr class="text-left text-gray-500 dark:text-gray-400 uppercase tracking-wide">
                    <th class="py-1.5 pr-3 font-semibold">Concepto</th>
                    <th class="py-1.5 pr-3 font-semibold text-right">Corresponde</th>
                    <th class="py-1.5 pr-3 font-semibold text-right">Generado</th>
                    <th class="py-1.5 pr-3 font-semibold text-right">Pagado</th>
                    <th class="py-1.5 pr-3 font-semibold text-right">Pendiente</th>
                    <th class="py-1.5 font-semibold">Estado</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-slate-800 text-gray-700 dark:text-gray-200">
                <tr>
                    <td class="py-2 pr-3">
                        Matrícula
                        <span class="block text-[11px] text-gray-400">10% del costo de la carrera</span>
                    </td>
                    <td class="py-2 pr-3 text-right">{{ $usd($m['esperado']) }}</td>
                    <td class="py-2 pr-3 text-right">
                        {{ $usd($m['generado']) }}
                        @if ($m['reservado'] > 0)
                            <span class="block text-[11px] text-emerald-600 dark:text-emerald-400">+ {{ $usd($m['reservado']) }} adelantado</span>
                        @endif
                    </td>
                    <td class="py-2 pr-3 text-right">{{ $usd($m['pagado']) }}</td>
                    <td class="py-2 pr-3 text-right">{{ $usd($m['pendiente']) }}</td>
                    <td class="py-2"><span class="px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $tono($m['estado']) }}">{{ $estados[$m['estado']] }}</span></td>
                </tr>
                <tr>
                    <td class="py-2 pr-3">
                        Colegiatura
                        <span class="block text-[11px] text-gray-400">{{ $cuadre['usa_arancel_convalidacion'] ? 'Arancel Convalidación' : 'Costo de la carrera' }}, antes de becas y convenios</span>
                    </td>
                    <td class="py-2 pr-3 text-right">{{ $usd($c['esperado']) }}</td>
                    <td class="py-2 pr-3 text-right">
                        {{ $usd($c['generado']) }}
                        @if ($c['descuentos'] > 0)
                            <span class="block text-[11px] text-violet-600 dark:text-violet-400">− {{ $usd($c['descuentos']) }} becas/convenios</span>
                        @endif
                    </td>
                    <td class="py-2 pr-3 text-right">{{ $usd($c['pagado']) }}</td>
                    <td class="py-2 pr-3 text-right">{{ $usd($c['pendiente']) }}</td>
                    <td class="py-2"><span class="px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $tono($c['estado']) }}">{{ $estados[$c['estado']] }}</span></td>
                </tr>
            </tbody>
        </table>
    </div>

    <p class="mt-3 text-xs text-gray-600 dark:text-gray-300">{{ $cuadre['explicacion'] }}</p>
    <p class="mt-1 text-[11px] text-gray-400">
        Compara con el precio actual de la carrera. No cuentan arrastres, reintegros, inscripción ni multas{{ $cuadre['retiradas'] > 0
            ? ', ni ' . $cuadre['retiradas'] . ($cuadre['retiradas'] === 1 ? ' matrícula retirada' : ' matrículas retiradas') . ' (se vuelven a cobrar)'
            : '' }}.
    </p>
</div>
