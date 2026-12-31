<?php

namespace App\Modules\Accounting\Livewire;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Exceptions\ClosedPeriodException;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Services\ClosePeriod;
use App\Modules\Accounting\Services\ReportService;
use App\Modules\Shared\Books\CurrentBook;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

#[Layout('layouts.app')]
#[Title('Estados financieros')]
class Reports extends Component
{
    #[Url]
    public string $tab = 'balance';

    #[Url]
    public string $asOf = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public bool $showZero = false;

    public string $closedUntil = '';

    public string $closingDate = '';

    public string $closingEquityAccountId = '';

    public string $closingDescription = '';

    public function mount(): void
    {
        $this->asOf = $this->asOf !== '' ? $this->asOf : now()->toDateString();
        $this->from = $this->from !== '' ? $this->from : now()->startOfYear()->toDateString();
        $this->to = $this->to !== '' ? $this->to : now()->toDateString();
        $this->closedUntil = CurrentBook::get()->accounting_closed_until?->toDateString() ?? '';
        $this->closingDate = now()->toDateString();

        $defaultEquity = Account::query()
            ->where('type', AccountType::Equity)
            ->where('is_postable', true)
            ->where('is_active', true)
            ->orderByRaw('CASE WHEN code = ? THEN 0 ELSE 1 END', [ClosePeriod::DEFAULT_EQUITY_CODE])
            ->orderBy('code')
            ->first();

        $this->closingEquityAccountId = $defaultEquity !== null ? (string) $defaultEquity->id : '';
    }

    public function saveClosedUntil(): void
    {
        if (! CurrentBook::get()->isOwnedBy(auth()->user())) {
            $this->addError('closedUntil', 'Solo el dueño de la contabilidad puede cerrar o reabrir períodos.');

            return;
        }

        $this->validate(['closedUntil' => ['nullable', 'date']]);

        CurrentBook::get()->update([
            'accounting_closed_until' => $this->closedUntil !== '' ? $this->closedUntil : null,
        ]);

        session()->flash('status', $this->closedUntil !== ''
            ? 'Período cerrado hasta el '.Carbon::parse($this->closedUntil)->format('d/m/Y').'.'
            : 'Período reabierto: no hay fechas bloqueadas.');
    }

    public function closeFiscalPeriod(ClosePeriod $closer): void
    {
        if (! CurrentBook::get()->isOwnedBy(auth()->user())) {
            $this->addError('closingDate', 'Solo el dueño de la contabilidad puede ejecutar el cierre de ejercicio.');

            return;
        }

        $this->validate([
            'closingDate' => ['required', 'date'],
            'closingEquityAccountId' => ['required', 'integer'],
            'closingDescription' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $result = $closer->close(
                bookId: CurrentBook::id(),
                closingDate: $this->closingDate,
                equityAccountId: (int) $this->closingEquityAccountId,
                description: $this->closingDescription !== '' ? $this->closingDescription : null,
            );
        } catch (ClosedPeriodException|RuntimeException $e) {
            $this->addError('closingDate', $e->getMessage());

            return;
        }

        $this->closedUntil = $result['closed_until'];
        $this->closingDescription = '';

        $formattedDate = Carbon::parse($result['closed_until'])->format('d/m/Y');
        $message = $result['entry'] !== null
            ? "Cierre de ejercicio ejecutado hasta el {$formattedDate} (asiento #{$result['entry']->number})."
            : "Período cerrado hasta el {$formattedDate} (sin saldos de resultado por refundir).";

        session()->flash('status', $message);
    }

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, ['balance', 'pnl', 'cashflow'], true) ? $tab : 'balance';
    }

    public function render(ReportService $reports, ClosePeriod $closer)
    {
        $bookId = CurrentBook::id();
        $isOwner = CurrentBook::get()->isOwnedBy(auth()->user());

        $equityAccounts = Account::query()
            ->where('type', AccountType::Equity)
            ->where('is_postable', true)
            ->where('is_active', true)
            ->orderBy('code')
            ->get();

        $closingPreview = null;
        if ($isOwner && $this->closingDate !== '' && $this->closingEquityAccountId !== '') {
            try {
                $closingPreview = $closer->preview($bookId, $this->closingDate, (int) $this->closingEquityAccountId);
            } catch (RuntimeException) {
                $closingPreview = null;
            }
        }

        return view('accounting::livewire.reports', [
            'balance' => $this->tab === 'balance'
                ? $reports->balanceSheet($bookId, $this->asOf, $this->showZero)
                : null,
            'pnl' => $this->tab === 'pnl'
                ? $reports->profitAndLoss($bookId, $this->from !== '' ? $this->from : null, $this->to, $this->showZero)
                : null,
            'cashflow' => $this->tab === 'cashflow'
                ? $reports->cashFlow($bookId, $this->from !== '' ? $this->from : null, $this->to, $this->showZero)
                : null,
            'isOwner' => $isOwner,
            'equityAccounts' => $equityAccounts,
            'closingPreview' => $closingPreview,
        ]);
    }
}
