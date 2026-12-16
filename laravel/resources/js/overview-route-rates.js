const ROUTES = {
    buaWp: {
        hauling: 'Coal Hauling ROM BUA to WP',
        loading: 'Coal Loading at ROM to WP',
    },
    buaPort: {
        hauling: 'Coal Hauling ROM BUA to Port',
        loading: 'Coal Loading at ROM to Port',
    },
    wpPort: {
        hauling: 'Coal Hauling WP to Port',
        loading: 'Coal Loading at WP to Port',
    },
};

/** Route cost follows the 3000 rule: loading + hauling cost / hauling volume. */
export function routeRateStats(summary, routeKey, months, selectedEntity = null) {
    const route = ROUTES[routeKey];
    if (!route) return { rate: null, cost: null, volume: null, note: 'Unknown route.' };

    const entities = selectedEntity ? [selectedEntity] : ['HRS', 'BP', 'SMA'];
    const rows = summary?.rows || [];
    const volumeRows = summary?.entityVolumes || [];
    let totalCost = 0;
    let totalVolume = 0;

    for (const month of months) for (const entity of entities) {
        const activities = [route.hauling, route.loading];
        const matching = rows.filter(row => activities.includes(row.activity) && row.entity === entity);
        const volumes = volumeRows.filter(row => row.activity === route.hauling && row.entity === entity);
        if (volumes.length > 1) return { rate: null, cost: null, volume: null, note: `${entity} has duplicate volume rows in ${month}.` };

        const volumeValue = volumes[0]?.months?.[month];
        const costs = matching.map(row => row.months?.[month]);
        const knownCost = costs.filter(Number.isFinite).reduce((sum, value) => sum + value, 0);
        if (volumeValue == null) {
            if (Math.abs(knownCost) > 1e-8) {
                return { rate: null, cost: null, volume: null, note: `${entity} has route cost without hauling volume in ${month}.` };
            }
            continue;
        }

        if (!Number.isFinite(volumeValue) || volumeValue < 0) return { rate: null, cost: null, volume: null, note: `${entity} has an invalid hauling volume in ${month}.` };
        const volume = volumeValue;
        if (volume === 0) {
            if (Math.abs(knownCost) > 1e-8) return { rate: null, cost: null, volume: null, note: `${entity} has route cost but zero hauling volume in ${month}.` };
            continue;
        }
        if (!matching.length || !costs.every(Number.isFinite)) return { rate: null, cost: null, volume: null, note: `${entity} has incomplete loading or hauling cost in ${month}.` };
        totalCost += knownCost;
        totalVolume += volume;
    }

    if (!(totalVolume > 0)) return { rate: null, cost: null, volume: null, note: 'No complete positive hauling volume is available.' };
    return {
        rate: totalCost / totalVolume,
        cost: totalCost,
        volume: totalVolume,
        note: `Loading + hauling cost USD ${totalCost.toLocaleString('en-US', { maximumFractionDigits: 2 })} ÷ hauling volume ${totalVolume.toLocaleString('en-US', { maximumFractionDigits: 2 })} MT.`,
    };
}

