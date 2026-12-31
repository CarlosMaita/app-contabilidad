<?php

use App\Mcp\Servers\ContabilidadServer;
use App\Mcp\Tools\CerrarPeriodo;
use App\Models\User;
use App\Modules\Accounting\Enums\EntrySide;
use App\Modules\Accounting\Exceptions\ClosedPeriodException;
use App\Modules\Accounting\Livewire\Reports;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\AnalyticsService;
use App\Modules\Accounting\Services\ClosePeriod;
use App\Modules\Accounting\Services\JournalEntryBuilder;
use App\Modules\Accounting\Services\ReportService;
use App\Modules\Accounting\Services\ReverseJournalEntry;
use App\Modules\Operations\Actions\ExecuteOperation;
use App\Modules\Operations\Models\OperationType;
use App\Modules\Operations\Models\OperationVariable;
use App\Modules\Shared\Books\Book;
use App\Modules\Shared\Books\CurrentBook;
use Livewire\Livewire;

/**
 * @return array{caja: Account, capital: Account, resultados: Account, ventas: Account, gastos: Account, gastoPadre: Account, gastoAux: Account}
 */
function setupClosingBook(User $user): array
{
    $book = bookOf($user);

    $caja = Account::factory()->for($book)->create(['code' => '1.1.01', 'name' => 'Caja', 'type' => 'asset', 'cash_flow_section' => 'cash']);
    $capital = Account::factory()->for($book)->create(['code' => '3.1', 'name' => 'Capital', 'type' => 'equity', 'cash_flow_section' => 'financing']);
    $resultados = Account::factory()->for($book)->create(['code' => '3.2', 'name' => 'Resultados acumulados', 'type' => 'equity', 'cash_flow_section' => 'financing']);
    $ventas = Account::factory()->for($book)->create(['code' => '4.1.01', 'name' => 'Ventas', 'type' => 'income', 'pnl_section' => 'operating_income']);
    $gastos = Account::factory()->for($book)->create(['code' => '6.1.01', 'name' => 'Gastos operativos', 'type' => 'expense', 'pnl_section' => 'operating_expense']);
    $gastoPadre = Account::factory()->for($book)->create(['code' => '5.1.02', 'name' => 'Plataformas', 'type' => 'expense', 'pnl_section' => 'cogs']);
    $gastoAux = Account::factory()->for($book)->create([
        'code' => '5.1.02.01',
        'name' => 'Hosting',
        'type' => 'expense',
        'parent_id' => $gastoPadre->id,
        'is_auxiliary' => true,
        'pnl_section' => 'cogs',
    ]);

    return compact('caja', 'capital', 'resultados', 'ventas', 'gastos', 'gastoPadre', 'gastoAux');
}

test('el cierre de ejercicio refunde resultados a 3.2 y preserva P&L, flujo de caja y analíticas', function () {
    $user = User::factory()->create();
    $book = bookOf($user);
    $s = setupClosingBook($user);
    $this->actingAs($user);

    $builder = app(JournalEntryBuilder::class);

    // Capital inicial 1000
    $builder->post($book->id, '2026-01-05', 'Aporte inicial', [
        ['side' => EntrySide::Debit, 'account_id' => $s['caja']->id, 'amount' => '1000.00', 'memo' => null],
        ['side' => EntrySide::Credit, 'account_id' => $s['capital']->id, 'amount' => '1000.00', 'memo' => null],
    ]);

    // Venta 500
    $builder->post($book->id, '2026-06-10', 'Venta', [
        ['side' => EntrySide::Debit, 'account_id' => $s['caja']->id, 'amount' => '500.00', 'memo' => null],
        ['side' => EntrySide::Credit, 'account_id' => $s['ventas']->id, 'amount' => '500.00', 'memo' => null],
    ]);

    // Gasto histórico en cuenta padre ANTES de pasar a no imputable
    $builder->post($book->id, '2026-07-01', 'Gasto plataformas histórico', [
        ['side' => EntrySide::Debit, 'account_id' => $s['gastoPadre']->id, 'amount' => '30.00', 'memo' => null],
        ['side' => EntrySide::Credit, 'account_id' => $s['caja']->id, 'amount' => '30.00', 'memo' => null],
    ]);
    $s['gastoPadre']->update(['is_postable' => false]);

    // Gasto en auxiliar 20 y gasto operativo 150
    $builder->post($book->id, '2026-10-15', 'Hosting y gastos', [
        ['side' => EntrySide::Debit, 'account_id' => $s['gastoAux']->id, 'amount' => '20.00', 'memo' => null],
        ['side' => EntrySide::Debit, 'account_id' => $s['gastos']->id, 'amount' => '150.00', 'memo' => null],
        ['side' => EntrySide::Credit, 'account_id' => $s['caja']->id, 'amount' => '170.00', 'memo' => null],
    ]);

    // Resultado 2026: 500 - 30 - 20 - 150 = +300.00
    $result = app(ClosePeriod::class)->close($book->id, '2026-12-31');

    expect($result['entry'])->not->toBeNull()
        ->and($result['entry']->is_closing)->toBeTrue()
        ->and($result['closed_until'])->toBe('2026-12-31')
        ->and($result['net_result'])->toBe('300.00')
        ->and($result['closed_accounts_count'])->toBe(4)
        ->and($book->fresh()->accounting_closed_until->toDateString())->toBe('2026-12-31');

    $reports = app(ReportService::class);

    // 1. Saldos de cuentas al 31/12/2026: todas las cuentas de resultado en cero, 3.2 en 300.00
    $balances = $reports->accountBalances($book->id, '2026-12-31');
    expect($balances['balanced'])->toBeTrue()
        ->and($balances['groups']['income']['rows'])->toBeEmpty()
        ->and($balances['groups']['expense']['rows'])->toBeEmpty()
        ->and(collect($balances['groups']['equity']['rows'])->firstWhere('account.code', '3.2')['balance'])->toBe('300.00');

    // 2. Balance general al 31/12/2026: resultado sin cerrar = 0.00, Patrimonio = 1300.00, Activo = 1300.00
    $bs = $reports->balanceSheet($book->id, '2026-12-31');
    expect($bs['check']['balanced'])->toBeTrue()
        ->and($bs['result'])->toBe('0.00')
        ->and($bs['sections']['equity']['total'])->toBe('1300.00')
        ->and($bs['sections']['asset']['total'])->toBe('1300.00');

    // 3. P&L 2026 sigue mostrando los números reales (NO 0.00)
    $pnl = $reports->profitAndLoss($book->id, '2026-01-01', '2026-12-31');
    expect($pnl['total_income'])->toBe('500.00')
        ->and($pnl['total_expense'])->toBe('200.00')
        ->and($pnl['lines']['net'])->toBe('300.00');

    // 4. Flujo de efectivo 2026: net_income = 300.00, financing solo tiene capital 1000.00, cuadra
    $cf = $reports->cashFlow($book->id, '2026-01-01', '2026-12-31');
    expect($cf['check']['balanced'])->toBeTrue()
        ->and($cf['net_income'])->toBe('300.00')
        ->and($cf['totals']['financing'])->toBe('1000.00')
        ->and($cf['cash_closing'])->toBe('1300.00');

    // 5. Analíticas 2026 excluyen el asiento de cierre
    $analytics = app(AnalyticsService::class)->report($book->id, '2026-01-01', '2026-12-31', 'month');
    expect($analytics['totals']['income'])->toBe('500.00')
        ->and($analytics['totals']['expense'])->toBe('200.00')
        ->and($analytics['totals']['net'])->toBe('300.00')
        ->and($analytics['totals']['entries'])->toBe('4');

    // 6. Movimiento en 2027: balance separa 3.2 (300.00) y resultado 2027 (-50.00)
    $builder->post($book->id, '2027-01-10', 'Gasto 2027', [
        ['side' => EntrySide::Debit, 'account_id' => $s['gastos']->id, 'amount' => '50.00', 'memo' => null],
        ['side' => EntrySide::Credit, 'account_id' => $s['caja']->id, 'amount' => '50.00', 'memo' => null],
    ]);

    $bs2027 = $reports->balanceSheet($book->id, '2027-01-31');
    expect($bs2027['check']['balanced'])->toBeTrue()
        ->and($bs2027['sections']['equity']['total'])->toBe('1300.00')
        ->and($bs2027['result'])->toBe('-50.00')
        ->and($bs2027['sections']['asset']['total'])->toBe('1250.00');
});

test('el cierre de ejercicio falla si hay eventos sin contabilizar hasta la fecha de cierre', function () {
    $user = User::factory()->create();
    $book = bookOf($user);
    setupClosingBook($user);
    $this->actingAs($user);

    $type = OperationType::factory()->for($book)->create(['code' => 'pago']);
    OperationVariable::factory()->for($type, 'operationType')->create(['name' => 'monto', 'label' => 'Monto', 'type' => 'decimal']);

    app(ExecuteOperation::class)->execute($type, ['monto' => '25.00'], '2026-12-20');

    expect(fn () => app(ClosePeriod::class)->close($book->id, '2026-12-31'))
        ->toThrow(RuntimeException::class, 'sin contabilizar');

    expect($book->fresh()->accounting_closed_until)->toBeNull();
});

test('no permite cerrar una fecha ya cerrada y cierra sin asiento si no hay resultados', function () {
    $user = User::factory()->create();
    $book = bookOf($user);
    setupClosingBook($user);
    $this->actingAs($user);

    $result = app(ClosePeriod::class)->close($book->id, '2026-12-31');
    expect($result['entry'])->toBeNull()
        ->and($book->fresh()->accounting_closed_until->toDateString())->toBe('2026-12-31');

    expect(fn () => app(ClosePeriod::class)->close($book->id, '2026-12-31'))
        ->toThrow(ClosedPeriodException::class);
});

test('revertir un asiento de cierre tras reabrir el período marca el contra-asiento como cierre', function () {
    $user = User::factory()->create();
    $book = bookOf($user);
    $s = setupClosingBook($user);
    $this->actingAs($user);

    app(JournalEntryBuilder::class)->post($book->id, '2026-11-01', 'Gasto', [
        ['side' => EntrySide::Debit, 'account_id' => $s['gastos']->id, 'amount' => '100.00', 'memo' => null],
        ['side' => EntrySide::Credit, 'account_id' => $s['caja']->id, 'amount' => '100.00', 'memo' => null],
    ]);

    $closed = app(ClosePeriod::class)->close($book->id, '2026-12-31');
    $book->refresh()->update(['accounting_closed_until' => null]);

    $reversal = app(ReverseJournalEntry::class)->reverse($closed['entry']);

    expect($reversal->is_closing)->toBeTrue();

    $pnl = app(ReportService::class)->profitAndLoss($book->id, '2026-01-01', '2026-12-31');
    expect($pnl['total_expense'])->toBe('100.00')
        ->and($pnl['lines']['net'])->toBe('-100.00');
});

test('solo el dueño puede cerrar o reabrir períodos en Reportes', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $shared = Book::factory()->create(['kind' => Book::SHARED, 'owner_id' => $owner->id, 'name' => 'Familia']);
    $shared->members()->syncWithoutDetaching([$owner->id => ['role' => Book::OWNER], $member->id => ['role' => Book::MEMBER]]);

    $eq = Account::factory()->for($shared)->create(['code' => '3.2', 'name' => 'Resultados acumulados', 'type' => 'equity']);
    CurrentBook::switchTo($member, $shared);
    $this->actingAs($member);

    Livewire::test(Reports::class)
        ->set('closedUntil', '2026-12-31')
        ->call('saveClosedUntil')
        ->assertHasErrors(['closedUntil']);

    Livewire::test(Reports::class)
        ->set('closingDate', '2026-12-31')
        ->set('closingEquityAccountId', (string) $eq->id)
        ->call('closeFiscalPeriod')
        ->assertHasErrors(['closingDate']);

    expect($shared->fresh()->accounting_closed_until)->toBeNull();
});

test('la tool MCP cerrar_periodo previsualiza y ejecuta el cierre', function () {
    $user = User::factory()->create();
    $book = bookOf($user);
    $s = setupClosingBook($user);

    app(JournalEntryBuilder::class)->post($book->id, '2026-11-15', 'Venta MCP', [
        ['side' => EntrySide::Debit, 'account_id' => $s['caja']->id, 'amount' => '250.00', 'memo' => null],
        ['side' => EntrySide::Credit, 'account_id' => $s['ventas']->id, 'amount' => '250.00', 'memo' => null],
    ]);

    $as = ContabilidadServer::actingAs($user);

    $as->tool(CerrarPeriodo::class, ['fecha' => '2026-12-31', 'solo_previsualizar' => true])
        ->assertOk()
        ->assertSee('250.00');

    expect($book->fresh()->accounting_closed_until)->toBeNull()
        ->and(JournalEntry::withoutGlobalScopes()->where('book_id', $book->id)->where('is_closing', true)->count())->toBe(0);

    $as->tool(CerrarPeriodo::class, ['fecha' => '2026-12-31'])
        ->assertOk()
        ->assertSee('Cierre de ejercicio ejecutado');

    expect($book->fresh()->accounting_closed_until->toDateString())->toBe('2026-12-31')
        ->and(JournalEntry::withoutGlobalScopes()->where('book_id', $book->id)->where('is_closing', true)->count())->toBe(1);
});
