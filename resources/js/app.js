window.initializeAnalyticsCharts = () => {
    const tabNavigation = document.querySelector('[data-analytics-tabs]');
    if (tabNavigation && !tabNavigation.dataset.analyticsTabsBound) {
        tabNavigation.dataset.analyticsTabsBound = 'true';
        const tabLinks = [...document.querySelectorAll('[data-analytics-tab-link]')];
        const tabPanels = [...document.querySelectorAll('[data-analytics-tab-panel]')];
        const activateTab = (key, updateUrl = true) => {
            if (!tabPanels.some(panel => panel.dataset.analyticsTabPanel === key)) return false;
            for (const panel of tabPanels) panel.hidden = panel.dataset.analyticsTabPanel !== key;
            for (const link of tabLinks) {
                const active = link.dataset.analyticsTabLink === key;
                if (link.getAttribute('role') === 'tab') {
                    link.setAttribute('aria-selected', String(active));
                    link.tabIndex = active ? 0 : -1;
                }
            }
            if (updateUrl) {
                const url = new URL(window.location.href);
                url.searchParams.set('tab', key);
                window.history.pushState({}, '', url);
            }
            window.requestAnimationFrame(() => window.initializeAnalyticsCharts?.());
            return true;
        };
        document.addEventListener('click', event => {
            const link = event.target.closest('[data-analytics-tab-link]');
            if (!link || !tabPanels.some(panel => panel.dataset.analyticsTabPanel === link.dataset.analyticsTabLink)) return;
            event.preventDefault();
            const destination = new URL(link.href, window.location.origin);
            activateTab(link.dataset.analyticsTabLink, false);
            window.history.pushState({}, '', destination);
        });
        tabNavigation.addEventListener('keydown', event => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            const links = [...tabNavigation.querySelectorAll('[role="tab"]')];
            const current = links.indexOf(document.activeElement);
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? links.length - 1
                : (current + (event.key === 'ArrowRight' ? 1 : links.length - 1)) % links.length;
            event.preventDefault();
            links[next]?.focus();
            links[next]?.click();
        });
        window.addEventListener('popstate', () => {
            const key = new URL(window.location.href).searchParams.get('tab') || 'overview';
            activateTab(key, false);
        });
        document.querySelectorAll('[data-analytics-workforce-filters]').forEach(form => {
            const search = form.querySelector('[name="attendance_search"]');
            let timer;
            search?.addEventListener('input', () => {
                window.clearTimeout(timer);
                timer = window.setTimeout(() => form.requestSubmit(), 350);
            });
            form.querySelectorAll('select').forEach(select => select.addEventListener('change', () => form.requestSubmit()));
        });
    }
    const dashboards = [...document.querySelectorAll('[data-analytics-dashboard-chart]')]
        .filter(canvas => !canvas.dataset.chartInitialized && !canvas.closest('[data-analytics-tab-panel][hidden]'));
    if (dashboards.length > 0) {
        import('chart.js').then(({ Chart, CategoryScale, LinearScale, LineController, LineElement, PointElement, Tooltip, Legend, Filler }) => {
            Chart.register(CategoryScale, LinearScale, LineController, LineElement, PointElement, Tooltip, Legend, Filler);
            for (const canvas of dashboards) {
                const points = JSON.parse(canvas.dataset.points);
                const currency = canvas.dataset.currency === 'true';
                const number = new Intl.NumberFormat('en-PH', currency
                    ? { style: 'currency', currency: 'PHP', minimumFractionDigits: 2 }
                    : { maximumFractionDigits: 1 });
                const dateLabel = new Intl.DateTimeFormat('en-PH', { month: 'short', day: 'numeric' });
                new Chart(canvas, {
                    type: 'line',
                    data: {
                        labels: points.map(point => dateLabel.format(new Date(`${point.date}T12:00:00`))),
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
    document.querySelectorAll('[data-analytics-refresh-form]').forEach(form => {
        if (form.dataset.analyticsRefreshBound) return;
        form.dataset.analyticsRefreshBound = 'true';
        form.addEventListener('submit', event => {
            if (form.dataset.submitting === 'true') {
                event.preventDefault();
                return;
            }
            form.dataset.submitting = 'true';
            const button = form.querySelector('[data-analytics-refresh-button]');
            if (button) {
                button.disabled = true;
                button.setAttribute('aria-busy', 'true');
                button.textContent = 'Refreshing forecast…';
            }
        });
    });
    document.querySelectorAll('[data-analytics-inventory-filters]').forEach(form => {
        if (form.dataset.analyticsFilterBound) return;
        form.dataset.analyticsFilterBound = 'true';
        const search = form.querySelector('[name="inventory_search"]');
        let debounceTimer;
        const navigateToFilteredAnalytics = () => {
            const baseUrl = form.dataset.analyticsFilterUrl;
            if (!baseUrl) return;
            const target = new URL(baseUrl, window.location.origin);
            for (const [name, value] of new FormData(form).entries()) {
                if (name === 'inventory_search' && String(value).trim() === '') continue;
                target.searchParams.set(name, String(value));
            }
            target.hash = 'inventory-forecast';
            window.location.assign(target.toString());
        };
        search?.addEventListener('input', () => {
            window.clearTimeout(debounceTimer);
            debounceTimer = window.setTimeout(navigateToFilteredAnalytics, 600);
        });
        form.querySelectorAll('select').forEach(select => select.addEventListener('change', () => {
            window.clearTimeout(debounceTimer);
            navigateToFilteredAnalytics();
        }));
        form.addEventListener('submit', event => {
            event.preventDefault();
            window.clearTimeout(debounceTimer);
            navigateToFilteredAnalytics();
        });
    });
    document.querySelectorAll('[data-analytics-restock-dialog]').forEach(dialog => {
        if (dialog.dataset.restockDialogBound) return;
        dialog.dataset.restockDialogBound = 'true';
        const fields = {
            product: '[data-restock-dialog-product]', reason: '[data-restock-dialog-reason]',
            available: '[data-restock-dialog-available]', reserved: '[data-restock-dialog-reserved]',
            incoming: '[data-restock-dialog-incoming]', demand: '[data-restock-dialog-demand]',
            days: '[data-restock-dialog-days]', suggested: '[data-restock-dialog-suggested]',
        };
        document.addEventListener('click', event => {
            const trigger = event.target.closest('[data-restock-calculation]');
            if (!trigger || !dialog.isConnected) return;
            event.preventDefault();
            for (const [key, selector] of Object.entries(fields)) {
                const value = key === 'product' ? `${trigger.dataset.product} · ${trigger.dataset.sku}`
                    : key === 'reason' ? trigger.dataset.reason
                        : key === 'available' ? `${trigger.dataset.available} ${trigger.dataset.unit}`
                            : key === 'reserved' ? `${trigger.dataset.reserved} ${trigger.dataset.unit}`
                                : key === 'incoming' ? `${trigger.dataset.incoming} ${trigger.dataset.unit}`
                                    : key === 'demand' ? `${trigger.dataset.demand} ${trigger.dataset.unit}`
                                        : key === 'suggested' ? `${trigger.dataset.suggested} ${trigger.dataset.unit}`
                                            : `${trigger.dataset.days}${trigger.dataset.days === 'Not available' ? '' : ' days'}`;
                const field = dialog.querySelector(selector);
                if (field) field.textContent = value;
            }
            dialog.showModal();
        });
        dialog.querySelector('[data-restock-dialog-close]')?.addEventListener('click', () => dialog.close());
        dialog.addEventListener('click', event => {
            if (event.target === dialog) dialog.close();
        });
    });
    const analyticsActionMenus = [...document.querySelectorAll('[data-analytics-actions-dropdown]')];
    const positionAnalyticsMenu = details => {
        if (!details.open) return;
        const trigger = details.querySelector('summary');
        const menu = details.querySelector('.analytics-actions-menu');
        if (!trigger || !menu) return;
        const triggerRect = trigger.getBoundingClientRect();
        menu.style.position = 'fixed';
        menu.style.left = '0px';
        menu.style.top = '0px';
        menu.style.visibility = 'hidden';
        const menuRect = menu.getBoundingClientRect();
        const left = Math.max(8, Math.min(triggerRect.right - menuRect.width, window.innerWidth - menuRect.width - 8));
        const below = triggerRect.bottom + 6;
        const top = below + menuRect.height <= window.innerHeight - 8
            ? below
            : Math.max(8, triggerRect.top - menuRect.height - 6);
        menu.style.left = `${left}px`;
        menu.style.top = `${top}px`;
        menu.style.visibility = '';
    };
    analyticsActionMenus.forEach(details => details.addEventListener('toggle', () => positionAnalyticsMenu(details)));
    if (analyticsActionMenus.length > 0 && !window.analyticsActionMenusBound) {
        window.analyticsActionMenusBound = true;
        window.addEventListener('resize', () => analyticsActionMenus.forEach(positionAnalyticsMenu));
        window.addEventListener('scroll', () => analyticsActionMenus.forEach(positionAnalyticsMenu), true);
        document.addEventListener('click', event => analyticsActionMenus.forEach(details => {
            const clickedAction = details.querySelector('.analytics-actions-menu')?.contains(event.target)
                && event.target.closest('a, button');
            if (details.open && (!details.contains(event.target) || clickedAction)) details.open = false;
        }));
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

(() => {
    const summary = document.querySelector('[data-daily-summary]');
    if (!summary) return;

    const content = summary.querySelector('[data-daily-summary-content]');
    const toggle = summary.querySelector('[data-daily-summary-toggle]');
    const userId = summary.dataset.userId;
    const preferenceKey = `ubms:daily-summary:collapsed:${userId}`;
    const money = new Intl.NumberFormat('en-PH', {
        style: 'currency', currency: 'PHP', minimumFractionDigits: 2,
    });
    const iconPaths = {
        stockout: 'M12 3 3.8 18h16.4L12 3Zm0 6v4m0 3h.01',
        'low-stock': 'M4 7h16M6 4h12l2 3v13H4V7l2-3Zm2 7h8m-8 4h5',
        deliveries: 'M3 6h11v11H3zM14 10h4l3 3v4h-7zM7.5 16.5a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3Zm10 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3Z',
        services: 'M14.5 6.5a4 4 0 0 0-5.7 5.7L4 17v3h3l4.8-4.8a4 4 0 0 0 5.7-5.7l-2.3 2.3-2.8-2.8 2.1-2.5Z',
        'slow-moving': 'M4 5h16v14H4zM8 9h8m-8 4h5',
    };

    const setCollapsed = collapsed => {
        content.hidden = collapsed;
        toggle.setAttribute('aria-expanded', String(!collapsed));
        toggle.textContent = collapsed ? 'Expand' : 'Collapse';
        try {
            localStorage.setItem(preferenceKey, String(collapsed));
        } catch {
            // The panel remains usable when browser storage is unavailable.
        }
    };

    try {
        setCollapsed(localStorage.getItem(preferenceKey) === 'true');
    } catch {
        setCollapsed(false);
    }

    toggle.addEventListener('click', () => setCollapsed(toggle.getAttribute('aria-expanded') === 'true'));

    const renderAlerts = data => {
        const container = summary.querySelector('[data-daily-alerts]');
        container.replaceChildren();
        if (data.alerts.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'daily-business-alert-empty';
            empty.textContent = 'All caught up! No urgent business actions today.';
            container.append(empty);
        } else {
            for (const alert of data.alerts) {
                const link = document.createElement('a');
                link.className = `daily-business-alert is-${alert.severity}`;
                link.dataset.alertKey = alert.key;
                link.href = alert.url;

                const icon = document.createElement('span');
                icon.className = 'daily-business-alert-icon';
                icon.setAttribute('aria-hidden', 'true');
                const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                svg.setAttribute('viewBox', '0 0 24 24');
                svg.setAttribute('fill', 'none');
                svg.setAttribute('stroke', 'currentColor');
                svg.setAttribute('stroke-width', '1.8');
                svg.setAttribute('stroke-linecap', 'round');
                svg.setAttribute('stroke-linejoin', 'round');
                const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
                path.setAttribute('d', iconPaths[alert.key] || iconPaths['slow-moving']);
                svg.append(path);
                icon.append(svg);

                const text = document.createElement('span');
                text.className = 'daily-business-alert-text';
                const label = document.createElement('strong');
                label.textContent = alert.label;
                const description = document.createElement('small');
                description.textContent = alert.description;
                text.append(label, description);

                const count = document.createElement('span');
                count.className = 'daily-business-alert-count';
                count.textContent = new Intl.NumberFormat().format(alert.count);
                link.append(icon, text, count);
                container.append(link);
            }
        }

        const viewAll = summary.querySelector('[data-daily-view-all]');
        viewAll.hidden = !data.has_more_alerts || !data.view_all_url;
        if (data.view_all_url) viewAll.href = data.view_all_url;
    };

    const refreshSummary = async () => {
        if (document.visibilityState !== 'visible') return;
        try {
            const response = await fetch(summary.dataset.refreshUrl, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                cache: 'no-store',
            });
            if (!response.ok) return;
            const data = await response.json();
            const greeting = document.querySelector('[data-daily-greeting]');
            const date = document.querySelector('[data-daily-date]');
            if (greeting) greeting.textContent = `${data.greeting}, ${data.first_name}!`;
            if (date) {
                date.dateTime = data.today;
                date.textContent = data.display_date;
            }

            const sales = summary.querySelector('[data-daily-sales]');
            if (!data.can_see_finance) {
                sales.textContent = 'No financial summary is available for this account.';
            } else if (data.has_yesterday_sales) {
                const value = data.yesterday_net_sales;
                const amount = document.createElement('strong');
                amount.textContent = money.format(value);
                sales.replaceChildren(
                    document.createTextNode('Yesterday, High End recorded '),
                    amount,
                    document.createTextNode(' in net sales after discounts and refund reversals, excluding VAT.'),
                );
                let comparison = summary.querySelector('[data-daily-comparison]');
                if (!comparison) {
                    comparison = document.createElement('p');
                    comparison.dataset.dailyComparison = '';
                    sales.after(comparison);
                }
                const descriptions = {
                    increase: data.comparison_percent === null ? 'Increased from the previous day’s net sales.' : `Increased ${data.comparison_percent.toFixed(1)}% compared with the previous day.`,
                    decrease: data.comparison_percent === null ? 'Decreased from the previous day’s net sales.' : `Decreased ${data.comparison_percent.toFixed(1)}% compared with the previous day.`,
                    from_zero: 'Up from no net sales the previous day.',
                    increase_from_nonpositive: 'Increased from a non-positive net sales result the previous day.',
                    decrease_from_nonpositive: 'Decreased from a non-positive net sales result the previous day.',
                    unchanged: 'Unchanged compared with the previous day.',
                };
                comparison.textContent = descriptions[data.comparison] || descriptions.unchanged;
                comparison.className = `daily-business-comparison is-${['increase', 'from_zero', 'increase_from_nonpositive'].includes(data.comparison) ? 'positive' : (['decrease', 'decrease_from_nonpositive'].includes(data.comparison) ? 'negative' : 'neutral')}`;
            } else {
                sales.textContent = 'No completed sales were recorded yesterday.';
                summary.querySelector('[data-daily-comparison]')?.remove();
            }

            const forecast = summary.querySelector('[data-daily-forecast]');
            if (data.forecast_next_seven_days === null) {
                forecast.textContent = 'Sales forecast will be available once enough transaction history is recorded.';
            } else {
                const amount = document.createElement('strong');
                amount.textContent = money.format(data.forecast_next_seven_days);
                forecast.replaceChildren(
                    document.createTextNode('Estimated sales for the next seven days (VAT-inclusive forecast): '),
                    amount,
                    document.createTextNode('.'),
                );
            }
            summary.querySelector('[data-daily-generated-note]').hidden = !data.includes_generated_data;
            const updated = summary.querySelector('[data-daily-updated]');
            updated.textContent = data.last_updated;
            updated.dateTime = data.updated_at;
            renderAlerts(data);
        } catch {
            // Keep the last successful summary visible if a background refresh fails.
        }
    };

    window.setInterval(refreshSummary, 60_000);
})();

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
