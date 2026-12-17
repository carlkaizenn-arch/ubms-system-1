window.initializeAnalyticsCharts = () => {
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
