<x-filament-panels::page>
    <div id="cleaning-workers-live-map" class="cw-live-map" dir="rtl">
        <div class="cw-live-map__summary">
            <div class="cw-live-map__card">
                <span class="cw-live-map__label">إجمالي العمال النشطين</span>
                <strong data-role="stat-total">—</strong>
            </div>
            <div class="cw-live-map__card cw-live-map__card--live">
                <span class="cw-live-map__label">موقع مباشر نشط</span>
                <strong data-role="stat-live">—</strong>
            </div>
            <div class="cw-live-map__card cw-live-map__card--danger">
                <span class="cw-live-map__label">الموقع مغلق (إنذار)</span>
                <strong data-role="stat-disabled">—</strong>
            </div>
            <div class="cw-live-map__card">
                <span class="cw-live-map__label">بدون إحداثيات / غير محدّث</span>
                <strong data-role="stat-other">—</strong>
            </div>
        </div>

        <div class="cw-live-map__toolbar">
            <div class="cw-live-map__filters" data-role="filters">
                <button type="button" data-filter="all" class="cw-live-map__chip is-active">الكل</button>
                <button type="button" data-filter="disabled" class="cw-live-map__chip">الموقع مغلق</button>
                <button type="button" data-filter="live" class="cw-live-map__chip">مباشر الآن</button>
                <button type="button" data-filter="stale" class="cw-live-map__chip">غير محدّث مؤخراً</button>
                <button type="button" data-filter="unknown" class="cw-live-map__chip">بلا إحداثيات</button>
            </div>
            <div class="cw-live-map__actions">
                <span class="cw-live-map__muted" data-role="last-refresh">جارٍ التحميل...</span>
                <button type="button" data-role="refresh" class="cw-live-map__refresh">تحديث الآن</button>
            </div>
        </div>

        <div class="cw-live-map__grid">
            <div class="cw-live-map__panel">
                <div data-role="map" wire:ignore class="cw-live-map__canvas"></div>
            </div>
            <div class="cw-live-map__panel cw-live-map__list-panel">
                <div class="cw-live-map__list" data-role="workers"></div>
            </div>
        </div>

        <div data-role="error" class="cw-live-map__error" hidden></div>
    </div>

    <style>
        .cw-live-map { display: grid; gap: 1rem; }
        .cw-live-map__summary { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: .75rem; }
        .cw-live-map__card, .cw-live-map__panel {
            border: 1px solid rgb(229 231 235);
            background: rgb(255 255 255);
            border-radius: .9rem;
            padding: .9rem 1rem;
        }
        .dark .cw-live-map__card, .dark .cw-live-map__panel {
            border-color: rgb(55 65 81);
            background: rgb(17 24 39 / .65);
        }
        .cw-live-map__card { display: grid; gap: .25rem; }
        .cw-live-map__card strong { font-size: 1.35rem; font-weight: 800; }
        .cw-live-map__card--live strong { color: rgb(5 150 105); }
        .cw-live-map__card--danger strong { color: rgb(220 38 38); }
        .cw-live-map__label, .cw-live-map__muted { color: rgb(107 114 128); font-size: .78rem; }
        .dark .cw-live-map__label, .dark .cw-live-map__muted { color: rgb(156 163 175); }
        .cw-live-map__toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; }
        .cw-live-map__filters { display: flex; flex-wrap: wrap; gap: .5rem; }
        .cw-live-map__chip, .cw-live-map__refresh {
            border: 1px solid rgb(209 213 219);
            border-radius: 999px;
            padding: .35rem .8rem;
            font-size: .78rem;
            font-weight: 700;
            cursor: pointer;
            background: rgb(255 255 255);
            color: rgb(55 65 81);
        }
        .dark .cw-live-map__chip, .dark .cw-live-map__refresh {
            border-color: rgb(75 85 99);
            background: rgb(31 41 55);
            color: rgb(229 231 235);
        }
        .cw-live-map__chip.is-active { background: rgb(37 99 235); border-color: rgb(37 99 235); color: white; }
        .cw-live-map__actions { display: flex; align-items: center; gap: .75rem; }
        .cw-live-map__grid { display: grid; grid-template-columns: minmax(0, 1.55fr) minmax(320px, .85fr); gap: 1rem; }
        .cw-live-map__canvas { width: 100%; height: 520px; border-radius: .75rem; z-index: 1; }
        .cw-live-map__list-panel { max-height: 552px; overflow: auto; }
        .cw-live-map__list { display: grid; gap: .65rem; }
        .cw-live-map__worker {
            border: 1px solid rgb(229 231 235);
            border-radius: .75rem;
            padding: .75rem;
            display: grid;
            gap: .4rem;
            cursor: pointer;
        }
        .dark .cw-live-map__worker { border-color: rgb(55 65 81); background: rgb(31 41 55 / .5); }
        .cw-live-map__worker[data-status="disabled"] { border-color: rgb(239 68 68); background: rgb(254 242 242); }
        .dark .cw-live-map__worker[data-status="disabled"] { border-color: rgb(185 28 28); background: rgb(127 29 29 / .22); }
        .cw-live-map__worker-head { display: flex; align-items: flex-start; justify-content: space-between; gap: .5rem; }
        .cw-live-map__worker-name { font-weight: 800; font-size: .88rem; }
        .cw-live-map__badge { border-radius: 999px; padding: .2rem .55rem; font-size: .7rem; font-weight: 800; white-space: nowrap; }
        .cw-live-map__badge[data-status="live"] { background: rgb(220 252 231); color: rgb(21 128 61); }
        .cw-live-map__badge[data-status="stale"] { background: rgb(254 243 199); color: rgb(180 83 9); }
        .cw-live-map__badge[data-status="disabled"] { background: rgb(254 226 226); color: rgb(185 28 28); }
        .cw-live-map__badge[data-status="unknown"] { background: rgb(243 244 246); color: rgb(75 85 99); }
        .cw-live-map__links { display: flex; flex-wrap: wrap; gap: .6rem; font-size: .75rem; }
        .cw-live-map__links a { color: rgb(37 99 235); text-decoration: underline; }
        .cw-live-map__error { border: 1px solid rgb(254 202 202); background: rgb(254 242 242); color: rgb(185 28 28); border-radius: .7rem; padding: .75rem; font-size: .8rem; }
        .cw-marker {
            display: grid; place-items: center; width: 32px; height: 32px; border: 3px solid #fff;
            border-radius: 999px; box-shadow: 0 4px 12px rgb(0 0 0 / .28); color: #fff; font-size: 12px; font-weight: 900;
        }
        .cw-marker--live { background: #16a34a; }
        .cw-marker--stale { background: #d97706; }
        .cw-marker--disabled { background: #dc2626; }
        @media (max-width: 1100px) {
            .cw-live-map__summary { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .cw-live-map__grid { grid-template-columns: minmax(0, 1fr); }
        }
    </style>

    @script
    <script>
        (() => {
            const root = document.getElementById('cleaning-workers-live-map');
            if (!root) return;
            const config = @js($liveMapConfig);

            const loadLeaflet = () => {
                if (window.L?.map) return Promise.resolve(window.L);
                if (window.__dllniLeafletPromise) return window.__dllniLeafletPromise;
                window.__dllniLeafletPromise = new Promise((resolve, reject) => {
                    if (!document.querySelector('link[data-dllni-leaflet]')) {
                        const link = document.createElement('link');
                        link.rel = 'stylesheet';
                        link.href = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';
                        link.integrity = 'sha256-p4NxAoJBhIINfQ3ynHTYKnqi2SM2g8h3E5A6bbVYUQ4=';
                        link.crossOrigin = '';
                        link.dataset.dllniLeaflet = '1';
                        document.head.appendChild(link);
                    }
                    const script = document.createElement('script');
                    script.src = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js';
                    script.integrity = 'sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=';
                    script.crossOrigin = '';
                    script.dataset.dllniLeaflet = '1';
                    script.onload = () => resolve(window.L);
                    script.onerror = reject;
                    document.head.appendChild(script);
                });
                return window.__dllniLeafletPromise;
            };

            const state = {
                map: null,
                layer: null,
                markers: new Map(),
                workers: [],
                filter: 'all',
                fittedOnce: false,
                pollTimer: null,
            };

            const fmt = (iso) => {
                if (!iso) return '—';
                const d = new Date(iso);
                return Number.isNaN(d.getTime()) ? '—' : d.toLocaleString('ar-SY');
            };

            const filteredWorkers = () => state.filter === 'all'
                ? state.workers
                : state.workers.filter((w) => w.gpsStatus === state.filter);

            const render = () => {
                const list = root.querySelector('[data-role="workers"]');
                if (!list) return;
                list.replaceChildren();

                const visible = filteredWorkers();
                if (visible.length === 0) {
                    const empty = document.createElement('div');
                    empty.className = 'cw-live-map__muted';
                    empty.textContent = 'لا يوجد عمال ضمن هذا الفلتر حالياً.';
                    list.appendChild(empty);
                }

                if (state.layer && window.L) {
                    state.layer.clearLayers();
                    state.markers.clear();
                }

                const bounds = window.L ? window.L.latLngBounds([]) : null;
                visible.forEach((w, idx) => {
                    const card = document.createElement('div');
                    card.className = 'cw-live-map__worker';
                    card.dataset.status = w.gpsStatus;

                    const head = document.createElement('div');
                    head.className = 'cw-live-map__worker-head';
                    const idBox = document.createElement('div');
                    const name = document.createElement('div');
                    name.className = 'cw-live-map__worker-name';
                    name.textContent = `${w.name}`;
                    const phone = document.createElement('div');
                    phone.className = 'cw-live-map__muted';
                    phone.textContent = w.phone || 'لا يوجد هاتف';
                    idBox.append(name, phone);

                    const badge = document.createElement('span');
                    badge.className = 'cw-live-map__badge';
                    badge.dataset.status = w.gpsStatus;
                    badge.textContent = w.gpsStatusLabel;
                    head.append(idBox, badge);

                    const meta = document.createElement('div');
                    meta.className = 'cw-live-map__muted';
                    const parts = [];
                    if (w.locationDisabledAt) parts.push(`إغلاق الموقع: ${fmt(w.locationDisabledAt)}`);
                    if (w.recordedAt) parts.push(`آخر إحداثية: ${fmt(w.recordedAt)}`);
                    else if (w.lastHeartbeatAt) parts.push(`آخر اتصال: ${fmt(w.lastHeartbeatAt)}`);
                    meta.textContent = parts.join(' • ') || 'لم يتم استلام إشارة بعد';

                    const links = document.createElement('div');
                    links.className = 'cw-live-map__links';
                    if (w.workerUrl) {
                        const a = document.createElement('a');
                        a.href = w.workerUrl;
                        a.textContent = 'ملف العامل';
                        links.appendChild(a);
                    }
                    if (w.activeBookingUrl && w.activeBookingNumber) {
                        const b = document.createElement('a');
                        b.href = w.activeBookingUrl;
                        b.textContent = `الحجز النشط: ${w.activeBookingNumber}`;
                        links.appendChild(b);
                    }

                    card.append(head, meta, links);
                    card.addEventListener('click', () => {
                        const marker = state.markers.get(w.workerId);
                        if (marker && state.map) {
                            state.map.setView(marker.getLatLng(), 16);
                            marker.openPopup();
                        }
                    });
                    list.appendChild(card);

                    if (state.layer && window.L && typeof w.latitude === 'number' && typeof w.longitude === 'number') {
                        const icon = window.L.divIcon({
                            className: '',
                            html: `<div class="cw-marker cw-marker--${w.gpsStatus === 'disabled' ? 'disabled' : (w.gpsStatus === 'live' ? 'live' : 'stale')}">${w.gpsStatus === 'disabled' ? '!' : (idx + 1)}</div>`,
                            iconSize: [32, 32],
                            iconAnchor: [16, 16],
                        });
                        const marker = window.L.marker([w.latitude, w.longitude], { icon, title: w.name }).addTo(state.layer);
                        marker.bindPopup(`<strong>${w.name}</strong><br>${w.phone || 'لا يوجد هاتف'}<br>${w.gpsStatusLabel}<br>${w.recordedAt ? fmt(w.recordedAt) : ''}`);
                        state.markers.set(w.workerId, marker);
                        bounds?.extend([w.latitude, w.longitude]);
                    }
                });

                if (state.map && !state.fittedOnce) {
                    if (config.focusWorkerId && state.markers.has(config.focusWorkerId)) {
                        const target = state.markers.get(config.focusWorkerId);
                        state.map.setView(target.getLatLng(), 16);
                        target.openPopup();
                        state.fittedOnce = true;
                    } else if (bounds && bounds.isValid()) {
                        state.map.fitBounds(bounds, { maxZoom: 15, padding: [36, 36] });
                        state.fittedOnce = true;
                    }
                }
            };

            const refresh = async () => {
                const err = root.querySelector('[data-role="error"]');
                try {
                    const res = await fetch(config.endpoint, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
                    if (!res.ok) throw new Error(`HTTP ${res.status}`);
                    const json = await res.json();
                    const data = json?.data ?? {};
                    const s = data.summary ?? {};
                    root.querySelector('[data-role="stat-total"]').textContent = String(s.total ?? 0);
                    root.querySelector('[data-role="stat-live"]').textContent = String(s.live ?? 0);
                    root.querySelector('[data-role="stat-disabled"]').textContent = String(s.disabled ?? 0);
                    root.querySelector('[data-role="stat-other"]').textContent = String((s.stale ?? 0) + (s.unknown ?? 0));
                    root.querySelector('[data-role="last-refresh"]').textContent = `آخر تحديث: ${fmt(data.updatedAt)}`;
                    state.workers = Array.isArray(data.workers) ? data.workers : [];
                    if (err) err.hidden = true;
                    render();
                } catch (_) {
                    if (err) {
                        err.textContent = 'تعذر تحديث مواقع العمال حالياً، سيتم المحاولة تلقائياً.';
                        err.hidden = false;
                    }
                }
            };

            root.querySelector('[data-role="refresh"]')?.addEventListener('click', refresh);
            root.querySelectorAll('[data-filter]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    state.filter = btn.dataset.filter || 'all';
                    root.querySelectorAll('[data-filter]').forEach((b) => b.classList.toggle('is-active', b === btn));
                    render();
                });
            });

            (async () => {
                const el = root.querySelector('[data-role="map"]');
                try {
                    const L = await loadLeaflet();
                    state.map = L.map(el, { scrollWheelZoom: false }).setView(config.defaultCenter, 12);
                    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19 }).addTo(state.map);
                    state.layer = L.layerGroup().addTo(state.map);
                } catch (_) {}
                await refresh();
                state.pollTimer = window.setInterval(() => {
                    if (!root.isConnected) {
                        window.clearInterval(state.pollTimer);
                        return;
                    }
                    if (!document.hidden) refresh();
                }, Number(config.pollIntervalMs) || 15000);
            })();
        })();
    </script>
    @endscript
</x-filament-panels::page>
