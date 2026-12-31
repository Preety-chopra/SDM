import { Chart, registerables } from 'chart.js';

Chart.register(...registerables);

const colors = {
    customer_facilitation: '#F6AA54', token_vending: '#0369a1', watch_and_ward: '#9FDEF0',
    marshal: '#6d28d9', baggage_handling: '#be123c',
};

const isDarkMode = () => typeof window !== 'undefined' && Boolean(window.matchMedia?.('(prefers-color-scheme: dark)').matches);

export const stackedCountLabelsPlugin = {
    id: 'assignedSdmStackCounts',
    afterDatasetsDraw(chart) {
        const { ctx, data } = chart;
        ctx.save();
        ctx.font = 'bold 12px sans-serif';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';

        data.labels.forEach((_, index) => {
            let total = 0;
            let top = chart.scales.y.getPixelForValue(0);
            const x = chart.scales.x.getPixelForValue(index);

            data.datasets.forEach((dataset, datasetIndex) => {
                if (!chart.isDatasetVisible(datasetIndex)) return;
                const value = Number(dataset.data[index] || 0);
                const bar = chart.getDatasetMeta(datasetIndex).data[index];
                if (!value || !bar) return;
                total += value;
                top = Math.min(top, bar.y);
                ctx.fillStyle = ['#F6AA54', '#9FDEF0'].includes(dataset.backgroundColor) ? '#111827' : '#ffffff';
                ctx.fillText(String(value), bar.x, (bar.y + bar.base) / 2);
            });

            ctx.fillStyle = isDarkMode() ? '#f9fafb' : '#111827';
            ctx.fillText(String(total), x, top - 10);
        });
        ctx.restore();
    },
};

export function createAssignedSdmChart(config, ChartClass = Chart) {
    // Keep Chart.js outside Alpine's reactive proxy.
    let chart;

    return {
        selectedLine: null,
        services: config.services,
        lines: config.lines,
        get rows() {
            return this.selectedLine ? this.selectedLine.stations : this.lines;
        },
        get title() {
            return this.selectedLine ? `SDMs by station — ${this.selectedLine.label}` : 'SDMs by line and station';
        },
        get hasCounts() {
            return this.rows.some((row) => row.counts.some((count) => count > 0));
        },
        get widthClass() {
            if (this.rows.length > 48) return 'min-w-[288rem]';
            if (this.rows.length > 24) return 'min-w-[144rem]';
            if (this.rows.length > 12) return 'min-w-[72rem]';
            if (this.rows.length > 6) return 'min-w-[36rem]';
            return 'min-w-[24rem]';
        },
        total(row) {
            return row.counts.reduce((sum, count) => sum + count, 0);
        },
        init() {
            this.$nextTick(() => {
                const dark = isDarkMode();
                const textColor = dark ? '#d1d5db' : '#4b5563';
                chart = new ChartClass(this.$refs.stacked, {
                    type: 'bar',
                    plugins: [stackedCountLabelsPlugin, {
                        id: 'assignedSdmStationNames',
                        afterEvent: (activeChart, { event }) => {
                            const axis = activeChart.scales.x;
                            const overStationLabel = this.selectedLine && event.type !== 'mouseout'
                                && event.x >= axis.left && event.x <= axis.right
                                && event.y >= axis.top && event.y <= axis.bottom;
                            const station = overStationLabel ? this.rows[axis.getValueForPixel(event.x)] : null;
                            activeChart.canvas.title = station?.name ?? '';
                        },
                    }],
                    data: this.chartData(),
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        animation: false,
                        layout: { padding: { top: 24 } },
                        interaction: { mode: 'index', intersect: false },
                        onClick: (_event, elements) => {
                            if (!this.selectedLine && elements.length) this.showLine(this.lines[elements[0].index].id);
                        },
                        plugins: {
                            legend: { display: false },
                            tooltip: { callbacks: {
                                title: (items) => {
                                    const row = this.rows[items[0]?.dataIndex];
                                    return row?.name ? `${row.label} — ${row.name}` : row?.label ?? '';
                                },
                                footer: (items) => `Total: ${items.reduce((sum, item) => sum + item.parsed.y, 0)}`,
                            } },
                        },
                        scales: {
                            x: {
                                stacked: true,
                                grid: { display: false },
                                ticks: { autoSkip: false, maxRotation: 60, minRotation: 0, color: textColor },
                            },
                            y: {
                                stacked: true, beginAtZero: true, grace: '10%',
                                ticks: { precision: 0, color: textColor },
                                grid: { color: dark ? '#374151' : '#e5e7eb' },
                                title: { display: true, text: 'SDM count', color: textColor },
                            },
                        },
                    },
                });
            });
        },
        chartData() {
            return {
                labels: this.rows.map((row) => row.label),
                datasets: this.services.map((service, index) => ({
                    label: service.label,
                    data: this.rows.map((row) => row.counts[index]),
                    backgroundColor: colors[service.service_type],
                    maxBarThickness: 40,
                })),
            };
        },
        showLine(id) {
            const line = this.lines.find((row) => row.id === Number(id));
            if (!line) return;
            this.selectedLine = line;
            this.refresh();
            this.$nextTick(() => this.$refs.backToLines?.focus());
        },
        showLines() {
            this.selectedLine = null;
            this.refresh();
            this.$nextTick(() => this.$refs.lineSelect?.focus());
        },
        refresh() {
            chart.canvas.title = '';
            chart.data = this.chartData();
            chart.update();
        },
        destroy() {
            chart?.destroy();
        },
    };
}
