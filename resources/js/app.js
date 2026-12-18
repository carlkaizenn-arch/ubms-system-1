window.initializeAnalyticsCharts = () => {
    const dashboards = [...document.querySelectorAll('[data-analytics-dashboard-chart]')]
        .filter(canvas => !canvas.dataset.chartInitialized);
    if (dashboards.length > 0) {
        import('chart.js').then(({ Chart, CategoryScale, LinearScale, LineController, LineElement, PointElement, Tooltip, Legend, Filler }) => {
            Chart.register(CategoryScale, LinearScale, LineController, LineElement, PointElement, Tooltip, Legend, Filler);
            for (const canvas of dashboards) {
                const points = JSON.parse(canvas.dataset.points);
                const currency = canvas.dataset.currency === 'true';
                const number = new Intl.NumberFormat('en-PH', currency
                    ? { style: 'currency', currency: 'PHP', minimumFractionDigits: 2 }
                    : { maximumFractionDigits: 1 });
                new Chart(canvas, {
                    type: 'line',
                    data: {
                        labels: points.map(point => point.date),
                        datasets: [
                            { label: 'Actual', data: points.map(point => point.actual), borderColor: '#5146ca', backgroundColor: 'rgba(81,70,202,.08)', pointRadius: 2, tension: .3, spanGaps: false },
                            { label: 'Forecast', data: points.map(point => point.forecast), borderColor: '#7469dc', backgroundColor: 'rgba(116,105,220,.06)', borderDash: [5, 4], pointRadius: 2, tension: .3, spanGaps: false },
                        ],
                    },
                    options: {
                        responsive: true, maintainAspectRatio: false, animation: false,
                        interaction: { mode: 'index', intersect: false },
                        plugins: { legend: { display: false }, tooltip: { callbacks: { label: context => `${context.dataset.label}: ${number.format(context.parsed.y ?? 0)}` } } },
                        scales: { y: { beginAtZero: true, ticks: { callback: value => currency ? `₱${number.format(value)}` : number.format(value) } } },
                    },
                });
                canvas.dataset.chartInitialized = 'true';
                canvas.parentElement.querySelector('[data-analytics-chart-state]')?.setAttribute('hidden', 'hidden');
            }
        }).catch(error => {
            document.querySelectorAll('[data-analytics-chart-state]').forEach(state => {
                state.hidden = false;
                state.textContent = 'The chart could not load. Refresh the page to try again.';
            });
            console.error('Unable to load analytics dashboard chart.', error);
        });
    }
    const canvases = [...document.querySelectorAll('[data-analytics-chart]')]
        .filter(canvas => !canvas.dataset.chartInitialized);
    if (canvases.length === 0) return;

    for (const canvas of canvases) canvas.dataset.chartInitialized = 'loading';
    import('chart.js').then(({
        Chart, BarController, BarElement, CategoryScale, Legend, LinearScale,
        LineController, LineElement, PointElement, Tooltip,
    }) => {
        Chart.register(BarController, BarElement, CategoryScale, Legend, LinearScale,
            LineController, LineElement, PointElement, Tooltip);
        for (const canvas of canvases) {
            const points = JSON.parse(canvas.dataset.points);
            const sales = canvas.dataset.analyticsChart === 'sales';
            const datasets = sales ? [
                {
                    label: 'Actual',
                    data: points.map(point => point.metric === 'actual_daily' ? point.value : null),
                    borderColor: '#5146ca',
                    pointRadius: 0,
                },
                {
                    label: 'Forecast',
                    data: points.map(point => point.metric === 'forecast_daily' ? point.value : null),
                    borderColor: '#7369d7',
                    borderDash: [5, 4],
                    pointRadius: 0,
                },
            ] : [{ label: 'Days until stockout', data: points.map(point => point.value), backgroundColor: '#7369d7' }];

            new Chart(canvas, {
                type: sales ? 'line' : 'bar',
                data: { labels: points.map(point => point.label), datasets },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    animation: false,
                    plugins: { legend: { labels: { font: { size: 13 } } } },
                    scales: { x: { ticks: { maxTicksLimit: 6, font: { size: 13 } } }, y: { ticks: { font: { size: 13 } } } },
                },
            });
            canvas.dataset.chartInitialized = 'true';
        }
    }).catch(error => {
        for (const canvas of canvases) delete canvas.dataset.chartInitialized;
        console.error('Unable to load analytics charts.', error);
    });
};

window.initializeAnalyticsCharts();

const financeChartNumber = new Intl.NumberFormat('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

window.initializeFinanceCharts = () => {
    const chartSeries = document.querySelector('[data-finance-chart-series]');
    const canvases = [...document.querySelectorAll('[data-finance-chart]')];
    if (!chartSeries || canvases.length === 0 || chartSeries.dataset.chartInitialized) return;

    chartSeries.dataset.chartInitialized = 'loading';
    import('chart.js').then(({ Chart, BarController, BarElement, CategoryScale, Legend, LinearScale, LineController, LineElement, PointElement, Tooltip }) => {
        Chart.register(BarController, BarElement, CategoryScale, Legend, LinearScale, LineController, LineElement, PointElement, Tooltip);
        const series = JSON.parse(chartSeries.dataset.financeChartSeries);

        for (const canvas of canvases) {
            const isCosts = canvas.dataset.financeChart === 'costs';
            const datasets = isCosts ? [
                { label: 'Revenue', data: series.revenue, backgroundColor: '#6258d7', borderRadius: 5 },
                { label: 'Total costs', data: series.total_costs, backgroundColor: '#96a2b6', borderRadius: 5 },
            ] : [
                { label: 'Net profit', data: series.net_profit, borderColor: '#6258d7', backgroundColor: 'rgba(98, 88, 215, 0.10)', pointBackgroundColor: '#6258d7', pointRadius: 3, pointHoverRadius: 5, borderWidth: 2, tension: 0.28, fill: true },
            ];

            canvas.financeChart = new Chart(canvas, {
                type: isCosts ? 'bar' : 'line',
                data: { labels: series.labels, datasets },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    animation: false,
                    interaction: { intersect: false, mode: 'index' },
                    plugins: {
                        legend: { position: 'bottom', labels: { usePointStyle: true, boxWidth: 8, color: '#718096', font: { size: 11 } } },
                        tooltip: { callbacks: { label: context => `${context.dataset.label}: ₱${financeChartNumber.format(Number(context.parsed.y || 0))}` } },
                    },
                    scales: {
                        x: { grid: { display: false }, ticks: { maxTicksLimit: 8, color: '#8290a4', font: { size: 10 } } },
                        y: { beginAtZero: true, grid: { color: '#edf0f5' }, ticks: { color: '#8290a4', font: { size: 10 }, callback: value => `₱${financeChartNumber.format(Number(value))}` } },
                    },
                },
            });
        }

        chartSeries.dataset.chartInitialized = 'true';
        window.updateFinanceCharts(series);
    }).catch(error => {
        chartSeries.dataset.chartInitialized = 'error';
        document.querySelectorAll('[data-finance-chart-state]').forEach(state => {
            state.hidden = false;
            state.textContent = 'Charts could not be loaded. Refresh the page to try again.';
        });
        console.error('Unable to load Finance charts.', error);
    });
};

window.updateFinanceCharts = series => {
    if (!series) return;
    const chartSeries = document.querySelector('[data-finance-chart-series]');
    chartSeries.dataset.financeChartSeries = JSON.stringify(series);

    for (const canvas of document.querySelectorAll('[data-finance-chart]')) {
        const chart = canvas.financeChart;
        if (chart) {
            chart.data.labels = series.labels;
            chart.data.datasets[0].data = canvas.dataset.financeChart === 'costs' ? series.revenue : series.net_profit;
            if (canvas.dataset.financeChart === 'costs') chart.data.datasets[1].data = series.total_costs;
            chart.update('none');
        }
    }

    document.querySelectorAll('[data-finance-chart-state]').forEach(state => {
        state.hidden = Boolean(series.has_data);
        state.textContent = series.has_data ? '' : 'No financial data recorded for this period.';
    });
};

window.addEventListener('finance-chart-refresh-error', () => {
    document.querySelectorAll('[data-finance-chart-state]').forEach(state => {
        state.hidden = false;
        state.textContent = 'Unable to refresh chart data. Retrying…';
    });
});

window.initializeFinanceCharts();
