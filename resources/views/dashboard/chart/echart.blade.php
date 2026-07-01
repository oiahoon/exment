{{-- Diverse chart types rendered by Apache ECharts (reuses single-series chart data) --}}
<div data-echart-id="{{ $suuid }}" style="width:100%;height:{{ $chart_height }}px;"></div>
<script type="text/javascript">
    (function () {
        if (typeof echarts === 'undefined') { return; }

        var el = document.querySelector('[data-echart-id="{{ $suuid }}"]');
        if (!el) { return; }

        var labels = {!! $chart_labels !!};
        var values = {!! $chart_data !!};
        var colors = {!! $chart_colors !!};
        var type = '{{ $chart_type }}';
        var showLegend = {{ $chart_legend ? 'true' : 'false' }};
        var axisXName = @json($chart_axisx);
        var axisYName = @json($chart_axisy);

        // numeric values (ECharts expects numbers)
        values = (values || []).map(function (v) {
            var n = parseFloat(v);
            return isNaN(n) ? 0 : n;
        });

        // label/value pairs for circular charts
        var pairs = labels.map(function (l, i) {
            return { name: String(l), value: values[i] };
        });

        var baseTooltip = { trigger: 'item' };
        var option;

        // render a friendly note instead of a chart (for types needing geo / extra config)
        function placeholder(msg) {
            el.innerHTML = '<div style="display:flex;height:100%;align-items:center;justify-content:center;'
                + 'text-align:center;color:#8a8a8a;font-size:13px;padding:16px;line-height:1.6;">' + msg + '</div>';
        }

        switch (type) {
            case 'hbar': // horizontal bar
                option = {
                    color: colors,
                    tooltip: { trigger: 'axis', axisPointer: { type: 'shadow' } },
                    grid: { left: '3%', right: '6%', bottom: '3%', top: '8%', containLabel: true },
                    xAxis: { type: 'value', name: axisYName },
                    yAxis: { type: 'category', data: labels, name: axisXName, inverse: true },
                    series: [{ type: 'bar', data: values, barMaxWidth: 28, itemStyle: { borderRadius: [0, 4, 4, 0] } }]
                };
                break;

            case 'area': // area line
                option = {
                    color: colors,
                    tooltip: { trigger: 'axis' },
                    grid: { left: '3%', right: '5%', bottom: '3%', top: '8%', containLabel: true },
                    xAxis: { type: 'category', boundaryGap: false, data: labels, name: axisXName },
                    yAxis: { type: 'value', name: axisYName },
                    series: [{ type: 'line', data: values, smooth: true, areaStyle: { opacity: 0.25 }, lineStyle: { width: 2 } }]
                };
                break;

            case 'doughnut':
                option = {
                    color: colors,
                    tooltip: baseTooltip,
                    legend: { show: showLegend, type: 'scroll', bottom: 0 },
                    series: [{
                        type: 'pie', radius: ['42%', '70%'], center: ['50%', '46%'],
                        avoidLabelOverlap: true, data: pairs,
                        label: { formatter: '{b}: {d}%' }
                    }]
                };
                break;

            case 'rose': // nightingale / rose
                option = {
                    color: colors,
                    tooltip: baseTooltip,
                    legend: { show: showLegend, type: 'scroll', bottom: 0 },
                    series: [{
                        type: 'pie', radius: ['15%', '72%'], center: ['50%', '46%'],
                        roseType: 'area', data: pairs,
                        label: { formatter: '{b}: {c}' }
                    }]
                };
                break;

            case 'radar':
                var maxVal = Math.max.apply(null, values.length ? values : [1]) || 1;
                option = {
                    color: colors,
                    tooltip: baseTooltip,
                    radar: {
                        indicator: labels.map(function (l) { return { name: String(l), max: maxVal }; }),
                        radius: '65%'
                    },
                    series: [{ type: 'radar', data: [{ value: values, name: axisYName, areaStyle: { opacity: 0.2 } }] }]
                };
                break;

            case 'funnel':
                option = {
                    color: colors,
                    tooltip: baseTooltip,
                    legend: { show: showLegend, type: 'scroll', bottom: 0 },
                    series: [{
                        type: 'funnel', left: '8%', right: '8%', top: '6%', bottom: '12%',
                        sort: 'descending', gap: 2, data: pairs,
                        label: { formatter: '{b}: {c}' }
                    }]
                };
                break;

            case 'gauge': { // single KPI gauge (uses the first data point)
                var gmax = Math.max.apply(null, values.length ? values : [1]) || 1;
                var gval = values.length ? values[0] : 0;
                option = {
                    color: colors,
                    tooltip: { formatter: '{b}: {c}' },
                    series: [{
                        type: 'gauge', min: 0, max: gmax, splitNumber: 5,
                        progress: { show: true, width: 14 },
                        axisLine: { lineStyle: { width: 14 } },
                        axisTick: { show: false },
                        splitLine: { length: 8 },
                        axisLabel: { fontSize: 9, distance: 12, formatter: function (v) { return Math.round(v); } },
                        detail: { valueAnimation: true, formatter: '{value}', fontSize: 22, offsetCenter: [0, '70%'] },
                        data: [{ value: gval, name: String(labels.length ? labels[0] : (axisYName || '')) }]
                    }]
                };
                break;
            }

            case 'pictorialbar':
                option = {
                    color: colors,
                    tooltip: { trigger: 'axis' },
                    grid: { left: '3%', right: '5%', bottom: '3%', top: '10%', containLabel: true },
                    xAxis: { type: 'category', data: labels, name: axisXName },
                    yAxis: { type: 'value', name: axisYName },
                    series: [{
                        type: 'pictorialBar', symbol: 'roundRect', symbolRepeat: true,
                        symbolSize: ['50%', '10%'], symbolMargin: 2, data: values
                    }]
                };
                break;

            case 'scatter':
                option = {
                    color: colors,
                    tooltip: { trigger: 'item', formatter: function (p) { return labels[p.dataIndex] + ': ' + p.value[1]; } },
                    grid: { left: '3%', right: '5%', bottom: '3%', top: '8%', containLabel: true },
                    xAxis: { type: 'category', data: labels, name: axisXName },
                    yAxis: { type: 'value', name: axisYName },
                    series: [{ type: 'scatter', symbolSize: 14, data: values.map(function (v, i) { return [i, v]; }) }]
                };
                break;

            case 'bubble': { // scatter sized by value
                var bmax = Math.max.apply(null, values.length ? values : [1]) || 1;
                option = {
                    color: colors,
                    tooltip: { trigger: 'item', formatter: function (p) { return labels[p.dataIndex] + ': ' + p.value[1]; } },
                    grid: { left: '3%', right: '5%', bottom: '3%', top: '8%', containLabel: true },
                    xAxis: { type: 'category', data: labels, name: axisXName },
                    yAxis: { type: 'value', name: axisYName },
                    series: [{
                        type: 'scatter', data: values.map(function (v, i) { return [i, v]; }),
                        symbolSize: function (d) { return 12 + (d[1] / bmax) * 44; }
                    }]
                };
                break;
            }

            case 'polarbar':
                option = {
                    color: colors,
                    tooltip: baseTooltip,
                    polar: { radius: ['15%', '75%'] },
                    angleAxis: { type: 'category', data: labels, startAngle: 90 },
                    radiusAxis: {},
                    series: [{ type: 'bar', data: values, coordinateSystem: 'polar' }]
                };
                break;

            case 'effectscatter': // scatter with a ripple animation
                option = {
                    color: colors,
                    tooltip: { trigger: 'item', formatter: function (p) { return labels[p.dataIndex] + ': ' + p.value[1]; } },
                    grid: { left: '3%', right: '5%', bottom: '3%', top: '8%', containLabel: true },
                    xAxis: { type: 'category', data: labels, name: axisXName },
                    yAxis: { type: 'value', name: axisYName },
                    series: [{ type: 'effectScatter', symbolSize: 14, rippleEffect: { scale: 3 }, data: values.map(function (v, i) { return [i, v]; }) }]
                };
                break;

            case 'wordcloud': // needs echarts-wordcloud plugin
                option = {
                    tooltip: { show: true },
                    series: [{
                        type: 'wordCloud', shape: 'circle', sizeRange: [12, 60], rotationRange: [-45, 45],
                        gridSize: 8, width: '100%', height: '100%', drawOutOfBound: false,
                        textStyle: { color: function () { return colors[Math.floor(Math.random() * colors.length)] || colors[0]; } },
                        data: pairs
                    }]
                };
                break;

            case 'liquidfill': { // needs echarts-liquidfill plugin; show first value as a fraction of max
                var lmax = Math.max.apply(null, values.length ? values : [1]) || 1;
                var frac = lmax > 0 ? (values.length ? values[0] : 0) / lmax : 0;
                option = {
                    series: [{
                        type: 'liquidFill', radius: '80%', data: [frac, frac * 0.9], color: colors,
                        label: { formatter: function () { return (frac * 100).toFixed(0) + '%'; }, fontSize: 28 }
                    }]
                };
                break;
            }

            default:
                return;
        }

        var chart;
        try {
            chart = echarts.init(el);
            chart.setOption(option);
        } catch (e) {
            placeholder('⚠️ Không render được loại biểu đồ này (có thể thiếu thư viện mở rộng hoặc dữ liệu không phù hợp).');
            return;
        }

        // resize: on window resize and when the dashboard box reloads
        var resize = function () { chart.resize(); };
        $(window).on('resize.echart_{{ $suuid }}', resize);
        $('[data-suuid="{{ $suuid }}"]').off('exment:dashboard_loaded.echart').on('exment:dashboard_loaded.echart', function () {
            setTimeout(resize, 50);
        });
    })();
</script>
