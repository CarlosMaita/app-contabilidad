<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\EntrySide;
use App\Modules\Accounting\Exceptions\ClosedPeriodException;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Operations\Enums\ExecutionStatus;
use App\Modules\Operations\Models\OperationExecution;
use App\Modules\Shared\Books\Book;
use App\Modules\Shared\Money\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Cierre contable de ejercicio: refunde los saldos acumulados de todas las
 * cuentas de resultado (ingresos y gastos) al corte contra una cuenta
 * patrimonial (por defecto 3.2 Resultados acumulados) mediante un asiento
 * marcado con `is_closing = true` y fija `accounting_closed_until`.
 */
class ClosePeriod
{
    public const DEFAULT_EQUITY_CODE = '3.2';

    public function __construct(
        private readonly JournalEntryBuilder $builder,
    ) {}

    /**
     * Previsualiza el asiento de cierre al corte sin modificar la base.
     *
     * @return array{
     *   closing_date: string,
     *   equity_account: Account,
     *   lines: array<int, array{side: EntrySide, account_id: int, account: Account, amount: string, memo: string}>,
     *   closed_accounts_count: int,
     *   total_income: string,
     *   total_expense: string,
     *   net_result: string,
     *   pending_executions: int,
     *   already_closed_until: ?string
     * }
     */
    public function preview(int $bookId, string $closingDate, ?int $equityAccountId = null): array
    {
        $date = Carbon::parse($closingDate)->toDateString();
        $book = Book::query()->findOrFail($bookId);
        $equityAccount = $this->resolveEquityAccount($bookId, $equityAccountId);

        $sums = JournalLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.book_id', $bookId)
            ->whereDate('journal_entries.date', '<=', $date)
            ->whereIn('accounts.type', [AccountType::Income->value, AccountType::Expense->value])
            ->groupBy('journal_lines.account_id')
            ->selectRaw('journal_lines.account_id, COALESCE(SUM(journal_lines.debit), 0) as total_debit, COALESCE(SUM(journal_lines.credit), 0) as total_credit')
            ->get()
            ->keyBy('account_id');

        $accounts = Account::withoutGlobalScopes()
            ->where('book_id', $bookId)
            ->whereIn('id', $sums->keys()->all())
            ->orderBy('code')
            ->get();

        $lines = [];
        $totalIncome = '0.00';
        $totalExpense = '0.00';
        $totalDebit = '0.00';
        $totalCredit = '0.00';
        $closedAccounts = 0;

        foreach ($accounts as $account) {
            $row = $sums->get($account->id);
            $debit = Money::normalize((string) $row->total_debit);
            $credit = Money::normalize((string) $row->total_credit);
            $net = bcsub($debit, $credit, 2);

            if (Money::isZero($net)) {
                continue;
            }

            if ($account->type === AccountType::Income) {
                $totalIncome = Money::add($totalIncome, bcsub($credit, $debit, 2));
            } else {
                $totalExpense = Money::add($totalExpense, $net);
            }

            // Saldo deudor (> 0) se cancela en el Haber; saldo acreedor (< 0) en el Debe.
            $side = Money::isNegative($net) ? EntrySide::Debit : EntrySide::Credit;
            $amount = Money::isNegative($net) ? bcmul($net, '-1', 2) : $net;

            if ($side === EntrySide::Debit) {
                $totalDebit = Money::add($totalDebit, $amount);
            } else {
                $totalCredit = Money::add($totalCredit, $amount);
            }

            $lines[] = [
                'side' => $side,
                'account_id' => $account->id,
                'account' => $account,
                'amount' => $amount,
                'memo' => 'Refundición de resultados',
            ];
            $closedAccounts++;
        }

        $netResult = bcsub($totalDebit, $totalCredit, 2);

        if (! Money::isZero($netResult)) {
            $equitySide = Money::isNegative($netResult) ? EntrySide::Debit : EntrySide::Credit;
            $equityAmount = Money::isNegative($netResult) ? bcmul($netResult, '-1', 2) : $netResult;

            $lines[] = [
                'side' => $equitySide,
                'account_id' => $equityAccount->id,
                'account' => $equityAccount,
                'amount' => $equityAmount,
                'memo' => Money::isNegative($netResult) ? 'Resultado negativo del ejercicio' : 'Resultado positivo del ejercicio',
            ];
        }

        $pendingExecutions = OperationExecution::withoutGlobalScopes()
            ->where('book_id', $bookId)
            ->whereDate('executed_at', '<=', $date)
            ->whereIn('status', [
                ExecutionStatus::Pending,
                ExecutionStatus::Unmapped,
                ExecutionStatus::Failed,
            ])
            ->count();

        return [
            'closing_date' => $date,
            'equity_account' => $equityAccount,
            'lines' => $lines,
            'closed_accounts_count' => $closedAccounts,
            'total_income' => $totalIncome,
            'total_expense' => $totalExpense,
            'net_result' => $netResult,
            'pending_executions' => $pendingExecutions,
            'already_closed_until' => $book->accounting_closed_until?->toDateString(),
        ];
    }

    /**
     * Ejecuta el cierre contable: valida eventos pendientes, registra el
     * asiento de cierre (si hay cuentas con saldo) y actualiza `accounting_closed_until`.
     *
     * @return array{
     *   entry: ?JournalEntry,
     *   closed_until: string,
     *   equity_account: Account,
     *   closed_accounts_count: int,
     *   net_result: string
     * }
     */
    public function close(
        int $bookId,
        string $closingDate,
        ?int $equityAccountId = null,
        ?string $description = null,
    ): array {
        $preview = $this->preview($bookId, $closingDate, $equityAccountId);

        if ($preview['already_closed_until'] !== null
            && Carbon::parse($preview['closing_date'])->lte(Carbon::parse($preview['already_closed_until']))) {
            throw new ClosedPeriodException(
                'El período contable ya está cerrado hasta el '.Carbon::parse($preview['already_closed_until'])->format('d/m/Y').'.',
            );
        }

        if ($preview['pending_executions'] > 0) {
            $count = $preview['pending_executions'];
            throw new RuntimeException(
                "Hay {$count} evento(s) sin contabilizar hasta el ".Carbon::parse($preview['closing_date'])->format('d/m/Y').'. Procesalos o anulalos antes de cerrar el período.',
            );
        }

        $entryDescription = trim((string) $description);
        if ($entryDescription === '') {
            $entryDescription = 'Cierre de ejercicio al '.Carbon::parse($preview['closing_date'])->format('d/m/Y');
        }

        return DB::transaction(function () use ($bookId, $preview, $entryDescription): array {
            $entry = null;

            if ($preview['lines'] !== []) {
                $builderLines = array_map(fn (array $line): array => [
                    'side' => $line['side'],
                    'account_id' => $line['account_id'],
                    'amount' => $line['amount'],
                    'memo' => $line['memo'],
                ], $preview['lines']);

                $entry = $this->builder->post(
                    bookId: $bookId,
                    date: $preview['closing_date'],
                    description: $entryDescription,
                    lines: $builderLines,
                    isClosing: true,
                );
            }

            Book::query()->whereKey($bookId)->update([
                'accounting_closed_until' => $preview['closing_date'],
            ]);

            return [
                'entry' => $entry,
                'closed_until' => $preview['closing_date'],
                'equity_account' => $preview['equity_account'],
                'closed_accounts_count' => $preview['closed_accounts_count'],
                'net_result' => $preview['net_result'],
            ];
        });
    }

    private function resolveEquityAccount(int $bookId, ?int $equityAccountId): Account
    {
        $query = Account::withoutGlobalScopes()->where('book_id', $bookId);

        $account = $equityAccountId !== null
            ? $query->find($equityAccountId)
            : $query->where('code', self::DEFAULT_EQUITY_CODE)->first();

        if ($account === null) {
            throw new RuntimeException(
                'No se encontró la cuenta de resultados acumulados ('.self::DEFAULT_EQUITY_CODE.'). Elegí una cuenta patrimonial imputable.',
            );
        }

        if ($account->type !== AccountType::Equity || ! $account->is_postable || ! $account->is_active) {
            throw new RuntimeException(
                "La cuenta {$account->code} {$account->name} debe ser una cuenta patrimonial imputable y activa.",
            );
        }

        return $account;
    }
}
