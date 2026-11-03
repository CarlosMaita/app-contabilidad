<?php

use App\Books\BookService;
use App\Books\BookTransferService;
use App\Models\User;
use App\Modules\Accounting\Enums\EntrySide;
use App\Modules\Accounting\Livewire\Analytics;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\AnalyticsService;
use App\Modules\Accounting\Services\DefaultChartOfAccounts;
use App\Modules\Accounting\Services\JournalEntryBuilder;
use App\Modules\Accounting\Services\ReverseJournalEntry;
use App\Modules\Shared\Books\Book;
use Livewire\Livewire;

/**
 * Escenario (plan base):
 *  20/08 aporte de capital a Bancos 2.000 (período anterior)
 *  02/09 venta cobrada en Bancos 1.000      → ingreso + entrada de efectivo
 *  10/09 sueldos pagados por Bancos 300      → gasto + salida de efectivo
 *  15/09 pase Bancos → Caja 100              → no es entrada ni salida
 *  05/10 venta a crédito 500                 → ingreso sin efectivo
 *  06/10 gasto 200 revertido                 → excluido
 */
function analyticsSetup(User $user): Book
{
    $book = bookOf($user);
    DefaultChartOfAccounts::seedFor($book);
    $id = fn (string $code) => Account::withoutGlobalScopes()->where('book_id', $book->id)->where('code', $code)->value('id');

    $post = fn (string $date, string $debit, string $credit, string $amount, string $desc = 'Mov') => app(JournalEntryBuilder::class)->post(
        bookId: $book->id, date: $date, description: $desc,
        lines: [
            ['side' => EntrySide::Debit, 'account_id' => $id($debit), 'amount' => $amount, 'memo' => null],
            ['side' => EntrySide::Credit, 'account_id' => $id($credit), 'amount' => $amount, 'memo' => null],
        ],
    );

    $post('2026-08-20', '1.1.02', '3.1', '2000.00', 'Capital');
    $post('2026-09-02', '1.1.02', '4.1.01', '1000.00', 'Venta contado');
    $post('2026-09-10', '6.1.02', '1.1.02', '300.00', 'Sueldos');
    $post('2026-09-15', '1.1.01', '1.1.02', '100.00', 'Pase a caja');
    $post('2026-10-05', '1.1.03', '4.1.01', '500.00', 'Venta a crédito');
    $wrong = $post('2026-10-06', '6.1.01', '1.1.02', '200.00', 'Error');
    app(ReverseJournalEntry::class)->reverse($wrong);

    return $book;
}

test('series mensuales de ingresos, gastos, efectivo y asientos', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $book = analyticsSetup($user);

    $r = app(AnalyticsService::class)->report($book->id, '2026-09-01', '2026-10-31', 'month');

    expect(array_column($r['buckets'], 'label'))->toBe(['sep 26', 'oct 26'])
        ->and($r['series']['income'])->toBe(['1000.00', '500.00'])
        ->and($r['series']['expense'])->toBe(['300.00', '0.00'])
        ->and($r['series']['net'])->toBe(['700.00', '500.00'])
        ->and($r['series']['cash_in'])->toBe(['1000.00', '0.00'])
        ->and($r['series']['cash_out'])->toBe(['300.00', '0.00'])
        ->and($r['series']['cash'])->toBe(['2700.00', '2700.00'])
        ->and($r['series']['entries'])->toBe([3, 1])
        ->and($r['totals']['entries'])->toBe('4')
        // Período anterior (jul–ago): el aporte de capital es una entrada de efectivo.
        ->and($r['previous'])->toBe(['from' => '2026-07-01', 'to' => '2026-08-31'])
        ->and($r['previousTotals']['cash_in'])->toBe('2000.00')
        ->and($r['previousTotals']['cash'])->toBe('2000.00')
        ->and(AnalyticsService::delta($r['totals']['cash'], $r['previousTotals']['cash']))->toBe(35.0)
        ->and(AnalyticsService::delta($r['totals']['income'], $r['previousTotals']['income']))->toBeNull();
});

test('agrupado por semana y desgloses por cuenta y origen', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $book = analyticsSetup($user);

    $r = app(AnalyticsService::class)->report($book->id, '2026-09-01', '2026-09-30', 'week');

    expect(array_column($r['buckets'], 'label'))->toBe(['31 ago', '7 sep', '14 sep', '21 sep', '28 sep'])
        ->and($r['buckets'][0]['from'])->toBe('2026-09-01')
        ->and($r['series']['cash_in'])->toBe(['1000.00', '0.00', '0.00', '0.00', '0.00'])
        ->and($r['series']['cash_out'])->toBe(['0.00', '300.00', '0.00', '0.00', '0.00'])
        ->and($r['expenseBreakdown'])->toHaveCount(1)
        ->and($r['expenseBreakdown'][0]['label'])->toBe('6.1.02 Sueldos y cargas')
        ->and($r['expenseBreakdown'][0]['share'])->toBe(100.0)
        ->and($r['activity'][0])->toBe(['label' => 'Asientos manuales', 'count' => 3, 'amount' => '1400.00'])
        ->and($r['largest'][0]['description'])->toBe('Venta contado')
        ->and($r['members'])->toBe([]);
});

test('una contabilidad compartida muestra actividad y aportes por miembro', function () {
    $carlos = User::factory()->create(['name' => 'Carlos']);
    $esposa = User::factory()->create(['name' => 'Ana', 'email' => 'ana@example.com']);
    DefaultChartOfAccounts::seedFor(bookOf($carlos));
    $family = app(BookService::class)->create($carlos, 'Familia', 'household');
    app(BookService::class)->invite($family, $carlos, 'ana@example.com');
    $this->actingAs($carlos);

    $acc = fn (Book $b, string $code) => Account::withoutGlobalScopes()->where('book_id', $b->id)->where('code', $code)->value('id');
    app(BookTransferService::class)->transfer($carlos, [
        'from' => bookOf($carlos), 'from_cash' => $acc(bookOf($carlos), '1.1.02'),
        'to' => $family, 'to_cash' => $acc($family, '1.1.01'),
        'amount' => '400', 'date' => '2026-10-03', 'description' => 'Aporte',
    ]);

    $r = app(AnalyticsService::class)->report($family->id, '2026-10-01', '2026-10-31', 'month');

    expect($r['members'][0])->toBe(['name' => 'Carlos', 'entries' => 1, 'contributions' => '400.00'])
        ->and($r['members'][1])->toBe(['name' => 'Ana', 'entries' => 0, 'contributions' => '0.00'])
        ->and($r['activity'][0]['label'])->toBe('Transferencias entre contabilidades')
        ->and($r['totals']['cash_in'])->toBe('400.00');
});

test('la página de analíticas muestra solo la contabilidad actual', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    analyticsSetup($user);
    $other = User::factory()->create();
    analyticsSetup($other);

    $this->get(route('analytics.index'))->assertOk()->assertSee('Analíticas')->assertSee('Entradas de efectivo');

    Livewire::withQueryParams(['range' => 'custom', 'from' => '2026-09-01', 'to' => '2026-10-31'])
        ->test(Analytics::class)
        ->assertSee('Entradas de efectivo por mes')
        ->assertSee('1.000,00')
        ->call('selectMetric', 'expense')
        ->assertSet('metric', 'expense')
        ->assertSee('Gastos por mes')
        ->set('grain', 'week')
        ->assertSee('Gastos por semana')
        ->set('flow', 'pnl')
        ->assertSee('Ingresos vs gastos')
        ->assertSee('Sueldos y cargas');

    expect(JournalEntry::withoutGlobalScopes()->count())->toBe(14);
});
