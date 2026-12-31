<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\CashFlowSection;
use App\Modules\Accounting\Enums\PnlSection;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Shared\Money\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Estados financieros por agregación sobre el diario.
 * Todos los montos como strings decimales (bcmath).
 */
class ReportService
{
    /**
     * Orden de presentación de la cascada del P&L:
     * ['section', clave, signo] intercalado con ['line'|'subline', clave, etiqueta, claveDeMargen|null].
     *
     * @var array<int, array{0: string, 1: string, 2: string, 3?: ?string}>
     */
    public const CASCADE = [
        ['section', 'operating_income', '+'],
        ['section', 'cogs', '−'],
        ['line', 'gross', 'Utilidad Bruta', 'gross'],
        ['section', 'operating_expense', '−'],
        ['line', 'ebitda', 'EBITDA', 'ebitda'],
        ['section', 'depreciation', '−'],
        ['line', 'ebit', 'EBIT · Utilidad Operativa', 'ebit'],
        ['section', 'financial_income', '+'],
        ['section', 'financial_expense', '−'],
        ['subline', 'financial', 'Resultado financiero', null],
        ['section', 'other_income', '+'],
        ['section', 'other_expense', '−'],
        ['subline', 'other', 'Resultado no operativo', null],
        ['line', 'ebt', 'Resultado antes de impuestos', null],
        ['section', 'tax', '−'],
        ['line', 'net', 'Resultado Neto', 'net'],
    ];

    /**
     * Balance general a una fecha (inclusive).
     *
     * @return array{
     *   as_of: string,
     *   sections: array<string, array{label: string, rows: array<int, array{account: Account, level: int, amount: string}>, total: string}>,
     *   result: string,
     *   check: array{assets: string, liabilities_equity: string, balanced: bool}
     * }
     */
    public function balanceSheet(int $bookId, string $asOf, bool $includeZero = false): array
    {
        $balances = $this->balancesByAccount($bookId, null, $asOf);

        $sections = [];
        foreach ([AccountType::Asset, AccountType::Liability, AccountType::Equity] as $type) {
            $sections[$type->value] = $this->buildSection(
                $this->accountsOfType($bookId, $type),
                $balances,
                $includeZero,
                $type->label(),
            );
        }

        // Resultado acumulado (ingresos - gastos) hasta la fecha, como línea del patrimonio.
        $income = $this->buildSection($this->accountsOfType($bookId, AccountType::Income), $balances, false, '')['total'];
        $expense = $this->buildSection($this->accountsOfType($bookId, AccountType::Expense), $balances, false, '')['total'];
        $result = bcsub($income, $expense, 2);

        $liabilitiesEquity = Money::add(
            $sections['liability']['total'],
            Money::add($sections['equity']['total'], $result),
        );

        return [
            'as_of' => $asOf,
            'sections' => $sections,
            'result' => $result,
            'check' => [
                'assets' => $sections['asset']['total'],
                'liabilities_equity' => $liabilitiesEquity,
                'balanced' => Money::equals($sections['asset']['total'], $liabilitiesEquity),
            ],
        ];
    }

    /**
     * Estado de resultados multi-step del rango (ambos extremos inclusive):
     * Ingresos − Costo = Bruta; − Gastos op. = EBITDA; − D&A = EBIT;
     * ± financiero ± otros = EBT; − impuestos = Neto. Márgenes sobre
     * los ingresos operativos.
     *
     * @return array{
     *   from: ?string,
     *   to: string,
     *   sections: array<string, array{label: string, rows: array<int, array{account: Account, level: int, amount: string}>, total: string}>,
     *   lines: array{gross: string, ebitda: string, ebit: string, financial: string, other: string, ebt: string, net: string},
     *   margins: array{gross: ?string, ebitda: ?string, ebit: ?string, net: ?string},
     *   total_income: string,
     *   total_expense: string
     * }
     */
    public function profitAndLoss(int $bookId, ?string $from, string $to, bool $includeZero = false): array
    {
        $balances = $this->balancesByAccount($bookId, $from, $to, excludeClosing: true);

        $bySection = Account::withoutGlobalScopes()
            ->where('book_id', $bookId)
            ->whereIn('type', [AccountType::Income, AccountType::Expense])
            ->orderBy('code')
            ->get()
            ->groupBy(fn (Account $a): string => $a->effectivePnlSection()->value);

        $sections = [];
        foreach (PnlSection::cases() as $section) {
            $sections[$section->value] = $this->buildSection(
                $bySection->get($section->value, collect()),
                $balances,
                $includeZero,
                $section->label(),
            );
        }

        $t = fn (PnlSection $s): string => $sections[$s->value]['total'];

        $operatingIncome = $t(PnlSection::OperatingIncome);
        $gross = bcsub($operatingIncome, $t(PnlSection::Cogs), 2);
        $ebitda = bcsub($gross, $t(PnlSection::OperatingExpense), 2);
        $ebit = bcsub($ebitda, $t(PnlSection::Depreciation), 2);
        $financial = bcsub($t(PnlSection::FinancialIncome), $t(PnlSection::FinancialExpense), 2);
        $other = bcsub($t(PnlSection::OtherIncome), $t(PnlSection::OtherExpense), 2);
        $ebt = Money::add($ebit, Money::add($financial, $other));
        $net = bcsub($ebt, $t(PnlSection::Tax), 2);

        $margin = fn (string $line): ?string => Money::isZero($operatingIncome)
            ? null
            : bcdiv(bcmul($line, '100', 4), $operatingIncome, 1);

        return [
            'from' => $from,
            'to' => $to,
            'cascade' => self::CASCADE,
            'sections' => $sections,
            'lines' => [
                'gross' => $gross,
                'ebitda' => $ebitda,
                'ebit' => $ebit,
                'financial' => $financial,
                'other' => $other,
                'ebt' => $ebt,
                'net' => $net,
            ],
            'margins' => [
                'gross' => $margin($gross),
                'ebitda' => $margin($ebitda),
                'ebit' => $margin($ebit),
                'net' => $margin($net),
            ],
            'total_income' => Money::add($operatingIncome, Money::add($t(PnlSection::FinancialIncome), $t(PnlSection::OtherIncome))),
            'total_expense' => array_reduce(
                [PnlSection::Cogs, PnlSection::OperatingExpense, PnlSection::Depreciation, PnlSection::FinancialExpense, PnlSection::Tax, PnlSection::OtherExpense],
                fn (string $carry, PnlSection $s): string => Money::add($carry, $t($s)),
                '0.00',
            ),
        ];
    }

    /**
     * Estado de flujo de efectivo del rango, método indirecto.
     *
     * Parte del resultado neto y suma la variación de cada cuenta de
     * balance que no es efectivo, medida como haber − debe del período
     * (un aumento de activo resta caja; un aumento de pasivo o patrimonio
     * la suma). Por partida doble la variación calculada coincide con la
     * variación real de las cuentas de efectivo, que se muestra como check.
     * Las auxiliares se consolidan en su cuenta principal.
     *
     * @return array{
     *   from: ?string,
     *   to: string,
     *   net_income: string,
     *   sections: array<string, array{rows: array<int, array{account: Account, amount: string}>, total: string}>,
     *   totals: array{operating: string, investing: string, financing: string},
     *   net_change: string,
     *   cash_opening: string,
     *   cash_closing: string,
     *   check: array{actual_change: string, balanced: bool}
     * }
     */
    public function cashFlow(int $bookId, ?string $from, string $to, bool $includeZero = false): array
    {
        $accounts = Account::withoutGlobalScopes()
            ->where('book_id', $bookId)
            ->whereIn('type', [AccountType::Asset, AccountType::Liability, AccountType::Equity])
            ->orderBy('code')
            ->get();
        $byId = $accounts->keyBy('id');
        $sectionOf = $accounts->mapWithKeys(fn (Account $a): array => [$a->id => $a->effectiveCashFlowSection($byId)]);

        $period = $this->balancesByAccount($bookId, $from, $to, excludeClosing: true);
        $impact = fn (int $id): string => isset($period[$id])
            ? bcsub($period[$id]['credit'], $period[$id]['debit'], 2)
            : '0.00';

        $sections = [];
        foreach ([CashFlowSection::NonCash, CashFlowSection::Operating, CashFlowSection::Investing, CashFlowSection::Financing] as $section) {
            $sections[$section->value] = ['rows' => [], 'total' => '0.00'];
        }

        $cashIds = [];

        foreach ($accounts as $account) {
            $section = $sectionOf[$account->id];

            if ($section === CashFlowSection::Cash) {
                $cashIds[] = $account->id;

                continue;
            }

            if ($account->is_auxiliary) {
                continue;
            }

            $amount = $impact($account->id);
            foreach ($accounts->where('parent_id', $account->id)->where('is_auxiliary', true) as $aux) {
                if ($sectionOf[$aux->id] !== CashFlowSection::Cash) {
                    $amount = Money::add($amount, $impact($aux->id));
                }
            }

            $isLeaf = $account->is_postable || $accounts->contains(fn (Account $a) => $a->parent_id === $account->id && $a->is_auxiliary);

            if (Money::isZero($amount) && ! ($includeZero && $isLeaf)) {
                continue;
            }

            $sections[$section->value]['rows'][] = ['account' => $account, 'amount' => $amount];
            $sections[$section->value]['total'] = Money::add($sections[$section->value]['total'], $amount);
        }

        $netIncome = $this->profitAndLoss($bookId, $from, $to)['lines']['net'];

        $operating = Money::add($netIncome, Money::add(
            $sections[CashFlowSection::NonCash->value]['total'],
            $sections[CashFlowSection::Operating->value]['total'],
        ));
        $investing = $sections[CashFlowSection::Investing->value]['total'];
        $financing = $sections[CashFlowSection::Financing->value]['total'];
        $netChange = Money::add($operating, Money::add($investing, $financing));

        $cashBalance = function (?string $until) use ($bookId, $cashIds): string {
            if ($until === null) {
                return '0.00';
            }

            $sums = $this->balancesByAccount($bookId, null, $until);

            return array_reduce(
                $cashIds,
                fn (string $carry, int $id): string => isset($sums[$id])
                    ? Money::add($carry, bcsub($sums[$id]['debit'], $sums[$id]['credit'], 2))
                    : $carry,
                '0.00',
            );
        };

        $opening = $cashBalance($from !== null ? Carbon::parse($from)->subDay()->toDateString() : null);
        $closing = $cashBalance($to);
        $actualChange = bcsub($closing, $opening, 2);

        return [
            'from' => $from,
            'to' => $to,
            'net_income' => $netIncome,
            'sections' => $sections,
            'totals' => [
                'operating' => $operating,
                'investing' => $investing,
                'financing' => $financing,
            ],
            'net_change' => $netChange,
            'cash_opening' => $opening,
            'cash_closing' => $closing,
            'check' => [
                'actual_change' => $actualChange,
                'balanced' => Money::equals($netChange, $actualChange),
            ],
        ];
    }

    /**
     * Saldos de las cuentas con movimientos propios a una fecha (inclusive),
     * agrupados por tipo. El saldo se expresa según la naturaleza de la
     * cuenta; además se clasifica como deudor o acreedor para el control
     * de sumas iguales. Las cuentas en cero se omiten.
     *
     * @return array{
     *   as_of: string,
     *   groups: array<string, array{label: string, rows: array<int, array{account: Account, balance: string, side: string}>, total: string}>,
     *   debit_total: string,
     *   credit_total: string,
     *   balanced: bool,
     *   count: int
     * }
     */
    public function accountBalances(int $bookId, string $asOf, string $search = ''): array
    {
        $sums = $this->balancesByAccount($bookId, null, $asOf);
        $term = mb_strtolower(trim($search));

        $accounts = Account::withoutGlobalScopes()
            ->where('book_id', $bookId)
            ->whereIn('id', array_keys($sums))
            ->orderBy('code')
            ->get();

        $headings = [
            AccountType::Asset->value => 'Activo',
            AccountType::Liability->value => 'Pasivo',
            AccountType::Equity->value => 'Patrimonio',
            AccountType::Income->value => 'Ingresos',
            AccountType::Expense->value => 'Gastos',
        ];

        $groups = [];
        foreach (AccountType::cases() as $type) {
            $groups[$type->value] = ['label' => $headings[$type->value], 'rows' => [], 'total' => '0.00'];
        }

        $debitTotal = '0.00';
        $creditTotal = '0.00';
        $count = 0;

        foreach ($accounts as $account) {
            $net = bcsub($sums[$account->id]['debit'], $sums[$account->id]['credit'], 2);

            if (Money::isZero($net)) {
                continue;
            }

            // Los totales de control incluyen todas las cuentas aunque haya búsqueda.
            if (Money::isNegative($net)) {
                $creditTotal = Money::add($creditTotal, bcmul($net, '-1', 2));
            } else {
                $debitTotal = Money::add($debitTotal, $net);
            }

            if ($term !== '' && ! str_contains(mb_strtolower($account->code.' '.$account->name), $term)) {
                continue;
            }

            $balance = $account->type->isDebitNature() ? $net : bcmul($net, '-1', 2);
            $type = $account->type->value;

            $groups[$type]['rows'][] = [
                'account' => $account,
                'balance' => $balance,
                'side' => Money::isNegative($net) ? 'credit' : 'debit',
            ];
            $groups[$type]['total'] = Money::add($groups[$type]['total'], $balance);
            $count++;
        }

        return [
            'as_of' => $asOf,
            'groups' => $groups,
            'debit_total' => $debitTotal,
            'credit_total' => $creditTotal,
            'balanced' => Money::equals($debitTotal, $creditTotal),
            'count' => $count,
        ];
    }

    /**
     * @return Collection<int, Account>
     */
    private function accountsOfType(int $bookId, AccountType $type): Collection
    {
        return Account::withoutGlobalScopes()
            ->where('book_id', $bookId)
            ->where('type', $type)
            ->orderBy('code')
            ->get();
    }

    /**
     * Filas jerárquicas de un conjunto de cuentas: cada padre acumula sus
     * hijas. Los subárboles con saldo 0 se omiten salvo que $includeZero.
     * Las raíces son las cuentas cuyo padre no pertenece al conjunto.
     *
     * @param  Collection<int, Account>  $accounts
     * @param  array<int, array{debit: string, credit: string}>  $balances
     * @return array{label: string, rows: array<int, array{account: Account, level: int, amount: string}>, total: string}
     */
    private function buildSection(Collection $accounts, array $balances, bool $includeZero, string $label): array
    {
        $ids = $accounts->pluck('id')->flip();
        $byParent = $accounts->groupBy(
            fn (Account $a) => $a->parent_id !== null && $ids->has($a->parent_id) ? $a->parent_id : 0,
        );

        $rows = [];

        $walk = function (int $parentKey, int $level) use (&$walk, &$rows, $byParent, $balances, $includeZero): string {
            $sum = '0.00';

            foreach ($byParent->get($parentKey, collect()) as $account) {
                $own = $this->signedBalance($account->type, $balances[$account->id] ?? null);

                // Las auxiliares consolidan en su principal sin fila propia:
                // su detalle vive en los Libros auxiliares.
                if ($account->is_auxiliary) {
                    $sum = Money::add($sum, $own);

                    continue;
                }

                // Reservar la posición del padre antes de recorrer sus hijas.
                $index = count($rows);
                $rows[] = null;

                $children = $walk($account->id, $level + 1);
                $subtotal = Money::add($own, $children);

                if (! $includeZero && Money::isZero($subtotal) && Money::isZero($own)) {
                    // Sin saldo en todo el subárbol: quitar la fila reservada y sus hijas.
                    array_splice($rows, $index);
                } else {
                    $rows[$index] = ['account' => $account, 'level' => $level, 'amount' => $subtotal];
                }

                $sum = Money::add($sum, $subtotal);
            }

            return $sum;
        };

        $total = $walk(0, 0);

        return [
            'label' => $label,
            'rows' => array_values(array_filter($rows, fn ($r): bool => $r !== null)),
            'total' => $total,
        ];
    }

    /**
     * Sumas de debe/haber por cuenta en el rango, en una sola consulta.
     *
     * @return array<int, array{debit: string, credit: string}>
     */
    private function balancesByAccount(int $bookId, ?string $from, ?string $to, bool $excludeClosing = false): array
    {
        return JournalLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.book_id', $bookId)
            ->when($excludeClosing, fn ($q) => $q->where('journal_entries.is_closing', false))
            ->when($from !== null, fn ($q) => $q->whereDate('journal_entries.date', '>=', $from))
            ->when($to !== null, fn ($q) => $q->whereDate('journal_entries.date', '<=', $to))
            ->groupBy('journal_lines.account_id')
            ->selectRaw('journal_lines.account_id, COALESCE(SUM(journal_lines.debit), 0) as total_debit, COALESCE(SUM(journal_lines.credit), 0) as total_credit')
            ->get()
            ->mapWithKeys(fn (object $row): array => [
                (int) $row->account_id => [
                    'debit' => Money::normalize((string) $row->total_debit),
                    'credit' => Money::normalize((string) $row->total_credit),
                ],
            ])
            ->all();
    }

    /**
     * @param  array{debit: string, credit: string}|null  $sums
     */
    private function signedBalance(AccountType $type, ?array $sums): string
    {
        if ($sums === null) {
            return '0.00';
        }

        return $type->isDebitNature()
            ? bcsub($sums['debit'], $sums['credit'], 2)
            : bcsub($sums['credit'], $sums['debit'], 2);
    }
}
