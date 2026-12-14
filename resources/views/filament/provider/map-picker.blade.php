{{--
    Store location on a map (provider panel, location section of the store form). A press on the map or a drag of
    the pin writes the point into the "lat" and "lng" fields next to it; a point that arrives another way (pasted
    Google Maps link, typed numbers) moves the pin. The map library is served from this site (the panel's
    content policy runs no foreign scripts); only the map pictures come from OpenStreetMap.
--}}
@php($base = $schemaComponent->getStatePath())
<div
    wire:ignore
    x-data="{
        lat: $wire.$entangle(@js($base.'.lat')),
        lng: $wire.$entangle(@js($base.'.lng')),
        map: null,
        pin: null,
        failed: false,
        point() {
            const a = parseFloat(this.lat), b = parseFloat(this.lng);
            return Number.isFinite(a) && Number.isFinite(b) && Math.abs(a) <= 90 && Math.abs(b) <= 180 ? [a, b] : null;
        },
        load() {
            if (window.L) return Promise.resolve();
            window.farahLeaflet ??= new Promise((done, fail) => {
                const css = document.createElement('link');
                css.rel = 'stylesheet';
                css.href = @js(asset('vendor/leaflet/leaflet.css'));
                document.head.appendChild(css);
                const js = document.createElement('script');
                js.src = @js(asset('vendor/leaflet/leaflet.js'));
                js.addEventListener('load', done);
                js.addEventListener('error', fail);
                document.head.appendChild(js);
            });
            return window.farahLeaflet;
        },
        async start() {
            await this.load();
            const at = this.point();
            // Riyadh until the store has a point of its own.
            this.map = L.map(this.$refs.map, { scrollWheelZoom: false }).setView(at ?? [24.7136, 46.6753], at ? 16 : 11);
            L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                attribution: '&copy; OpenStreetMap',
            }).addTo(this.map);
            this.map.on('click', (e) => this.choose(e.latlng.lat, e.latlng.lng));
            if (at) this.place(at);
            this.$watch('lat', () => this.follow());
            this.$watch('lng', () => this.follow());
            // Drawn inside a tab or a wizard step that may be hidden at first: measure again once it shows.
            new IntersectionObserver(() => this.map.invalidateSize()).observe(this.$refs.map);
        },
        place(at) {
            if (this.pin) {
                this.pin.setLatLng(at);
                return;
            }
            this.pin = L.marker(at, { draggable: true }).addTo(this.map);
            this.pin.on('dragend', () => {
                const p = this.pin.getLatLng();
                this.choose(p.lat, p.lng);
            });
        },
        choose(a, b) {
            this.failed = false;
            this.lat = a.toFixed(6);
            this.lng = b.toFixed(6);
        },
        follow() {
            const at = this.point();
            if (! at || ! this.map) return;
            this.place(at);
            if (! this.map.getBounds().contains(at)) this.map.setView(at, Math.max(this.map.getZoom(), 16));
        },
        locate() {
            this.failed = false;
            if (! navigator.geolocation) {
                this.failed = true;
                return;
            }
            navigator.geolocation.getCurrentPosition(
                (p) => {
                    this.choose(p.coords.latitude, p.coords.longitude);
                    this.map.setView([p.coords.latitude, p.coords.longitude], 17);
                },
                () => { this.failed = true; },
                { enableHighAccuracy: true, timeout: 10000 },
            );
        },
    }"
    x-init="start()"
    class="space-y-2"
>
    {{-- Inline styles: the panel stylesheet does not carry utility classes for this view. --}}
    <div style="display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:8px; margin-bottom:8px;">
        <p style="font-size:13px; color:#6b7280; margin:0;">{{ __('provider.venues.map_hint') }}</p>
        <button type="button" x-on:click="locate()" class="fi-map-locate"
            style="border:1px solid #d1d5db; border-radius:8px; padding:4px 12px; font-size:13px; font-weight:500; color:#374151; background:#fff; cursor:pointer;">
            {{ __('provider.venues.map_locate') }}
        </button>
    </div>
    <p x-show="failed" x-cloak style="font-size:13px; color:#dc2626; margin:0 0 8px;">{{ __('provider.venues.map_locate_failed') }}</p>
    {{-- The map draws itself left to right whatever the page direction; z-index keeps it under panel menus. --}}
    <div x-ref="map" dir="ltr" style="height: 220px; z-index: 0;" class="w-full overflow-hidden rounded-xl border border-gray-200 dark:border-white/10"></div>
</div>
