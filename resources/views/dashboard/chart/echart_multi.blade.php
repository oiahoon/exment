{{-- Multi-series charts rendered by Apache ECharts. --}}
{{-- Data is pivoted from a 2-column aggregate view: x_categories (X axis) x series_names (legend) => matrix[seriesIndex][xIndex]. --}}
<div data-echart-id="{{ $suuid }}" style="width:100%;height:{{ $chart_height }}px;"></div>
<script type="text/javascript">
    (function () {
        if (typeof echarts === 'undefined') { return; }

        var el = document.querySelector('[data-echart-id="{{ $suuid }}"]');
        if (!el) { return; }

        var xCategories = {!! $x_categories !!};
        var seriesNames = {!! $series_names !!};
        var matrix = {!! $matrix !!};        // matrix[seriesIndex][xIndex]
        var colors = {!! $chart_colors !!};
        var type = '{{ $chart_type }}';
        var showLegend = {{ $chart_legend ? 'true' : 'false' }};
        var axisXName = @json($chart_axisx);
        var axisYName = @json($chart_axisy);

        var legend = { show: showLegend, type: 'scroll', top: 0, data: seriesNames };

        // helper: build hierarchical data [{name: series, children:[{name: x, value}]}]
        function buildHierarchy() {
            return seriesNames.map(function (name, i) {
                return {
                    name: String(name),
                    children: xCategories.map(function (xc, xi) {
                        return { name: String(xc), value: (matrix[i] && matrix[i][xi]) || 0 };
                    })
                };
            });
        }

        // helper: build unique node list + links (series -> category) for sankey / graph
        function buildNetwork() {
            var set = {}, nodes = [], links = [];
            function add(n, cat) { if (!set[n]) { set[n] = true; nodes.push(cat === undefined ? { name: n } : { name: n, category: cat }); } }
            for (var s = 0; s < seriesNames.length; s++) {
                var sn = String(seriesNames[s]);
                add(sn, 0);
                for (var x = 0; x < xCategories.length; x++) {
                    var xn = String(xCategories[x]);
                    if (xn === sn) { xn = xn + '​'; } // avoid duplicate node name
                    var val = (matrix[s] && matrix[s][x]) || 0;
                    if (val <= 0) { continue; }
                    add(xn, 1);
                    links.push({ source: sn, target: xn, value: val });
                }
            }
            return { nodes: nodes, links: links };
        }

        function quantile(sorted, q) {
            var pos = (sorted.length - 1) * q, base = Math.floor(pos), rest = pos - base;
            return (sorted[base + 1] !== undefined) ? sorted[base] + rest * (sorted[base + 1] - sorted[base]) : sorted[base];
        }

        function placeholder(msg) {
            el.innerHTML = '<div style="display:flex;height:100%;align-items:center;justify-content:center;'
                + 'text-align:center;color:#8a8a8a;font-size:13px;padding:16px;line-height:1.6;">' + msg + '</div>';
        }

        var option;

        switch (type) {
            case 'heatmap': {
                var data = [], maxVal = 0;
                for (var s = 0; s < matrix.length; s++) {
                    for (var x = 0; x < matrix[s].length; x++) {
                        var v = matrix[s][x];
                        data.push([x, s, v]);
                        if (v > maxVal) { maxVal = v; }
                    }
                }
                option = {
                    tooltip: { position: 'top' },
                    grid: { left: '3%', right: '7%', bottom: '10%', top: '6%', containLabel: true },
                    xAxis: { type: 'category', data: xCategories, name: axisXName, splitArea: { show: true } },
                    yAxis: { type: 'category', data: seriesNames, splitArea: { show: true } },
                    visualMap: {
                        min: 0, max: maxVal || 1, calculable: true,
                        orient: 'vertical', right: 0, top: 'center',
                        inRange: { color: ['#e0ffff', '#5b8ff9', '#1d39c4'] }
                    },
                    series: [{
                        name: axisYName, type: 'heatmap', data: data,
                        label: { show: true },
                        emphasis: { itemStyle: { shadowBlur: 8, shadowColor: 'rgba(0,0,0,0.3)' } }
                    }]
                };
                break;
            }

            case 'treemap': {
                option = {
                    color: colors,
                    tooltip: { formatter: '{b}: {c}' },
                    series: [{
                        type: 'treemap', roam: false, data: buildHierarchy(),
                        label: { show: true },
                        levels: [{ itemStyle: { borderWidth: 3, gapWidth: 3 } }, { itemStyle: { gapWidth: 1 } }]
                    }]
                };
                break;
            }

            case 'sunburst': {
                option = {
                    color: colors,
                    tooltip: { trigger: 'item', formatter: '{b}: {c}' },
                    series: [{ type: 'sunburst', radius: ['15%', '90%'], data: buildHierarchy(), label: { minAngle: 8 } }]
                };
                break;
            }

            case 'tree': {
                var root = { name: String(axisYName || 'Total'), children: buildHierarchy() };
                option = {
                    tooltip: { trigger: 'item', triggerOn: 'mousemove' },
                    series: [{
                        type: 'tree', data: [root], top: '4%', left: '12%', bottom: '4%', right: '18%',
                        symbolSize: 9, expandAndCollapse: true, initialTreeDepth: 2,
                        label: { position: 'left', verticalAlign: 'middle', align: 'right', fontSize: 11 },
                        leaves: { label: { position: 'right', align: 'left' } }
                    }]
                };
                break;
            }

            case 'sankey': {
                var net = buildNetwork();
                option = {
                    color: colors,
                    tooltip: { trigger: 'item' },
                    series: [{
                        type: 'sankey', data: net.nodes, links: net.links,
                        emphasis: { focus: 'adjacency' },
                        lineStyle: { color: 'gradient', curveness: 0.5 },
                        label: { fontSize: 11 }
                    }]
                };
                break;
            }

            case 'graph': {
                var g = buildNetwork();
                option = {
                    color: colors,
                    tooltip: { trigger: 'item' },
                    legend: { show: showLegend, data: ['Series', String(axisXName || 'X')], top: 0 },
                    series: [{
                        type: 'graph', layout: 'force', roam: true,
                        data: g.nodes.map(function (n) { return { name: n.name, category: n.category, symbolSize: 22 }; }),
                        links: g.links,
                        categories: [{ name: 'Series' }, { name: String(axisXName || 'X') }],
                        force: { repulsion: 130, edgeLength: 80 },
                        label: { show: true, position: 'right', fontSize: 11 },
                        lineStyle: { opacity: 0.6, width: 1, curveness: 0.1 }
                    }]
                };
                break;
            }

            case 'parallel': {
                option = {
                    color: colors,
                    tooltip: {},
                    legend: { show: showLegend, data: seriesNames, top: 0 },
                    parallelAxis: xCategories.map(function (xc, i) { return { dim: i, name: String(xc) }; }),
                    parallel: { left: '5%', right: '13%', bottom: '10%', top: showLegend ? '18%' : '10%' },
                    series: seriesNames.map(function (name, i) {
                        return { name: String(name), type: 'parallel', lineStyle: { width: 2 }, data: [matrix[i] || []] };
                    })
                };
                break;
            }

            case 'themeriver': {
                var triver = [];
                for (var s2 = 0; s2 < matrix.length; s2++) {
                    for (var x2 = 0; x2 < matrix[s2].length; x2++) {
                        triver.push([x2, matrix[s2][x2], String(seriesNames[s2])]);
                    }
                }
                option = {
                    color: colors,
                    tooltip: { trigger: 'axis', axisPointer: { type: 'line' } },
                    legend: { show: showLegend, data: seriesNames, top: 0 },
                    singleAxis: {
                        type: 'value', top: showLegend ? '14%' : '6%', bottom: '10%',
                        axisLabel: { formatter: function (v) { return (xCategories[v] !== undefined) ? xCategories[v] : v; } }
                    },
                    series: [{ type: 'themeRiver', data: triver, label: { show: false } }]
                };
                break;
            }

            case 'boxplot': {
                var boxData = [];
                for (var bx = 0; bx < xCategories.length; bx++) {
                    var col = [];
                    for (var bs = 0; bs < matrix.length; bs++) { col.push((matrix[bs] && matrix[bs][bx]) || 0); }
                    col.sort(function (a, b) { return a - b; });
                    boxData.push([col[0], quantile(col, 0.25), quantile(col, 0.5), quantile(col, 0.75), col[col.length - 1]]);
                }
                option = {
                    color: colors,
                    tooltip: { trigger: 'item' },
                    grid: { left: '3%', right: '5%', bottom: '3%', top: '8%', containLabel: true },
                    xAxis: { type: 'category', data: xCategories, name: axisXName, boundaryGap: true },
                    yAxis: { type: 'value', name: axisYName },
                    series: [{ type: 'boxplot', data: boxData }]
                };
                break;
            }

            case 'candlestick': {
                // first 4 series act as Open, Close, Low, High; low/high fall back to min/max(open,close)
                var cdata = [];
                for (var cx = 0; cx < xCategories.length; cx++) {
                    var o = (matrix[0] && matrix[0][cx]) || 0;
                    var c = (matrix[1] && matrix[1][cx]) || 0;
                    var l = (matrix[2] !== undefined) ? ((matrix[2] && matrix[2][cx]) || 0) : Math.min(o, c);
                    var h = (matrix[3] !== undefined) ? ((matrix[3] && matrix[3][cx]) || 0) : Math.max(o, c);
                    cdata.push([o, c, l, h]);
                }
                option = {
                    color: colors,
                    tooltip: { trigger: 'item' },
                    grid: { left: '3%', right: '5%', bottom: '3%', top: '8%', containLabel: true },
                    xAxis: { type: 'category', data: xCategories, name: axisXName },
                    yAxis: { type: 'value', name: axisYName },
                    series: [{ type: 'candlestick', data: cdata }]
                };
                break;
            }

            default: {
                // grouped bar (mbar) / stacked bar (sbar) / multi-line (mline) / stacked area (sarea)
                var isLine = (type === 'mline' || type === 'sarea');
                var seriesType = isLine ? 'line' : 'bar';
                var stack = (type === 'sbar' || type === 'sarea') ? 'total' : undefined;

                var series = seriesNames.map(function (name, i) {
                    var s = { name: String(name), type: seriesType, data: matrix[i] || [] };
                    if (stack) { s.stack = stack; }
                    if (isLine) { s.smooth = true; s.lineStyle = { width: 2 }; }
                    if (type === 'sarea') { s.areaStyle = { opacity: 0.3 }; }
                    if (seriesType === 'bar') { s.barMaxWidth = 36; }
                    return s;
                });

                option = {
                    color: colors,
                    tooltip: { trigger: 'axis', axisPointer: { type: seriesType === 'bar' ? 'shadow' : 'line' } },
                    legend: legend,
                    grid: { left: '3%', right: '5%', bottom: '3%', top: showLegend ? '14%' : '8%', containLabel: true },
                    xAxis: { type: 'category', data: xCategories, name: axisXName, boundaryGap: seriesType === 'bar' },
                    yAxis: { type: 'value', name: axisYName },
                    series: series
                };
                break;
            }
        }

        var chart;
        try {
            chart = echarts.init(el);
            chart.setOption(option);
        } catch (e) {
            placeholder('⚠️ Không render được loại biểu đồ này (có thể thiếu thư viện mở rộng hoặc dữ liệu không phù hợp).');
            return;
        }

        // resize on window resize and when the dashboard box reloads
        var resize = function () { chart.resize(); };
        $(window).on('resize.echart_{{ $suuid }}', resize);
        $('[data-suuid="{{ $suuid }}"]').off('exment:dashboard_loaded.echart').on('exment:dashboard_loaded.echart', function () {
            setTimeout(resize, 50);
        });
    })();
</script>
