// Gráficos de Analíticas (Chart.js se carga solo en esa página).
// Componente Alpine: x-data="analyticsChart({...})" con un <canvas x-ref="canvas">.

let chartModule = null;
const loadChart = () => (chartModule ??= import('chart.js/auto').then((m) => m.default));

const INK = '#201e1d';
const MUTED = '#6b6866';
const GRID = 'rgba(32, 30, 29, 0.08)';

const money = new Intl.NumberFormat('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const compact = new Intl.NumberFormat('es-AR', { notation: 'compact', maximumFractionDigits: 1 });
const integer = new Intl.NumberFormat('es-AR', { maximumFractionDigits: 0 });

// Línea vertical que sigue al cursor (crosshair) en los gráficos de líneas.
const crosshair = {
    id: 'crosshair',
    afterDatasetsDraw(chart) {
        const active = chart.tooltip?.getActiveElements?.() ?? [];
        if (chart.config.type !== 'line' || active.length === 0) return;
        const { ctx, chartArea } = chart;
        const x = active[0].element.x;
        ctx.save();
        ctx.strokeStyle = 'rgba(32, 30, 29, 0.35)';
        ctx.lineWidth = 1;
        ctx.beginPath();
        ctx.moveTo(x, chartArea.top);
        ctx.lineTo(x, chartArea.bottom);
        ctx.stroke();
        ctx.restore();
    },
};

function withAlpha(hex, alpha) {
    const n = parseInt(hex.slice(1), 16);
    return `rgba(${(n >> 16) & 255}, ${(n >> 8) & 255}, ${n & 255}, ${alpha})`;
}

export function analyticsChart(config) {
    return {
        chart: null,

        async init() {
            const Chart = await loadChart();
            const isLine = config.type === 'line';
            const fmt = config.integer ? integer : money;

            const datasets = config.series.map((s, i) => isLine
                ? {
                    label: s.label,
                    data: s.data,
                    borderColor: s.color,
                    backgroundColor: i === 0 ? withAlpha(s.color, 0.08) : 'transparent',
                    fill: i === 0 ? 'origin' : false,
                    borderWidth: 2,
                    borderDash: s.dashed ? [5, 4] : [],
                    pointRadius: 0,
                    pointHoverRadius: 5,
                    pointHoverBorderWidth: 2,
                    pointHoverBorderColor: '#fff',
                    pointHoverBackgroundColor: s.color,
                    // Monótona: suaviza sin inventar picos entre puntos.
                    cubicInterpolationMode: 'monotone',
                }
                : {
                    label: s.label,
                    data: s.data,
                    backgroundColor: s.color,
                    borderColor: '#fff',
                    borderWidth: { left: 1, right: 1 },
                    borderSkipped: 'start',
                    borderRadius: { topLeft: 4, topRight: 4 },
                    maxBarThickness: 28,
                    categoryPercentage: 0.7,
                    barPercentage: 0.92,
                });

            this.chart = new Chart(this.$refs.canvas, {
                type: config.type,
                data: { labels: config.labels, datasets },
                plugins: [crosshair],
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    animation: { duration: 250 },
                    interaction: { mode: 'index', intersect: false },
                    font: { family: 'Archivo' },
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            backgroundColor: INK,
                            titleColor: '#f3f2f2',
                            bodyColor: '#f3f2f2',
                            titleFont: { family: 'Archivo', weight: '800', size: 12 },
                            bodyFont: { family: 'Archivo', size: 12 },
                            padding: 10,
                            cornerRadius: 0,
                            boxWidth: 14,
                            boxHeight: 2,
                            boxPadding: 4,
                            usePointStyle: false,
                            callbacks: {
                                title: (items) => items.length ? config.labels[items[0].dataIndex] : '',
                                label: (item) => {
                                    const s = config.series[item.datasetIndex];
                                    const when = s.labels ? ` (${s.labels[item.dataIndex] ?? '—'})` : '';
                                    return ` ${fmt.format(item.parsed.y)}  ${s.label}${when}`;
                                },
                            },
                        },
                    },
                    scales: {
                        x: {
                            grid: { display: false },
                            border: { color: INK },
                            ticks: { color: MUTED, font: { family: 'Archivo', size: 11 }, maxRotation: 0, autoSkipPadding: 12 },
                        },
                        y: {
                            beginAtZero: true,
                            grid: { color: GRID },
                            border: { display: false },
                            ticks: {
                                color: MUTED,
                                font: { family: 'Archivo', size: 11 },
                                maxTicksLimit: 6,
                                callback: (v) => (config.integer ? integer : compact).format(v),
                            },
                        },
                    },
                },
            });
        },

        destroy() {
            this.chart?.destroy();
            this.chart = null;
        },
    };
}
