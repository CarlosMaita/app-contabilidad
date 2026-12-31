<div>
    <x-page-header title="Estados financieros" route="/reports · Reports" />

    <div class="flex flex-col gap-4 p-6">
        @if (session('status'))
            <div class="note-accent text-sm">{{ session('status') }}</div>
        @endif

        <div class="flex">
            <button type="button" wire:click="setTab('balance')"
                    class="border border-ink px-3.5 py-2 text-left text-[13px] font-extrabold {{ $tab === 'balance' ? 'bg-ink text-ground' : 'bg-transparent hover:bg-ink/5' }}">
                Balance general
            </button>
            <button type="button" wire:click="setTab('pnl')"
                    class="border border-l-0 border-ink px-3.5 py-2 text-left text-[13px] font-extrabold {{ $tab === 'pnl' ? 'bg-ink text-ground' : 'bg-transparent hover:bg-ink/5' }}">
                Estado de resultados
            </button>
            <button type="button" wire:click="setTab('cashflow')"
                    class="border border-l-0 border-ink px-3.5 py-2 text-left text-[13px] font-extrabold {{ $tab === 'cashflow' ? 'bg-ink text-ground' : 'bg-transparent hover:bg-ink/5' }}">
                Flujo de efectivo
            </button>
        </div>

        @if ($tab === 'balance' && $balance)
            <div class="panel flex flex-col gap-4 p-4 sm:p-6">
                <div class="flex flex-wrap items-end justify-between gap-4">
                    <div class="flex flex-wrap items-end gap-4">
                        <div>
                            <x-input-label value="Al día" class="text-[10px]" />
                            <x-text-input type="date" class="mt-1 w-[150px]" wire:model.live="asOf" />
                        </div>
                        <label class="flex items-center gap-2 pb-2 text-xs text-neutral-800">
                            <input type="checkbox" wire:model.live="showZero" style="border-radius: 0;"
                                   class="border-neutral-400 text-accent focus:ring-accent">
                            Mostrar cuentas en cero
                        </label>
                    </div>
                    <div class="flex gap-2">
                        <a href="{{ route('exports.balance', ['format' => 'pdf', 'as_of' => $asOf, 'show_zero' => $showZero ? 1 : 0]) }}" class="btn-secondary">PDF</a>
                        <a href="{{ route('exports.balance', ['format' => 'xlsx', 'as_of' => $asOf, 'show_zero' => $showZero ? 1 : 0]) }}" class="btn-secondary">XLSX</a>
                    </div>
                </div>

                <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
                    <div>
                        @php($section = $balance['sections']['asset'])
                        <h3 class="mb-2 border-b-2 border-ink pb-1 text-sm font-extrabold uppercase tracking-[0.06em]">{{ $section['label'] }}</h3>
                        <table class="w-full text-[13px]">
                            <tbody>
                                @foreach ($section['rows'] as $row)
                                    <tr>
                                        <td class="py-0.5" style="padding-left: {{ $row['level'] * 18 }}px">
                                            <span class="font-mono text-xs text-neutral-600">{{ $row['account']->code }}</span>
                                            <span class="{{ $row['level'] === 0 ? 'font-extrabold' : '' }}">{{ $row['account']->name }}</span>
                                        </td>
                                        <td class="py-0.5 text-right font-mono">{{ number_format((float) $row['amount'], 2, ',', '.') }}</td>
                                    </tr>
                                @endforeach
                                <tr>
                                    <td class="border-t-2 border-ink py-1.5 font-extrabold">Total {{ $section['label'] }}</td>
                                    <td class="border-t-2 border-ink py-1.5 text-right font-mono font-extrabold">{{ number_format((float) $section['total'], 2, ',', '.') }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="flex flex-col gap-6">
                        @foreach (['liability', 'equity'] as $key)
                            @php($section = $balance['sections'][$key])
                            <div>
                                <h3 class="mb-2 border-b-2 border-ink pb-1 text-sm font-extrabold uppercase tracking-[0.06em]">{{ $section['label'] }}</h3>
                                <table class="w-full text-[13px]">
                                    <tbody>
                                        @foreach ($section['rows'] as $row)
                                            <tr>
                                                <td class="py-0.5" style="padding-left: {{ $row['level'] * 18 }}px">
                                                    <span class="font-mono text-xs text-neutral-600">{{ $row['account']->code }}</span>
                                                    <span class="{{ $row['level'] === 0 ? 'font-extrabold' : '' }}">{{ $row['account']->name }}</span>
                                                </td>
                                                <td class="py-0.5 text-right font-mono">{{ number_format((float) $row['amount'], 2, ',', '.') }}</td>
                                            </tr>
                                        @endforeach
                                        @if ($key === 'equity')
                                            <tr>
                                                <td class="py-0.5 italic text-neutral-700">Resultado del período</td>
                                                <td class="py-0.5 text-right font-mono italic">{{ number_format((float) $balance['result'], 2, ',', '.') }}</td>
                                            </tr>
                                        @endif
                                        <tr>
                                            <td class="border-t-2 border-ink py-1.5 font-extrabold">Total {{ $section['label'] }}{{ $key === 'equity' ? ' + Resultado' : '' }}</td>
                                            <td class="border-t-2 border-ink py-1.5 text-right font-mono font-extrabold">
                                                {{ number_format((float) ($key === 'equity' ? bcadd($section['total'], $balance['result'], 2) : $section['total']), 2, ',', '.') }}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        @endforeach
                    </div>
                </div>

                <div class="border px-4 py-3 text-[13px] font-extrabold {{ $balance['check']['balanced'] ? 'border-ink' : 'border-accent text-accent-600' }}">
                    Activo = Pasivo + Patrimonio + Resultado:
                    <span class="font-mono">{{ number_format((float) $balance['check']['assets'], 2, ',', '.') }}</span> vs
                    <span class="font-mono">{{ number_format((float) $balance['check']['liabilities_equity'], 2, ',', '.') }}</span>
                    {{ $balance['check']['balanced'] ? '✓' : '✗' }}
                </div>
            </div>
        @endif

        @if ($tab === 'pnl' && $pnl)
            <div class="panel flex flex-col gap-4 p-4 sm:p-6">
                <div class="flex flex-wrap items-end justify-between gap-4">
                    <div class="flex flex-wrap items-end gap-4">
                        <div>
                            <x-input-label value="Desde" class="text-[10px]" />
                            <x-text-input type="date" class="mt-1 w-[150px]" wire:model.live="from" />
                        </div>
                        <div>
                            <x-input-label value="Hasta" class="text-[10px]" />
                            <x-text-input type="date" class="mt-1 w-[150px]" wire:model.live="to" />
                        </div>
                        <label class="flex items-center gap-2 pb-2 text-xs text-neutral-800">
                            <input type="checkbox" wire:model.live="showZero" style="border-radius: 0;"
                                   class="border-neutral-400 text-accent focus:ring-accent">
                            Mostrar cuentas en cero
                        </label>
                    </div>
                    <div class="flex gap-2">
                        <a href="{{ route('exports.pnl', ['format' => 'pdf', 'from' => $from, 'to' => $to, 'show_zero' => $showZero ? 1 : 0]) }}" class="btn-secondary">PDF</a>
                        <a href="{{ route('exports.pnl', ['format' => 'xlsx', 'from' => $from, 'to' => $to, 'show_zero' => $showZero ? 1 : 0]) }}" class="btn-secondary">XLSX</a>
                    </div>
                </div>

                @php($money = fn ($v) => number_format((float) $v, 2, ',', '.'))

                <table class="w-full text-[13px]">
                    <tbody>
                        @foreach ($pnl['cascade'] as $item)
                            @if ($item[0] === 'section')
                                @php($section = $pnl['sections'][$item[1]])
                                @if (count($section['rows']) > 0 || (float) $section['total'] != 0)
                                    <tr>
                                        <td class="pt-3 pb-1">
                                            <span class="kicker">{{ $item[2] === '−' ? '(−) ' : '' }}{{ $section['label'] }}</span>
                                        </td>
                                        <td class="pt-3 pb-1 text-right font-mono text-neutral-700">{{ $money($section['total']) }}</td>
                                        <td class="w-24"></td>
                                    </tr>
                                    @foreach ($section['rows'] as $row)
                                        <tr>
                                            <td class="py-0.5" style="padding-left: {{ 12 + $row['level'] * 18 }}px">
                                                <span class="font-mono text-xs text-neutral-600">{{ $row['account']->code }}</span>
                                                <span class="{{ $row['level'] === 0 ? 'font-semibold' : 'text-neutral-800' }}">{{ $row['account']->name }}</span>
                                            </td>
                                            <td class="py-0.5 text-right font-mono {{ (float) $row['amount'] == 0 ? 'text-neutral-500' : '' }}">{{ $money($row['amount']) }}</td>
                                            <td></td>
                                        </tr>
                                    @endforeach
                                @endif
                            @elseif ($item[0] === 'line')
                                <tr>
                                    <td class="border-t-2 border-ink py-1.5 font-extrabold">{{ $item[2] }}</td>
                                    <td class="border-t-2 border-ink py-1.5 text-right font-mono font-extrabold {{ (float) $pnl['lines'][$item[1]] < 0 ? 'text-accent-600' : '' }}">
                                        {{ $money($pnl['lines'][$item[1]]) }}
                                    </td>
                                    <td class="w-24 border-t-2 border-ink py-1.5 pl-3 text-right text-xs text-neutral-600">
                                        @if (($item[3] ?? null) !== null && $pnl['margins'][$item[3]] !== null)
                                            {{ str_replace('.', ',', $pnl['margins'][$item[3]]) }}%
                                        @endif
                                    </td>
                                </tr>
                            @else
                                <tr>
                                    <td class="border-t border-neutral-300 py-1 font-semibold">{{ $item[2] }}</td>
                                    <td class="border-t border-neutral-300 py-1 text-right font-mono font-semibold {{ (float) $pnl['lines'][$item[1]] < 0 ? 'text-accent-600' : '' }}">
                                        {{ $money($pnl['lines'][$item[1]]) }}
                                    </td>
                                    <td class="border-t border-neutral-300"></td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>

                <div class="border px-4 py-3 text-[13px] font-extrabold {{ (float) $pnl['lines']['net'] >= 0 ? 'border-ink' : 'border-accent text-accent-600' }}">
                    Resultado Neto del período: <span class="font-mono">{{ $money($pnl['lines']['net']) }}</span>
                    @if ($pnl['margins']['net'] !== null)
                        · Margen neto: <span class="font-mono">{{ str_replace('.', ',', $pnl['margins']['net']) }}%</span>
                    @endif
                </div>
            </div>
        @endif

        @if ($tab === 'cashflow' && $cashflow)
            @php($money = fn ($v) => number_format((float) $v, 2, ',', '.'))
            @php($cf = $cashflow['sections'])
            <div class="panel flex flex-col gap-4 p-4 sm:p-6">
                <div class="flex flex-wrap items-end justify-between gap-4">
                    <div class="flex flex-wrap items-end gap-4">
                        <div>
                            <x-input-label value="Desde" class="text-[10px]" />
                            <x-text-input type="date" class="mt-1 w-[150px]" wire:model.live="from" />
                        </div>
                        <div>
                            <x-input-label value="Hasta" class="text-[10px]" />
                            <x-text-input type="date" class="mt-1 w-[150px]" wire:model.live="to" />
                        </div>
                        <label class="flex items-center gap-2 pb-2 text-xs text-neutral-800">
                            <input type="checkbox" wire:model.live="showZero" style="border-radius: 0;"
                                   class="border-neutral-400 text-accent focus:ring-accent">
                            Mostrar cuentas en cero
                        </label>
                    </div>
                    <div class="flex gap-2">
                        <a href="{{ route('exports.cashflow', ['format' => 'pdf', 'from' => $from, 'to' => $to, 'show_zero' => $showZero ? 1 : 0]) }}" class="btn-secondary">PDF</a>
                        <a href="{{ route('exports.cashflow', ['format' => 'xlsx', 'from' => $from, 'to' => $to, 'show_zero' => $showZero ? 1 : 0]) }}" class="btn-secondary">XLSX</a>
                    </div>
                </div>

                <p class="text-xs text-neutral-600">
                    Método indirecto: parte del resultado neto y explica la variación de las cuentas de efectivo
                    con la variación de las demás cuentas de balance. Los importes negativos son salidas de efectivo.
                </p>

                <table class="w-full text-[13px]">
                    <tbody>
                        <tr><td class="pb-1" colspan="2"><span class="kicker">Actividades operativas</span></td></tr>
                        <tr>
                            <td class="py-0.5 pl-3 font-semibold">Resultado neto del período</td>
                            <td class="py-0.5 text-right font-mono font-semibold {{ (float) $cashflow['net_income'] < 0 ? 'text-accent-600' : '' }}">{{ $money($cashflow['net_income']) }}</td>
                        </tr>
                        @foreach (['non_cash' => 'Ajustes sin movimiento de efectivo', 'operating' => 'Variaciones en capital de trabajo'] as $key => $label)
                            @if (count($cf[$key]['rows']) > 0)
                                <tr><td class="pt-2 pb-0.5 pl-3 text-xs text-neutral-600" colspan="2">{{ $label }}</td></tr>
                                @foreach ($cf[$key]['rows'] as $row)
                                    <tr>
                                        <td class="py-0.5 pl-7">
                                            <span class="font-mono text-xs text-neutral-600">{{ $row['account']->code }}</span>
                                            {{ $row['account']->name }}
                                        </td>
                                        <td class="py-0.5 text-right font-mono {{ (float) $row['amount'] < 0 ? 'text-accent-600' : ((float) $row['amount'] == 0 ? 'text-neutral-500' : '') }}">{{ $money($row['amount']) }}</td>
                                    </tr>
                                @endforeach
                            @endif
                        @endforeach
                        <tr>
                            <td class="border-t-2 border-ink py-1.5 font-extrabold">Flujo neto de actividades operativas</td>
                            <td class="border-t-2 border-ink py-1.5 text-right font-mono font-extrabold {{ (float) $cashflow['totals']['operating'] < 0 ? 'text-accent-600' : '' }}">{{ $money($cashflow['totals']['operating']) }}</td>
                        </tr>

                        @foreach (['investing' => ['Actividades de inversión', 'Flujo neto de actividades de inversión'], 'financing' => ['Actividades de financiamiento', 'Flujo neto de actividades de financiamiento']] as $key => [$title, $totalLabel])
                            <tr><td class="pt-4 pb-1" colspan="2"><span class="kicker">{{ $title }}</span></td></tr>
                            @forelse ($cf[$key]['rows'] as $row)
                                <tr>
                                    <td class="py-0.5 pl-7">
                                        <span class="font-mono text-xs text-neutral-600">{{ $row['account']->code }}</span>
                                        {{ $row['account']->name }}
                                    </td>
                                    <td class="py-0.5 text-right font-mono {{ (float) $row['amount'] < 0 ? 'text-accent-600' : ((float) $row['amount'] == 0 ? 'text-neutral-500' : '') }}">{{ $money($row['amount']) }}</td>
                                </tr>
                            @empty
                                <tr><td class="py-0.5 pl-7 text-neutral-600" colspan="2">Sin movimientos.</td></tr>
                            @endforelse
                            <tr>
                                <td class="border-t-2 border-ink py-1.5 font-extrabold">{{ $totalLabel }}</td>
                                <td class="border-t-2 border-ink py-1.5 text-right font-mono font-extrabold {{ (float) $cashflow['totals'][$key] < 0 ? 'text-accent-600' : '' }}">{{ $money($cashflow['totals'][$key]) }}</td>
                            </tr>
                        @endforeach

                        <tr>
                            <td class="border-t-2 border-ink pt-4 pb-1.5 font-extrabold">Variación neta del efectivo</td>
                            <td class="border-t-2 border-ink pt-4 pb-1.5 text-right font-mono font-extrabold {{ (float) $cashflow['net_change'] < 0 ? 'text-accent-600' : '' }}">{{ $money($cashflow['net_change']) }}</td>
                        </tr>
                        <tr>
                            <td class="py-0.5 text-neutral-700">Efectivo al inicio del período</td>
                            <td class="py-0.5 text-right font-mono text-neutral-700">{{ $money($cashflow['cash_opening']) }}</td>
                        </tr>
                        <tr>
                            <td class="border-t border-neutral-300 py-1.5 font-extrabold">Efectivo al final del período</td>
                            <td class="border-t border-neutral-300 py-1.5 text-right font-mono font-extrabold">{{ $money($cashflow['cash_closing']) }}</td>
                        </tr>
                    </tbody>
                </table>

                <div class="border px-4 py-3 text-[13px] font-extrabold {{ $cashflow['check']['balanced'] ? 'border-ink' : 'border-accent text-accent-600' }}">
                    Variación calculada = variación real de las cuentas de efectivo:
                    <span class="font-mono">{{ $money($cashflow['net_change']) }}</span> vs
                    <span class="font-mono">{{ $money($cashflow['check']['actual_change']) }}</span>
                    {{ $cashflow['check']['balanced'] ? '✓' : '✗' }}
                </div>
            </div>
        @endif

        <div class="panel flex flex-col gap-5 p-4 sm:p-6">
            <div class="flex flex-col gap-3">
                <h3 class="text-sm font-extrabold">Cierre contable de ejercicio</h3>
                <p class="max-w-[75ch] text-[13px] text-neutral-700">
                    Refunde los saldos de ingresos y gastos al corte contra una cuenta patrimonial
                    (por defecto <span class="font-mono">3.2 Resultados acumulados</span>) y bloquea las fechas
                    hasta ese día. El asiento de cierre queda excluido del P&amp;L, flujo de efectivo y analíticas.
                </p>

                @if ($isOwner)
                    <form wire:submit="closeFiscalPeriod" class="flex flex-wrap items-end gap-3">
                        <div>
                            <x-input-label value="Fecha de cierre (inclusive)" class="text-[10px]" />
                            <x-text-input type="date" class="mt-1 w-[150px]" wire:model.live="closingDate" />
                        </div>
                        <div class="min-w-[220px]">
                            <x-input-label value="Cuenta de resultados acumulados" class="text-[10px]" />
                            <select wire:model.live="closingEquityAccountId"
                                    class="mt-1 block w-full border border-ink bg-white px-2.5 py-1.5 text-[13px] text-ink focus:border-accent focus:outline-none">
                                @foreach ($equityAccounts as $eq)
                                    <option value="{{ $eq->id }}">{{ $eq->code }} · {{ $eq->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="min-w-[220px] grow sm:max-w-[300px]">
                            <x-input-label value="Descripción (opcional)" class="text-[10px]" />
                            <x-text-input type="text" class="mt-1" placeholder="Cierre de ejercicio al..." wire:model="closingDescription" />
                        </div>
                        <x-primary-button type="submit"
                                          wire:confirm="¿Ejecutar el cierre contable al {{ $closingDate }}? Se registrará el asiento de refundición y se cerrará el período hasta esa fecha.">
                            Ejecutar cierre
                        </x-primary-button>
                    </form>
                    <x-input-error :messages="$errors->get('closingDate')" class="mt-1" />
                    <x-input-error :messages="$errors->get('closingEquityAccountId')" class="mt-1" />

                    @if ($closingPreview !== null)
                        <div class="border border-neutral-300 bg-neutral-50 px-4 py-3 text-[13px]">
                            <div class="flex flex-wrap items-center gap-x-6 gap-y-1">
                                <span>Cuentas a refundir: <strong class="font-mono">{{ $closingPreview['closed_accounts_count'] }}</strong></span>
                                <span>Ingresos: <strong class="font-mono">{{ number_format((float) $closingPreview['total_income'], 2, ',', '.') }}</strong></span>
                                <span>Gastos: <strong class="font-mono">{{ number_format((float) $closingPreview['total_expense'], 2, ',', '.') }}</strong></span>
                                <span>Resultado neto a transferir: <strong class="font-mono">{{ number_format((float) $closingPreview['net_result'], 2, ',', '.') }}</strong></span>
                            </div>
                            @if ($closingPreview['pending_executions'] > 0)
                                <p class="mt-2 font-extrabold text-accent-600">
                                    Hay {{ $closingPreview['pending_executions'] }} evento(s) sin contabilizar hasta esa fecha. Procesalos o anulalos antes de cerrar.
                                </p>
                            @endif
                        </div>
                    @endif
                @else
                    <p class="text-[13px] text-neutral-600">Solo el dueño de esta contabilidad puede cerrar o reabrir períodos.</p>
                @endif
            </div>

            <div class="border-t border-neutral-200 pt-4 flex flex-col gap-3">
                <h3 class="text-sm font-extrabold">Bloqueo manual de fechas</h3>
                <p class="max-w-[70ch] text-[13px] text-neutral-700">
                    Con el período cerrado no se puede registrar, generar ni revertir ningún asiento con fecha
                    igual o anterior al día indicado. Dejalo vacío para reabrir y quitar el bloqueo.
                </p>
                @if ($isOwner)
                    <form wire:submit="saveClosedUntil" class="flex items-end gap-3">
                        <div>
                            <x-input-label value="Cerrado hasta (inclusive)" class="text-[10px]" />
                            <x-text-input type="date" class="mt-1 w-[150px]" wire:model="closedUntil" />
                            <x-input-error :messages="$errors->get('closedUntil')" class="mt-1" />
                        </div>
                        <x-secondary-button type="submit">Guardar bloqueo</x-secondary-button>
                    </form>
                @endif
            </div>
        </div>
    </div>
</div>
