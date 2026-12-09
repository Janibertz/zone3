<script setup>
import { ref, watch, onMounted, onUnmounted } from 'vue';
import { useDarkMode } from '@/Composables/useDarkMode';
import { baseStyle } from './routeMapStyle';

/**
 * Eine Karte mit einem Punkt (Freunde, Paket B: der Treffpunkt). Derselbe
 * Stil wie die Streckenkarte (MapLibre + OpenFreeMap). Mit `pick` setzt ein
 * Tipp den Punkt; sonst zeigt sie ihn nur.
 *
 * Lädt die Karte nicht (kein Netz zu den Kacheln), bleibt die Fläche leer
 * und der Treffpunkt funktioniert über seinen Namen weiter.
 */
const props = defineProps({
    /** { lat, lng } oder null */
    point:  { type: Object, default: null },
    /** Wo die Karte aufgeht, solange kein Punkt gesetzt ist. */
    center: { type: Object, default: null },
    /** Dorthin springt die Karte (Ortssuche), ohne dass der Punkt gesetzt wird: { lat, lng }. */
    focus:  { type: Object, default: null },
    pick:   { type: Boolean, default: false },
    label:  { type: String, default: null },
});

const emit = defineEmits(['update:point']);

const el = ref(null);
const { isDark } = useDarkMode();
let map = null;
let maplib = null;
let marker = null;
let sizes = null;

// Mitte Deutschlands, solange niemand einen Punkt oder einen Lauf hat.
const FALLBACK = { lat: 51.2, lng: 10.4, zoom: 5 };
// So nah, dass man an einem gesuchten Ort Wege und Straßen erkennt.
const FOCUS_ZOOM = 14;

function markerEl() {
    const dot = document.createElement('div');
    dot.className = 'z3-point-marker';
    dot.innerHTML = '<span></span>';
    // Der Name hängt am Punkt und wandert beim Verschieben der Karte mit.
    if (props.label) {
        const name = document.createElement('em');
        name.textContent = props.label;
        dot.appendChild(name);
    }
    return dot;
}

function place(point) {
    if (!map || !maplib) return;
    if (!point) {
        marker?.remove();
        marker = null;
        return;
    }
    if (!marker) marker = new maplib.Marker({ element: markerEl(), anchor: 'center' }).setLngLat([point.lng, point.lat]).addTo(map);
    else marker.setLngLat([point.lng, point.lat]);
}

onMounted(async () => {
    if (!el.value) return;
    try {
        maplib = (await import('maplibre-gl')).default;
        await import('maplibre-gl/dist/maplibre-gl.css');
        const start = props.point ?? props.focus ?? props.center;
        map = new maplib.Map({
            container: el.value,
            style: baseStyle(isDark.value, { labels: true }),
            center: start ? [start.lng, start.lat] : [FALLBACK.lng, FALLBACK.lat],
            zoom: props.point ? 14.5 : (props.focus ? FOCUS_ZOOM : (start ? 12.5 : FALLBACK.zoom)),
            attributionControl: false,
            dragRotate: false,
            pitchWithRotate: false,
            touchPitch: false,
            interactive: true,
            cooperativeGestures: !props.pick,
        });
        map.touchZoomRotate?.disableRotation();
        map.addControl(new maplib.AttributionControl({ compact: true }), 'bottom-right');
        if (props.pick) {
            map.addControl(new maplib.NavigationControl({ showCompass: false }), 'top-right');
            map.on('click', (e) => {
                emit('update:point', { lat: Number(e.lngLat.lat.toFixed(5)), lng: Number(e.lngLat.lng.toFixed(5)) });
            });
        }
        place(props.point);
        // Im Blatt bekommt die Fläche ihre Größe manchmal erst nach dem Einblenden.
        if (typeof ResizeObserver !== 'undefined') {
            sizes = new ResizeObserver(() => map?.resize());
            sizes.observe(el.value);
        }
    } catch (e) {
        // Ohne Karte bleibt der Name des Orts.
        console.warn('Karte konnte nicht geladen werden', e);
    }
});

watch(() => props.point, (p, old) => {
    place(p);
    if (p && map && (!old || Math.abs(p.lat - old.lat) > 0.02 || Math.abs(p.lng - old.lng) > 0.02)) {
        map.easeTo({ center: [p.lng, p.lat], zoom: Math.max(map.getZoom(), 14) });
    }
});

// Ein gesuchter Ort: die Karte springt hin, den Punkt setzt weiter der Tipp.
watch(() => props.focus, (f) => {
    if (f && map) map.easeTo({ center: [f.lng, f.lat], zoom: FOCUS_ZOOM });
});

// Der Name ändert sich beim Tippen (Blatt „Zusammen laufen“): Punkt neu zeichnen.
watch(() => props.label, () => {
    if (!marker) return;
    marker.remove();
    marker = null;
    place(props.point);
});

watch(isDark, (dark) => { map?.setStyle(baseStyle(dark, { labels: true })); });

onUnmounted(() => { sizes?.disconnect(); sizes = null; map?.remove(); map = null; });
</script>

<template>
    <div class="relative overflow-hidden bg-surface-2">
        <!-- Höhe über h-full, nicht über absolute: MapLibre setzt am Container selbst
             position: relative, und ein absolut gelegter Container fiel damit auf 0 px. -->
        <div ref="el" class="h-full w-full" :aria-label="label ? `Karte: ${label}` : 'Karte'" role="img" />
        <slot />
    </div>
</template>

<style>
.z3-point-marker { position: relative; width: 26px; height: 26px; border-radius: 9999px; background: rgb(var(--z-accent) / 0.25); display: grid; place-items: center; }
.z3-point-marker span { width: 14px; height: 14px; border-radius: 9999px; background: rgb(var(--z-accent)); border: 2.5px solid #fff; box-shadow: 0 1px 4px rgb(0 0 0 / 0.4); }
.z3-point-marker em { position: absolute; top: 30px; left: 50%; transform: translateX(-50%); white-space: nowrap; border-radius: 9999px; background: rgb(0 0 0 / 0.7); padding: 3px 10px; font: 600 12px/1.3 inherit; font-style: normal; color: #fff; pointer-events: none; }
</style>
