<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Enums\EntrySide;
use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Exceptions\ClosedPeriodException;
use App\Modules\Accounting\Exceptions\MappingResolutionException;
use App\Modules\Accounting\Exceptions\UnbalancedEntryException;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Shared\Books\Book;
use App\Modules\Shared\Money\Money;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class JournalEntryBuilder
{
    /**
     * Registra un asiento balanceado con numeración correlativa por contabilidad.
     * Todo dentro de una transacción; nunca modifica asientos existentes.
     *
     * @param  array<int, array{side: EntrySide, account_id: int, amount: string, memo: ?string}>  $lines
     */
    public function post(
        int $bookId,
        DateTimeInterface|string $date,
        string $description,
        array $lines,
        ?int $operationExecutionId = null,
        ?int $mappingId = null,
        ?int $reversesEntryId = null,
        bool $isClosing = false,
    ): JournalEntry {
        if ($lines === []) {
            throw new UnbalancedEntryException('El asiento no tiene líneas (todas evaluaron a 0).');
        }

        $this->assertPeriodIsOpen($bookId, $date);
        $this->assertAccountsArePostable($bookId, array_column($lines, 'account_id'), allowInactiveOrParent: $isClosing);

        [$totalDebit, $totalCredit] = $this->totals($lines);

        if (! Money::equals($totalDebit, $totalCredit)) {
            throw new UnbalancedEntryException(
                "El asiento no balancea: Debe {$totalDebit} ≠ Haber {$totalCredit}.",
            );
        }

        if (Money::isZero($totalDebit)) {
            throw new UnbalancedEntryException('El asiento está en cero.');
        }

        return DB::transaction(function () use ($bookId, $date, $description, $lines, $operationExecutionId, $mappingId, $reversesEntryId, $isClosing): JournalEntry {
            $lastNumber = (int) JournalEntry::withoutGlobalScopes()
                ->where('book_id', $bookId)
                ->orderByDesc('number')
                ->lockForUpdate()
                ->value('number');

            $entry = JournalEntry::withoutGlobalScopes()->create([
                'book_id' => $bookId,
                'number' => $lastNumber + 1,
                'date' => $date,
                'description' => $description,
                'operation_execution_id' => $operationExecutionId,
                'accounting_mapping_id' => $mappingId,
                'reverses_entry_id' => $reversesEntryId,
                'status' => JournalEntryStatus::Posted,
                'is_closing' => $isClosing,
                'posted_at' => now(),
            ]);

            foreach ($lines as $line) {
                $entry->lines()->create([
                    'account_id' => $line['account_id'],
                    'debit' => $line['side'] === EntrySide::Debit ? $line['amount'] : '0.00',
                    'credit' => $line['side'] === EntrySide::Credit ? $line['amount'] : '0.00',
                    'memo' => $line['memo'],
                ]);
            }

            return $entry;
        });
    }

    /**
     * Cierre de período: nada se registra con fecha dentro del período cerrado.
     */
    private function assertPeriodIsOpen(int $bookId, DateTimeInterface|string $date): void
    {
        $closedUntil = Book::query()->whereKey($bookId)->value('accounting_closed_until');

        if ($closedUntil === null) {
            return;
        }

        $closedUntil = Carbon::parse($closedUntil);

        if (Carbon::parse($date)->lte($closedUntil)) {
            throw new ClosedPeriodException(
                'El período contable está cerrado hasta el '.$closedUntil->format('d/m/Y').'. Usá una fecha posterior o reabrí el período en Reportes.',
            );
        }
    }

    /**
     * @param  array<int, int>  $accountIds
     */
    private function assertAccountsArePostable(int $bookId, array $accountIds, bool $allowInactiveOrParent = false): void
    {
        $accounts = Account::withoutGlobalScopes()
            ->where('book_id', $bookId)
            ->whereIn('id', array_unique($accountIds))
            ->get()
            ->keyBy('id');

        foreach (array_unique($accountIds) as $id) {
            $account = $accounts->get($id);

            if ($account === null) {
                throw new MappingResolutionException("La cuenta #{$id} no existe o no pertenece a esta contabilidad.");
            }

            if (! $allowInactiveOrParent && (! $account->is_postable || ! $account->is_active)) {
                throw new MappingResolutionException(
                    "La cuenta {$account->code} {$account->name} no es imputable o está inactiva.",
                );
            }
        }
    }

    /**
     * @param  array<int, array{side: EntrySide, amount: string}>  $lines
     * @return array{0: string, 1: string}
     */
    private function totals(array $lines): array
    {
        $debit = '0.00';
        $credit = '0.00';

        foreach ($lines as $line) {
            if ($line['side'] === EntrySide::Debit) {
                $debit = Money::add($debit, $line['amount']);
            } else {
                $credit = Money::add($credit, $line['amount']);
            }
        }

        return [$debit, $credit];
    }
}
