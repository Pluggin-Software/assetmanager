/*
 * Asset Manager Reports (1.12.0): draws each .am-chart placeholder with Apache
 * ECharts, which core loads on demand (es_load('echarts')), so a page with no
 * chart downloads nothing. The numbers come in the placeholder's data-chart;
 * the same numbers are in the "Show as a table" beneath it, so nothing here is
 * the only way to read them. The palette and chart shapes are BlueSheets
 * Reports' (checked for colorblind separation there).
 */
(function () {
    'use strict';

    var COLORS = ['#008A9E', '#E2702A', '#6A55C2', '#C99A00', '#D0567F', '#2F7FD0'];
    var INK = '#12313B', MUTED = '#4A626A', LINE = '#D5E3E7', GRID = '#EEF3F5';

    function num(v, digits) {
        return (Number(v) || 0).toLocaleString('en-US', {maximumFractionDigits: digits || 0});
    }

    function esc(s) {
        return String(s).replace(/[&<>"']/g, function (c) {
            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
        });
    }

    var base = {
        textStyle: {fontFamily: 'Open Sans, Helvetica, Arial, sans-serif', color: INK},
        aria: {enabled: true},
        animationDuration: 400
    };

    var axis = {
        axisLine: {lineStyle: {color: LINE}},
        axisTick: {show: false},
        axisLabel: {color: MUTED, fontSize: 11},
        splitLine: {lineStyle: {color: GRID}}
    };

    /*
     * This year as bars, the year before as a dashed line behind them:
     * {labels, this, prior, this_name, prior_name, unit, elapsed}. Months of
     * this year still to come are left empty and shaded, so the year before's
     * line running on past today is not read as this year's.
     */
    function months(d) {
        var fmt = function (v) { return v === null || v === undefined ? '—' : num(v) + (d.unit ? ' ' + d.unit : ''); };
        var elapsed = typeof d.elapsed === 'number' ? d.elapsed : 12;
        var current = d.this.map(function (v, i) { return i < elapsed ? v : null; });
        var ahead = elapsed < 12 ? [[{xAxis: d.labels[elapsed], name: 'Still to come'}, {xAxis: d.labels[11]}]] : [];
        return {
            grid: {left: 52, right: 12, top: 32, bottom: 28},
            legend: {top: 0, right: 0, itemWidth: 14, itemHeight: 8, textStyle: {color: MUTED, fontSize: 12}},
            tooltip: {trigger: 'axis', valueFormatter: fmt},
            xAxis: Object.assign({type: 'category', data: d.labels}, axis),
            yAxis: Object.assign({}, axis, {type: 'value', minInterval: 1}),
            series: [
                {name: d.prior_name, type: 'line', data: d.prior, z: 1, symbol: 'circle', symbolSize: 5,
                 lineStyle: {width: 2, type: 'dashed', color: COLORS[1], opacity: 0.75},
                 itemStyle: {color: COLORS[1], opacity: 0.75}},
                {name: d.this_name, type: 'bar', data: current, z: 2, barMaxWidth: 26,
                 itemStyle: {color: COLORS[0], borderRadius: [4, 4, 0, 0]},
                 markArea: {silent: true, itemStyle: {color: 'rgba(159, 180, 186, 0.14)'},
                            label: {color: MUTED, fontSize: 11, position: 'insideTop'}, data: ahead}}
            ]
        };
    }

    /* ranked horizontal bars: [{label, value}], with data-unit for the label */
    function bars(rows, el) {
        var unit = el.getAttribute('data-unit') || '';
        var digits = Number(el.getAttribute('data-digits')) || 0;
        var names = rows.map(function (r) { return r.label; });
        return {
            grid: {left: 6, right: 70, top: 4, bottom: 4, containLabel: true},
            tooltip: {trigger: 'item', formatter: function (p) { return esc(names[p.dataIndex]) + ': ' + num(p.value, digits) + (unit ? ' ' + unit : ''); }},
            xAxis: {type: 'value', show: false},
            yAxis: {type: 'category', inverse: true, data: names, axisLine: {show: false}, axisTick: {show: false},
                    axisLabel: {color: INK, fontSize: 12, width: 190, overflow: 'truncate'}},
            series: [{type: 'bar', data: rows.map(function (r) { return r.value; }), barMaxWidth: 16,
                      itemStyle: {color: COLORS[0], borderRadius: [0, 4, 4, 0]},
                      label: {show: true, position: 'right', color: MUTED, fontSize: 11,
                              formatter: function (p) { return num(p.value, digits); }}}]
        };
    }

    /* active vs inactive per type: [{label, active, inactive}] */
    function stacked(rows) {
        var names = rows.map(function (r) { return r.label; });
        var part = function (key, name, color, end) {
            return {name: name, type: 'bar', stack: 'all', barMaxWidth: 18, data: rows.map(function (r) { return r[key]; }),
                    itemStyle: {color: color, borderRadius: end ? [0, 4, 4, 0] : 0},
                    label: {show: true, position: 'inside', color: '#fff', fontSize: 11, formatter: function (p) { return p.value || ''; }}};
        };
        return {
            grid: {left: 6, right: 16, top: 30, bottom: 4, containLabel: true},
            legend: {top: 0, right: 0, itemWidth: 12, itemHeight: 8, textStyle: {color: MUTED, fontSize: 12}},
            tooltip: {trigger: 'axis', axisPointer: {type: 'shadow'}},
            xAxis: {type: 'value', show: false},
            yAxis: {type: 'category', inverse: true, data: names, axisLine: {show: false}, axisTick: {show: false},
                    axisLabel: {color: INK, fontSize: 12, width: 190, overflow: 'truncate'}},
            series: [part('active', 'Active', COLORS[0], false), part('inactive', 'Inactive', '#9FB4BA', true)]
        };
    }

    /* upright bars by year: {labels, values} */
    function columns(d) {
        return {
            grid: {left: 36, right: 8, top: 16, bottom: 28},
            tooltip: {trigger: 'axis'},
            xAxis: Object.assign({type: 'category', data: d.labels}, axis),
            yAxis: Object.assign({}, axis, {type: 'value', minInterval: 1}),
            series: [{type: 'bar', data: d.values, barMaxWidth: 26, itemStyle: {color: COLORS[2], borderRadius: [4, 4, 0, 0]},
                      label: {show: true, position: 'top', color: MUTED, fontSize: 11}}]
        };
    }

    var KINDS = {months: months, bars: bars, stacked: stacked, columns: columns};

    function draw(el) {
        if (el.getAttribute('data-drawn')) { return; }
        var kind = KINDS[el.getAttribute('data-kind')];
        var data;
        try { data = JSON.parse(el.getAttribute('data-chart') || 'null'); } catch (e) { data = null; }
        if (!kind || !data) { return; }

        el.setAttribute('data-drawn', '1');
        var chart = window.echarts.init(el, null, {renderer: 'svg'});
        chart.setOption(Object.assign({}, base, kind(data, el)));
        window.addEventListener('resize', function () { chart.resize(); });
    }

    /*
     * An asset's own Reports page (1.13.0): Download CSV takes the dates or
     * the month chosen in its log's form, as the PDF does. The link's own
     * address is the whole log, for a browser running no script.
     */
    document.addEventListener('click', function (e) {
        var link = e.target.closest ? e.target.closest('a.am-log-csv') : null;
        if (!link) { return; }
        var form = link.closest('form');
        if (!form) { return; }
        var url = new URL(link.getAttribute('href'), window.location.href);
        ['month', 'fromdate', 'todate'].forEach(function (name) {
            var input = form.querySelector('[name="' + name + '"]');
            url.searchParams.delete(name);
            if (input && input.value) { url.searchParams.set(name, input.value); }
        });
        link.setAttribute('href', url.pathname + url.search);
    }, true);

    function start() {
        var charts = document.querySelectorAll('.am-chart');
        if (charts.length && typeof window.es_load === 'function') {
            window.es_load('echarts').then(function () {
                charts.forEach(draw);
            }).catch(function () {
                //the tables are still there; open them so the numbers show
                document.querySelectorAll('.am-rep-table').forEach(function (d) { d.open = true; });
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
