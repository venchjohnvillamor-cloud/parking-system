(() => {
    'use strict';

    const filterForm = document.getElementById('analyticsFilters');
    const rangeInput = document.getElementById('analyticsRange');
    const customDates = document.getElementById('customDateFields');
    const chartDataElement = document.getElementById('analyticsChartData');
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const charts = [];
    const palette = ['#4F46E5', '#0EA5E9', '#14B8A6', '#818CF8', '#C7D2FE'];
    const currency = new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
        maximumFractionDigits: 2,
    });
    const number = new Intl.NumberFormat('en-PH');

    if (filterForm && rangeInput && customDates) {
        const submitFilters = () => {
            charts.forEach((chart) => chart.destroy());
            filterForm.requestSubmit();
        };

        filterForm.querySelectorAll('[data-analytics-range]').forEach((button) => {
            button.addEventListener('click', () => {
                rangeInput.value = button.dataset.analyticsRange;
                customDates.hidden = rangeInput.value !== 'custom';
                if (rangeInput.value !== 'custom') {
                    submitFilters();
                    return;
                }

                const from = document.getElementById('analyticsFrom');
                from?.focus();
            });
        });

        filterForm.querySelectorAll('select, input[type="checkbox"]').forEach((control) => {
            control.addEventListener('change', submitFilters);
        });
        filterForm.querySelectorAll('input[type="date"]').forEach((control) => {
            control.addEventListener('change', () => {
                if (rangeInput.value === 'custom') {
                    submitFilters();
                }
            });
        });
    }

    if (!chartDataElement || typeof Chart === 'undefined') {
        return;
    }

    const data = JSON.parse(chartDataElement.textContent || '{}');
    Chart.defaults.font.family = 'Manrope, "Segoe UI", sans-serif';
    Chart.defaults.font.size = 12;
    Chart.defaults.color = '#64748B';
    Chart.defaults.plugins.tooltip.backgroundColor = '#0F172A';
    Chart.defaults.plugins.tooltip.titleColor = '#FFFFFF';
    Chart.defaults.plugins.tooltip.bodyColor = '#FFFFFF';
    Chart.defaults.plugins.tooltip.padding = 10;
    Chart.defaults.plugins.tooltip.cornerRadius = 9;
    Chart.defaults.plugins.tooltip.titleFont = {family: 'Manrope, "Segoe UI", sans-serif', size: 12, weight: '600'};
    Chart.defaults.plugins.tooltip.bodyFont = {family: 'Manrope, "Segoe UI", sans-serif', size: 12};
    Chart.defaults.animation.duration = reducedMotion ? 0 : 400;

    const commonScale = {
        border: {display: false},
        grid: {color: '#EEF0F5'},
        ticks: {color: '#64748B', font: {family: 'Manrope, "Segoe UI", sans-serif', size: 12}},
    };
    const commonOptions = {
        responsive: true,
        maintainAspectRatio: false,
        animation: {duration: reducedMotion ? 0 : 400},
        plugins: {
            legend: {display: false},
            tooltip: {
                displayColors: false,
                callbacks: {
                    label: (context) => {
                        const value = Number(context.parsed.y ?? context.parsed.x ?? context.raw ?? 0);
                        return currency.format(value);
                    },
                },
            },
        },
        scales: {
            x: {...commonScale, grid: {display: false, drawBorder: false}},
            y: {...commonScale, beginAtZero: true, grid: {color: '#EEF0F5', drawBorder: false}},
        },
    };
    const barDatasetOptions = {
        borderRadius: 6,
        maxBarThickness: 40,
        categoryPercentage: 0.7,
        barPercentage: 0.82,
    };
    const endLabels = {
        id: 'analyticsBarEndLabels',
        afterDatasetsDraw(chart, _args, options) {
            const dataset = chart.data.datasets[0];
            const meta = chart.getDatasetMeta(0);
            if (!dataset || !meta) {
                return;
            }
            const context = chart.ctx;
            context.save();
            context.font = '600 11px Manrope, "Segoe UI", sans-serif';
            context.fillStyle = '#334155';
            context.textBaseline = 'middle';
            meta.data.forEach((element, index) => {
                const value = Number(dataset.data[index] || 0);
                const label = options.format === 'currency'
                    ? currency.format(value)
                    : `${number.format(value)}%`;
                const width = context.measureText(label).width;
                let x = element.x + 8;
                context.textAlign = 'left';
                if (x + width > chart.chartArea.right) {
                    x = element.x - 8;
                    context.textAlign = 'right';
                }
                context.fillText(label, x, element.y);
            });
            context.restore();
        },
    };
    const createChart = (id, configuration) => {
        const canvas = document.getElementById(id);
        if (!canvas) {
            return null;
        }
        const chart = new Chart(canvas, configuration);
        charts.push(chart);
        window.requestAnimationFrame(() => {
            canvas.closest('[data-chart-viewport]')?.classList.add('is-ready');
        });
        return chart;
    };

    if (data.revenue) {
        createChart('dailyRevenueChart', {
            type: 'line',
            data: {
                labels: data.revenue.labels,
                datasets: [{
                    label: 'Paid revenue',
                    data: data.revenue.values,
                    borderColor: '#4F46E5',
                    borderWidth: 2.5,
                    backgroundColor(context) {
                        const {chart} = context;
                        if (!chart.chartArea) {
                            return 'rgba(79, 70, 229, 0.12)';
                        }
                        const gradient = chart.ctx.createLinearGradient(0, chart.chartArea.top, 0, chart.chartArea.bottom);
                        gradient.addColorStop(0, 'rgba(79, 70, 229, 0.20)');
                        gradient.addColorStop(1, 'rgba(79, 70, 229, 0)');
                        return gradient;
                    },
                    fill: true,
                    tension: 0.25,
                    pointRadius: (context) => context.dataIndex === context.dataset.data.length - 1 ? 3 : 0,
                    pointHoverRadius: 4,
                    pointBackgroundColor: '#4F46E5',
                }],
            },
            options: {
                ...commonOptions,
                interaction: {intersect: false, mode: 'index'},
                scales: {
                    ...commonOptions.scales,
                    y: {
                        ...commonScale,
                        beginAtZero: true,
                        ticks: {
                            ...commonScale.ticks,
                            precision: 0,
                            callback: (value) => number.format(value),
                        },
                    },
                },
                plugins: {
                    ...commonOptions.plugins,
                    tooltip: {
                        ...commonOptions.plugins.tooltip,
                        callbacks: {
                            title: (items) => items[0]?.label || '',
                            label: (context) => currency.format(Number(context.parsed.y || 0)),
                        },
                    },
                },
            },
        });
    }

    if (data.revenueByLocation) {
        const maxRevenue = Math.max(1, ...data.revenueByLocation.values);
        createChart('revenueByLocationChart', {
            type: 'bar',
            data: {
                labels: data.revenueByLocation.labels,
                datasets: [{
                    label: 'Paid revenue',
                    data: data.revenueByLocation.values,
                    backgroundColor: data.revenueByLocation.values.map((_, index) => palette[index % palette.length]),
                    ...barDatasetOptions,
                }],
            },
            options: {
                ...commonOptions,
                indexAxis: 'y',
                scales: {
                    x: {
                        ...commonScale,
                        grid: {display: false, drawBorder: false},
                        beginAtZero: true,
                        max: maxRevenue * 1.6,
                        ticks: {callback: (value) => number.format(value)},
                    },
                    y: {...commonScale, grid: {color: '#EEF0F5', drawBorder: false}},
                },
                plugins: {
                    ...commonOptions.plugins,
                    analyticsBarEndLabels: {format: 'currency'},
                    tooltip: {
                        ...commonOptions.plugins.tooltip,
                        callbacks: {
                            label: (context) => currency.format(Number(context.parsed.x || 0)),
                        },
                    },
                },
            },
            plugins: [endLabels],
        });
    }

    if (data.peakHours) {
        const highest = Math.max(...data.peakHours.values);
        const peakIndex = data.peakHours.values.indexOf(highest);
        createChart('peakHoursChart', {
            type: 'bar',
            data: {
                labels: data.peakHours.labels,
                datasets: [{
                    label: 'Entries',
                    data: data.peakHours.values,
                    backgroundColor: data.peakHours.values.map((_, index) => index === peakIndex ? '#4F46E5' : '#C7D2FE'),
                    ...barDatasetOptions,
                }],
            },
            options: {
                ...commonOptions,
                scales: {
                    ...commonOptions.scales,
                    y: {...commonScale, beginAtZero: true, ticks: {...commonScale.ticks, precision: 0}},
                },
                plugins: {
                    ...commonOptions.plugins,
                    tooltip: {
                        ...commonOptions.plugins.tooltip,
                        callbacks: {
                            title: (items) => items[0]?.label || '',
                            label: (context) => `${number.format(Number(context.parsed.y || 0))} entries`,
                        },
                    },
                },
            },
        });
    }

    if (data.occupancy) {
        createChart('occupancyChart', {
            type: 'line',
            data: {
                labels: data.occupancy.labels,
                datasets: [
                    {
                        label: 'Occupancy',
                        data: data.occupancy.values,
                        borderColor: '#0EA5E9',
                        backgroundColor: 'rgba(14, 165, 233, 0.16)',
                        borderWidth: 2.5,
                        fill: true,
                        tension: 0.25,
                        pointRadius: 0,
                        pointHoverRadius: 4,
                    },
                    {
                        label: '80% reference',
                        data: data.occupancy.values.map(() => 80),
                        borderColor: '#94A3B8',
                        borderWidth: 1.5,
                        borderDash: [6, 5],
                        fill: false,
                        pointRadius: 0,
                        pointHoverRadius: 0,
                    },
                ],
            },
            options: {
                ...commonOptions,
                scales: {
                    ...commonOptions.scales,
                    y: {
                        ...commonScale,
                        min: 0,
                        max: 100,
                        ticks: {
                            ...commonScale.ticks,
                            stepSize: 25,
                            callback: (value) => `${value}%`,
                        },
                    },
                },
                plugins: {
                    ...commonOptions.plugins,
                    tooltip: {
                        ...commonOptions.plugins.tooltip,
                        callbacks: {
                            label: (context) => `${context.dataset.label}: ${Number(context.parsed.y || 0).toFixed(1)}%`,
                        },
                    },
                },
            },
        });
    }

    if (data.vehicleTypes) {
        const canvas = document.getElementById('vehicleTypesChart');
        const legend = document.getElementById('vehicleTypesLegend');
        if (canvas && legend) {
            legend.querySelectorAll('.analytics-legend-swatch').forEach((swatch, index) => {
                swatch.style.setProperty('--legend-color', palette[index % 3]);
            });
        }
        const centerTotal = {
            id: 'analyticsDoughnutCenter',
            afterDraw(chart) {
                const {ctx, chartArea} = chart;
                if (!chartArea) {
                    return;
                }
                const centerX = (chartArea.left + chartArea.right) / 2;
                const centerY = (chartArea.top + chartArea.bottom) / 2;
                ctx.save();
                ctx.textAlign = 'center';
                ctx.textBaseline = 'middle';
                ctx.fillStyle = '#0F172A';
                ctx.font = '700 24px Manrope, "Segoe UI", sans-serif';
                ctx.fillText(number.format(data.vehicleTypes.total), centerX, centerY - 5);
                ctx.fillStyle = '#64748B';
                ctx.font = '500 10px Manrope, "Segoe UI", sans-serif';
                ctx.fillText('SESSIONS', centerX, centerY + 15);
                ctx.restore();
            },
        };
        createChart('vehicleTypesChart', {
            type: 'doughnut',
            data: {
                labels: data.vehicleTypes.labels,
                datasets: [{
                    data: data.vehicleTypes.values,
                    backgroundColor: data.vehicleTypes.values.map((_, index) => palette[index % 3]),
                    borderColor: '#FFFFFF',
                    borderWidth: 2,
                    spacing: 2,
                    hoverOffset: 3,
                }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '72%',
                animation: {duration: reducedMotion ? 0 : 400},
                plugins: {
                    legend: {display: false},
                    tooltip: {
                        backgroundColor: '#0F172A',
                        titleColor: '#FFFFFF',
                        bodyColor: '#FFFFFF',
                        padding: 10,
                        cornerRadius: 9,
                        callbacks: {
                            label: (context) => {
                                const total = data.vehicleTypes.total || 1;
                                const share = (Number(context.raw) / total) * 100;
                                return `${context.label}: ${number.format(Number(context.raw))} (${share.toFixed(1)}%)`;
                            },
                        },
                    },
                },
            },
            plugins: [centerTotal],
        });
    }

    if (data.slotUtilization) {
        createChart('slotUtilizationChart', {
            type: 'bar',
            data: {
                labels: data.slotUtilization.labels,
                datasets: [{
                    label: 'Utilization',
                    data: data.slotUtilization.values,
                    backgroundColor: '#818CF8',
                    ...barDatasetOptions,
                }],
            },
            options: {
                ...commonOptions,
                indexAxis: 'y',
                layout: {padding: {right: 28}},
                scales: {
                    x: {
                        ...commonScale,
                        grid: {display: false, drawBorder: false},
                        min: 0,
                        max: 100,
                        ticks: {callback: (value) => `${value}%`},
                    },
                    y: {...commonScale, grid: {color: '#EEF0F5', drawBorder: false}},
                },
                plugins: {
                    ...commonOptions.plugins,
                    analyticsBarEndLabels: {format: 'percent'},
                    tooltip: {
                        ...commonOptions.plugins.tooltip,
                        callbacks: {
                            label: (context) => `${Number(context.parsed.x || 0).toFixed(1)}% utilization`,
                        },
                    },
                },
            },
            plugins: [endLabels],
        });
    }

    if (data.monthlyRevenue) {
        createChart('monthlyRevenueChart', {
            type: 'bar',
            data: {
                labels: data.monthlyRevenue.labels,
                datasets: [{
                    label: 'Paid revenue',
                    data: data.monthlyRevenue.values,
                    backgroundColor: '#818CF8',
                    ...barDatasetOptions,
                }],
            },
            options: {
                ...commonOptions,
                scales: {
                    ...commonOptions.scales,
                    y: {
                        ...commonScale,
                        beginAtZero: true,
                        ticks: {...commonScale.ticks, callback: (value) => number.format(value)},
                    },
                },
                plugins: {
                    ...commonOptions.plugins,
                    tooltip: {
                        ...commonOptions.plugins.tooltip,
                        callbacks: {
                            label: (context) => currency.format(Number(context.parsed.y || 0)),
                        },
                    },
                },
            },
        });
    }
})();
