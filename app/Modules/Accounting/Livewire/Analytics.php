<?php

namespace App\Modules\Accounting\Livewire;

use App\Modules\Accounting\Services\AnalyticsService;
use App\Modules\Shared\Books\CurrentBook;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Analíticas')]
class Analytics extends Component
{
    /** Colores categóricos validados (paleta de referencia, orden fijo). */
    public const COLORS = ['in' => '#2a78d6', 'out' => '#eb6834', 'net' => '#1baf7a'];

    public const RANGES = [
        '12w' => 'Últimas 12 semanas',
        '6m' => 'Últimos 6 meses',
        '12m' => 'Últimos 12 meses',
        'ytd' => 'Este año',
        'custom' => 'Personalizado',
    ];

    #[Url]
    public string $range = '6m';

    #[Url]
    public string $grain = 'month';

    #[Url]
    public string $metric = 'cash_in';

    #[Url]
    public string $flow = 'cash';

    #[Url]
    public bool $compare = true;

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    public function updatedRange(string $value): void
    {
        $this->grain = $value === '12w' ? 'week' : ($value === 'custom' ? $this->grain : 'month');

        if ($value === 'custom' && ($this->from === '' || $this->to === '')) {
            [$this->from, $this->to] = $this->presetRange('6m');
        }
    }

    public function selectMetric(string $metric): void
    {
        $this->metric = array_key_exists($metric, AnalyticsService::METRICS) ? $metric : 'cash_in';
    }

    public function render(AnalyticsService $analytics)
    {
        $this->grain = $this->grain === 'week' ? 'week' : 'month';
        $this->flow = $this->flow === 'pnl' ? 'pnl' : 'cash';
        if (! array_key_exists($this->metric, AnalyticsService::METRICS) || $this->metric === 'entries') {
            $this->metric = 'cash_in';
        }

        [$from, $to] = $this->range === 'custom' && $this->validDates()
            ? [$this->from, $this->to]
            : $this->presetRange(array_key_exists($this->range, self::RANGES) && $this->range !== 'custom' ? $this->range : '6m');

        $report = $analytics->report(CurrentBook::id(), $from, $to, $this->grain);
        $labels = array_column($report['buckets'], 'label');
        $prevLabels = array_column($report['previousBuckets'], 'label');
        $meta = AnalyticsService::METRICS[$this->metric];
        $color = in_array($this->metric, ['cash_out', 'expense'], true) ? self::COLORS['out'] : ($this->metric === 'net' ? self::COLORS['net'] : self::COLORS['in']);

        $main = [
            'type' => 'line',
            'labels' => $labels,
            'series' => array_values(array_filter([
                ['label' => $meta['label'], 'data' => array_map('floatval', $report['series'][$this->metric]), 'color' => $color],
                $this->compare ? [
                    'label' => 'Período anterior', 'data' => array_map('floatval', $report['previousSeries'][$this->metric]),
                    'color' => $color, 'dashed' => true, 'labels' => $prevLabels,
                ] : null,
            ])),
        ];

        [$inKey, $outKey] = $this->flow === 'pnl' ? ['income', 'expense'] : ['cash_in', 'cash_out'];
        $bars = [
            'type' => 'bar',
            'labels' => $labels,
            'series' => [
                ['label' => AnalyticsService::METRICS[$inKey]['label'], 'data' => array_map('floatval', $report['series'][$inKey]), 'color' => self::COLORS['in']],
                ['label' => AnalyticsService::METRICS[$outKey]['label'], 'data' => array_map('floatval', $report['series'][$outKey]), 'color' => self::COLORS['out']],
            ],
        ];

        return view('accounting::livewire.analytics', [
            'report' => $report,
            'main' => $main,
            'bars' => $bars,
            'inKey' => $inKey,
            'outKey' => $outKey,
            'metrics' => AnalyticsService::METRICS,
            'ranges' => self::RANGES,
            'colors' => self::COLORS,
            'chartKey' => md5(json_encode([$from, $to, $this->grain, $this->metric, $this->compare, $this->flow, CurrentBook::id()])),
        ]);
    }

    /** @return array{0: string, 1: string} */
    private function presetRange(string $preset): array
    {
        $today = Carbon::today();

        $from = match ($preset) {
            '12w' => $today->copy()->startOfWeek(Carbon::MONDAY)->subWeeks(11),
            '12m' => $today->copy()->startOfMonth()->subMonthsNoOverflow(11),
            'ytd' => $today->copy()->startOfYear(),
            default => $today->copy()->startOfMonth()->subMonthsNoOverflow(5),
        };

        return [$from->toDateString(), $today->toDateString()];
    }

    private function validDates(): bool
    {
        try {
            return Carbon::parse($this->from)->lte(Carbon::parse($this->to))
                && Carbon::parse($this->from)->diffInDays(Carbon::parse($this->to)) <= 1100;
        } catch (\Throwable) {
            return false;
        }
    }
}
