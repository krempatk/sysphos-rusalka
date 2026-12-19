// www/js/MapManager.js

const IDW_CONFIG = {
    gridCols: 300, //rozlíšení interpolačního gridu (sloupce)
    gridRows: 300, //rozlíšení interpolačního gridu (řádky)
    power: 2, // mocnitel IDW (2 = standardní)
    neighbors: 12, //počet nejbližších sousedů pro IDW
    tresholds: 20, // počet konturových pásem
};

class MapManager {
    constructor(mapContainerId, config) {
        this.mapContainerId = mapContainerId;
        this.config = config;
        this.map = null;
        this.wmsLayers = config.wmsLayers || {};
        this.apiGeoJsonProxyUrl = config.apiGeoJsonProxyUrl;
        this.wqDataProxyUrl = config.wqDataProxyUrl;
        this.datesListProxyUrl = config.datesListProxyUrl;
        this.pondsGeoJson = config.pondsGeoJson || { type: 'FeatureCollection', features: [] };
        this.filteredOsmIds = config.filteredOsmIds || [];
        this.initialMeasurementPointsGeoJson = config.initialMeasurementPointsGeoJson || { type: 'FeatureCollection', features: [] };
        this.pondOsmId = config.pondOsmId;
        this.focusPoint = config.focusPoint;
        this.pondsOsmIdMap = config.pondsOsmIdMap || {};
        this.pondsOsmToIdMap = config.pondsOsmToIdMap || {}; // Map OSM ID → DB ID for analytics
        this.measurementPointMarkers = []; // Array to store MapLibre GL JS Marker instances
        this.activePopup = null; // Currently open popup reference

        this.markerStyles = {
            '0': { icon: 'fa-solid fa-tower-broadcast', color: '#dc3545', label: 'MMS' },
            '1': { icon: 'fa-solid fa-water', color: '#0d6efd', label: 'Rybník' },
            '2': { icon: 'fa-solid fa-bridge-water', color: '#20c997', label: 'Řeka' },
            'default': { icon: 'fa-solid fa-location-dot', color: '#6c757d', label: 'Monitorovací profil' }
        };

        this.currentVisualizationType = 'interpolation'; // Default to interpolation visualization
        // Eutrofizace (Chl-a) stav
        this.availableDates = [];
        this.timelineYearDates = [];
        this.timelinePlayInterval = null;
        this.currentPointsGeoJson = null;
        this.currentSelectedPondPolygon = null;

        // ID zdrojů a vrstev
        this.pointsSourceId = 'wq-points-source';
        this.interpolatedGridSourceId = 'interpolated-grid';
        this.interpolatedGridLayerId = 'interpolated-grid-layer';

        // Barevné schéma Chl-a
        this.chlaLegendData = [
            { color: '#1B3F67', label: '0 - 30' },
            { color: '#2F6DB3', label: '30 - 60' },
            { color: '#00A651', label: '60 - 90' },
            { color: '#FFF200', label: '90 - 120' },
            { color: '#FF8C00', label: '120 - 200' },
            { color: '#E31A1C', label: '200 - 350' },
            { color: '#7F0000', label: '> 350' }
        ];
        this.chlaColorExpression = [
            'interpolate', ['linear'], ['get', 'feature_value'],
            0, '#1B3F67',
            30, '#2F6DB3',
            60, '#00A651',
            90, '#FFF200',
            120, '#FF8C00',
            200, '#E31A1C',
            350, '#7F0000',
            500, '#7F0000'
        ];
        this.zoomBasedRadiusExpression = ['interpolate', ['linear'], ['zoom'], 8, 4, 16, 14];
        this.chlaTextColorExpression = ['step', ['get', 'feature_value'], '#ffffff', 90, '#343a40', 200, '#ffffff'];

        this.initMap();
    }

    initMap() {
        const mapElement = document.getElementById(this.mapContainerId);
        if (!mapElement) return;

        this.map = new maplibregl.Map({
            container: this.mapContainerId,
            style: {
                'version': 8,
                'sources': {
                    'osm': { 'type': 'raster', 'tiles': ['https://a.tile.openstreetmap.org/{z}/{x}/{y}.png'], 'tileSize': 256, 'attribution': '&copy; OpenStreetMap' }
                },
                'layers': [{ 'id': 'osm', 'type': 'raster', 'source': 'osm' }],
                'glyphs': 'https://fonts.openmaptiles.org/{fontstack}/{range}.pbf'
            },
            center: [15.5, 49.8],
            zoom: 6,
            attributionControl: false
        });

        this.map.addControl(new maplibregl.NavigationControl(), 'top-right');
        this.map.addControl(new maplibregl.FullscreenControl(), 'top-right');

        this.map.on('load', () => {
            this.addWmsLayers();
            this.addDynamicPondsAndWatercourses();
            this.setupBaseLayers();
            this.setupInteractivity();
            this.setupEutrophicationControls();
            this.setupAjaxIntegration();

            // Kontextuální inicializace
            if (this.config.context === 'pond-list') {
                this.loadFilteredPonds();
                this.renderInternalMarkers(this.initialMeasurementPointsGeoJson);
            } else if (this.config.context === 'dashboard') {
                if (this.pondsGeoJson?.features?.length > 0) this.map.fitBounds(turf.bbox(this.pondsGeoJson), { padding: 50, duration: 0 });
                this.renderInternalMarkers(this.initialMeasurementPointsGeoJson);
            } else if (this.config.context === 'pond-detail' && this.pondOsmId) {
                this.highlightSinglePond(this.pondOsmId);
                this.renderInternalMarkers(this.initialMeasurementPointsGeoJson);
            } else if (this.config.context === 'measurement-list') {
                this.renderInternalMarkers(this.initialMeasurementPointsGeoJson);
            } else if (this.config.context === 'measurement-edit') {
                this.setupMeasurementEdit();
            } else if (this.config.context === 'measurement-point-edit') {
                this.setupMeasurementPointEdit();
            }
        });
    }

    addWmsLayers() {
        for (const id in this.wmsLayers) {
            const l = this.wmsLayers[id];
            let tilesArray;
            let tileSize = l.tileSize || 256; // Use configured tileSize or default to 256
            // Pro WMS chceme požádat o 2x větší rozlišení pro ostrost (Retina efekt), 
            // ale v mapě zachovat rozměr tileSize pro velikost písma.
            let requestSize = tileSize * 2;

            // Check if the URL is an XYZ tile template (WMTS-like)
            if (l.url.includes('{x}') && l.url.includes('{y}') && l.url.includes('{z}')) {
                tilesArray = [l.url];
            } else {
                // Assume it's a WMS service
                tilesArray = [`${l.url}?SERVICE=WMS&VERSION=1.1.1&REQUEST=GetMap&FORMAT=${l.format}&TRANSPARENT=${l.transparent ? 'true' : 'false'}&STYLES=&LAYERS=${l.layers}&SRS=EPSG:3857&BBOX={bbox-epsg-3857}&WIDTH=${requestSize}&HEIGHT=${requestSize}`];
            }
            this.map.addSource(`wms-${id}-source`, {
                'type': 'raster',
                'tiles': tilesArray,
                'tileSize': tileSize,
                'attribution': l.attribution || '',
                'minzoom': l.minzoom !== undefined ? l.minzoom : 0,
                'maxzoom': l.maxzoom !== undefined ? l.maxzoom : 22
            });
            this.map.addLayer({ 'id': `wms-${id}-layer`, 'type': 'raster', 'source': `wms-${id}-source`, 'layout': { 'visibility': 'none' } });
        }
    }

    addDynamicPondsAndWatercourses() {
        this.map.addSource('dynamic-ponds-source', { 'type': 'geojson', 'data': { 'type': 'FeatureCollection', 'features': [] } });
        this.map.addLayer({ 'id': 'dynamic-ponds-fill-layer', 'type': 'fill', 'source': 'dynamic-ponds-source', 'layout': { 'visibility': 'none' }, 'paint': { 'fill-color': '#0d6efd', 'fill-opacity': 0.4 } });
        this.map.addLayer({ 'id': 'dynamic-ponds-outline-layer', 'type': 'line', 'source': 'dynamic-ponds-source', 'layout': { 'visibility': 'none' }, 'paint': { 'line-color': '#000', 'line-width': 1 } });

        this.map.addSource('watercourses-source', { 'type': 'geojson', 'data': { 'type': 'FeatureCollection', 'features': [] } });
        this.map.addLayer({ 'id': 'watercourses-hitbox-layer', 'type': 'line', 'source': 'watercourses-source', 'layout': { 'visibility': 'none' }, 'paint': { 'line-width': 15, 'line-opacity': 0 } });
        this.map.addLayer({ 'id': 'watercourses-layer', 'type': 'line', 'source': 'watercourses-source', 'layout': { 'visibility': 'none' }, 'paint': { 'line-color': '#0077be', 'line-width': 1.5 } });

        const load = this.debounce(() => this.fetchDynamicData(), 500);
        this.map.on('moveend', load);
        this.map.on('zoomend', load);
    }

    setupBaseLayers() {
        this.map.addSource('ponds-polygons', { 'type': 'geojson', 'data': this.pondsGeoJson });
        this.map.addLayer({ 'id': 'ponds-fill-layer', 'type': 'fill', 'source': 'ponds-polygons', 'paint': { 'fill-color': '#0d6efd', 'fill-opacity': 0.4 } });
        this.map.addLayer({ 'id': 'ponds-outline-layer', 'type': 'line', 'source': 'ponds-polygons', 'paint': { 'line-color': '#000', 'line-width': 1 } });
    }

    toggleMeasurementPoints(visible) {
        this.measurementPointMarkers.forEach(marker => {
            if (visible) marker.addTo(this.map);
            else marker.remove();
        });
        this.updatePointsLegend();
    }

    updatePointsLegend() {
        const isDetail = this.config.context === 'pond-detail';
        const legendId = isDetail ? 'detail-map-legend' : 'map-legend';
        const legendContainer = document.getElementById(legendId);
        if (!legendContainer) return;

        let pointsSection = legendContainer.querySelector('.points-legend-section');
        if (!pointsSection) {
            pointsSection = document.createElement('div');
            pointsSection.className = 'points-legend-section mb-2';
            legendContainer.prepend(pointsSection);
        }

        // Jsou body viditelné a existují nějaké?
        const checkbox = document.querySelector(`.layer-toggle-check[value="measurement-points"]`);
        const isVisible = checkbox ? checkbox.checked : true;

        if (!isVisible || this.measurementPointMarkers.length === 0) {
            pointsSection.innerHTML = '';
            this.checkLegendVisibility(legendId);
            return;
        }

        let html = '<div class="fs-9 fw-semibold pb-1 text-secondary">Monitorovací profily</div>';
        html += '<div class="d-flex flex-column gap-1 fs-9">';
        for (const key in this.markerStyles) {
            if (key === 'default') continue;
            const style = this.markerStyles[key];
            html += `<div class="d-flex align-items-center"><i class="${style.icon} me-2" style="color: ${style.color}; width: 14px; text-align: center;"></i> ${style.label}</div>`;
        }
        html += '</div>';
        pointsSection.innerHTML = html;
        this.checkLegendVisibility(legendId);
    }

    checkLegendVisibility(legendId) {
        const legendContainer = document.getElementById(legendId);
        if (!legendContainer) return;
        const isDetail = legendId.startsWith('detail-');
        const prefix = isDetail ? 'detail-' : '';
        const pillEl = document.getElementById(`${prefix}legend-minimized-pill`);

        const pointsSection = legendContainer.querySelector('.points-legend-section');
        const chlaItems = legendContainer.querySelector(`#${prefix}legend-items`);

        const hasPoints = pointsSection && pointsSection.innerHTML.trim() !== '';
        const hasChla = chlaItems && this.currentPointsGeoJson?.features?.length > 0;

        // Pokud je aktivní aspoň jedna sekce legendy (monitorovací profily nebo eutrofizace)
        if (hasPoints || hasChla) {
            if (chlaItems) {
                if (hasChla) chlaItems.classList.remove('d-none');
                else chlaItems.classList.add('d-none');
            }

            if (pillEl && !pillEl.classList.contains('d-none')) {
                legendContainer.classList.add('d-none');
            } else {
                legendContainer.classList.remove('d-none');
                if (pillEl) pillEl.classList.add('d-none');
            }
        } else {
            legendContainer.classList.add('d-none');
            if (pillEl) pillEl.classList.add('d-none');
        }
    }

    setupInteractivity() {
        const handleToggle = (e) => {
            if (!this.map.isStyleLoaded()) return;
            const type = e.target.value;
            const visible = e.target.checked ? 'visible' : 'none';

            if (this.wmsLayers[type]) {
                this.map.setLayoutProperty(`wms-${type}-layer`, 'visibility', visible);
            } else if (type === 'dynamic-ponds') {
                this.map.setLayoutProperty('dynamic-ponds-fill-layer', 'visibility', visible);
                this.map.setLayoutProperty('dynamic-ponds-outline-layer', 'visibility', visible);
                if (e.target.checked) this.fetchDynamicData();
            } else if (type === 'watercourses') {
                this.map.setLayoutProperty('watercourses-layer', 'visibility', visible);
                this.map.setLayoutProperty('watercourses-hitbox-layer', 'visibility', visible);
                if (e.target.checked) this.fetchDynamicData();
            } else if (type === 'measurement-points') {
                this.toggleMeasurementPoints(e.target.checked);
            }
        };

        $(document).on('change', '.layer-toggle-check', handleToggle);

        this.map.on('click', 'ponds-fill-layer', (e) => {
            if (e.features.length > 0) {
                if (this.activePopup) {
                    this.activePopup.remove();
                }
                const p = e.features[0].properties;
                const osmId = p.osm_id || '';
                const pondName = p.name || '';
                const editUrl = p.editUrl || '#';

                // Výpočet plochy polygonu v m² pomocí turf.js
                // Tlačítko Eutrofizace zobrazíme jen pro rybníky ≥ 1 ha (10 000 m²)
                const area = turf.area(e.features[0]);
                const showEutro = area >= 10000;

                let buttonsHtml = '';
                if (showEutro && osmId) {
                    buttonsHtml = `<div class="mt-2 d-flex gap-1 flex-wrap">
                        <button class="btn btn-sm btn-green show-eutro-btn" data-osm-id="${osmId}" data-pond-name="${pondName.replace(/"/g, '"')}">Eutrofizace</button>
                        <button class="btn btn-sm btn-light-green show-analytics-btn" data-osm-id="${osmId}" data-pond-name="${pondName.replace(/"/g, '"')}">Analýza dat</button>
                    </div>`;
                }

                const popupContent = `<div style="min-width: 220px;">
                    <h6 class="fs-6"><a class="text-decoration-none" href="${editUrl}">${pondName || 'Rybník'}</a></h6>
                    <dl class="row g-0 mb-0 fs-8">
                        <dt class="col-4">OSM ID:</dt>
                        <dd class="col-8 mb-0">${osmId || 'N/A'}</dd>
                        <dt class="col-4">ČHP:</dt>
                        <dd class="col-8 mb-0">${p.chp_4_max || 'N/A'}</dd>
                    </dl>
                    ${buttonsHtml}
                </div>`;
                this.activePopup = new maplibregl.Popup().setLngLat(e.lngLat).setHTML(popupContent).addTo(this.map);
            }
        });

        this.map.on('click', 'dynamic-ponds-fill-layer', (e) => {
            if (e.features.length > 0) {
                if (this.activePopup) {
                    this.activePopup.remove();
                }
                const p = e.features[0].properties;
                const osmId = p.osm_id || '';
                const pondName = p.name || '';

                // Výpočet plochy polygonu v m² pomocí turf.js
                // Tlačítko Eutrofizace zobrazíme jen pro rybníky ≥ 1 ha (10 000 m²)
                const area = turf.area(e.features[0]);
                const showEutro = area >= 5000;

                let buttonsHtml = '';
                if (showEutro) {
                    buttonsHtml = `<div class="mt-2 d-flex gap-1 flex-wrap">
                        <button class="btn btn-sm btn-green show-eutro-btn" data-osm-id="${osmId}" data-pond-name="${pondName.replace(/"/g, '"')}">Eutrofizace</button>
                        <button class="btn btn-sm btn-light-green show-analytics-btn" data-osm-id="${osmId}" data-pond-name="${pondName.replace(/"/g, '"')}">Analýza dat</button>
                    </div>`;
                }

                const popupContent = `<div style="min-width: 220px;"><h6 class="fs-7">${pondName || 'Rybník'}</h6><dl class="row g-0 mb-0 fs-8"><dt class="col-4">OSM ID:</dt><dd class="col-8 mb-0">${osmId || 'N/A'}</dd><dt class="col-4">ČHP:</dt><dd class="col-8 mb-0">${p.chp_4_max || 'N/A'}</dd></dl>${buttonsHtml}</div>`;
                this.activePopup = new maplibregl.Popup().setLngLat(e.lngLat).setHTML(popupContent).addTo(this.map);
            }
        });

        this.map.on('click', 'watercourses-hitbox-layer', (e) => {
            if (e.features.length > 0) {
                if (this.activePopup) {
                    this.activePopup.remove();
                }
                const p = e.features[0].properties;
                const popupContent = `<div style="min-width: 250px;"><h6 class="fs-7">${p.jmeno || 'Vodní tok'}</h6><dl class="row gx-2 gy-0 mb-0 fs-8"><dt class="col-3">ČHP:</dt><dd class="col-9 mb-0">${p.chp || 'N/A'}</dd></dl></div>`;
                this.activePopup = new maplibregl.Popup().setLngLat(e.lngLat).setHTML(popupContent).addTo(this.map);
            }
        });

        ['dynamic-ponds-fill-layer', 'watercourses-hitbox-layer'].forEach(layer => {
            this.map.on('mouseenter', layer, () => this.map.getCanvas().style.cursor = 'pointer');
            this.map.on('mouseleave', layer, () => this.map.getCanvas().style.cursor = '');
        });

        this.map.on('mouseenter', 'ponds-fill-layer', () => this.map.getCanvas().style.cursor = 'pointer');
        this.map.on('mouseleave', 'ponds-fill-layer', () => this.map.getCanvas().style.cursor = '');

        // Handler pro tlačítko "Analýza dat" v popupu
        $(document).on('click', '.show-analytics-btn', (e) => {
            const btn = e.currentTarget;
            const osmId = btn.dataset.osmId;
            const pondName = btn.dataset.pondName || 'Rybník ' + osmId;
            if (!osmId) return;

            // Zavřeme aktuální popup na mapě
            $('.maplibregl-popup').remove();

            // Zavoláme globální funkci pro nastavení rybníka v analytics widgetu
            if (typeof window.setAnalyticsPondByOsmId === 'function') {
                window.setAnalyticsPondByOsmId(osmId, pondName);
            } else {
                console.warn('Funkce window.setAnalyticsPondByOsmId není dostupná.');
            }
        });

        // Handler pro tlačítko "Analýza dat" v popupu monitorovacího profilu
        $(document).on('click', '.show-point-analytics-btn', (e) => {
            const btn = e.currentTarget;
            const pointId = btn.dataset.pointId;
            const pointName = btn.dataset.pointName || 'Profil ' + pointId;
            const pondId = btn.dataset.pondId;
            const variables = btn.dataset.variables || '';
            const unitIds = btn.dataset.unitIds || '';
            const minTime = btn.dataset.minTime || '';
            const maxTime = btn.dataset.maxTime || '';
            if (!pointId) return;

            // Zavřeme aktuální popup na mapě
            $('.maplibregl-popup').remove();

            // Zavoláme globální funkci pro nastavení monitorovacího profilu v analytics widgetu
            if (typeof window.setAnalyticsPointById === 'function') {
                window.setAnalyticsPointById(pointId, pointName, pondId, variables, minTime, maxTime, unitIds);
            } else {
                console.warn('Funkce window.setAnalyticsPointById není dostupná.');
            }
        });

        // Handler pro tlačítko "Zobrazit eutrofizaci" v popupu
        $(document).on('click', '.show-eutro-btn', (e) => {
            const btn = e.currentTarget;
            const osmId = btn.dataset.osmId;
            if (!osmId) return;

            // Zavřeme aktuální popup na mapě
            $('.maplibregl-popup').remove();

            const isDetail = this.config.context === 'pond-detail';
            const prefix = isDetail ? 'detail-' : '';

            // Okamžitě zobrazíme timeline widget ve stavu načítání pro okamžitou odezvu uživateli
            const timelineWidget = document.getElementById(`${prefix}map-timeline-widget`);
            const dateBadge = document.getElementById(`${prefix}timeline-date-badge`);
            if (timelineWidget) {
                timelineWidget.classList.remove('d-none');
                $(`#${prefix}timeline-minimized-pill`).addClass('d-none');
                $(`#${prefix}map-timeline-widget .chl-timeline-card`).removeClass('d-none');
            }
            this.setTimelineLoadingState(isDetail, true);

            if (isDetail) {
                this.fetchDates(osmId);
            } else {
                const pondSelect = document.getElementById('pond-select');
                if (!pondSelect) return;

                const option = Array.from(pondSelect.options).find(opt => opt.value === osmId);
                if (option) {
                    pondSelect.value = osmId;
                } else {
                    const newOption = document.createElement('option');
                    newOption.value = osmId;
                    newOption.textContent = btn.dataset.pondName || 'Rybník ' + osmId;
                    pondSelect.appendChild(newOption);
                    pondSelect.value = osmId;
                }

                $(pondSelect).trigger('change');
            }
        });
    }

    async loadFilteredPonds() {
        if (!this.filteredOsmIds.length) return;
        const url = `${this.apiGeoJsonProxyUrl}?action=get_ponds&osm_id=${this.filteredOsmIds.join(',')}`;
        try {
            const response = await fetch(url);
            const data = await response.json();
            this.pondsGeoJson = data;
            const source = this.map.getSource('ponds-polygons');
            if (source) {
                source.setData(data);
                if (data.features.length) this.map.fitBounds(turf.bbox(data), { padding: 50, duration: 0 });
            }
        } catch (e) { console.error(e); }
    }

    async highlightSinglePond(osmId, fitBounds = true) {
        if (!osmId || !this.apiGeoJsonProxyUrl) return;
        const url = `${this.apiGeoJsonProxyUrl}?action=get_ponds&osm_id=${osmId}`;
        try {
            const response = await fetch(url);
            const data = await response.json();
            this.currentSelectedPondPolygon = data;
            this.map.addSource('highlight-pond-source', { 'type': 'geojson', 'data': data });
            this.map.addLayer({ 'id': 'highlight-pond-layer', 'type': 'line', 'source': 'highlight-pond-source', 'paint': { 'line-color': '#ffc107', 'line-width': 4 } });
            if (data.features.length && fitBounds) this.map.fitBounds(turf.bbox(data), { padding: 80, duration: 0 });

            // Uložíme první nalezený polygon pro potřeby interpolace
            this.currentSelectedPondPolygon = data.features?.length ? data.features[0] : null;

            const sourceId = 'highlight-pond-source';
            const source = this.map.getSource(sourceId);

            if (source) {
                source.setData(data);
            } else {
                this.map.addSource(sourceId, { 'type': 'geojson', 'data': data });
                // Přidáme jak výplň, tak obrys pro lepší viditelnost
                this.map.addLayer({ 'id': 'highlight-pond-fill-layer', 'type': 'fill', 'source': sourceId, 'paint': { 'fill-color': '#ffc107', 'fill-opacity': 0.3 } });
                this.map.addLayer({ 'id': 'highlight-pond-outline-layer', 'type': 'line', 'source': sourceId, 'paint': { 'line-color': '#ffc107', 'line-width': 3 } });
            }

            if (data.features?.length && fitBounds) {
                const bbox = turf.bbox(data);
                this.map.fitBounds(bbox, { padding: 80, duration: 800 });
            }
        } catch (e) { console.error(e); }
    }

    fetchDynamicData() {
        const bounds = this.map.getBounds();
        const bbox = [bounds.getWest(), bounds.getSouth(), bounds.getEast(), bounds.getNorth()].join(',');

        if ($('#layer-check-dynamic-ponds').is(':checked')) {
            this.fetchLayer('dynamic-ponds-source', `${this.apiGeoJsonProxyUrl}?action=get_ponds&bbox=${bbox}`);
        }
        if ($('#layer-check-watercourses').is(':checked')) {
            this.fetchLayer('watercourses-source', `${this.apiGeoJsonProxyUrl}?action=get_watercourses&bbox=${bbox}`);
        }
    }

    fetchLayer(sourceId, url) {
        const isDetail = this.config.context === 'pond-detail';
        const targetBtn = isDetail ? '#detail-layers-dropdown' : '#layersDropdown';
        this.showSpinner(targetBtn);
        fetch(url).then(r => r.json()).then(data => {
            const s = this.map.getSource(sourceId);
            if (s) s.setData(data);
        }).finally(() => this.hideSpinner(targetBtn));
    }

    setupEutrophicationControls() {
        const updateLegend = (containerId) => {
            const container = document.getElementById(containerId);
            if (!container) return;
            const titleHtml = '<div class="fs-9 fw-semibold pb-1 text-secondary">Chl-a (µg/L)</div>';
            const gradientCss = `linear-gradient(to top, ${this.chlaLegendData.map(d => d.color).join(', ')})`;
            const labelsHtml = this.chlaColorExpression.filter((_, i) => i > 2 && i % 2 !== 0).slice(0, -1).reverse().filter(v => v !== 0).map(v => `<div>${v}</div>`).join('');
            container.innerHTML = titleHtml + `<div class="d-flex"><div class="d-flex flex-column justify-content-between text-end pe-2 fs-10">${labelsHtml}</div><div style="width: 20px; height: 120px; background: ${gradientCss}; border: 1px solid #ccc;"></div></div>`;
        };

        updateLegend('legend-items');
        updateLegend('detail-legend-items');

        this.checkLegendVisibility('map-legend');
        this.checkLegendVisibility('detail-map-legend');

        $(document).on('click', '#legend-toggle-minimize, #detail-legend-toggle-minimize', (e) => {
            const isDetail = e.currentTarget.id.startsWith('detail-');
            const prefix = isDetail ? 'detail-' : '';
            $(`#${prefix}map-legend`).addClass('d-none');
            $(`#${prefix}legend-minimized-pill`).removeClass('d-none');
        });

        $(document).on('click', '#legend-minimized-pill, #detail-legend-minimized-pill', (e) => {
            const isDetail = e.currentTarget.id.startsWith('detail-');
            const prefix = isDetail ? 'detail-' : '';
            $(`#${prefix}map-legend`).removeClass('d-none');
            $(`#${prefix}legend-minimized-pill`).addClass('d-none');
        });

        $(document).on('change', '#pond-select', (e) => {
            const val = e.target.value;
            // Převedeme DB ID na OSM ID pomocí mapy, pokud existuje (řeší kontext editace měření)
            const osmId = this.pondsOsmIdMap[val] || val;

            this.fetchDates(osmId);
            const polygon = this.pondsGeoJson?.features?.find(f => String(f.properties.osm_id) === String(osmId));
            if (polygon) {
                this.map.fitBounds(turf.bbox(polygon), { padding: 50, duration: 0 });
                this.currentSelectedPondPolygon = polygon;
            } else {
                // Pokud polygon není v lokální kolekci (seznam), zkusíme ho načíst a zvýraznit přes API
                this.highlightSinglePond(osmId);
            }
        });

        $(document).on('show.bs.dropdown', '#detail-eutro-dropdown', () => {
            if (this.pondOsmId && !this.availableDates.length) this.fetchDates(this.pondOsmId);
        });

        $(document).on('change', '#date-year-select, #detail-date-year-select', (e) => {
            this.updateDateSelectors(e.target, 'month');
            const isDetail = e.target.id.startsWith('detail-');
            this.updateDateNavButtons(isDetail);
        });
        $(document).on('change', '#date-month-select, #detail-date-month-select', (e) => {
            this.updateDateSelectors(e.target, 'day');
            const isDetail = e.target.id.startsWith('detail-');
            this.updateDateNavButtons(isDetail);
        });
        $(document).on('change', '#date-day-select, #detail-date-day-select', () => this.triggerLoadPoints());

        $(document).on('click', '#prev-date-btn, #detail-prev-date-btn', (e) => {
            const isDetail = e.currentTarget.id.startsWith('detail-');
            this.navigateDate(isDetail, 'prev');
        });
        $(document).on('click', '#next-date-btn, #detail-next-date-btn', (e) => {
            const isDetail = e.currentTarget.id.startsWith('detail-');
            this.navigateDate(isDetail, 'next');
        });

        $(document).on('change', 'input[name="viz-type"], input[name="detail-viz-type"]', (e) => this.toggleVisualization(e.target.value));
        $(document).on('change', 'input[name="viz-type"], input[name="detail-viz-type"]', (e) => { this.currentVisualizationType = e.target.value; });

        // Eventy pro Timeline widget (posouvací lištu)
        $(document).on('change', '#timeline-year-select, #detail-timeline-year-select', (e) => {
            const isDetail = e.target.id.startsWith('detail-');
            const targetYear = e.target.value;
            if (!targetYear || !this.availableDates) return;
            const datesInYear = this.availableDates.filter(d => d.startsWith(targetYear));
            if (datesInYear.length > 0) {
                this.setDateSelectorsValue(isDetail, datesInYear[0]);
            }
        });

        $(document).on('input change', '#timeline-slider, #detail-timeline-slider', (e) => {
            const isDetail = e.target.id.startsWith('detail-');
            const idx = parseInt(e.target.value, 10);
            if (this.timelineYearDates && this.timelineYearDates[idx]) {
                const targetDate = this.timelineYearDates[idx];
                if (targetDate !== this.currentActiveDate) {
                    this.setDateSelectorsValue(isDetail, targetDate);
                }
            }
        });

        $(document).on('click', '#timeline-play-btn, #detail-timeline-play-btn', (e) => {
            const isDetail = e.currentTarget.id.startsWith('detail-');
            this.startTimelinePlayback(isDetail);
        });

        $(document).on('click', '#timeline-prev-btn, #detail-timeline-prev-btn', (e) => {
            const isDetail = e.currentTarget.id.startsWith('detail-');
            this.navigateTimelineStep(isDetail, -1);
        });

        $(document).on('click', '#timeline-next-btn, #detail-timeline-next-btn', (e) => {
            const isDetail = e.currentTarget.id.startsWith('detail-');
            this.navigateTimelineStep(isDetail, 1);
        });

        $(document).on('click', '.chl-tick', (e) => {
            const tick = e.currentTarget;
            const idx = parseInt(tick.dataset.index, 10);
            const ticksContainer = tick.parentElement;
            const isDetail = ticksContainer.id.startsWith('detail-');
            if (this.timelineYearDates && this.timelineYearDates[idx]) {
                this.setDateSelectorsValue(isDetail, this.timelineYearDates[idx]);
            }
        });

        $(document).on('click', '.chl-month-block', (e) => {
            const block = e.currentTarget;
            const monthNum = parseInt(block.dataset.monthNum, 10);
            const container = block.parentElement;
            const isDetail = container.id.startsWith('detail-');
            if (this.timelineYearDates) {
                const firstIdx = this.timelineYearDates.findIndex(d => parseInt(d.substring(5, 7), 10) === monthNum);
                if (firstIdx !== -1) {
                    this.setDateSelectorsValue(isDetail, this.timelineYearDates[firstIdx]);
                }
            }
        });

        $(document).on('click', '.timeline-viz-btn', (e) => {
            const btn = e.currentTarget;
            const type = btn.dataset.viz;
            this.currentVisualizationType = type;
            $('.timeline-viz-btn').removeClass('active btn-green').addClass('btn-outline-green');
            $(`.timeline-viz-btn[data-viz="${type}"]`).addClass('active btn-green').removeClass('btn-outline-green');
            this.toggleVisualization(type);
        });

        $(document).on('click', '#timeline-toggle-minimize, #detail-timeline-toggle-minimize', (e) => {
            const isDetail = e.currentTarget.id.startsWith('detail-');
            const prefix = isDetail ? 'detail-' : '';
            $(`#${prefix}map-timeline-widget .chl-timeline-card`).addClass('d-none');
            $(`#${prefix}timeline-minimized-pill`).removeClass('d-none');
        });

        $(document).on('click', '#timeline-minimized-pill, #detail-timeline-minimized-pill', (e) => {
            const isDetail = e.currentTarget.id.startsWith('detail-');
            const prefix = isDetail ? 'detail-' : '';
            $(`#${prefix}map-timeline-widget .chl-timeline-card`).removeClass('d-none');
            $(`#${prefix}timeline-minimized-pill`).addClass('d-none');
        });

        // Handler pro úplné zavření eutrofizace
        $(document).on('click', '#timeline-close-btn, #detail-timeline-close-btn', (e) => {
            const isDetail = e.currentTarget.id.startsWith('detail-');
            const prefix = isDetail ? 'detail-' : '';

            // Zastavíme přehrávání
            this.stopTimelinePlayback(isDetail);

            // Skryjeme celý widget i minimalizovaný pill
            $(`#${prefix}map-timeline-widget`).addClass('d-none');
            $(`#${prefix}timeline-minimized-pill`).addClass('d-none');

            // Skryjeme legendu i její pill
            $(`#${prefix}map-legend`).addClass('d-none');
            $(`#${prefix}legend-minimized-pill`).addClass('d-none');

            // Odstraníme vrstvy a zdroje z mapy
            if (this.map.getLayer(this.pointsSourceId + '-labels')) this.map.removeLayer(this.pointsSourceId + '-labels');
            if (this.map.getLayer(this.pointsSourceId)) this.map.removeLayer(this.pointsSourceId);
            if (this.map.getLayer(this.interpolatedGridLayerId)) this.map.removeLayer(this.interpolatedGridLayerId);
            if (this.map.getSource(this.pointsSourceId)) this.map.removeSource(this.pointsSourceId);
            if (this.map.getSource(this.interpolatedGridSourceId)) this.map.removeSource(this.interpolatedGridSourceId);

            this.currentPointsGeoJson = null;
            this.setTimelineLoadingState(isDetail, 'off');
        });

        // Handler pro tlačítko zapnutí/vypnutí eutrofizace v levém horním rohu mapy
        $(document).on('click', '#detail-toggle-eutro-btn, #toggle-eutro-btn', (e) => {
            const isDetail = e.currentTarget.id.startsWith('detail-');
            const prefix = isDetail ? 'detail-' : '';
            const widget = document.getElementById(`${prefix}map-timeline-widget`);
            const pill = document.getElementById(`${prefix}timeline-minimized-pill`);
            const card = document.querySelector(`#${prefix}map-timeline-widget .chl-timeline-card`);

            let osmId = isDetail ? (this.pondOsmId || this.config.pondOsmId) : document.getElementById('pond-select')?.value;
            if (isDetail && !osmId) {
                const el = document.querySelector('[data-pond-osm-id]');
                if (el) osmId = el.dataset.pondOsmId;
            }

            if (!osmId && !isDetail) {
                alert('Pro zobrazení eutrofizace nejdříve vyberte rybník v mapě.');
                return;
            }

            if (!widget || widget.classList.contains('d-none') || (card && card.classList.contains('d-none'))) {
                if (widget) widget.classList.remove('d-none');
                if (pill) pill.classList.add('d-none');
                if (card) card.classList.remove('d-none');

                if (osmId) {
                    this.fetchDates(osmId);
                }
            } else {
                const closeBtn = document.getElementById(`${prefix}timeline-close-btn`);
                if (closeBtn) closeBtn.click();
            }
        });
    }

    async fetchDates(osmId) {
        if (!osmId || !this.datesListProxyUrl) return;
        const isDetail = this.config.context === 'pond-detail';

        this.setTimelineLoadingState(isDetail, true);

        const url = new URL(this.datesListProxyUrl, window.location.origin);
        url.searchParams.set('osm_id', osmId);
        try {
            const r = await fetch(url.href);
            const data = await r.json();
            const rawDates = data.date ? Object.values(data.date) : [];
            this.availableDates = rawDates.sort((a, b) => b.localeCompare(a));
            if (this.availableDates.length === 0) {
                this.finalizeDateBadge(isDetail);
                this.setTimelineLoadingState(isDetail, false);
            } else {
                this.renderDateSelectors();
            }
        } catch (e) {
            console.error(e);
            this.finalizeDateBadge(isDetail);
            this.setTimelineLoadingState(isDetail, false);
        }
    }

    renderDateSelectors() {
        const isDetail = this.config.context === 'pond-detail';
        const prefix = isDetail ? 'detail-' : '';
        const yearSel = document.getElementById(`${prefix}date-year-select`);

        $(`#${prefix}date-selector-wrapper`).removeClass('d-none');

        if (yearSel) {
            const years = [...new Set(this.availableDates.map(d => d.substring(0, 4)))].sort((a, b) => b - a);
            yearSel.innerHTML = '<option value="">Rok</option>' + years.map(y => `<option value="${y}">${y}</option>`).join('');

            if (this.availableDates.length > 0) {
                const latest = this.availableDates[0];
                yearSel.value = latest.substring(0, 4);
                $(yearSel).trigger('change');
                const monthSel = document.getElementById(`${prefix}date-month-select`);
                if (monthSel) monthSel.value = latest.substring(5, 7);
                const daySel = document.getElementById(`${prefix}date-day-select`);
                if (daySel) daySel.value = latest.substring(8, 10);
            }
        }

        this.updateTimelineWidget(isDetail);
        this.triggerLoadPoints();
    }

    updateDateSelectors(target, nextType) {
        const isDetail = target.id.startsWith('detail-');
        const prefix = isDetail ? 'detail-' : '';
        const year = document.getElementById(`${prefix}date-year-select`).value;
        const monthSel = document.getElementById(`${prefix}date-month-select`);
        const daySel = document.getElementById(`${prefix}date-day-select`);

        if (nextType === 'month') {
            daySel.innerHTML = '<option value="">Den</option>'; daySel.disabled = true;
            if (!year) { monthSel.innerHTML = '<option value="">Měsíc</option>'; monthSel.disabled = true; return; }
            const months = [...new Set(this.availableDates.filter(d => d.startsWith(year)).map(d => d.substring(5, 7)))];
            monthSel.innerHTML = '<option value="">Měsíc</option>' + months.map(m => `<option value="${m}">${m}</option>`).join('');
            monthSel.disabled = false;
        } else {
            const month = monthSel.value;
            if (!year || !month) { daySel.innerHTML = '<option value="">Den</option>'; daySel.disabled = true; return; }
            const days = [...new Set(this.availableDates.filter(d => d.startsWith(`${year}-${month}`)).map(d => d.substring(8, 10)))].sort();
            daySel.innerHTML = '<option value="">Den</option>' + days.map(d => `<option value="${d}">${d}</option>`).join('');
            daySel.disabled = false;
        }

        // Set the radio button based on currentVisualizationType
        $(`input[name="${prefix}viz-type"][value="${this.currentVisualizationType}"]`).prop('checked', true);
    }

    getOsmId(isDetail) {
        if (isDetail) {
            return this.pondOsmId || this.config.pondOsmId || document.querySelector('[data-pond-osm-id]')?.dataset?.pondOsmId || null;
        }
        return document.getElementById('pond-select')?.value || null;
    }

    triggerLoadPoints() {
        const isDetail = this.config.context === 'pond-detail';
        const prefix = isDetail ? 'detail-' : '';
        const osmId = this.getOsmId(isDetail);
        const y = document.getElementById(`${prefix}date-year-select`)?.value;
        const m = document.getElementById(`${prefix}date-month-select`)?.value;
        const d = document.getElementById(`${prefix}date-day-select`)?.value;
        this.updateDateNavButtons(isDetail);
        this.syncTimelineState(isDetail);

        if (osmId && y && m && d) {
            this.loadPoints(osmId, `${y}-${m}-${d}`);
        } else if (osmId && this.availableDates?.length > 0) {
            this.loadPoints(osmId, this.availableDates[0]);
        } else {
            this.finalizeDateBadge(isDetail);
        }
    }

    // --- Metody pro obsluhu Timeline Widgetu ---
    updateTimelineWidget(isDetail) {
        const prefix = isDetail ? 'detail-' : '';
        const container = document.getElementById(`${prefix}map-timeline-widget`);
        if (!container) return;

        if (!this.availableDates || this.availableDates.length === 0) {
            $(container).addClass('d-none');
            this.stopTimelinePlayback(isDetail);
            return;
        }

        $(container).removeClass('d-none');

        const years = [...new Set(this.availableDates.map(d => d.substring(0, 4)))].sort((a, b) => b - a);
        const yearSel = document.getElementById(`${prefix}timeline-year-select`);
        if (yearSel) {
            const currentSelectedYear = document.getElementById(`${prefix}date-year-select`)?.value || years[0];
            yearSel.innerHTML = years.map(y => `<option value="${y}">${y}</option>`).join('');
            yearSel.value = currentSelectedYear;
        }

        this.syncTimelineState(isDetail);
    }

    normalizeIsoDate(dateStr) {
        if (!dateStr) return null;
        if (/^\d{4}-\d{2}-\d{2}$/.test(dateStr)) return dateStr;
        if (/^\d{1,2}\.\d{1,2}\.\d{4}$/.test(dateStr)) {
            const [d, m, y] = dateStr.split('.');
            return `${y}-${m.padStart(2, '0')}-${d.padStart(2, '0')}`;
        }
        return dateStr;
    }

    syncTimelineState(isDetail, overrideDate) {
        const prefix = isDetail ? 'detail-' : '';
        const normOverride = this.normalizeIsoDate(overrideDate);
        const y = document.getElementById(`${prefix}date-year-select`)?.value;
        const m = document.getElementById(`${prefix}date-month-select`)?.value;
        const d = document.getElementById(`${prefix}date-day-select`)?.value;
        const domDate = (y && m && d) ? `${y}-${m}-${d}` : null;

        let currentDate = normOverride || domDate || this.currentActiveDate || (this.availableDates ? this.availableDates[0] : null);
        currentDate = this.normalizeIsoDate(currentDate);

        if (currentDate) {
            this.currentActiveDate = currentDate;
        }

        const yearSel = document.getElementById(`${prefix}timeline-year-select`);
        const targetYear = yearSel?.value || (currentDate ? currentDate.substring(0, 4) : (this.availableDates && this.availableDates[0]?.substring(0, 4)));

        if (!targetYear || !this.availableDates) return;

        if (yearSel && yearSel.value !== targetYear) {
            yearSel.value = targetYear;
        }

        this.timelineYearDates = this.availableDates
            .filter(dateStr => dateStr.startsWith(targetYear))
            .sort((a, b) => a.localeCompare(b));

        const slider = document.getElementById(`${prefix}timeline-slider`);
        const ticksContainer = document.getElementById(`${prefix}timeline-ticks-container`);
        const dateBadge = document.getElementById(`${prefix}timeline-date-badge`);
        const minDateSpan = document.getElementById(`${prefix}timeline-minimized-date`);

        if (!slider || this.timelineYearDates.length === 0) return;

        const maxIdx = this.timelineYearDates.length - 1;
        slider.min = 0;
        slider.max = maxIdx;

        let activeIdx = currentDate ? this.timelineYearDates.indexOf(currentDate) : 0;
        if (activeIdx === -1) activeIdx = 0;

        slider.value = activeIdx;

        const activeDateStr = this.timelineYearDates[activeIdx] || currentDate || '';
        const formattedDate = this.formatCzechDate(activeDateStr);
        if (dateBadge) {
            dateBadge.dataset.pendingDate = formattedDate;
            dateBadge.innerText = formattedDate;
        }
        if (minDateSpan) {
            minDateSpan.dataset.pendingDate = formattedDate;
            minDateSpan.innerText = formattedDate;
        }

        // Zjištění unikátních měsíců s daty v tomto roce pro rovnoměrné rozložení (100 / N %)
        const czechMonths = ['', 'Jan', 'Úno', 'Bře', 'Dub', 'Kvě', 'Čer', 'Čvc', 'Srp', 'Zář', 'Říj', 'Lis', 'Pro'];
        const distinctMonths = [...new Set(this.timelineYearDates.map(d => parseInt(d.substring(5, 7), 10)))].sort((a, b) => a - b);
        const numMonths = distinctMonths.length;
        const equalMonthWidthPct = 100 / (numMonths || 1);
        const activeMonthNum = activeDateStr ? parseInt(activeDateStr.substring(5, 7), 10) : 0;

        if (ticksContainer) {
            ticksContainer.innerHTML = '';

            // Svislé dělicí čáry mezi rovnoměrně širokými bloky měsíců
            if (numMonths > 1) {
                for (let i = 1; i < numMonths; i++) {
                    const sepPct = i * equalMonthWidthPct;
                    const sep = document.createElement('div');
                    sep.className = 'chl-month-divider';
                    sep.style.left = `${sepPct}%`;
                    ticksContainer.appendChild(sep);
                }
            }

            // Tečky měření (rozmístěné v rámci příslušného rovnoměrného bloku podle dne v měsíci)
            this.timelineYearDates.forEach((dateStr, idx) => {
                const monthNum = parseInt(dateStr.substring(5, 7), 10);
                const dayNum = parseInt(dateStr.substring(8, 10), 10);
                const yearNum = parseInt(dateStr.substring(0, 4), 10);
                const daysInMonth = new Date(yearNum, monthNum, 0).getDate() || 30;

                const monthIdx = distinctMonths.indexOf(monthNum);
                const dayFrac = Math.max(0, Math.min(1, (dayNum - 0.5) / daysInMonth));
                const pct = (monthIdx * equalMonthWidthPct) + (dayFrac * equalMonthWidthPct);

                const tick = document.createElement('div');
                tick.className = `chl-tick ${idx === activeIdx ? 'active' : ''}`;
                tick.style.left = `${pct}%`;
                tick.title = this.formatCzechDate(dateStr);
                tick.dataset.index = idx;
                ticksContainer.appendChild(tick);
            });
        }

        // Vykreslení ROVNOMĚRNĚ ŠIROKÝCH bloků měsíců pod osou (každý měsíc zabírá přesně 100/N %)
        const monthsContainer = document.getElementById(`${prefix}timeline-months-container`);
        if (monthsContainer) {
            monthsContainer.innerHTML = '';

            distinctMonths.forEach((monthNum, i) => {
                const block = document.createElement('div');
                block.className = `chl-month-block ${monthNum === activeMonthNum ? 'active' : ''}`;
                block.style.left = `${i * equalMonthWidthPct}%`;
                block.style.width = `${equalMonthWidthPct}%`;
                block.dataset.monthNum = monthNum;
                block.title = `Zobrazit měření pro měsíc ${czechMonths[monthNum]}`;

                const nameSpan = document.createElement('span');
                nameSpan.className = 'month-name';
                nameSpan.innerText = czechMonths[monthNum] || `${monthNum}.`;
                block.appendChild(nameSpan);

                monthsContainer.appendChild(block);
            });
        }

        const prevBtn = document.getElementById(`${prefix}timeline-prev-btn`);
        const nextBtn = document.getElementById(`${prefix}timeline-next-btn`);
        if (prevBtn && nextBtn) {
            prevBtn.disabled = activeIdx <= 0;
            nextBtn.disabled = activeIdx >= maxIdx;
        }
    }

    navigateTimelineStep(isDetail, direction) {
        const prefix = isDetail ? 'detail-' : '';
        const slider = document.getElementById(`${prefix}timeline-slider`);
        if (!slider || !this.timelineYearDates || this.timelineYearDates.length === 0) return;

        let newIdx = parseInt(slider.value, 10) + direction;
        if (newIdx < 0) newIdx = 0;
        if (newIdx >= this.timelineYearDates.length) newIdx = this.timelineYearDates.length - 1;

        const targetDate = this.timelineYearDates[newIdx];
        if (targetDate) {
            this.setDateSelectorsValue(isDetail, targetDate);
        }
    }

    startTimelinePlayback(isDetail) {
        const prefix = isDetail ? 'detail-' : '';
        const playBtn = document.getElementById(`${prefix}timeline-play-btn`);

        if (this.timelinePlayInterval) {
            this.stopTimelinePlayback(isDetail);
            return;
        }

        if (playBtn) {
            playBtn.classList.remove('btn-outline-success');
            playBtn.classList.add('btn-warning');
            playBtn.innerHTML = '<i class="fa-solid fa-pause"></i><span></span>';
        }

        this.timelinePlayInterval = setInterval(() => {
            const slider = document.getElementById(`${prefix}timeline-slider`);
            if (!slider || !this.timelineYearDates || this.timelineYearDates.length === 0) {
                this.stopTimelinePlayback(isDetail);
                return;
            }

            let nextIdx = parseInt(slider.value, 10) + 1;
            if (nextIdx >= this.timelineYearDates.length) {
                nextIdx = 0;
            }

            const targetDate = this.timelineYearDates[nextIdx];
            if (targetDate) {
                this.setDateSelectorsValue(isDetail, targetDate);
            }
        }, 1800);
    }

    stopTimelinePlayback(isDetail) {
        if (this.timelinePlayInterval) {
            clearInterval(this.timelinePlayInterval);
            this.timelinePlayInterval = null;
        }

        const prefix = isDetail ? 'detail-' : '';
        const playBtn = document.getElementById(`${prefix}timeline-play-btn`);
        if (playBtn) {
            playBtn.classList.remove('btn-warning');
            playBtn.classList.add('btn-outline-success');
            playBtn.innerHTML = '<i class="fa-solid fa-play"></i>';
        }
    }

    formatCzechDate(isoDateStr) {
        if (!isoDateStr || isoDateStr.length < 10) return isoDateStr;
        const [y, m, d] = isoDateStr.substring(0, 10).split('-');
        return `${d}.${m}.${y}`;
    }

    updateDateNavButtons(isDetail) {
        const prefix = isDetail ? 'detail-' : '';
        const y = document.getElementById(`${prefix}date-year-select`)?.value;
        const m = document.getElementById(`${prefix}date-month-select`)?.value;
        const d = document.getElementById(`${prefix}date-day-select`)?.value;
        const currentDate = (y && m && d) ? `${y}-${m}-${d}` : null;

        const prevBtn = document.getElementById(`${prefix}prev-date-btn`);
        const nextBtn = document.getElementById(`${prefix}next-date-btn`);
        if (!prevBtn || !nextBtn) return;

        if (!currentDate || !this.availableDates || this.availableDates.length === 0) {
            prevBtn.disabled = true;
            nextBtn.disabled = true;
            prevBtn.title = 'Předchozí měření (starší)';
            nextBtn.title = 'Následující měření (novější)';
            return;
        }

        const currentIndex = this.availableDates.indexOf(currentDate);
        if (currentIndex === -1) {
            prevBtn.disabled = true;
            nextBtn.disabled = true;
            return;
        }

        // availableDates is sorted descending (newest first at index 0)
        // Previous measurement in time (starší) = index + 1
        if (currentIndex < this.availableDates.length - 1) {
            const olderDate = this.availableDates[currentIndex + 1];
            prevBtn.disabled = false;
            prevBtn.title = `Předchozí měření (${this.formatCzechDate(olderDate)})`;
        } else {
            prevBtn.disabled = true;
            prevBtn.title = 'Žádné starší měření';
        }

        // Next measurement in time (novější) = index - 1
        if (currentIndex > 0) {
            const newerDate = this.availableDates[currentIndex - 1];
            nextBtn.disabled = false;
            nextBtn.title = `Následující měření (${this.formatCzechDate(newerDate)})`;
        } else {
            nextBtn.disabled = true;
            nextBtn.title = 'Žádné novější měření';
        }
    }

    navigateDate(isDetail, direction) {
        const prefix = isDetail ? 'detail-' : '';
        const y = document.getElementById(`${prefix}date-year-select`)?.value;
        const m = document.getElementById(`${prefix}date-month-select`)?.value;
        const d = document.getElementById(`${prefix}date-day-select`)?.value;
        const currentDate = (y && m && d) ? `${y}-${m}-${d}` : null;

        if (!currentDate || !this.availableDates || this.availableDates.length === 0) return;
        const currentIndex = this.availableDates.indexOf(currentDate);
        if (currentIndex === -1) return;

        let targetIndex = currentIndex;
        if (direction === 'prev' && currentIndex < this.availableDates.length - 1) {
            targetIndex = currentIndex + 1;
        } else if (direction === 'next' && currentIndex > 0) {
            targetIndex = currentIndex - 1;
        }

        if (targetIndex !== currentIndex) {
            this.setDateSelectorsValue(isDetail, this.availableDates[targetIndex]);
        }
    }

    setDateSelectorsValue(isDetail, targetDate) {
        const prefix = isDetail ? 'detail-' : '';
        const yearSel = document.getElementById(`${prefix}date-year-select`);
        const monthSel = document.getElementById(`${prefix}date-month-select`);
        const daySel = document.getElementById(`${prefix}date-day-select`);

        if (yearSel && monthSel && daySel) {
            const parts = targetDate.split('-');
            if (parts.length >= 3) {
                const [y, m, d] = parts;
                yearSel.value = y;
                $(yearSel).trigger('change');
                monthSel.value = m;
                $(monthSel).trigger('change');
                daySel.value = d;
                $(daySel).trigger('change');
                return;
            }
        }

        const osmId = this.getOsmId(isDetail);
        if (osmId) {
            this.syncTimelineState(isDetail);
            this.loadPoints(osmId, targetDate);
        }
    }

    async loadPoints(osmId, date) {
        if (!this.wqDataProxyUrl) return;
        const isDetail = this.config.context === 'pond-detail';
        const prefix = isDetail ? 'detail-' : '';

        this.setTimelineLoadingState(isDetail, true);

        const url = new URL(this.wqDataProxyUrl, window.location.origin);
        url.searchParams.set('osm_id', osmId);
        url.searchParams.set('date', date);

        try {
            const r = await fetch(url.href);
            const data = await r.json();
            this.currentPointsGeoJson = data;

            if (this.map.getLayer(this.pointsSourceId + '-labels')) this.map.removeLayer(this.pointsSourceId + '-labels');
            if (this.map.getLayer(this.pointsSourceId)) this.map.removeLayer(this.pointsSourceId);
            if (this.map.getSource(this.pointsSourceId)) this.map.removeSource(this.pointsSourceId);

            if (!data.features?.length) {
                this.checkLegendVisibility(isDetail ? 'detail-map-legend' : 'map-legend');
                this.finalizeDateBadge(isDetail);
                return;
            }

            const initialVisibility = (this.currentVisualizationType === 'points') ? 'visible' : 'none';

            this.map.addSource(this.pointsSourceId, { type: 'geojson', data: data });
            this.map.addLayer({
                id: this.pointsSourceId, type: 'circle', source: this.pointsSourceId,
                layout: { 'visibility': initialVisibility },
                paint: { 'circle-color': this.chlaColorExpression, 'circle-radius': this.zoomBasedRadiusExpression, 'circle-stroke-color': '#fff', 'circle-stroke-width': 1 }
            });
            this.map.addLayer({
                id: this.pointsSourceId + '-labels', type: 'symbol', source: this.pointsSourceId,
                layout: { 'text-field': ['to-string', ['round', ['get', 'feature_value']]], 'text-font': ['Open Sans Regular'], 'text-size': 11, 'text-allow-overlap': true, 'visibility': initialVisibility },
                paint: { 'text-color': this.chlaTextColorExpression }
            });

            this.checkLegendVisibility(isDetail ? 'detail-map-legend' : 'map-legend');

            // Po načtení nových bodů pro vybrané datum přepočítáme a aktualizujeme vrstvu v mapě
            if (this.currentVisualizationType === 'interpolation') {
                this.runInterpolation();
            } else {
                this.toggleVisualization(this.currentVisualizationType);
            }
        } catch (e) {
            console.error(e);
            if (dateBadge && dateBadge.innerText.includes('Načítání')) {
                dateBadge.innerText = 'Chyba';
            }
        }
    }

    setTimelineLoadingState(isDetail, state) {
        const prefix = isDetail ? 'detail-' : '';
        const iconEl = document.getElementById(`${prefix}timeline-eutro-icon`);

        const isLoading = state === true || state === 'loading';
        if (iconEl) {
            if (isLoading) {
                iconEl.className = 'fa-solid fa-spinner fa-spin text-success';
            } else {
                iconEl.className = 'fa-solid fa-droplet text-success';
            }
        }
    }

    finalizeDateBadge(isDetail, fallbackDateStr) {
        const prefix = isDetail ? 'detail-' : '';
        const dateBadge = document.getElementById(`${prefix}timeline-date-badge`);
        const minDateSpan = document.getElementById(`${prefix}timeline-minimized-date`);

        let dateStr = this.currentActiveDate || fallbackDateStr || this.availableDates?.[0];
        let formattedDate = dateStr ? this.formatCzechDate(dateStr) : dateBadge?.dataset?.pendingDate;

        if (dateBadge && formattedDate) {
            dateBadge.dataset.pendingDate = formattedDate;
            dateBadge.innerText = formattedDate;
        }
        if (minDateSpan && formattedDate) {
            minDateSpan.dataset.pendingDate = formattedDate;
            minDateSpan.innerText = formattedDate;
        }

        this.setTimelineLoadingState(isDetail, false);
    }

    toggleVisualization(type) {
        const isDetail = this.config.context === 'pond-detail';
        const visible = type === 'points' ? 'visible' : 'none';
        if (this.map.getLayer(this.pointsSourceId)) this.map.setLayoutProperty(this.pointsSourceId, 'visibility', visible);
        if (this.map.getLayer(this.pointsSourceId + '-labels')) this.map.setLayoutProperty(this.pointsSourceId + '-labels', 'visibility', visible);

        if (type === 'points') {
            if (this.map.getLayer(this.interpolatedGridLayerId)) {
                this.map.setLayoutProperty(this.interpolatedGridLayerId, 'visibility', 'none');
            }
            this.finalizeDateBadge(isDetail);
        } else if (type === 'interpolation') {
            if (this.map.getLayer(this.interpolatedGridLayerId)) {
                this.map.setLayoutProperty(this.interpolatedGridLayerId, 'visibility', 'visible');
                this.finalizeDateBadge(isDetail);
            } else {
                setTimeout(() => this.runInterpolation(), 20);
            }
        } else if (this.map.getLayer(this.interpolatedGridLayerId)) {
            this.map.setLayoutProperty(this.interpolatedGridLayerId, 'visibility', 'none');
        }
    }

    async runInterpolation() {
        const isDetail = this.config.context === 'pond-detail';

        if (!this.currentSelectedPondPolygon) {
            const osmId = isDetail ? (this.pondOsmId || this.config.pondOsmId) : document.getElementById('pond-select')?.value;
            if (osmId && this.apiGeoJsonProxyUrl) {
                try {
                    const url = `${this.apiGeoJsonProxyUrl}?action=get_ponds&osm_id=${osmId}`;
                    const response = await fetch(url);
                    const data = await response.json();
                    if (data.features?.length) {
                        this.currentSelectedPondPolygon = data.features[0];
                    }
                } catch (e) { console.error(e); }
            }
        }

        if (!this.currentPointsGeoJson?.features?.length || !this.currentSelectedPondPolygon) {
            this.finalizeDateBadge(isDetail);
            return;
        }
        const bbox = turf.bbox(this.currentSelectedPondPolygon);

        const minLng = bbox[0];
        const minLat = bbox[1];
        const maxLng = bbox[2];
        const maxLat = bbox[3];
        if (minLng === maxLng || minLat === maxLat) return;

        const values = this.currentPointsGeoJson.features.map(p => p.properties.feature_value);
        if (values.length === 0) return;

        // Support MultiPolygon and FeatureCollections with multiple polygon features
        const pondFeatures = this.currentSelectedPondPolygon.type === 'FeatureCollection'
            ? this.currentSelectedPondPolygon.features
            : [this.currentSelectedPondPolygon];

        const isPointInPond = (pt) => {
            for (let i = 0; i < pondFeatures.length; i++) {
                if (turf.booleanPointInPolygon(pt, pondFeatures[i])) return true;
            }
            return false;
        };

        // Aspect-ratio aware grid resolution
        const midLat = (minLat + maxLat) / 2;
        const cosLat = Math.cos(midLat * Math.PI / 180);
        const widthKm = Math.max(0.001, (maxLng - minLng) * 111.32 * cosLat);
        const heightKm = Math.max(0.001, (maxLat - minLat) * 110.57);

        let cols = IDW_CONFIG.gridCols;
        let rows = Math.round(cols * (heightKm / widthKm));
        rows = Math.max(50, Math.min(600, rows)); // Keep rows within reasonable bounds

        const lngStep = (maxLng - minLng) / cols;
        const latStep = (maxLat - minLat) / rows;

        // Color stops matching MapLibre legend
        const colorStops = [
            { val: 0, r: 27, g: 63, b: 103 },    // #1B3F67
            { val: 30, r: 47, g: 109, b: 179 },  // #2F6DB3
            { val: 60, r: 0, g: 166, b: 81 },    // #00A651
            { val: 90, r: 255, g: 242, b: 0 },   // #FFF200
            { val: 120, r: 255, g: 140, b: 0 },  // #FF8C00
            { val: 200, r: 227, g: 26, b: 28 },  // #E31A1C
            { val: 350, r: 127, g: 0, b: 0 }     // #7F0000
        ];

        const getColorForValue = (val) => {
            if (isNaN(val) || val <= colorStops[0].val) return colorStops[0];
            if (val >= colorStops[colorStops.length - 1].val) return colorStops[colorStops.length - 1];
            for (let i = 0; i < colorStops.length - 1; i++) {
                if (val >= colorStops[i].val && val <= colorStops[i + 1].val) {
                    const t = (val - colorStops[i].val) / (colorStops[i + 1].val - colorStops[i].val);
                    return {
                        r: Math.round(colorStops[i].r + t * (colorStops[i + 1].r - colorStops[i].r)),
                        g: Math.round(colorStops[i].g + t * (colorStops[i + 1].g - colorStops[i].g)),
                        b: Math.round(colorStops[i].b + t * (colorStops[i + 1].b - colorStops[i].b))
                    };
                }
            }
            return colorStops[0];
        };

        const canvas = document.createElement('canvas');
        canvas.width = cols;
        canvas.height = rows;
        const ctx = canvas.getContext('2d');
        const imgData = ctx.createImageData(cols, rows);
        const data = imgData.data;

        // Pre-extract valid points coordinates and values
        const points = this.currentPointsGeoJson.features
            .filter(p => p.geometry && p.geometry.coordinates && p.properties.feature_value != null)
            .map(p => ({
                lng: p.geometry.coordinates[0],
                lat: p.geometry.coordinates[1],
                val: Number(p.properties.feature_value)
            }));

        if (points.length === 0) return;

        const numNeighbors = Math.min(IDW_CONFIG.neighbors, points.length);
        const power = IDW_CONFIG.power;

        const distBuf = new Float64Array(points.length);

        // Přísně omezený dosah interpolace (cca 250 - 500 m od měřicích bodů pro zamezení šíření na celý rybník)
        const maxDistKm = Math.max(0.25, Math.min(0.5, Math.max(widthKm, heightKm) * 0.15));

        for (let r = 0; r < rows; r++) {
            const centerLat = maxLat - (r + 0.5) * latStep;
            const centerCosLat = Math.cos(centerLat * Math.PI / 180);

            for (let c = 0; c < cols; c++) {
                const centerLng = minLng + (c + 0.5) * lngStep;
                const centerPoint = turf.point([centerLng, centerLat]);

                const pixelIndex = (r * cols + c) * 4;

                if (!isPointInPond(centerPoint)) {
                    data[pixelIndex + 3] = 0; // Transparent outside reservoir polygon
                    continue;
                }

                // Compute distances to all points efficiently
                let exactMatchVal = null;
                let minPointDist = Infinity;
                for (let i = 0; i < points.length; i++) {
                    const dx = (centerLng - points[i].lng) * 111.32 * centerCosLat;
                    const dy = (centerLat - points[i].lat) * 110.57;
                    const dist = Math.sqrt(dx * dx + dy * dy);
                    if (dist < minPointDist) minPointDist = dist;
                    if (dist < 0.0001) { // Exact match within 10 cm
                        exactMatchVal = points[i].val;
                        break;
                    }
                    distBuf[i] = dist;
                }

                // Pokud je buňka příliš daleko od všech měřicích bodů, necháme ji průhlednou
                if (minPointDist > maxDistKm) {
                    data[pixelIndex + 3] = 0;
                    continue;
                }

                let cellValue;
                if (exactMatchVal !== null) {
                    cellValue = exactMatchVal;
                } else {
                    let nearestCount = 0;
                    const nearestDists = new Float64Array(numNeighbors);
                    const nearestVals = new Float64Array(numNeighbors);

                    for (let i = 0; i < points.length; i++) {
                        const d = distBuf[i];
                        if (nearestCount < numNeighbors) {
                            nearestDists[nearestCount] = d;
                            nearestVals[nearestCount] = points[i].val;
                            nearestCount++;
                        } else {
                            let maxIdx = 0;
                            for (let k = 1; k < numNeighbors; k++) {
                                if (nearestDists[k] > nearestDists[maxIdx]) maxIdx = k;
                            }
                            if (d < nearestDists[maxIdx]) {
                                nearestDists[maxIdx] = d;
                                nearestVals[maxIdx] = points[i].val;
                            }
                        }
                    }

                    let valSum = 0;
                    let weightSum = 0;
                    for (let i = 0; i < nearestCount; i++) {
                        const d = Math.max(0.0001, nearestDists[i]);
                        const w = 1 / Math.pow(d, power);
                        valSum += nearestVals[i] * w;
                        weightSum += w;
                    }

                    if (weightSum > 0) {
                        cellValue = valSum / weightSum;
                    }
                }

                if (cellValue !== undefined && !isNaN(cellValue)) {
                    const color = getColorForValue(cellValue);
                    data[pixelIndex] = color.r;
                    data[pixelIndex + 1] = color.g;
                    data[pixelIndex + 2] = color.b;

                    // Plynulý přechod do průhlednosti směrem k hranici dosahu měření
                    let alpha = 255;
                    const fadeStart = maxDistKm * 0.5;
                    if (minPointDist > fadeStart) {
                        const fadeRatio = 1 - (minPointDist - fadeStart) / (maxDistKm - fadeStart);
                        alpha = Math.round(255 * Math.max(0, Math.min(1, fadeRatio)));
                    }
                    data[pixelIndex + 3] = alpha;
                } else {
                    data[pixelIndex + 3] = 0;
                }
            }
        }

        ctx.putImageData(imgData, 0, 0);
        const dataUrl = canvas.toDataURL();

        const existingSource = this.map.getSource(this.interpolatedGridSourceId);
        if (existingSource && typeof existingSource.updateImage === 'function') {
            existingSource.updateImage({
                url: dataUrl,
                coordinates: [
                    [minLng, maxLat],
                    [maxLng, maxLat],
                    [maxLng, minLat],
                    [minLng, minLat]
                ]
            });
            if (this.map.getLayer(this.interpolatedGridLayerId)) {
                this.map.setLayoutProperty(this.interpolatedGridLayerId, 'visibility', 'visible');
            }
        } else {
            if (this.map.getLayer(this.interpolatedGridLayerId)) this.map.removeLayer(this.interpolatedGridLayerId);
            if (this.map.getSource(this.interpolatedGridSourceId)) this.map.removeSource(this.interpolatedGridSourceId);

            this.map.addSource(this.interpolatedGridSourceId, {
                type: 'image',
                url: dataUrl,
                coordinates: [
                    [minLng, maxLat],
                    [maxLng, maxLat],
                    [maxLng, minLat],
                    [minLng, minLat]
                ]
            });

            this.map.addLayer({
                id: this.interpolatedGridLayerId,
                type: 'raster',
                source: this.interpolatedGridSourceId,
                paint: {
                    'raster-opacity': 0.7,
                    'raster-fade-duration': 0
                }
            }, this.map.getLayer('ponds-outline-layer') ? 'ponds-outline-layer' : undefined);
        }

        this.finalizeDateBadge(this.config.context === 'pond-detail');
    }

    renderInternalMarkers(geojson) {
        if (!geojson?.features) return;

        // Remove existing markers
        this.measurementPointMarkers.forEach(marker => marker.remove());
        this.measurementPointMarkers = [];

        const checkbox = document.querySelector(`.layer-toggle-check[value="measurement-points"]`);
        const isVisible = checkbox ? checkbox.checked : true;

        const bounds = new maplibregl.LngLatBounds();

        // Řazení bodů: nenasdílené vespod (přidány dříve, nižší z-index), nasdílené a vlastní nahoře
        const sortedFeatures = [...geojson.features].sort((a, b) => {
            const priority = { unshared: 0, shared: 1, owner: 2 };
            const pA = priority[a.properties?.access_status || 'owner'] ?? 2;
            const pB = priority[b.properties?.access_status || 'owner'] ?? 2;
            return pA - pB;
        });

        sortedFeatures.forEach(f => {
            const props = f.properties;
            const typeKey = String(props.type);
            const style = this.markerStyles[typeKey] || this.markerStyles.default;
            const accessStatus = props.access_status || 'owner';

            const el = document.createElement('div');
            el.className = 'map-marker';
            if (accessStatus === 'unshared') {
                el.style.backgroundColor = '#6c757d';
                el.style.zIndex = '1';
                el.innerHTML = `<i class="fa-solid fa-lock"></i>`;
                el.title = `${props.name} (Nenasdíleno${props.subject_name ? ' - vlastník: ' + props.subject_name : ''})`;
            } else if (accessStatus === 'shared') {
                el.style.backgroundColor = style.color;
                el.style.zIndex = '5';
                el.innerHTML = `<i class="${style.icon}"></i>`;
                el.title = `${props.name} (Nasdíleno)`;
            } else {
                el.style.backgroundColor = style.color;
                el.style.zIndex = '10';
                el.innerHTML = `<i class="${style.icon}"></i>`;
                el.title = props.name;
            }

            const marker = new maplibregl.Marker({ element: el, anchor: 'center' })
                .setLngLat(f.geometry.coordinates);
            if (isVisible) marker.addTo(this.map);

            let popupContent = `<div class="p-1" style="max-width: 260px; font-size: 0.8rem; line-height: 1.3;">`;
            popupContent += `<div class="fw-bold text-dark text-truncate" title="${props.name}">${props.name}</div>`;
            popupContent += `<div class="text-muted fs-9 mb-1">${style.label}${props.subject_name ? ' • ' + props.subject_name : ''}</div>`;
            if (props.source) {
                popupContent += `<div class="fs-9 text-muted text-truncate mb-1"><strong>Zdroj dat:</strong> ${props.source}</div>`;
            }
            if (props.variables) {
                popupContent += `<div class="fs-9 text-muted text-truncate mb-1" title="${props.variables}"><strong>Měřené veličiny:</strong> ${props.variables}</div>`;
            }
            if (props.min_time && props.max_time) {
                popupContent += `<div class="fs-9 text-muted mb-1"><strong>Časový úsek:</strong> ${props.min_time} – ${props.max_time}</div>`;
            }

            if (accessStatus === 'unshared') {
                if (props.edit_url) {
                    popupContent += `<div class="mt-2 pt-1">
                        <a href="${props.edit_url}" class="btn btn-sm fs-8 btn-green">
                            <i class="fa-solid fa-envelope me-1"></i>Požádat o přístup
                        </a>
                    </div>`;
                }
            } else {
                popupContent += `<div class="mt-2 pt-1 d-flex gap-1">
                    <button class="btn btn-sm btn-green show-point-analytics-btn fs-8 text-nowrap" 
                        data-point-id="${props.id}" 
                        data-point-name="${(props.name || '').replace(/"/g, '&quot;')}"
                        data-pond-id="${props.pond_id || ''}"
                        data-variables="${(props.variables || '').replace(/"/g, '&quot;')}"
                        data-unit-ids="${props.unit_ids || ''}"
                        data-min-time="${props.min_time || ''}"
                        data-max-time="${props.max_time || ''}">
                        <i class="fa-solid fa-chart-line me-1"></i>Analýza dat
                    </button>
                    ${props.edit_url ? `<a href="${props.edit_url}" class="btn btn-sm btn-light-green fs-8 text-nowrap">Detail</a>` : ''}
                </div>`;
            }
            popupContent += `</div>`;
            const popup = new maplibregl.Popup({ offset: 25, closeButton: false, maxWidth: '280px' }).setHTML(popupContent);

            el.addEventListener('click', (e) => {
                e.stopPropagation();
                if (this.activePopup && this.activePopup !== popup) {
                    this.activePopup.remove();
                }
                if (popup.isOpen()) {
                    popup.remove();
                    this.activePopup = null;
                } else {
                    popup.setLngLat(f.geometry.coordinates).addTo(this.map);
                    this.activePopup = popup;
                    if (popup.getElement()) {
                        popup.getElement().style.zIndex = '1100';
                    }
                }
            });

            if (this.config.context === 'measurement-edit') {
                el.addEventListener('click', (e) => {
                    const pondSelect = document.getElementById('pond-select');
                    const pointSelect = document.getElementById('point-select');

                    if (pondSelect && pointSelect) {
                        if (pondSelect.value != props.pond_id) {
                            pondSelect.value = props.pond_id;
                            const event = new Event('change');
                            pondSelect.dispatchEvent(event);
                            setTimeout(() => {
                                if (pointSelect) pointSelect.value = props.id;
                            }, 500);
                        } else {
                            pointSelect.value = props.id;
                        }
                    }
                });
            }

            this.measurementPointMarkers.push(marker);
            bounds.extend(f.geometry.coordinates);
        });
        this.updatePointsLegend();

        if (geojson.features.length > 0 && this.config.context !== 'pond-detail' && !this.focusPoint) {
            this.map.fitBounds(bounds, { padding: 50, maxZoom: 15 });
        }
    }

    setupMeasurementEdit() {
        this.renderInternalMarkers(this.initialMeasurementPointsGeoJson);

        // Add source and layer for highlighted pond
        this.map.addSource('highlighted-pond', { 'type': 'geojson', 'data': { 'type': 'FeatureCollection', 'features': [] } });
        this.map.addLayer({
            'id': 'highlighted-pond-layer',
            'type': 'fill',
            'source': 'highlighted-pond',
            'paint': { 'fill-color': '#ffc107', 'fill-opacity': 0.4 }
        });

        // Initial highlight if pondOsmId is set
        if (this.pondOsmId) this.highlightSinglePond(this.pondOsmId);
    }

    setupMeasurementPointEdit() {
        this.renderInternalMarkers(this.initialMeasurementPointsGeoJson);

        // Map click updates coordinates input directly in the main form
        this.map.on('click', (e) => {
            const input = document.querySelector('input[name="coordinates_gps"]');
            if (input) {
                input.value = `${e.lngLat.lat.toFixed(5)}, ${e.lngLat.lng.toFixed(5)}`;
                // Trigger change for any potential listeners
                input.dispatchEvent(new Event('change'));
            }
        });

        if (this.pondOsmId) this.highlightSinglePond(this.pondOsmId, !this.focusPoint);

        if (this.focusPoint) {
            const coords = this.focusPoint.split(',').map(c => parseFloat(c.trim()));
            if (coords.length === 2 && !isNaN(coords[0]) && !isNaN(coords[1])) {
                this.map.flyTo({ center: [coords[1], coords[0]], zoom: 16 });
            }
        }
    }

    setupAjaxIntegration() {
        $.nette.ext('mapUpdate', {
            success: (payload) => {
                if (payload.filteredOsmIds) {
                    this.filteredOsmIds = JSON.parse(payload.filteredOsmIds);
                    this.loadFilteredPonds();
                }
                if (payload.measurementPointsGeoJson) {
                    this.renderInternalMarkers(JSON.parse(payload.measurementPointsGeoJson));
                }
            }
        });
    }

    showSpinner(target) {
        const $target = $(target);
        if (!$target.length) return;

        let count = $target.data('active-loads') || 0;
        count++;
        $target.data('active-loads', count);

        $target.find('.spinner-wrapper').removeClass('d-none');
        $target.find('.icon-wrapper').addClass('d-none');
    }

    hideSpinner(target) {
        const $target = $(target);
        if (!$target.length) return;

        let count = $target.data('active-loads') || 0;
        count = Math.max(0, count - 1);
        $target.data('active-loads', count);

        if (count === 0) {
            $target.find('.spinner-wrapper').addClass('d-none');
            $target.find('.icon-wrapper').removeClass('d-none');
        }
    }

    debounce(func, delay) {
        let timeout;
        return (...args) => {
            clearTimeout(timeout);
            timeout = setTimeout(() => func.apply(this, args), delay);
        };
    }
}
