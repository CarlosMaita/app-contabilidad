<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\CashFlowSection;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\BookTransfer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Analíticas de movimientos de una contabilidad por semana o por mes, con
 * comparación contra el período anterior de igual largo.
 *
 * - Ingresos / gastos: resultado de las cuentas de resultado.
 * - Entradas / salidas de efectivo: variación neta de las cuentas de
 *   efectivo por asiento (un pase Caja → Banco no cuenta como entrada ni
 *   salida).
 * - Los asientos revertidos y sus contra-asientos se excluyen de los
 *   flujos y conteos (se anulan entre sí, así que el saldo no cambia).
 */
class AnalyticsService
{
    private const MONTHS = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

    public const METRICS = [
        'cash_in' => ['label' => 'Entradas de efectivo', 'better' => 'up'],
        'cash_out' => ['label' => 'Salidas de efectivo', 'better' => 'down'],
        'income' => ['label' => 'Ingresos', 'better' => 'up'],
        'expense' => ['label' => 'Gastos', 'better' => 'down'],
        'net' => ['label' => 'Resultado', 'better' => 'up'],
        'cash' => ['label' => 'Saldo de efectivo', 'better' => 'up'],
        'entries' => ['label' => 'Asientos', 'better' => null],
    ];

    /**
     * @return array{
     *   from: string, to: string, grain: string,
     *   previous: array{from: string, to: string},
     *   buckets: array<int, array{key: string, label: string, from: string, to: string}>,
     *   series: array<string, array<int, string>>,
     *   previousSeries: array<string, array<int, string>>,
     *   totals: array<string, string>,
     *   previousTotals: array<string, string>,
     *   expenseBreakdown: array<int, array{label: string, amount: string, previous: string, share: float}>,
     *   incomeBreakdown: array<int, array{label: string, amount: string, previous: string, share: float}>,
     *   activity: array<int, array{label: string, count: int, amount: string}>,
     *   members: array<int, array{name: string, entries: int, contributions: string}>,
     *   largest: array<int, array{number: int, date: string, description: string, amount: string}>
     * }
     */
    public function report(int $bookId, string $from, string $to, string $grain = 'month'): array
    {
        $grain = $grain === 'week' ? 'week' : 'month';
        $fromDate = Carbon::parse($from)->startOfDay();
        $toDate = Carbon::parse($to)->startOfDay();

        $buckets = $this->buckets($fromDate, $toDate, $grain);
        [$prevFrom, $prevTo] = $this->previousRange($fromDate, $toDate, $grain, count($buckets));
        $prevBuckets = $this->buckets($prevFrom, $prevTo, $grain);

        $accounts = Account::withoutGlobalScopes()->where('book_id', $bookId)->get()->keyBy('id');
        $kinds = $this->accountKinds($accounts);

        $current = $this->aggregate($bookId, $buckets, $kinds, $fromDate, $toDate);
        $previous = $this->aggregate($bookId, $prevBuckets, $kinds, $prevFrom, $prevTo);

        return [
            'from' => $fromDate->toDateString(),
            'to' => $toDate->toDateString(),
            'grain' => $grain,
            'previous' => ['from' => $prevFrom->toDateString(), 'to' => $prevTo->toDateString()],
            'buckets' => $buckets,
            'series' => $current['series'],
            // El período anterior se alinea por posición con el actual.
            'previousBuckets' => $this->align($prevBuckets, count($buckets), ['key' => '', 'label' => '—', 'from' => '', 'to' => '']),
            'previousSeries' => array_map(fn (array $values) => $this->align($values, count($buckets), 0), $previous['series']),
            'totals' => $current['totals'],
            'previousTotals' => $previous['totals'],
            'expenseBreakdown' => $this->breakdown($current['byAccount'], $previous['byAccount'], $accounts, AccountType::Expense),
            'incomeBreakdown' => $this->breakdown($current['byAccount'], $previous['byAccount'], $accounts, AccountType::Income),
            'activity' => $current['activity'],
            'members' => $this->members($bookId, $current['rows']),
            'largest' => $current['largest'],
        ];
    }

    /** Recorta o completa una lista a $count elementos. */
    private function align(array $values, int $count, mixed $fill): array
    {
        return array_slice(array_pad($values, $count, $fill), 0, $count);
    }

    /** Variación porcentual (null si la base es cero). */
    public static function delta(string $current, string $previous): ?float
    {
        if (bccomp($previous, '0', 2) === 0) {
            return null;
        }

        return round((float) bcdiv(bcmul(bcsub($current, $previous, 2), '100', 4), ltrim($previous, '-'), 4), 1);
    }

    /**
     * @return array<int, array{key: string, label: string, from: string, to: string}>
     */
    private function buckets(Carbon $from, Carbon $to, string $grain): array
    {
        $buckets = [];
        $cursor = $grain === 'week' ? $from->copy()->startOfWeek(Carbon::MONDAY) : $from->copy()->startOfMonth();

        while ($cursor->lte($to)) {
            $end = $grain === 'week' ? $cursor->copy()->endOfWeek(Carbon::SUNDAY) : $cursor->copy()->endOfMonth();
            $buckets[] = [
                'key' => $cursor->toDateString(),
                'label' => $grain === 'week'
                    ? $cursor->day.' '.self::MONTHS[$cursor->month - 1]
                    : self::MONTHS[$cursor->month - 1].' '.$cursor->format('y'),
                'from' => $cursor->max($from)->toDateString(),
                'to' => $end->copy()->startOfDay()->min($to)->toDateString(),
            ];
            $cursor = $grain === 'week' ? $cursor->copy()->addWeek() : $cursor->copy()->addMonthNoOverflow()->startOfMonth();
        }

        return $buckets;
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function previousRange(Carbon $from, Carbon $to, string $grain, int $count): array
    {
        $prevTo = $from->copy()->subDay();

        $prevFrom = $grain === 'month' && $from->day === 1
            ? $from->copy()->subMonthsNoOverflow($count)
            : $from->copy()->subDays($from->diffInDays($to) + 1);

        return [$prevFrom, $prevTo];
    }

    /**
     * Rol analítico de cada cuenta: income, expense, cash u other.
     *
     * @param  Collection<int, Account>  $accounts
     * @return array<int, string>
     */
    private function accountKinds(Collection $accounts): array
    {
        $kinds = [];

        foreach ($accounts as $account) {
            $kinds[$account->id] = match (true) {
                $account->type === AccountType::Income => 'income',
                $account->type === AccountType::Expense => 'expense',
                $account->type === AccountType::Asset && $account->effectiveCashFlowSection($accounts) === CashFlowSection::Cash => 'cash',
                default => 'other',
            };
        }

        return $kinds;
    }

    /**
     * @param  array<int, array{key: string, label: string, from: string, to: string}>  $buckets
     * @param  array<int, string>  $kinds
     */
    private function aggregate(int $bookId, array $buckets, array $kinds, Carbon $from, Carbon $to): array
    {
        $cashIds = array_keys(array_filter($kinds, fn (string $k): bool => $k === 'cash'));

        $opening = $cashIds === [] ? '0.00' : (string) DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.book_id', $bookId)
            ->where('e.date', '<', $from->toDateString())
            ->whereIn('l.account_id', $cashIds)
            ->selectRaw('COALESCE(SUM(l.debit) - SUM(l.credit), 0) as net')
            ->value('net');
        $opening = bcadd($opening, '0', 2);

        $rows = DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->leftJoin('operation_executions as x', 'x.id', '=', 'e.operation_execution_id')
            ->leftJoin('operation_types as t', 't.id', '=', 'x.operation_type_id')
            ->where('e.book_id', $bookId)
            ->whereBetween('e.date', [$from->toDateString(), $to->toDateString()])
            ->where('e.status', '!=', 'reversed')
            ->where('e.is_closing', false)
            ->whereNull('e.reverses_entry_id')
            ->orderBy('e.date')
            ->get(['e.id as entry_id', 'e.number', 'e.date', 'e.description', 'e.created_by', 't.name as operation',
                'l.account_id', 'l.debit', 'l.credit']);

        $index = array_flip(array_column($buckets, 'key'));
        $blank = array_fill(0, count($buckets), '0.00');
        $series = array_fill_keys(['cash_in', 'cash_out', 'income', 'expense', 'net', 'cash'], $blank);
        $series['entries'] = array_fill(0, count($buckets), 0);
        $byAccount = [];
        $entries = [];

        foreach ($rows as $row) {
            $i = $index[$this->bucketKey(Carbon::parse($row->date), $buckets)] ?? null;
            if ($i === null) {
                continue;
            }

            $debit = bcadd((string) $row->debit, '0', 2);
            $credit = bcadd((string) $row->credit, '0', 2);
            $kind = $kinds[$row->account_id] ?? 'other';

            $entry = $entries[$row->entry_id] ??= [
                'bucket' => $i, 'number' => (int) $row->number, 'date' => (string) $row->date,
                'description' => (string) $row->description, 'operation' => $row->operation,
                'created_by' => $row->created_by, 'cash' => '0.00', 'amount' => '0.00',
            ];
            $entry['amount'] = bcadd($entry['amount'], $debit, 2);

            if ($kind === 'income') {
                $series['income'][$i] = bcadd($series['income'][$i], bcsub($credit, $debit, 2), 2);
                $byAccount[$row->account_id] = bcadd($byAccount[$row->account_id] ?? '0.00', bcsub($credit, $debit, 2), 2);
            } elseif ($kind === 'expense') {
                $series['expense'][$i] = bcadd($series['expense'][$i], bcsub($debit, $credit, 2), 2);
                $byAccount[$row->account_id] = bcadd($byAccount[$row->account_id] ?? '0.00', bcsub($debit, $credit, 2), 2);
            } elseif ($kind === 'cash') {
                $entry['cash'] = bcadd($entry['cash'], bcsub($debit, $credit, 2), 2);
            }

            $entries[$row->entry_id] = $entry;
        }

        $transfers = BookTransfer::whereIn('from_entry_id', array_keys($entries))->orWhereIn('to_entry_id', array_keys($entries))
            ->get(['from_entry_id', 'to_entry_id'])
            ->flatMap(fn ($t) => [$t->from_entry_id, $t->to_entry_id])->flip();

        $activity = [];
        foreach ($entries as $id => $entry) {
            $i = $entry['bucket'];
            $series['entries'][$i]++;

            if (bccomp($entry['cash'], '0', 2) > 0) {
                $series['cash_in'][$i] = bcadd($series['cash_in'][$i], $entry['cash'], 2);
            } elseif (bccomp($entry['cash'], '0', 2) < 0) {
                $series['cash_out'][$i] = bcadd($series['cash_out'][$i], ltrim($entry['cash'], '-'), 2);
            }

            $label = isset($transfers[$id]) ? 'Transferencias entre contabilidades' : ($entry['operation'] ?? 'Asientos manuales');
            $activity[$label] ??= ['label' => $label, 'count' => 0, 'amount' => '0.00'];
            $activity[$label]['count']++;
            $activity[$label]['amount'] = bcadd($activity[$label]['amount'], $entry['amount'], 2);
        }

        $running = $opening;
        foreach ($buckets as $i => $bucket) {
            $series['net'][$i] = bcsub($series['income'][$i], $series['expense'][$i], 2);
            $running = bcadd($running, bcsub($series['cash_in'][$i], $series['cash_out'][$i], 2), 2);
            $series['cash'][$i] = $running;
        }

        $sum = fn (string $key): string => array_reduce($series[$key], fn (string $c, string $v): string => bcadd($c, $v, 2), '0.00');

        usort($activity, fn ($a, $b) => bccomp($b['amount'], $a['amount'], 2));

        $largest = collect($entries)->sortByDesc(fn ($e) => (float) $e['amount'])->take(5)
            ->map(fn ($e) => ['number' => $e['number'], 'date' => $e['date'], 'description' => $e['description'], 'amount' => $e['amount']])
            ->values()->all();

        return [
            'series' => $series,
            'totals' => [
                'cash_in' => $sum('cash_in'),
                'cash_out' => $sum('cash_out'),
                'income' => $sum('income'),
                'expense' => $sum('expense'),
                'net' => $sum('net'),
                'cash' => $running,
                'entries' => (string) array_sum($series['entries']),
            ],
            'byAccount' => $byAccount,
            'activity' => array_values($activity),
            'largest' => $largest,
            'rows' => $entries,
        ];
    }

    private function bucketKey(Carbon $date, array $buckets): string
    {
        foreach ($buckets as $bucket) {
            if ($date->toDateString() >= $bucket['from'] && $date->toDateString() <= $bucket['to']) {
                return $bucket['key'];
            }
        }

        return '';
    }

    /**
     * Top 7 cuentas del tipo (los auxiliares suman en su principal) + «Otras».
     *
     * @param  array<int, string>  $current
     * @param  array<int, string>  $previous
     * @param  Collection<int, Account>  $accounts
     */
    private function breakdown(array $current, array $previous, Collection $accounts, AccountType $type): array
    {
        $group = function (array $amounts) use ($accounts, $type): array {
            $out = [];
            foreach ($amounts as $id => $amount) {
                $account = $accounts->get($id);
                if ($account === null || $account->type !== $type) {
                    continue;
                }
                if ($account->is_auxiliary && $account->parent_id !== null && $accounts->has($account->parent_id)) {
                    $account = $accounts->get($account->parent_id);
                }
                $out[$account->id] = bcadd($out[$account->id] ?? '0.00', $amount, 2);
            }

            return $out;
        };

        $now = $group($current);
        $before = $group($previous);
        arsort($now, SORT_NUMERIC);

        $total = array_reduce($now, fn ($c, $v) => bcadd($c, $v, 2), '0.00');
        $rows = [];
        $other = ['label' => 'Otras', 'amount' => '0.00', 'previous' => '0.00'];

        foreach ($now as $id => $amount) {
            if (bccomp($amount, '0', 2) <= 0) {
                continue;
            }
            if (count($rows) < 7) {
                $account = $accounts->get($id);
                $rows[] = ['label' => $account->code.' '.$account->name, 'amount' => $amount, 'previous' => $before[$id] ?? '0.00'];
            } else {
                $other['amount'] = bcadd($other['amount'], $amount, 2);
                $other['previous'] = bcadd($other['previous'], $before[$id] ?? '0.00', 2);
            }
        }
        if (bccomp($other['amount'], '0', 2) > 0) {
            $rows[] = $other;
        }

        return array_map(fn ($r) => $r + [
            'share' => bccomp($total, '0', 2) > 0 ? round((float) bcdiv(bcmul($r['amount'], '100', 4), $total, 4), 1) : 0.0,
        ], $rows);
    }

    /**
     * Actividad por miembro en contabilidades compartidas: asientos que
     * registró y aportes (haber en su cuenta «Aportes de …»).
     */
    private function members(int $bookId, array $entries): array
    {
        $members = DB::table('book_user')->join('users', 'users.id', '=', 'book_user.user_id')
            ->where('book_user.book_id', $bookId)
            ->get(['users.id', 'users.name', 'book_user.contribution_account_id']);

        if ($members->count() < 2) {
            return [];
        }

        $contributions = DB::table('journal_lines')->whereIn('journal_entry_id', array_keys($entries))
            ->whereIn('account_id', $members->pluck('contribution_account_id')->filter())
            ->groupBy('account_id')
            ->selectRaw('account_id, SUM(credit) - SUM(debit) as net')
            ->pluck('net', 'account_id');

        $counts = collect($entries)->countBy('created_by');

        return $members->map(fn ($m) => [
            'name' => $m->name,
            'entries' => (int) ($counts[$m->id] ?? 0),
            'contributions' => bcadd((string) ($contributions[$m->contribution_account_id] ?? '0'), '0', 2),
        ])->sortByDesc('entries')->values()->all();
    }
}
