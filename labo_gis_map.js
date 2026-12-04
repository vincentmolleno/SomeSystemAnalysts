/* Labo Municipal GIS & 52-Barangay Interactive Map Module
 * Include via: <script src="labo_gis_map.js"></script>
 */
(function (global) {
  'use strict';

  const DEFAULT_CENTER = [14.1560, 122.8310];

  const LABO_BRGY_COORDS = {
    'Anahaw': [14.1562, 122.8312],
    'Anameam': [14.1645, 122.8420],
    'Awitan': [14.1410, 122.8150],
    'Baay': [14.1320, 122.7980],
    'Bagacay': [14.1780, 122.8210],
    'Bagong Silang I': [14.1180, 122.7650],
    'Bagong Silang II': [14.1120, 122.7520],
    'Bagong Silang III': [14.1060, 122.7400],
    'Bakiad': [14.1490, 122.8050],
    'Bautista': [14.1680, 122.8560],
    'Bayabas': [14.1840, 122.8490],
    'Bayan-bayan': [14.1535, 122.8285],
    'Benit': [14.1390, 122.7820],
    'Bulhao': [14.1710, 122.8090],
    'Cabatuhan': [14.1290, 122.8410],
    'Cabusay': [14.1610, 122.8670],
    'Calabasa': [14.1920, 122.8330],
    'Canapawan': [14.1440, 122.8580],
    'Daguit': [14.1220, 122.8190],
    'Dalas': [14.1590, 122.8240],
    'Dumagmang': [14.1750, 122.8380],
    'Exciban': [14.1350, 122.8640],
    'Fundado': [14.1660, 122.7940],
    'Gumamela': [14.1575, 122.8340],
    'Guinacutan': [14.1470, 122.8460],
    'Guisican': [14.1150, 122.8350],
    'Iberica': [14.1890, 122.8120],
    'Kalamunding': [14.1548, 122.8325],
    'Lugui': [14.1270, 122.7890],
    'Mabilo I': [14.1730, 122.8610],
    'Mabilo II': [14.1790, 122.8720],
    'Macogon': [14.1190, 122.8530],
    'Mahawan-hawan': [14.1420, 122.8710],
    'Malangcao-Basud': [14.1310, 122.8790],
    'Malasugui': [14.1510, 122.8390],
    'Malatap': [14.1860, 122.8580],
    'Malaya': [14.1074, 122.5901],
    'Malibago': [14.1630, 122.8140],
    'Maot': [14.1950, 122.8450],
    'Masalong': [14.1460, 122.8210],
    'Matanlang': [14.1130, 122.8040],
    'Napaod': [14.1690, 122.8270],
    'Pag-Asa': [14.1550, 122.8180],
    'Pangpang': [14.1585, 122.8295],
    'Pinya': [14.1525, 122.8360],
    'San Antonio': [14.1380, 122.8510],
    'San Francisco': [14.1760, 122.7990],
    'Santa Cruz': [14.1500, 122.8110],
    'Submakin': [14.1210, 122.7710],
    'Talobatib': [14.1620, 122.8520],
    'Tigbinan': [14.1340, 122.8280],
    'Tulay na Lupa': [14.1670, 122.8830],
  };

  function escapeHtml(val) {
    return String(val ?? '')
      .replaceAll('&', '&amp;')
      .replaceAll('<', '&lt;')
      .replaceAll('>', '&gt;')
      .replaceAll('"', '&quot;')
      .replaceAll("'", '&#039;');
  }

  function getEcosystemColor(eco) {
    const e = String(eco || '').toLowerCase();
    if (e.includes('irrigated')) return '#059669';
    if (e.includes('lowland')) return '#0284c7';
    if (e.includes('upland')) return '#d97706';
    return '#475569';
  }

  function resolveCoords(brgy, idx) {
    const lat = parseFloat(brgy.center_lat);
    const lng = parseFloat(brgy.center_lng);
    if (!Number.isNaN(lat) && !Number.isNaN(lng) && lat !== 0 && lng !== 0) {
      return [lat, lng];
    }
    const name = String(brgy.barangay_name || '').trim();
    if (LABO_BRGY_COORDS[name]) {
      return LABO_BRGY_COORDS[name];
    }
    const angle = (idx / 52) * Math.PI * 2;
    const radius = 0.015 + (idx % 5) * 0.008;
    return [
      DEFAULT_CENTER[0] + Math.sin(angle) * radius,
      DEFAULT_CENTER[1] + Math.cos(angle) * radius,
    ];
  }

  function buildFallbackBarangayList() {
    return Object.entries(LABO_BRGY_COORDS).map(([name, coords], idx) => ({
      id: idx + 1,
      barangay_name: name,
      dominant_ecosystem: idx % 3 === 0 ? 'Irrigated' : (idx % 3 === 1 ? 'Rainfed-Lowland' : 'Rainfed-Upland'),
      total_rice_ha: 55.0,
      center_lat: coords[0],
      center_lng: coords[1],
    }));
  }

  class LaboGisMapController {
    constructor(options = {}) {
      this.mapId = options.mapId || 'labo-map';
      this.center = options.center || DEFAULT_CENTER;
      this.zoom = options.zoom || 12;
      this.onSelectBarangay = typeof options.onSelectBarangay === 'function' ? options.onSelectBarangay : null;
      this.map = null;
      this.layerGroup = null;
      this.barangays = [];
      this.markersById = new Map();
      this.ecoFilter = 'All';
      this.searchQuery = '';
    }

    init() {
      const container = document.getElementById(this.mapId);
      if (!container || typeof L === 'undefined') return null;

      if (this.map) {
        setTimeout(() => this.map.invalidateSize(), 80);
        return this.map;
      }

      this.map = L.map(this.mapId).setView(this.center, this.zoom);
      L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        attribution: '&copy; OpenStreetMap contributors',
        maxZoom: 18,
      }).addTo(this.map);

      this.layerGroup = L.layerGroup().addTo(this.map);
      this.addLegend();
      return this.map;
    }

    addLegend() {
      if (!this.map || typeof L === 'undefined') return;
      const legend = L.control({ position: 'bottomleft' });
      legend.onAdd = function () {
        const div = L.DomUtil.create('div');
        div.style.cssText = 'background:rgba(255,255,255,0.95);padding:8px 10px;border-radius:10px;border:1px solid #cbd5e1;font-family:Inter,system-ui,sans-serif;font-size:11px;line-height:1.5;color:#1e293b;box-shadow:0 1px 4px rgba(0,0,0,0.08);';
        div.innerHTML = `
          <div style="font-weight:700;margin-bottom:3px;color:#0f172a;">Labo GIS Legend</div>
          <div><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#0f172a;margin-right:6px;"></span>OMAg Municipal Hub</div>
          <div><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#059669;margin-right:6px;"></span>Irrigated</div>
          <div><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#0284c7;margin-right:6px;"></span>Rainfed-Lowland</div>
          <div><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#d97706;margin-right:6px;"></span>Rainfed-Upland</div>
        `;
        return div;
      };
      legend.addTo(this.map);
    }

    setBarangays(list) {
      this.barangays = Array.isArray(list) && list.length ? list : buildFallbackBarangayList();
      this.render();
    }

    setFilter({ ecosystem, search } = {}) {
      if (ecosystem !== undefined) this.ecoFilter = ecosystem;
      if (search !== undefined) this.searchQuery = search;
      this.render();
    }

    render(fitAll = true) {
      this.init();
      if (!this.map || !this.layerGroup) return 0;

      this.layerGroup.clearLayers();
      this.markersById.clear();

      // Municipal Hub Marker
      L.circleMarker(this.center, {
        radius: 9,
        fillColor: '#0f172a',
        color: '#ffffff',
        weight: 2.5,
        opacity: 1,
        fillOpacity: 0.95,
      })
        .addTo(this.layerGroup)
        .bindPopup('<strong>OMAg Labo Distribution Hub</strong><br>14.1560&deg; N, 122.8310&deg; E<br>52 Barangays &bull; 2,860.19 ha');

      const q = String(this.searchQuery || '').trim().toLowerCase();
      const bounds = [this.center];
      let count = 0;

      this.barangays.forEach((b, idx) => {
        const eco = String(b.dominant_ecosystem || 'Irrigated');
        const name = String(b.barangay_name || `Barangay ${idx + 1}`);

        if (this.ecoFilter && this.ecoFilter !== 'All' && eco.toLowerCase() !== this.ecoFilter.toLowerCase()) {
          return;
        }
        if (q && !name.toLowerCase().includes(q) && !eco.toLowerCase().includes(q)) {
          return;
        }

        const coords = resolveCoords(b, idx);
        const color = getEcosystemColor(eco);
        const ha = Number(b.total_rice_ha || 0).toFixed(2);
        const brgyId = String(b.id ?? idx + 1);

        const marker = L.circleMarker(coords, {
          radius: 7,
          fillColor: color,
          color: '#ffffff',
          weight: 2,
          opacity: 1,
          fillOpacity: 0.9,
        });

        const actionBtnHtml = this.onSelectBarangay
          ? `<button type="button" data-brgy-id="${escapeHtml(brgyId)}" class="labo-gis-select-btn" style="margin-top:6px;width:100%;padding:5px 8px;border-radius:6px;border:none;background:#065f46;color:#fff;font-weight:700;font-size:11px;cursor:pointer;">Inspect Varieties &rarr;</button>`
          : '';

        marker.bindPopup(`
          <div style="min-width:180px;font-family:Inter,system-ui,sans-serif;font-size:12px;line-height:1.45;">
            <div style="font-weight:800;color:#0f172a;font-size:13px;">${escapeHtml(name)}</div>
            <div style="color:#475569;margin-top:2px;">Ecosystem: <strong style="color:${color};">${escapeHtml(eco)}</strong></div>
            <div style="color:#475569;">Rice Area: <strong>${ha} ha</strong></div>
            <div style="color:#64748b;font-size:11px;margin-top:2px;">${coords[0].toFixed(4)}&deg; N, ${coords[1].toFixed(4)}&deg; E</div>
            ${actionBtnHtml}
          </div>
        `);

        marker.on('popupopen', (e) => {
          const btn = e.popup.getElement()?.querySelector('.labo-gis-select-btn');
          if (btn && this.onSelectBarangay) {
            btn.onclick = () => this.onSelectBarangay(b);
          }
        });

        marker.bindTooltip(`${name} (${eco})`, { direction: 'top' });
        marker.addTo(this.layerGroup);
        this.markersById.set(brgyId, marker);
        bounds.push(coords);
        count += 1;
      });

      if (fitAll && bounds.length > 1) {
        this.map.fitBounds(bounds, { padding: [24, 24] });
      }
      return count;
    }

    focusBarangay(brgyId) {
      this.init();
      const marker = this.markersById.get(String(brgyId));
      if (!marker || !this.map) return false;
      this.map.setView(marker.getLatLng(), 13);
      marker.openPopup();
      return true;
    }

    centerHub() {
      this.init();
      if (this.map) {
        this.map.setView(this.center, this.zoom);
      }
    }

    fitAll() {
      this.render(true);
    }
  }

  global.LaboGisMapController = LaboGisMapController;
  global.LABO_BRGY_COORDS = LABO_BRGY_COORDS;
})(window);