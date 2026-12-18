import '../css/production-map.css';
import { routeRateStats } from './overview-route-rates';
// Geographic presentation only: quantities and costs are supplied by the overview.

function comparisonMonths(selectedPeriod, selectedMode) {
    return selectedMode === 'ytd'
        ? Array.from({ length:Number(selectedPeriod.slice(5)) }, (_, index) => `${selectedPeriod.slice(0, 4)}-${String(index + 1).padStart(2, '0')}`)
        : [selectedPeriod];
}

function internalStageBreakdown(inventory, location, period, mode) {
    const config = {
        'Washing Plant': { stage:'washed', receipt:[['Received from BUA','bua','buaToWp']], groups:[{ key:'washComponents', totalKey:'washActivityCostUSD', label:'WP activity cost' }] },
        'BP Port': { stage:'port', receipt:[['Received from BUA','bua','buaToPort'],['Received from Washing Plant','washed','wpToPort']], groups:[
            { key:'portDirectComponents', totalKey:'portDirectRouteCostUSD', label:'BUA to Port activity cost' },
            { key:'portWpComponents', totalKey:'portWpRouteCostUSD', label:'WP to Port activity cost' },
            { key:'portHandlingComponents', totalKey:'portLoadingCostUSD', label:'Port handling cost' },
        ] },
        ISP: { stage:'kunz', receipt:[['Received from BP Port','port','portToIsp']], groups:[{ key:'ispTransportComponents', totalKey:'ispTransportCostUSD', label:'Port to ISP transhipment' }] },
    }[location];
    const stageId = config?.stage;
    const stage = inventory?.stages?.find(item => item.id === stageId);
    if (!stage || !Number.isFinite(Number(stage.availableQtyMT)) || !Number.isFinite(Number(stage.availableValueUSD))) return null;
    const inSelectedMonth = row => mode !== 'ytd' || String(row.label || '').startsWith(`${period} — `);
    const stageRows = (stage.rows || []).filter(inSelectedMonth);
    const opening = stageRows.find(row => row.type === 'opening');
    if (!opening || !Number.isFinite(Number(opening.valueUSD))) return null;
    const items = [{ label:'Opening inventory', qty:Number(opening.qtyMT || 0), amount:Number(opening.valueUSD) }];
    const movements = inventory.liveMovements || {};
    const waCosts = inventory.costMapping?.waCosts;
    for (const [label, source, quantityKey] of config.receipt) {
        const row = stageRows.find(item => item.type === 'receipt' && item.source === source);
        const qty = movements[quantityKey];
        if (!Number.isFinite(Number(qty))) return null;
        if (!row && Number(qty) !== 0) return null;
        items.push({ label, qty:Number(qty), amount:Number(row?.valueUSD || 0) });
    }
    for (const group of config.groups) {
        const componentValues = waCosts?.[group.key];
        const reconciliation = waCosts?.reconciliation?.[group.key];
        const actual = waCosts?.[group.totalKey];
        if (!Array.isArray(componentValues) || !Number.isFinite(Number(actual)) || !reconciliation) return null;
        for (const component of componentValues) items.push({ label:component.label, qty:null, amount:component.amountUSD === null ? null : Number(component.amountUSD) });
    }
    const overhead = stageRows.find(row => row.type === 'cost' && row.source === 'Internal allocation');
    if (!overhead || !Number.isFinite(Number(overhead.valueUSD))) return null;
    items.push({ label:'Allocated JKT & PC / ISP Rent', qty:null, amount:Number(overhead.valueUSD) });
    const qty = Number(stage.availableQtyMT);
    const total = Number(stage.availableValueUSD);
    const difference = total - items.reduce((sum, item) => sum + (Number(item.amount) || 0), 0);
    return { items, qty, total, rate: qty ? total / qty : null, difference, missingActivities:waCosts?.missingActivities || [], complete:waCosts?.complete === true };
}

export function mountProductionMap(panel, options) {
    const { card, buaStock, stockLine } = options;
    const map = panel.querySelector('.overview-flow-map');
    map.classList.add('production-geography');
    map.querySelectorAll('.overview-bypass, .overview-vessel-direct, .overview-scene').forEach(node => node.remove());
    const locations = map.querySelector('.overview-flow-cards');
    const [buaQuantity, buaRate = ''] = stockLine(buaStock).split(' · ');
    locations.insertAdjacentHTML('beforeend', card('Stockpile BUA', buaRate, 'Closing inventory', [['Closing stock', stockLine(buaStock)]], buaQuantity));
    const metricLabels = { 'Coal Mining': 'Coal getting', 'Pit Takalot': 'Coal getting', 'Pit North G': 'Coal getting', 'Stockpile BUA': 'Closing stock', 'Washing Plant': 'Clean coal', 'BP Port': 'Closing stock', 'ISP': 'Closing stock', 'Mother Vessel': 'Sales volume' };
    const comparisonMarkup = (label, current, previous, unit) => {
        if (current == null || previous == null || !Number.isFinite(Number(current)) || !Number.isFinite(Number(previous))) return '';
        const change = Number(current) - Number(previous);
        const higherIsGood = unit === 'MT';
        const state = change === 0 ? 'is-neutral' : ((change > 0) === higherIsGood ? 'is-good' : 'is-bad');
        const percent = Number(previous) ? ` <span class="production-delta-percent ${state}">(${(Math.abs(change / Number(previous)) * 100).toFixed(1)}%)</span>` : '';
        const number = Number(Math.abs(change)).toLocaleString('en-US', { maximumFractionDigits: 2 });
        const value = unit === 'MT' ? `${options.qty(Math.abs(change))} MT` : unit === 'USD/MT' ? `USD ${number} / MT` : number;
        return `<span class="production-period-delta ${state}" title="${label}: ${current}; previous period: ${previous}">${label}: ${Math.abs(change) < 0.005 ? '— No change' : `${change > 0 ? '▲' : '▼'} ${value}${percent}`}</span>`;
    };
    locations.querySelectorAll('[data-overview-card]').forEach(item => {
        item.querySelector('.overview-scene')?.remove();
        const label = document.createElement('span');
        label.className = 'production-metric-label';
        label.textContent = metricLabels[item.dataset.overviewCard];
        const values = item.querySelector('.overview-card-values');
        if (item.dataset.overviewCard === 'Coal Mining') {
            const quantity = values.querySelector('.overview-stage-qty');
            const metricRow = document.createElement('div');
            metricRow.className = 'production-mining-metrics';
            const coalMetric = document.createElement('div');
            coalMetric.className = 'production-mining-metric';
            coalMetric.append(label, quantity);
            const ratioMetric = document.createElement('div');
            ratioMetric.className = 'production-mining-metric';
            const ratioLabel = document.createElement('span');
            ratioLabel.className = 'production-metric-label';
            ratioLabel.textContent = 'Stripping Ratio';
            const rawRatio = options.dbMetrics?.strippingRatio?.value;
            const ratio = document.createElement('span');
            ratio.className = 'production-stripping-ratio';
            ratio.textContent = rawRatio == null || !Number.isFinite(Number(rawRatio)) ? '—' : Number(rawRatio).toLocaleString('en-US', { maximumFractionDigits: 2 });
            ratio.title = `Google Sheets DB · ${options.periodLabel || options.period}`;
            ratioMetric.append(ratioLabel, ratio);
            metricRow.append(coalMetric, ratioMetric);
            values.prepend(metricRow);
        } else values.prepend(label);
        const comparison = options.periodComparison;
        const current = comparison?.currentRates?.[item.dataset.overviewCard];
        const previous = comparison?.previousRates?.[item.dataset.overviewCard];
        if (document.getElementById('overview-date-mode')?.value !== 'daily' && Number.isFinite(current) && Number.isFinite(previous)) {
            const change = current - previous;
            const delta = document.createElement('span');
            const state = change === 0 ? 'is-neutral' : change > 0 ? 'is-bad' : 'is-good';
            delta.className = `production-period-delta ${state}`;
            if (Math.abs(change) < 0.005) delta.textContent = '— No change';
            else {
                delta.append(document.createTextNode(`${change > 0 ? '▲' : '▼'} USD ${options.flowRate(Math.abs(change))}`));
                if (previous) {
                    const percent = document.createElement('span');
                    percent.className = `production-delta-percent ${state}`;
                    percent.textContent = ` (${(Math.abs(change / previous) * 100).toFixed(1)}%)`;
                    delta.append(percent);
                }
            }
            delta.title = `Cost per MT: USD ${options.flowRate(current)}; previous period: USD ${options.flowRate(previous)} / MT`;
            values.append(delta);
        }
        for (const [label, currentValue, previousValue, unit] of options.metricComparisons?.[item.dataset.overviewCard] || []) {
            const delta = comparisonMarkup(label, currentValue, previousValue, unit);
            if (delta) values.insertAdjacentHTML('beforeend', delta);
        }
    });
    panel.querySelector('.overview-flow-detail').setAttribute('aria-live', 'polite');
    map.insertAdjacentHTML('afterbegin', '<img class="production-landscape" src="/images/production-flow-map-v14.png" alt="Forested mainland fills the map. The pit connects to the BUA stockpile and Washing Plant by gravel haul roads. The lower river shows separate barge legs and the direct Mother Vessel route." width="1672" height="941"><div class="production-map-heading">Production flow <small>Illustrative geography · select a location for details</small></div>');
    const routes = document.createElement('div');
    routes.className = 'production-route-strip';
    map.querySelectorAll('.overview-route').forEach(route => routes.append(route));
    const portRoutes = document.createElement('section');
    portRoutes.className = 'production-port-routes';
    portRoutes.setAttribute('aria-label', 'Hauling to Port');
    portRoutes.innerHTML = '<strong class="production-port-heading">Hauling to Port</strong>';
    ['buaPort', 'wpPort'].forEach(key => portRoutes.append(routes.querySelector(`[data-overview-route="${key}"]`)));
    routes.append(portRoutes);
    const routeMetrics = {
        buaWp: ['haulingBuaWp'],
        buaPort: ['haulingBuaPort'],
        wpPort: ['haulingWpPort'],
    };
    const validatedRouteRate = (summary, routeKey, selectedPeriod, selectedMode, expectedVolume) => {
        const stats = routeRateStats(summary, routeKey, comparisonMonths(selectedPeriod, selectedMode));
        return stats.rate === null || expectedVolume == null || Math.abs(stats.volume - Number(expectedVolume)) >= 0.5 ? null : stats.rate;
    };
    for (const [key, [metricKey]] of Object.entries(routeMetrics)) {
        const route = routes.querySelector(`[data-overview-route="${key}"]`);
        const currentVolume = options.dbMetrics?.[metricKey]?.value;
        const previousVolume = options.previousDbMetrics?.[metricKey]?.value;
        const currentRate = validatedRouteRate(options.dbCostSummary, key, options.period, options.mode, currentVolume);
        const previousRate = options.previousPeriod
            ? validatedRouteRate(options.previousDbCostSummary, key, options.previousPeriod, options.mode, previousVolume)
            : null;
        const volumeDelta = comparisonMarkup('Route volume', currentVolume, previousVolume, 'MT');
        const rateDelta = comparisonMarkup('Route cost per MT', currentRate, previousRate, 'USD/MT');
        if (route && (volumeDelta || rateDelta)) {
            const metrics = document.createElement('div');
            metrics.className = 'production-route-comparisons';
            metrics.innerHTML = `${volumeDelta}${rateDelta}`;
            route.querySelector('summary')?.append(metrics);
        }
    }
    map.append(routes);
    map.insertAdjacentHTML('beforeend', '<svg class="production-shipping" viewBox="0 0 1672 941" aria-label="Three separated river routes: direct ship from BP Port to Mother Vessel, barge from BP Port to ISP, and barge from ISP to Mother Vessel"><defs><marker id="production-ship-arrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M0 0L10 5L0 10z" fill="#75e7ff"/></marker><marker id="production-barge-arrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M0 0L10 5L0 10z" fill="#ffd166"/></marker><marker id="production-isp-barge-arrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M0 0L10 5L0 10z" fill="#ff9bd5"/></marker></defs><path d="M430 854 C760 887 1200 862 1570 792" fill="none" stroke="#75e7ff" stroke-width="4" stroke-dasharray="12 9" marker-end="url(#production-ship-arrow)"/><path d="M465 818 C690 842 930 823 1160 790" fill="none" stroke="#ffd166" stroke-width="4" stroke-dasharray="9 8" marker-end="url(#production-barge-arrow)"/><path d="M1205 778 C1325 776 1450 758 1570 735" fill="none" stroke="#ff9bd5" stroke-width="4" stroke-dasharray="8 8" marker-end="url(#production-isp-barge-arrow)"/></svg>');
    for (const [key, id, label] of [['bat','transitPort','BAT Transit'],['isp','transitKunz','ISP Transit'],['direct','transitDirectPort','Direct Transit']]) {
        const stage = options.stages.find(entry => entry.id === id);
        const marker = document.createElement('details');
        marker.className = `production-transit-card ${id}`;
        marker.dataset.transitCard = key;
        const summary = document.createElement('summary');
        const title = document.createElement('span'); title.textContent = label;
        const value = document.createElement('small');
        const shippingSource = options.inventory?.shippingSource;
        if (document.getElementById('overview-date-mode')?.value === 'daily') {
            const date = document.getElementById('overview-date')?.value;
            const daily = shippingSource?.daily?.find(row => row.date === date);
            const metric = key === 'bat' ? 'bat' : key === 'isp' ? 'departIsp' : 'directDeparture';
            const dailyQty = daily?.reported?.[metric] ? daily[metric] : null;
            value.textContent = dailyQty == null ? 'Daily movement not reported' : `${options.qty(Number(dailyQty))} MT movement`;
        } else if (stage?.endingQtyMT != null && Number.isFinite(Number(stage.endingQtyMT)) && (
            key === 'bat'
                ? shippingSource?.reported?.bat || Number(shippingSource?.reportedDays?.bat || 0) > 0 || shippingSource?.reported?.arriveIsp || Number(shippingSource?.reportedDays?.arriveIsp || 0) > 0
                    : key === 'isp'
                    ? shippingSource?.reported?.departIsp || Number(shippingSource?.reportedDays?.departIsp || 0) > 0 || shippingSource?.reported?.ispTransitSalesMT
                    : shippingSource?.reported?.directDeparture || Number(shippingSource?.reportedDays?.directDeparture || 0) > 0
        )) {
            const closingQty = Number(stage.endingQtyMT);
            const rate = Number(stage.endingRateUSD);
            const rateLabel = closingQty !== 0 && Number.isFinite(rate) ? `USD ${options.flowRate(rate)}/MT` : 'USD —/MT';
            value.textContent = `Check source · ${options.qty(closingQty)} MT · ${rateLabel}`;
        } else value.textContent = 'Awaiting source data';
        summary.append(title, value);
        marker.append(summary);
        map.append(marker);
    }
    const shippingLegend = document.createElement('div');
    shippingLegend.className = 'production-shipping-legend';
    shippingLegend.innerHTML = '<span><i aria-hidden="true"></i>BP Port → Mother Vessel · Ship</span><span><i class="barge-key" aria-hidden="true"></i>BP Port → ISP · Barge</span><span><i class="isp-barge-key" aria-hidden="true"></i>ISP → Mother Vessel · Barge</span>';
    const placeMobileRoutes = () => {
        const mobile = matchMedia('(max-width: 760px)').matches;
        routes.classList.toggle('production-route-strip-mobile', mobile);
        if (mobile && routes.parentElement === map) map.after(routes);
        if (!mobile && routes.parentElement !== map) map.append(routes);
        if (mobile) routes.after(shippingLegend);
        else map.after(shippingLegend);
    };
    placeMobileRoutes();
    window.addEventListener('resize', placeMobileRoutes, { passive: true });
    attachMapPopover(panel, map, options);
}

function attachMapPopover(panel, map, options) {
    const popup = panel.querySelector('.overview-flow-detail');
    popup.hidden = false;
    popup.setAttribute('popover', 'manual');
    popup.setAttribute('role', 'dialog');
    popup.setAttribute('aria-label', 'Production details');
    popup.id = 'production-location-detail';
    popup.classList.add('production-detail-popover');
    let active = null, pinned = false, clickedItem = null, timer, listeners, revision = 0;
    let costsPromise;
    let matrixPromise;
    const matchingDetails = async item => {
        const { stages, qty, number, flowRate, period, mode, dailyData, dbMetrics, api } = options;
        const detailQty = options.detailQty || qty;
        const stock = id => stages.find(stage => stage.id === id);
        const mt = value => value == null ? '—' : `${detailQty(value)} MT`;
        const detailMonths = comparisonMonths(period, mode);
        const summaryAmount = row => {
            if (!row) return null;
            const value = row.sourceAmount ?? row.amount ?? (mode === 'ytd'
                ? detailMonths.reduce((sum, month) => sum + Number(row.sourceMonths?.[month] ?? row.months?.[month] ?? 0), 0)
                : row.sourceMonths?.[period] ?? row.months?.[period]);
            return value == null || !Number.isFinite(Number(value)) ? null : Number(value);
        };
        if (item.dataset.transitCard) {
            const key = item.dataset.transitCard;
            const config = {
                bat: { title:'BAT Transit', stageId:'transitPort', inbound:'bat', outbound:'arriveIsp', adjustment:'BAT adjustment' },
                isp: { title:'ISP Transit', stageId:'transitKunz', inbound:'departIsp', adjustment:'ISP transit adjustment' },
                direct: { title:'Direct Transit', stageId:'transitDirectPort', inbound:'directDeparture', adjustment:'Direct transit adjustment' },
            }[key];
            if (!config) return null;
            const source = options.inventory?.shippingSource;
            const stage = stock(config.stageId);
            const raw = source || {};
            const coverageComplete = mode !== 'ytd' || (raw.from && raw.from <= `${period.slice(0, 4)}-01-01`);
            const has = field => raw.reported?.[field] === true && Number.isFinite(Number(raw[field]));
            const showQty = value => value == null || !Number.isFinite(Number(value)) ? 'Not reported' : `${detailQty(Number(value))} MT`;
            const sourceQty = field => {
                if (!Number.isFinite(Number(raw[field])) || raw[field] == null) return 'Not reported';
                if (has(field)) return showQty(raw[field]);
                return Number(raw.reportedDays?.[field] || 0) > 0 ? `Partial · ${showQty(raw[field])}` : 'Not reported';
            };
            const adjustments = (stage?.rows || []).filter(row => row.type === 'adjustment' || row.source === 'manual_input');
            const adjustmentQty = adjustments.length
                ? adjustments.reduce((sum, row) => sum + (Number.isFinite(Number(row.qtyMT)) ? Number(row.qtyMT) : 0), 0)
                : 0;
            const adjustmentReported = adjustments.length > 0;
            const closing = Number.isFinite(Number(stage?.endingQtyMT)) ? Number(stage.endingQtyMT) : null;
            const opening = Number.isFinite(Number(stage?.beginningQtyMT)) ? Number(stage.beginningQtyMT) : null;
            const routeSales = key === 'isp' ? raw.ispTransitSalesMT : key === 'direct' ? raw.directTransitSalesMT : 0;
            const routeSalesAvailable = key === 'bat' || (key === 'isp' && raw.reported?.ispTransitSalesMT === true) || (key === 'direct' && raw.reported?.directTransitSalesMT === true);
            const movementIn = key === 'bat' ? raw.bat : key === 'isp' ? raw.departIsp : raw.directDeparture;
            const movementInAvailable = key === 'bat' ? has('bat') : key === 'isp' ? has('departIsp') : has('directDeparture');
            const movementOut = key === 'bat' ? raw.arriveIsp : routeSales;
            const movementOutAvailable = key === 'bat' ? has('arriveIsp') : routeSalesAvailable;
            const expectedClosing = coverageComplete && opening !== null && movementInAvailable && movementOutAvailable
                ? opening + Number(movementIn) - Number(movementOut) + adjustmentQty
                : null;
            const discrepancy = expectedClosing !== null && closing !== null ? closing - expectedClosing : null;
            const reconciled = discrepancy !== null && Math.abs(discrepancy) <= 0.05;
            const controlRows = [];
            const movementRows = [];
            const dailyMode = document.getElementById('overview-date-mode')?.value === 'daily';
            if (dailyMode) {
                const selectedDate = document.getElementById('overview-date')?.value;
                const daily = (raw.daily || []).find(row => row.date === selectedDate);
                const dailyValue = field => daily?.reported?.[field] && Number.isFinite(Number(daily[field])) ? Number(daily[field]) : null;
                const dailyFields = key === 'bat'
                    ? [['Sent to BAT (BB)','bat'],['Loaded ISP (BC)','arriveIsp'],['Barging Port control (BA)','departPort']]
                    : key === 'isp'
                        ? [['Barging ISP (BD)','departIsp'],['BE closing balance control','ispTransit'],['Total Sales (BG; route allocation unavailable)','sales']]
                        : [['Direct dispatch (BA − BB)','directDeparture'],['Barging Port control (BA)','departPort'],['Sent to BAT control (BB)','bat']];
                dailyFields.forEach(([label, field]) => movementRows.push([label, showQty(dailyValue(field))]));
                const dateLabel = selectedDate ? new Date(`${selectedDate}T00:00:00`).toLocaleDateString('en-GB', {day:'2-digit',month:'short',year:'numeric'}) : 'selected date';
                return {
                    title:`${config.title} — Daily movement`,
                    sections:[{title:dateLabel,rows:movementRows}],
                    note:'Daily view shows only movements reported for the selected date. The daily opening and closing transit balance are not available from this source; no daily balance is inferred.'+
                        (daily ? '' : ' No movement row was synced for this date.'),
                };
            }
            const periodLabel = mode === 'ytd' ? `YTD through ${period}` : period;
            if (key === 'bat') {
                controlRows.push(['Barging Port control (BA)', sourceQty('departPort')]);
                movementRows.push(['Opening balance', showQty(opening)]);
                movementRows.push(['Sent to BAT (BB)', sourceQty('bat')]);
                movementRows.push(['Loaded ISP (BC)', sourceQty('arriveIsp')]);
            } else if (key === 'isp') {
                movementRows.push(['Opening balance', showQty(opening)]);
                movementRows.push(['Barging ISP (BD)', sourceQty('departIsp')]);
                movementRows.push(['BE closing balance control (not added again)', sourceQty('ispTransit')]);
                movementRows.push(['Sales charged to ISP transit', showQty(routeSalesAvailable ? routeSales : null)]);
                controlRows.push(['Total Sales (BG; not route-allocated)', sourceQty('sales')]);
            } else {
                movementRows.push(['Opening balance', showQty(opening)]);
                movementRows.push(['Direct dispatch (BA − BB; BF fallback when BB is unavailable)', sourceQty('directDeparture')]);
                movementRows.push(['Sales charged to Direct Transit', showQty(routeSalesAvailable ? routeSales : null)]);
                controlRows.push(['Barging Port total departures (BA)', sourceQty('departPort')]);
                controlRows.push(['Sent to BAT (BB)', sourceQty('bat')]);
                controlRows.push(['Total Sales (BG; not route-allocated)', sourceQty('sales')]);
                controlRows.push(['Direct transit closing control (BF)', sourceQty('direct')]);
            }
            if (adjustmentReported) adjustments.forEach(row => movementRows.push([row.label || config.adjustment, showQty(row.qtyMT)]));
            else movementRows.push([config.adjustment, '0 MT · no recorded adjustment rows']);
            const formula = key === 'bat'
                ? 'Opening + BB − BC + adjustments'
                : key === 'isp'
                    ? 'Opening + BD − ISP-routed sales + adjustments (BE is a closing balance control, not an added movement)'
                    : 'Opening + (BA − BB; BF fallback if BB is unavailable) − direct-routed sales + adjustments';
            movementRows.push(['Closing from documented formula', showQty(expectedClosing)]);
            movementRows.push(['Inventory roll-forward closing', showQty(closing)]);
            if (discrepancy !== null) movementRows.push(['Difference (roll-forward − documented formula)', showQty(discrepancy)]);
            const status = reconciled ? 'Reconciled' : expectedClosing === null ? 'Awaiting source reconciliation' : 'Needs reconciliation';
            const requiredMovementFields = key === 'bat' ? ['bat','arriveIsp'] : key === 'isp' ? ['departIsp'] : ['directDeparture'];
            const partialMovement = requiredMovementFields.some(field => Number(raw.reportedDays?.[field] || 0) > 0 && !raw.reported?.[field]);
            const sourceNote = mode === 'ytd' && !coverageComplete
                ? `Transit movement source coverage starts ${raw.from || 'after the beginning of the year'}; a full YTD closing cannot be calculated from the available source range.`
                : partialMovement
                    ? 'Some required movement values are partial across reported source days; incomplete movements are not treated as a verified closing.'
                : key === 'isp' && !routeSalesAvailable
                ? 'Sales BG is only available as a total; the source does not identify the portion charged to ISP Transit.'
                    : key === 'isp'
                        ? 'ISP-routed sales are read from the synchronized WA inventory movement; total Sales BG is shown separately because it is not route-attributed in the movement table.'
                    : key === 'direct' && !routeSalesAvailable
                    ? 'The synced movement source does not provide route-attributed Direct Transit sales.'
                    : key === 'bat' && has('departPort') && has('bat') && Math.abs(Number(raw.departPort) - Number(raw.bat)) > 0.05
                    ? 'BA and BB differ. BA is the total BP Port departure control; BAT uses BB and the direct route uses BA minus BB.'
                        : 'Movement values are from synced Google Sheets Produksi; inventory balance and rate are from the selected report inventory response.';
            return {
                title:`${config.title} — ${status}`,
                sections:[
                    {title:`${periodLabel} · ${formula}`,rows:movementRows},
                    ...(controlRows.length ? [{title:'Control figures',rows:controlRows}] : []),
                ],
                note:`Source status: ${status}. ${sourceNote} ${options.inventory?.shippingApplied ? 'The existing inventory roll-forward applied its current movement logic.' : 'The existing inventory roll-forward did not apply the shipping movements.'} USD/MT: ${stage?.endingRateUSD != null && Number.isFinite(Number(stage.endingRateUSD)) && closing !== null ? `USD ${flowRate(Number(stage.endingRateUSD))} / MT from the inventory response.` : 'not available.'}`,
            };
        }
        const ledgerRows = stageIds => stageIds.flatMap(id => {
            const stage = stock(id);
            return (stage?.rows || []).map(row => [
                stage.name || id, row.label,
                row.qtyMT == null ? '—' : mt(Number(row.qtyMT)),
                row.valueUSD == null ? '—' : `USD ${number(Number(row.valueUSD))}`,
                row.rateUSD == null ? '—' : `USD ${flowRate(Number(row.rateUSD))} / MT`,
                row.source === 'manual_input' ? 'Manual input' : row.source || (row.type === 'opening' ? 'Opening balance' : '—'),
            ]);
        });
        const locationLedger = async (title, stageIds, cardName, note) => {
            costsPromise ||= api(`/api/db-cost-summary?period=${period}&mode=${mode}`).catch(error => { costsPromise = null; throw error; });
            matrixPromise ||= api(`/api/cost-matrix?period=${period}&mode=${mode}&report=internal`).catch(error => { matrixPromise = null; throw error; });
            const [costSummary, matrix] = await Promise.all([costsPromise, matrixPromise]);
            const months = mode === 'ytd' ? Array.from({length:Number(period.slice(5))}, (_, index) => `${period.slice(0,4)}-${String(index+1).padStart(2,'0')}`) : [period];
            const activity = name => (costSummary.rows || []).find(row => row.entity === 'BP' && row.activity === name);
            const glAmount = row => row ? Number(row.glAmount ?? (mode === 'ytd' ? months.reduce((sum, month) => sum + Number(row.glMonths?.[month] || 0), 0) : row.glMonths?.[period] ?? 0)) : null;
            const allocationsByPeriod = new Map((costSummary.overheadAllocations || []).map(row => [row.period, row]));
            const allocationAmount = field => {
                const values = months.map(month => allocationsByPeriod.get(month)?.[field]);
                return values.length && values.every(value => value !== null && value !== undefined && Number.isFinite(Number(value)))
                    ? values.reduce((sum, value) => sum + Number(value), 0) : null;
            };
            const costRows = [];
            const addCost = (label, amount, source) => { if (amount !== null && Number.isFinite(amount)) costRows.push([cardName, label, '—', `USD ${number(amount)}`, '—', source]); };
            const addAllocation = (location, field) => {
                const amount = allocationAmount(field);
                if (amount === null) costRows.push([cardName, `Allocated JKT & PC / ISP Rent · ${location}`, '—', '—', '—', 'No synced allocation for selected period']);
                else addCost(`Allocated JKT & PC / ISP Rent · ${location}`, amount, 'Google Sheets · WA COGP-COGS');
            };
            const grand = matrix.grandTotal || {};
            const overhead = activity('Overhead BUA'), pool = activity('OVH JKT & PC'), rent = activity('ISP Rent');
            if (cardName === 'Coal Mining') {
                addCost('Mining COGP', Number(grand.costMining || 0), 'D365 GL · Costing to Mining');
                addCost('Direct Overhead BUA · synchronized sheet source', summaryAmount(overhead), 'Google Sheets · DB Cost Summary');
                addCost('Overhead BUA · D365 GL mapped value', glAmount(overhead), 'D365 GL · Valuation to Mining');
                addCost('JKT & PC overhead pool · not allocated by location', summaryAmount(pool), 'Google Sheets · DB Cost Summary');
                addCost('ISP Rent pool · not allocated by location', summaryAmount(rent), 'Google Sheets · DB Cost Summary');
                addAllocation('BUA', 'allocatedBuaUSD');
            } else if (cardName === 'Stockpile BUA') {
                addCost('Mining COGP added to BUA stock', Number(grand.costMining || 0), 'D365 GL · Costing to Mining');
                addCost('Direct Overhead BUA · synchronized sheet source', summaryAmount(overhead), 'Google Sheets · DB Cost Summary · shown separately from stock valuation');
                addAllocation('BUA', 'allocatedBuaUSD');
            } else if (cardName === 'Washing Plant') {
                addCost('Coal Hauling BUA to WP', Number(grand.costHaulingBUAToWP || 0), 'D365 GL · route allocation');
                addCost('Washing Plant COGP', Number(grand.costWP || 0), 'D365 GL · Costing to Washing Plant');
                addCost('Washplant · synchronized sheet source', summaryAmount(activity('Washplant')), 'Google Sheets · DB Cost Summary');
                addCost('Washplant · D365 GL valuation addition', glAmount(activity('Washplant')), 'D365 GL · Valuation to Washing Plant');
                addAllocation('Washing Plant', 'allocatedWashUSD');
            } else if (cardName === 'BP Port') {
                addCost('Coal Hauling BUA to Port', Number(grand.costHaulingBUAToPort || 0), 'D365 GL · route allocation');
                addCost('Coal Hauling WP to Port', Number(grand.costHaulingWPToPort || 0), 'D365 GL · route allocation');
                addCost('BP PORT COGP', Number(grand.costPort || 0), 'D365 GL · Costing to BP PORT');
                addCost('Loading BLC · synchronized sheet source', summaryAmount(activity('Loading BLC')), 'Google Sheets · DB Cost Summary');
                addCost('Loading BLC · D365 GL valuation addition', glAmount(activity('Loading BLC')), 'D365 GL · Valuation to BP PORT');
                addAllocation('BP Port', 'allocatedPortUSD');
            } else if (cardName === 'ISP') {
                addCost('ISP Rent · synchronized sheet source', summaryAmount(rent), 'Google Sheets · DB Cost Summary');
                addCost('Transhipment BP Port to ISP', summaryAmount(activity('Transhipmet BP Port To ISP')), 'Google Sheets · DB Cost Summary');
                addCost('Transhipment ISP to Taboneo', summaryAmount(activity('Transhipmet ISP to Taboneo')), 'Google Sheets · DB Cost Summary');
                addAllocation('ISP', 'allocatedIspUSD');
            }
            return {
                title, columns:['Stage','Movement / cost detail','Quantity','Amount','Rate','Source'],
                tableRows:[...costRows, ...ledgerRows(stageIds)],
                note:`${note} Cost allocation is shown from the 8000 D365 GL and synchronized Google Sheets. The JKT & PC / ISP Rent pool is shown as source data; 8000 has no synced per-location allocation, so the pool is not presented as an allocated location amount. Inventory roll-forward rows remain the basis for stock quantities and moving-average values.`,
            };
        };
        if (item.dataset.overviewCard === 'Coal Mining') {
            if (document.getElementById('overview-date-mode')?.value === 'daily') return { title:'Coal Mining — Activity details', rows:[], note:'Daily activity cost breakdown is unavailable; select MTD or YTD to view synchronized DB costs.' };
            const labels = ['OB Removal include blasting','OB removal freedig','OB Overdistance','Topsoil','Mud','Coal Getting + Hauling 1km','Coal Hauling Overdistance'];
            const metricKeys = { 'OB Removal include blasting':'blasting','OB removal freedig':'freedig','Topsoil':'topsoil','Mud':'mud','Coal Getting + Hauling 1km':'coalGetting','Coal Hauling Overdistance':'coalGetting' };
            const sourceRows = dailyData.miningBreakdown || [];
            const periods = mode === 'ytd' ? Array.from({length:Number(period.slice(5))}, (_, index) => `${period.slice(0,4)}-${String(index+1).padStart(2,'0')}`) : [period];
            const internalDetail = options.reportType === 'internal';
            const detailPeriods = internalDetail ? [period] : periods;
            let metrics = dbMetrics || {};
            if (internalDetail && mode === 'ytd') {
                const monthlyProduction = await api(`/api/production-summary?period=${period}&mode=mtd`);
                metrics = monthlyProduction.dbMetrics || {};
            }
            const metric = key => metrics[key]?.value == null ? null : Number(metrics[key].value);
            const tableRows = labels.map(label => {
                const qtyValue = label === 'OB Overdistance'
                    ? [metric('blasting'), metric('freedig')].every(value => value != null) ? metric('blasting') + metric('freedig') : null
                    : metricKeys[label] ? metric(metricKeys[label]) : null;
                const sourceAmount = (section) => {
                    const matching = sourceRows.filter(row => row.label.toLowerCase() === label.toLowerCase() && row.section === section && row.entity === 'HRS');
                    const values = detailPeriods.map(month => matching.find(row => row.period === month)?.amount_usd);
                    return matching.length && values.every(value => value != null && Number.isFinite(Number(value))) ? values.reduce((sum, value) => sum + Number(value), 0) : null;
                };
                const operation = sourceAmount('operation');
                const fuel = sourceAmount('fuel');
                const total = operation == null || fuel == null ? null : operation + fuel;
                return [label, qtyValue == null ? '—' : `${detailQty(qtyValue)} ${['OB Removal include blasting','OB removal freedig','OB Overdistance','Topsoil','Mud'].includes(label) ? 'Bcm' : 'MT'}`, operation == null ? '—' : `USD ${number(operation)}`, fuel == null ? '—' : `USD ${number(fuel)}`, total == null ? '—' : `USD ${number(total)}`, total == null || !metric('coalGetting') ? '—' : `USD ${flowRate(total / metric('coalGetting'))} / MT`];
            });
            if (options.reportType === 'internal') {
                costsPromise ||= api(`/api/db-cost-summary?period=${period}&mode=${mode}`).catch(error => { costsPromise = null; throw error; });
                const summary = await costsPromise;
                const overheadRow = (summary.rows || []).find(row => row.entity === 'BP' && row.activity === 'Overhead BUA');
                const directOverhead = summaryAmount(overheadRow);
                const allocationRows = new Map((summary.overheadAllocations || []).map(row => [row.period, row]));
                const allocationStage = options.inventory?.stages?.find(stage => stage.id === 'bua');
                const stageAllocations = (allocationStage?.rows || []).filter(row => row.source === 'Internal allocation' && row.type === 'cost' && row.valueUSD != null);
                const stageAllocationTotal = stageAllocations.length
                    ? stageAllocations.reduce((sum, row) => sum + Number(row.valueUSD), 0)
                    : null;
                const allocationValues = detailMonths.map(month => allocationRows.get(month)?.allocatedBuaUSD);
                const allocation = stageAllocationTotal !== null
                    ? stageAllocationTotal
                    : allocationValues.length && allocationValues.every(value => value !== null && value !== undefined && Number.isFinite(Number(value)))
                        ? allocationValues.reduce((sum, value) => sum + Number(value), 0)
                        : null;
                const coalGetting = metric('coalGetting');
                const costRate = amount => amount !== null && amount !== undefined && Number.isFinite(Number(amount)) && coalGetting > 0
                    ? `USD ${flowRate(Number(amount) / coalGetting)} / MT coal`
                    : '—';
                tableRows.push(['Direct Overhead BUA', '—', '—', '—', directOverhead === null ? '—' : `USD ${number(directOverhead)}`, directOverhead === null ? '—' : `${costRate(directOverhead)} · Google Sheets DB`]);
                tableRows.push([
                    'Allocated JKT & PC / ISP Rent', '—', '—', '—', allocation === null ? '—' : `USD ${number(allocation)}`,
                    allocation === null ? '—' : `${costRate(allocation)} · WA COGP-COGS`,
                ]);
            }
            const basisNote = options.reportType === 'internal'
                ? 'Seven DB activity rows, Direct Overhead BUA, and allocated JKT & PC / ISP Rent follow localhost:3000 Internal detail.'
                : 'Seven DB activity rows follow localhost:3000 External detail.';
            return { title:'Coal Mining — Activity details', columns:['Activity','Quantity','Operation cost','Fuel cost','Total cost','Cost / MT · Source'], tableRows, note:`${basisNote} Quantities and activity costs use synchronized Google Sheets DB data for ${mode.toUpperCase()} ${period}. Overhead allocation is shown only in Internal mode; it is not added to inventory valuation.` };
        }
        if (item.dataset.overviewCard === 'Stockpile BUA') return locationLedger('Stockpile BUA — Movement & cost detail', ['bua','transitBuaWp','transitBuaPort'], 'Stockpile BUA', `Opening, receipts, costs, available balance, route loading, adjustments and closing are from the 8000 inventory roll-forward for ${period}. Route transit is shown as its own stage.`);
        if (['Washing Plant', 'BP Port', 'ISP'].includes(item.dataset.overviewCard)) {
            if (options.reportType !== 'internal') return null;
            const location = item.dataset.overviewCard;
            const breakdown = internalStageBreakdown(options.inventory, location, period, mode);
            if (!breakdown) {
                const stageIds = location === 'Washing Plant' ? ['nonWash', 'washed', 'highAsh'] : location === 'BP Port' ? ['port', 'transitPort'] : ['kunz', 'transitKunz'];
                const tableRows = stageIds.flatMap(id => {
                    const stage = options.inventory?.stages?.find(entry => entry.id === id);
                    const sourceRows = stage?.rows || [];
                    const periodRows = sourceRows.filter(row => String(row.label || '').startsWith(`${period} — `));
                    const rows = mode === 'ytd' && periodRows.length ? periodRows : sourceRows;
                    return rows.map(row => [
                        stage.name || id, row.label,
                        row.qtyMT == null ? '—' : `${detailQty(Number(row.qtyMT))} MT`,
                        row.valueUSD == null ? '—' : `USD ${number(Number(row.valueUSD))}`,
                        row.rateUSD == null ? '—' : `USD ${flowRate(Number(row.rateUSD))} / MT`,
                        row.source || row.type || 'Google Sheets · WA COGP-COGS',
                    ]);
                });
                return {
                    title: `${location} — ${options.reportType === 'internal' ? 'WA COGP-COGS' : 'Inventory'} Movement & Cost`,
                    columns: ['Location', 'Movement / cost detail', 'Quantity', 'Amount', 'Rate', 'Source'],
                    tableRows,
                    note: `Synchronized inventory roll-forward, ${options.periodLabel || period}. Showing available movement and cost rows; a separate activity-level breakdown is not present for every source row.`,
                };
            }
            const rows = breakdown.items.map(entry => [
                entry.label,
                `${entry.qty === null ? '—' : qty(entry.qty)} · ${entry.amount === null ? '—' : `USD ${number(entry.amount)} · ${breakdown.qty ? `USD ${flowRate(entry.amount / breakdown.qty)} / MT available` : '—'}`}`,
            ]);
            if (breakdown.missingActivities.length) rows.push(['Missing DB activity rows', breakdown.missingActivities.join(', ')]);
            rows.push(['Total available / WA COGP', `${qty(breakdown.qty)} · USD ${number(breakdown.total)} · ${breakdown.rate === null ? '—' : `USD ${flowRate(breakdown.rate)} / MT`}`]);
            const sections = [{ title: '', rows }];
            if (location === 'Washing Plant') {
                const data = options.inventory?.internalWPOperational || {};
                const months = Object.entries(data).filter(([month]) => month >= (options.inventory?.rangeStart || period) && month <= (options.inventory?.periodKey || period));
                const value = key => months.length && months.every(([, entry]) => Number.isFinite(entry[key]))
                    ? qty(months.reduce((sum, [, entry]) => sum + entry[key], 0)) : '—';
                sections.push({ title: 'Washing Plant — Operational Movements', rows: [
                    ['Raw coal received from BUA', value('fromBuaMT')],
                    ['Feed to washing', value('feedMT')],
                    ['Clean coal produced', value('cleanCoalMT')],
                    ['Reject / High Ash', value('rejectMT')],
                    ['Transfer to Port', value('toPortMT')],
                    ['Combined WP closing', options.washStock ? `${qty(options.washStock.qty)} · ${options.washStock.rate == null ? '—' : `USD ${flowRate(options.washStock.rate)} / MT`}` : '—'],
                ], note:'Combined WP closing is the sum of raw, clean coal, and reject closing balances from Inventory Valuation. WA COGP-COGS supplies operating movements; its available quantity is shown separately above.' });
            }
            return {
                title: `${location} — WA Cost Breakdown`,
                sections,
                note: `WA COGP-COGS, ${options.periodLabel || period}. USD/MT uses the available stock quantity. YTD view shows the selected month’s inventory position.`,
            };
        }
        const route = { buaWp: ['5000407','Coal Hauling ROM BUA to WP'], wpPort: ['5000408','Coal Hauling WP to Port'], buaPort: ['5000409','Coal Hauling ROM BUA to Port'] }[item.dataset.overviewRoute];
        if (!route) return null;
        const title = `${item.querySelector('summary span').textContent} — Cost by Entity`;
        if (document.getElementById('overview-date-mode')?.value === 'daily') return {title, rows: [], note: 'Daily entity costs are unavailable; DB provides monthly costs.'};
        costsPromise ||= api(`/api/db-cost-summary?period=${period}&mode=${mode}`).catch(error => { costsPromise = null; throw error; });
        const costs = await costsPromise;
        const months = mode === 'ytd' ? Array.from({length:Number(period.slice(5))}, (_, index) => `${period.slice(0,4)}-${String(index+1).padStart(2,'0')}`) : [period];
        const rows = ['HRS','BP','SMA'].map(entity => {
            const current = routeRateStats(costs, item.dataset.overviewRoute, months, entity);
            return [entity, current.volume === null ? '—' : `${mt(current.volume)} · USD ${flowRate(current.rate)} / MT`];
        });
        return {title, rows, note: `Google Sheets DB Summary cost; hauling volume prefers Production sheet details and falls back to DB entity volume · ${mode.toUpperCase()} · USD/MT = loading + hauling cost ÷ hauling volume.`};
    };
    const close = () => {
        clearTimeout(timer);
        if (popup.classList.contains('is-mobile-open')) {
            popup.classList.remove('is-mobile-open');
            popup.hidden = true;
            popup.scrollTop = 0;
            listeners?.abort();
            if (active) { active.open = false; active.querySelector('summary').setAttribute('aria-expanded', 'false'); }
            active = null; pinned = false; clickedItem = null;
            return;
        }
        if (popup.matches(':popover-open')) popup.hidePopover();
    };
    const position = () => {
        if (!active?.isConnected) { close(); return; }
        if (matchMedia('(max-width: 760px)').matches) {
            if (popup.matches(':popover-open')) popup.hidePopover();
            popup.hidden = false;
            popup.classList.add('is-mobile-open');
            popup.style.left = '';
            popup.style.top = '';
            return;
        }
        if (popup.classList.contains('is-mobile-open')) {
            popup.classList.remove('is-mobile-open');
            popup.hidden = false;
            if (!popup.matches(':popover-open')) popup.showPopover();
        }
        const anchor = active.querySelector('summary').getBoundingClientRect();
        const box = popup.getBoundingClientRect();
        const left = Math.max(12, Math.min(anchor.left + anchor.width / 2 - box.width / 2, innerWidth - box.width - 12));
        const below = anchor.bottom + 10;
        const top = below + box.height <= innerHeight - 12 ? below : Math.max(12, anchor.top - box.height - 10);
        popup.style.left = `${left}px`;
        popup.style.top = `${top}px`;
    };
    const show = (item, pin = false) => {
        clearTimeout(timer);
        if (pinned && !pin) return;
        if (active && active !== item) { active.open = false; active.querySelector('summary').setAttribute('aria-expanded', 'false'); }
        active = item; pinned = pin; item.open = true;
        const summary = item.querySelector('summary');
        summary.setAttribute('aria-expanded', 'true');
        popup.hidden = false;
        popup.scrollTop = 0;
        if (matchMedia('(max-width: 760px)').matches) popup.classList.add('is-mobile-open');
        else popup.classList.remove('is-mobile-open');
        popup.replaceChildren();
        const heading = document.createElement('strong');
        heading.textContent = `${summary.querySelector('span')?.textContent || 'Production'} — Details`;
        const dismiss = document.createElement('button');
        dismiss.type = 'button'; dismiss.className = 'production-detail-close'; dismiss.textContent = '×';
        dismiss.setAttribute('aria-label', 'Close production details');
        dismiss.addEventListener('click', () => { close(); summary.focus(); });
        const content = document.createElement('div');
        const source = item.querySelector(':scope > div, :scope > p');
        if (source) content.append(...Array.from(source.childNodes, node => node.cloneNode(true)));
        const loading = document.createElement('div');
        loading.className = 'production-detail-loading';
        loading.setAttribute('role', 'status');
        loading.innerHTML = '<span>Loading details…</span><span class="production-detail-progress" role="progressbar" aria-label="Loading details"><i></i></span>';
        content.append(loading);
        popup.append(heading, dismiss, content);
        const currentRevision = ++revision;
        matchingDetails(item).then(result => {
            if (active !== item || revision !== currentRevision) return;
            if (!result) { loading.remove(); position(); return; }
            heading.textContent = result.title;
            content.replaceChildren();
            if (result.sections) {
                result.sections.forEach(section => {
                    if (section.title) {
                        const label = document.createElement('strong');
                        label.className = 'production-detail-section-title';
                        label.textContent = section.title;
                        content.append(label);
                    }
                    section.rows.forEach(([name, value]) => {
                        const line = document.createElement('div'); line.className = 'overview-detail-line';
                        const label = document.createElement('span'); label.textContent = name;
                        const amount = document.createElement('strong'); amount.textContent = value;
                        line.append(label, amount); content.append(line);
                    });
                    if (section.note) { const note = document.createElement('small'); note.textContent = section.note; content.append(note); }
                });
            } else if (result.columns && result.tableRows) {
                const wrapper = document.createElement('div'); wrapper.className = 'production-detail-table-wrap';
                const table = document.createElement('table'); table.className = 'production-detail-table';
                const thead = document.createElement('thead'), headerRow = document.createElement('tr');
                result.columns.forEach(value => { const th = document.createElement('th'); th.textContent = value; headerRow.append(th); });
                thead.append(headerRow); table.append(thead);
                const tbody = document.createElement('tbody');
                result.tableRows.forEach(values => { const row = document.createElement('tr'); values.forEach(value => { const cell = document.createElement('td'); cell.textContent = value; row.append(cell); }); tbody.append(row); });
                table.append(tbody); wrapper.append(table); content.append(wrapper);
            } else result.rows.forEach(([name, value]) => {
                const line = document.createElement('div'); line.className = 'overview-detail-line';
                const label = document.createElement('span'); label.textContent = name;
                const amount = document.createElement('strong'); amount.textContent = value;
                line.append(label, amount); content.append(line);
            });
            const note = document.createElement('small'); note.textContent = result.note; content.append(note); position();
        }).catch(() => { if (active === item && revision === currentRevision) content.textContent = 'DB data unavailable. Please sync production data.'; });
        if (!matchMedia('(max-width: 760px)').matches && !popup.matches(':popover-open')) popup.showPopover();
        position();
        listeners?.abort(); listeners = new AbortController();
        document.addEventListener('pointerdown', event => {
            if (active && !popup.contains(event.target) && !active.contains(event.target)) close();
        }, { signal: listeners.signal, capture: true });
        window.addEventListener('resize', position, { signal: listeners.signal });
        window.addEventListener('scroll', position, { capture: true, signal: listeners.signal });
    };
    const deferClose = () => { if (!pinned) timer = setTimeout(close, 180); };
    popup.addEventListener('pointerenter', () => clearTimeout(timer));
    popup.addEventListener('pointerleave', deferClose);
    popup.addEventListener('toggle', event => {
        if (event.newState === 'closed') {
            if (popup.classList.contains('is-mobile-open')) return;
            listeners?.abort(); clearTimeout(timer);
            if (active) { active.open = false; active.querySelector('summary').setAttribute('aria-expanded', 'false'); }
            active = null; pinned = false; clickedItem = null;
        }
    });
    map.querySelectorAll('details').forEach(item => {
        const summary = item.querySelector('summary');
        summary.setAttribute('aria-controls', popup.id);
        summary.setAttribute('aria-expanded', 'false');
        summary.addEventListener('click', event => {
            event.preventDefault();
            if (clickedItem === item) { close(); return; }
            clickedItem = item;
            show(item, true);
        });
        summary.addEventListener('pointerenter', event => { if (event.pointerType === 'mouse') show(item); });
        summary.addEventListener('pointerleave', deferClose);
    });
}
