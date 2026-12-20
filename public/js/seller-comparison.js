(() => {
    'use strict';
    const get = id => document.getElementById('sr-' + id);
    const root = get('chart');
    if (!root) return;
    const {summary, sellers, condition} = JSON.parse(get('chart-data').textContent);
    const kinds = ['healthy', 'damaged', 'unknown'].filter(k =>
        condition === 'all' ? k !== 'unknown' || summary.unknown_quantity || summary.unknown_amount : k === condition);
    const titles = {healthy:'سالم', damaged:'معیوب', unknown:'نامشخص', sales:'فروش', rate:'درصد ریالی برگشت', quantity_rate:'درصد تعدادی برگشت'};
    const metrics = [...root.querySelectorAll('[data-metric]')];
    const digits = new Intl.NumberFormat('fa-IR', {maximumFractionDigits: 2});
    const exact = new Intl.NumberFormat('fa-IR', {maximumFractionDigits: 0});
    const percent = new Intl.NumberFormat('fa-IR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const names = new Map();
    for (const row of sellers) names.set(row.seller, (names.get(row.seller) || 0) + 1);
    const name = row => row.seller + (names.get(row.seller) > 1 ? ' · ' + exact.format(row.seller_id) : '');
    let metric = 'return_amount', depth = true, page = 0;
    const table = get('table-panel');
    const detail = get('detail');
    const view = get('view');
    const overview = get('overview');
    const exports = Array.from(document.querySelectorAll('.sr-head [data-export]'), link => [link,link.href]);
    const isCount = () => metric === 'return_quantity' || metric === 'quantity_rate';
    const isRate = () => metric === 'rate' || metric === 'quantity_rate';
    const breakdown = () => isCount() ? 'quantity' : 'amount';
    const unit = () => isCount() ? 'عدد' : 'ریال';
    const fullValue = row => row[metric] == null ? '—' : isRate() ?
        percent.format(row[metric]) + '٪' : exact.format(row[metric]) + ' ' + unit();
    const label = () => metrics.find(button => button.dataset.metric === metric).textContent;
    const sorted = () => [...sellers].sort((a,b) => (b[metric] ?? -Infinity) - (a[metric] ?? -Infinity) || b.sales - a.sales);
    function element(tag, className, value) {
        const node = document.createElement(tag);
        node.className = className;
        if (value !== undefined) node.textContent = value;
        return node;
    }
    function svg(tag, attributes) {
        const node = document.createElementNS('http://www.w3.org/2000/svg', tag);
        for (const [k,v] of Object.entries(attributes)) node.setAttribute(k, v);
        return node;
    }
    const swatch = key => element('i', 'sr-color sr-color-' + key);
    function projection(width, height) {
        return svg('svg', {viewBox:'0 0 '+width+' '+height, 'aria-hidden':'true', focusable:'false'});
    }

    // Lighting is a transparent overlay so each series keeps its key colour in both themes.
    function lighting(scene, id) {
        const gradient = svg('linearGradient', {id, x1:0, y1:0, x2:1, y2:0.35});
        for (const [offset,color,opacity] of [[0,'#fff',.14],[.52,'#fff',0],[1,'#0c294d',.13]]) {
            gradient.append(svg('stop', {offset, 'stop-color':color, 'stop-opacity':opacity}));
        }
        scene.append(gradient);
        return 'url(#'+id+')';
    }

    // One scale for all seller pages. Only the front face encodes height, even in 3D.
    function scale(max) {
        const steps = [1, 1.25, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10];
        const raw = Math.max(max / 4, isRate() ? 0.01 : 1);
        const base = 10 ** Math.floor(Math.log10(raw));
        const step = base * (steps.find(x => x * base >= raw) ?? 10);
        const tick = isRate() ? Math.ceil(step * 100 - 1e-8) / 100 : Math.ceil(step);
        const limit = 4 * tick;
        const [factor, suffix] = metric === 'return_quantity' ? [1,'عدد'] : isRate() ? [1,'درصد'] :
            limit >= 1e10 ? [1e9,'میلیارد ریال'] : limit >= 1e7 ? [1e6,'میلیون ریال'] :
            limit >= 1e4 ? [1e3,'هزار ریال'] : [1,'ریال'];
        const format = value => {
            if (value == null) return '—';
            if (value > 0 && value / factor < 0.01) return '<' + digits.format(0.01);
            return digits.format(value / factor) + (isRate() ? '٪' : '');
        };
        return {limit, suffix, format};
    }

    // Parallel projection keeps identical widths and a common baseline, without perspective distortion.
    function column(row, max, width, height) {
        const w = Math.min(54, width * .44);
        const dx = depth ? Math.min(14, w * .3) : 0, dy = dx * .58;
        const left = (width - w - dx) / 2, right = left + w;
        const base = height + 12;
        const shape = projection(width,base);
        const segments = metric === 'sales' || isRate() ? [[metric, row[metric]]] :
            kinds.map(k => [k, row[k+'_'+breakdown()]]);
        let y = base;
        let last;
        for (const [kind,value] of segments) {
            if (!(value > 0)) continue;
            const size = value * height / max;
            const group = svg('g', {class:'sr-color-'+kind});
            group.append(svg('rect', {x:left, y:y-size, width:w, height:size, class:'sr-face'}));
            if (depth) group.append(svg('path', {d:'M'+right+' '+y+'l'+dx+' -'+dy+'v-'+size+'l-'+dx+' '+dy+'Z',class:'sr-side'}));
            y -= size;
            shape.append(group);
            last = group;
        }
        if (depth && last) {
            // A tiny last segment must not appear to be a full cap of its own.
            const top = segments.filter(([,v]) => v > 0).at(-1);
            const thinCap = top[1] * height / max < 1;
            last.append(svg('path', {d:'M'+left+' '+y+'h'+w+'l'+dx+' -'+dy+'h-'+w+'Z',class:thinCap?'sr-fine-cap':'sr-cap'}));
            shape.append(svg('rect', {x:left, y, width:w, height:base-y, fill:lighting(shape, 'sr-light-'+row.seller_id)}));
        }
        return shape;
    }

    // The projected ring encodes only the current return mix, never the fraction of total sales.
    function ring(row) {
        const amount = row['return_'+breakdown()];
        const scene = projection(210,144);
        const ry = depth ? .66 : 1, outer = depth ? 92 : 67, inner = outer * .62;
        const levels = depth ? 14 : 0;
        const point = (r,a) => [105 + r*Math.cos(a), (144-levels)/2 + ry*r*Math.sin(a)].join(' ');
        let start = -Math.PI * .72;
        const sectors = [];
        for (const kind of (amount ? kinds : ['empty'])) {
            const ratio = amount ? row[kind+'_'+breakdown()] / amount : 1;
            if (!(ratio > 0)) continue;
            const end = start + Math.min(ratio, .99999999) * Math.PI * 2;
            const flag = ratio > .5 ? 1 : 0;
            const arc = 'M'+point(outer,start)+' A'+outer+' '+(outer*ry)+' 0 '+flag+' 1 '+point(outer,end)+
                ' L'+point(inner,end)+' A'+inner+' '+(inner*ry)+' 0 '+flag+' 0 '+point(inner,start)+'Z';
            sectors.push({kind,arc});
            start = end;
        }
        for (let level = levels; level >= 0; level--) {
            const layer = svg('g', {transform:'translate(0 '+level+')',class:level?'sr-ring-edge':'sr-ring-surface'});
            for (const {kind,arc} of sectors) layer.append(svg('path', {class:'sr-color-'+kind,d:arc}));
            scene.append(layer);
        }
        if (depth) scene.append(svg('path', {d:sectors.map(s => s.arc).join(' '),fill:lighting(scene,'sr-ring-light')}));
        get('ring').replaceChildren(scene);
    }

    const money = n => exact.format(n) + ' ریال';
    const rate = n => n == null ? '—' : percent.format(n) + '٪';
    function showDetail(row) {
        const measure = breakdown();
        get('focus-title').textContent = row.seller_id ? name(row) :
            sellers.length === 1 ? name(sellers[0]) : 'مجموع فروشندگان';
        get('sales').textContent = money(row.sales);
        get('return-amount').textContent = money(row.return_amount);
        get('net').textContent = money(row.net);
        get('rate').textContent = rate(row.rate);
        get('units').textContent = exact.format(row.return_quantity) + ' از ' + exact.format(row.quantity) +
            ' عدد (' + rate(row.quantity_rate) + ')';
        get('returned').textContent = exact.format(row.returned_count) + ' از ' + exact.format(row.count) + ' فاکتور';
        get('sent').textContent = exact.format(row.shipped_count) + ' فاکتور · ' + money(row.shipped);
        const split = get('split');
        split.replaceChildren();
        const total = row['return_' + measure];
        get('mix-label').textContent = total ?
            'سهم از '+ (isCount() ? 'تعداد' : 'مبلغ') +' برگشت'+(condition === 'all' ? '' : ' '+titles[condition]) :
            (isCount() || !row.return_quantity ? 'بدون برگشت در این انتخاب' : 'مبلغ برگشت صفر است');
        for (const kind of kinds) {
            const value = row[kind+'_'+measure];
            const line = element('div','sr-split-line');
            line.append(swatch(kind), element('span','',titles[kind]),
                element('bdi','',total ? digits.format(value * 100 / total)+'٪' : '—'),
                element('strong','',exact.format(value)+' '+unit()));
            split.append(line);
        }
        get('drill').href = row.url || '#sr-invoices';
        get('drill').textContent = 'ریز فاکتورها ('+exact.format(row.count)+')';
        ring(row);
    }

    const plot = get('plot');
    const columns = get('columns');
    function render() {
        if (root.hidden) return;
        const rows = sorted();
        const width = columns.clientWidth;
        if (!width) return;
        const height = parseFloat(getComputedStyle(plot).getPropertyValue('--plot-height'));
        const pageSize = Math.max(1, Math.floor(width / (width < 530 ? 84 : 106)));
        const pages = Math.ceil(rows.length / pageSize);
        page = Math.min(Math.max(0,page),pages-1);
        const start = page * pageSize;
        const visible = rows.slice(start,start+pageSize);
        const {limit,suffix,format} = scale(Math.max(0,rows[0][metric] || 0));
        get('unit').textContent = (isRate() ? titles[metric] : label() + ' (' + suffix + ')');
        const legend = get('legend');
        legend.replaceChildren();
        const series = isRate() || metric === 'sales' ? [] : kinds;
        for (const kind of series) {
            const item = element('span','');
            item.append(swatch(kind),document.createTextNode(titles[kind]));
            legend.append(item);
        }
        const axis = get('axis');
        axis.replaceChildren();
        for (let tick = 0; tick <= 4; tick++) {
            const grid = element('div','sr-grid');
            grid.style.bottom = tick*25+'%';
            grid.append(element('bdi','',format(limit*tick/4)));
            axis.append(grid);
        }
        columns.replaceChildren();
        const slots = Math.min(pageSize,rows.length);
        const colWidth = Math.min(width/slots,225);
        columns.style.gridTemplateColumns = 'repeat('+slots+', minmax(0, '+colWidth+'px))';
        for (const row of visible) {
            const value = row[metric];
            const link = element('a','sr-column');
            link.href = row.url;
            link.dataset.seller = row.seller_id;
            const description = 'ریز فاکتورهای '+name(row)+'، '+get('unit').textContent.split(' (')[0]+' '+fullValue(row);
            link.title = description;
            link.setAttribute('aria-label',description);
            const number = element('bdi','sr-value',format(value));
            number.style.bottom = height * (value || 0) / limit + (value && depth ? 12 : 4) + 'px';
            link.append(column(row,limit,colWidth,height), number, element('span','sr-name',name(row)));
            columns.append(link);
        }
        get('prev').disabled = page === 0;
        get('next').disabled = page + 1 === pages;
        get('prev').hidden = get('next').hidden = pages <= 1;
        get('range').textContent = (pages > 1 ? exact.format(start+1)+' تا '+exact.format(start+visible.length)+' از ' : '') +
            exact.format(rows.length)+' فروشنده';
    }
    function selectMetric(key) {
        metric = key;
        get('metric').value = key;
        for (const button of metrics) button.setAttribute('aria-pressed',String(button.dataset.metric === key));
    }
    function changeMetric(key) {
        if (metric === key) return;
        selectMetric(key);
        page = 0;
        render();
    }
    for (const button of metrics) button.addEventListener('click', () => changeMetric(button.dataset.metric));
    get('metric').addEventListener('change', event => changeMetric(event.target.value));
    get('depth').addEventListener('click', () => {
        depth = !depth;
        get('depth').setAttribute('aria-pressed',String(depth));
        render();
    });
    for (const [id,delta] of [['prev',-1],['next',1]]) get(id).addEventListener('click', () => {
        page += delta;
        render();
        if (get(id).disabled) get(delta > 0 ? 'prev' : 'next').focus({preventScroll:true});
    });

    // A fragment restores the same comparison on browser Back without changing the report query.
    let activeSeller = null;
    const showStage = () => {
        const match = /^#sr-(chart|compare)(?:-(all|\d+))?$/.exec(location.hash);
        const chartMode = match?.[1] !== 'compare';
        const id = match?.[2];
        const row = id === 'all' ? summary : sellers.find(s => String(s.seller_id) === id);
        const previous = activeSeller;
        activeSeller = row;
        get('comparison-tools').hidden = !!row;
        table.hidden = !!row || chartMode;
        root.hidden = !!row || !chartMode;
        detail.hidden = !row;
        // Keep group totals, invoice lists and export links out of an individual seller's view.
        get('highlights').hidden = !!row;
        get('folds').hidden = !!row?.seller_id;
        get('applied-sellers')?.toggleAttribute('hidden', !!row?.seller_id);
        get('more').hidden = !!row;
        if (row) {
            get('filters').hidden = true;
            get('more').setAttribute('aria-expanded','false');
        }
        for (const [link,original] of exports) link.href = row?.[link.dataset.export] || original;
        view.querySelector('span').textContent = chartMode ? 'نمای جدول' : depth ? 'نمودار سه‌بعدی' : 'نمایش نمودار';
        view.querySelector('svg').toggleAttribute('hidden', chartMode);
        for (const link of get('comparison-tools').querySelectorAll('[data-condition]')) {
            link.hash = chartMode ? 'sr-chart' : 'sr-compare';
        }
        if (row) {
            get('show-all').textContent = chartMode ? 'بازگشت به نمودار' : 'بازگشت به جدول';
            showDetail(row);
            get('focus-title').focus({preventScroll:true});
        } else if (chartMode) {
            render();
        }
        if (previous && !row && location.hash !== '#sr-invoices') {
            const parent = chartMode ? columns : table;
            const link = previous === summary ? overview : parent.querySelector('[data-seller="'+previous.seller_id+'"]');
            // Browser history can focus the fragment target after popstate.
            requestAnimationFrame(() => (link || view).focus({preventScroll:true}));
        }
    };
    function inspect(id) {
        const origin = root.hidden ? 'compare' : 'chart';
        const state = {metric, depth, page};
        history.replaceState(state, '', location.href);
        history.pushState({...state, sellerOrigin:origin}, '', '#sr-'+origin+'-'+id);
        showStage();
        get('compare').scrollIntoView({block:'start'});
    }
    // Keep the selected metric, projection and seller page when returning from an invoice list.
    const rememberView = () => history.replaceState({metric,depth,page}, '', location.href);
    columns.addEventListener('click', rememberView);
    get('highlights').addEventListener('click', event => {
        if (event.target.closest('a[href]')) rememberView();
    });
    for (const link of table.querySelectorAll('[data-seller]')) {
        link.addEventListener('click', event => {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            inspect(link.dataset.seller);
        });
    }
    overview.addEventListener('click', () => inspect('all'));
    view.addEventListener('click', () => {
        history.pushState({metric,depth,page}, '', root.hidden ? '#sr-chart' : '#sr-compare');
        showStage();
        get('compare').scrollIntoView({block:'nearest'});
    });
    get('show-all').addEventListener('click', () => {
        if (history.state?.sellerOrigin) {
            history.back();
            return;
        }
        history.replaceState(null, '', location.hash.startsWith('#sr-chart-') ? '#sr-chart' : '#sr-compare');
        showStage();
    });
    function restore() {
        const state = history.state;
        if (metrics.some(button => button.dataset.metric === state?.metric)) {
            selectMetric(state.metric);
            depth = state.depth;
            page = state.page;
            get('depth').setAttribute('aria-pressed',String(depth));
        }
        showStage();
    }
    window.addEventListener('popstate', restore);
    overview.hidden = view.hidden = false;
    restore();
    let lastSize;
    const resize = () => {
        if (root.hidden) return;
        const size = plot.clientWidth + ':' + plot.clientHeight;
        if (lastSize === size) return;
        lastSize = size;
        render();
    };
    new ResizeObserver(resize).observe(plot);
})();
