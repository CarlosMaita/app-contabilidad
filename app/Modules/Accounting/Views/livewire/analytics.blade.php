<div>
    <x-page-header title="Analíticas" route="/analytics · Analytics" />

    <div class="flex flex-col gap-4 p-4 sm:p-6">
        @php($money = fn ($v) => number_format((float) $v, 2, ',', '.'))
        @php($short = fn ($v) => number_format((float) $v, 0, ',', '.'))
        @php($fmtDate = fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('d/m/Y'))
        @php($unit = $report['grain'] === 'week' ? 'semana' : 'mes')

        {{-- Filtros: una fila, arriba de todo --}}
        <div class="flex flex-wrap items-end gap-3">
            <div>
                <x-input-label value="Período" class="text-[10px]" />
                <select wire:model.live="range" class="wf-input mt-1 w-auto pr-8">
                    @foreach ($ranges as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            @if ($range === 'custom')
                <div>
                    <x-input-label value="Desde" class="text-[10px]" />
                    <x-text-input type="date" class="mt-1 w-[150px]" wire:model.live="from" />
                </div>
                <div>
                    <x-input-label value="Hasta" class="text-[10px]" />
                    <x-text-input type="date" class="mt-1 w-[150px]" wire:model.live="to" />
                </div>
            @endif
            <div>
                <x-input-label value="Agrupar por" class="text-[10px]" />
                <div class="mt-1 flex border-2 border-ink">
                    @foreach (['week' => 'Semana', 'month' => 'Mes'] as $key => $label)
                        <button type="button" wire:click="$set('grain', '{{ $key }}')"
                                class="px-3 py-1.5 text-[13px] font-extrabold {{ $grain === $key ? 'bg-ink text-ground' : 'bg-white hover:bg-neutral-100' }}">{{ $label }}</button>
                    @endforeach
                </div>
            </div>
            <label class="mb-1.5 inline-flex items-center gap-2 text-sm">
                <input type="checkbox" wire:model.live="compare" class="border-neutral-400 text-accent focus:ring-accent" style="border-radius: 0">
                Comparar con el período anterior
            </label>
            <div class="mb-1.5 text-xs text-neutral-600 sm:ml-auto">
                {{ $fmtDate($report['from']) }} – {{ $fmtDate($report['to']) }}
                @if ($compare)
                    <span class="text-neutral-500">· vs {{ $fmtDate($report['previous']['from']) }} – {{ $fmtDate($report['previous']['to']) }}</span>
                @endif
            </div>
        </div>

        {{-- Indicadores: al tocar uno se grafica abajo (como las pestañas de GA) --}}
        <div class="grid grid-cols-2 border-2 border-ink sm:grid-cols-3 lg:grid-cols-6" role="tablist">
            @foreach (['cash_in', 'cash_out', 'income', 'expense', 'net', 'cash'] as $key)
                @php($delta = \App\Modules\Accounting\Services\AnalyticsService::delta($report['totals'][$key], $report['previousTotals'][$key]))
                @php($better = $metrics[$key]['better'])
                @php($good = $delta !== null && $delta != 0 && (($delta > 0) === ($better === 'up')))
                <button type="button" role="tab" aria-selected="{{ $metric === $key ? 'true' : 'false' }}" wire:click="selectMetric('{{ $key }}')"
                        class="relative border-b border-r border-neutral-300 p-3 text-left transition sm:p-4 {{ $metric === $key ? 'bg-white' : 'bg-neutral-50 hover:bg-white' }}">
                    @if ($metric === $key)
                        <span class="absolute inset-x-0 top-0 h-1 bg-accent"></span>
                    @endif
                    <span class="kicker block">{{ $metrics[$key]['label'] }}</span>
                    <span class="mt-1 block truncate font-mono text-[16px] font-extrabold leading-tight sm:text-[19px]" title="{{ $money($report['totals'][$key]) }}">{{ $short($report['totals'][$key]) }}</span>
                    <span class="mt-1 flex items-center gap-1 text-[11px] text-neutral-700">
                        @if ($delta === null)
                            <span class="text-neutral-500">sin base anterior</span>
                        @else
                            <span aria-hidden="true" style="color: {{ $delta == 0 ? '#6b6866' : ($good ? '#0ca30c' : '#d03b3b') }}">{{ $delta > 0 ? '▲' : ($delta < 0 ? '▼' : '■') }}</span>
                            <span>{{ number_format(abs($delta), 1, ',', '.') }} %</span>
                            <span class="text-neutral-500">{{ $delta == 0 ? 'igual' : ($good ? 'mejor' : 'peor') }} que antes</span>
                        @endif
                    </span>
                </button>
            @endforeach
        </div>

        {{-- Gráfico principal --}}
        <section class="panel">
            <div class="panel-head flex flex-wrap items-center gap-x-4 gap-y-1">
                <span class="panel-title">{{ $metrics[$metric]['label'] }} por {{ $unit }}</span>
                <span class="flex items-center gap-1.5 text-xs text-neutral-700">
                    <span class="inline-block h-0.5 w-4" style="background: {{ $main['series'][0]['color'] }}"></span> Período actual
                </span>
                @if ($compare)
                    <span class="flex items-center gap-1.5 text-xs text-neutral-700">
                        <span class="inline-block w-4 border-t-2 border-dashed" style="border-color: {{ $main['series'][0]['color'] }}"></span> Período anterior
                    </span>
                @endif
            </div>
            <div class="h-[260px] p-3 sm:h-[300px] sm:p-4" wire:key="main-{{ $chartKey }}" x-data="analyticsChart(@js($main))">
                <canvas x-ref="canvas" role="img" aria-label="{{ $metrics[$metric]['label'] }} por {{ $unit }}"></canvas>
            </div>
            <details class="border-t border-neutral-200 px-4 py-2 text-sm">
                <summary class="cursor-pointer text-xs font-extrabold text-accent">Ver como tabla</summary>
                <div class="mt-2 overflow-x-auto">
                    <table class="w-full text-[13px]">
                        <thead>
                            <tr class="border-b-2 border-ink">
                                <th class="th">{{ ucfirst($unit) }}</th>
                                <th class="th text-right">{{ $metrics[$metric]['label'] }}</th>
                                @if ($compare)
                                    <th class="th text-right">Período anterior</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($report['buckets'] as $i => $bucket)
                                <tr class="border-b border-neutral-200">
                                    <td class="px-4 py-1.5">{{ $bucket['label'] }}</td>
                                    <td class="px-4 py-1.5 text-right font-mono">{{ $money($report['series'][$metric][$i]) }}</td>
                                    @if ($compare)
                                        <td class="px-4 py-1.5 text-right font-mono text-neutral-600">{{ $money($report['previousSeries'][$metric][$i]) }} <span class="text-[11px]">({{ $report['previousBuckets'][$i]['label'] }})</span></td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        </section>

        <div class="grid gap-4 lg:grid-cols-2">
            {{-- Entradas vs salidas --}}
            <section class="panel">
                <div class="panel-head flex flex-wrap items-center gap-x-3 gap-y-2">
                    <span class="panel-title">{{ $metrics[$inKey]['label'] }} vs {{ mb_strtolower($metrics[$outKey]['label']) }}</span>
                    <div class="ml-auto flex border-2 border-ink">
                        @foreach (['cash' => 'Efectivo', 'pnl' => 'Resultado'] as $key => $label)
                            <button type="button" wire:click="$set('flow', '{{ $key }}')"
                                    class="px-2.5 py-1 text-xs font-extrabold {{ $flow === $key ? 'bg-ink text-ground' : 'bg-white hover:bg-neutral-100' }}">{{ $label }}</button>
                        @endforeach
                    </div>
                </div>
                <div class="flex flex-wrap gap-4 px-4 pt-3 text-xs text-neutral-700">
                    @foreach ($bars['series'] as $s)
                        <span class="flex items-center gap-1.5"><span class="inline-block h-2.5 w-2.5 rounded-sm" style="background: {{ $s['color'] }}"></span>{{ $s['label'] }}: <span class="font-mono font-extrabold text-ink">{{ $money(array_sum($s['data'])) }}</span></span>
                    @endforeach
                </div>
                <div class="h-[240px] p-3 sm:p-4" wire:key="bars-{{ $chartKey }}" x-data="analyticsChart(@js($bars))">
                    <canvas x-ref="canvas" role="img" aria-label="{{ $metrics[$inKey]['label'] }} y {{ $metrics[$outKey]['label'] }} por {{ $unit }}"></canvas>
                </div>
            </section>

            {{-- Actividad por tipo de operación --}}
            <section class="panel">
                <div class="panel-head flex items-center">
                    <span class="panel-title">Actividad por tipo</span>
                    <span class="ml-auto text-xs text-neutral-700"><span class="font-mono font-extrabold text-ink">{{ $report['totals']['entries'] }}</span> asientos</span>
                </div>
                @if ($report['activity'] === [])
                    <p class="p-6 text-center text-sm text-neutral-600">Sin movimientos en el período.</p>
                @else
                    <table class="w-full text-[13px]">
                        <thead>
                            <tr class="border-b-2 border-ink">
                                <th class="th">Origen</th>
                                <th class="th text-right">Asientos</th>
                                <th class="th text-right">Monto</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($report['activity'] as $row)
                                <tr class="row-hover">
                                    <td class="td">{{ $row['label'] }}</td>
                                    <td class="td text-right font-mono">{{ $row['count'] }}</td>
                                    <td class="td text-right font-mono">{{ $money($row['amount']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </section>
        </div>

        <div class="grid gap-4 lg:grid-cols-2">
            @foreach ([['Gastos por cuenta', $report['expenseBreakdown'], $colors['out'], 'down'], ['Ingresos por cuenta', $report['incomeBreakdown'], $colors['in'], 'up']] as [$title, $rows, $color, $better])
                <section class="panel">
                    <div class="panel-head"><span class="panel-title">{{ $title }}</span></div>
                    @if ($rows === [])
                        <p class="p-6 text-center text-sm text-neutral-600">Sin movimientos en el período.</p>
                    @else
                        <ul class="flex flex-col gap-3 p-4">
                            @foreach ($rows as $row)
                                @php($d = \App\Modules\Accounting\Services\AnalyticsService::delta($row['amount'], $row['previous']))
                                <li>
                                    <div class="flex items-baseline gap-3 text-[13px]">
                                        <span class="min-w-0 grow truncate">{{ $row['label'] }}</span>
                                        <span class="shrink-0 font-mono font-extrabold">{{ $money($row['amount']) }}</span>
                                    </div>
                                    <div class="mt-1 h-2 bg-neutral-200">
                                        <div class="h-2 rounded-r-sm" style="width: {{ max($row['share'], 1) }}%; background: {{ $color }}"></div>
                                    </div>
                                    <div class="mt-0.5 flex justify-between text-[11px] text-neutral-600">
                                        <span>{{ number_format($row['share'], 1, ',', '.') }} % del total</span>
                                        @if ($compare)
                                            <span>
                                                @if ($d === null)
                                                    nuevo en el período
                                                @else
                                                    {{ $d > 0 ? '▲' : ($d < 0 ? '▼' : '■') }} {{ number_format(abs($d), 1, ',', '.') }} % vs anterior
                                                @endif
                                            </span>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            @endforeach
        </div>

        <div class="grid gap-4 lg:grid-cols-2">
            @if ($report['members'] !== [])
                <section class="panel">
                    <div class="panel-head"><span class="panel-title">Por miembro</span></div>
                    <table class="w-full text-[13px]">
                        <thead>
                            <tr class="border-b-2 border-ink">
                                <th class="th">Miembro</th>
                                <th class="th text-right">Asientos cargados</th>
                                <th class="th text-right">Aportes</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($report['members'] as $member)
                                <tr class="row-hover">
                                    <td class="td font-extrabold">{{ $member['name'] }}</td>
                                    <td class="td text-right font-mono">{{ $member['entries'] }}</td>
                                    <td class="td text-right font-mono">{{ $money($member['contributions']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </section>
            @endif

            <section class="panel">
                <div class="panel-head"><span class="panel-title">Movimientos más grandes</span></div>
                @if ($report['largest'] === [])
                    <p class="p-6 text-center text-sm text-neutral-600">Sin movimientos en el período.</p>
                @else
                    <ul class="divide-y divide-neutral-200">
                        @foreach ($report['largest'] as $entry)
                            <li class="flex items-baseline gap-3 px-4 py-2 text-[13px]">
                                <span class="shrink-0 font-mono text-[11px] text-neutral-600">#{{ $entry['number'] }} · {{ $fmtDate($entry['date']) }}</span>
                                <span class="min-w-0 grow truncate">{{ $entry['description'] }}</span>
                                <span class="shrink-0 font-mono font-extrabold">{{ $money($entry['amount']) }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        </div>

        <p class="text-xs text-neutral-600">
            Entradas y salidas de efectivo = variación neta de caja, bancos y billeteras por asiento (un pase entre cuentas propias no cuenta).
            Los asientos revertidos y sus contra-asientos no se incluyen. Montos de la contabilidad «{{ \App\Modules\Shared\Books\CurrentBook::get()?->label() }}».
        </p>
    </div>
</div>
