import { onMounted, onUnmounted, ref } from 'vue';

/**
 * Bewegung für die Startseite (19.12.2026, Jan: „darf interaktiv sein und
 * auch wild werden. Sollte wie der Sport auch ein Abenteuer sein.“).
 *
 * Drei Bausteine, alle ohne Bibliothek:
 *  - `vReveal`: setzt `is-in`, sobald ein Element ins Bild kommt. Die
 *    Animation selbst steht im CSS der Seite, also greift dort auch
 *    `prefers-reduced-motion`.
 *  - `vTilt`: eine Karte kippt der Maus nach. Nur mit feinem Zeiger
 *    (am Telefon gibt es kein Hover, ein Tipp würde sie schief stehen lassen).
 *  - `useRaceProgress()`: wie weit die Seite gelesen ist, als Anteil eines
 *    Halbmarathons für die Laufleiste oben. Die Kilometer hängen an den
 *    Kapiteln (`[data-km]`): steht „km 3 · Dein Plan“ auf der Leselinie, zeigt
 *    die Leiste km 3, dazwischen wird gleichmäßig weitergezählt.
 */

export function prefersReducedMotion() {
    return typeof window !== 'undefined'
        && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
}

function finePointer() {
    return typeof window !== 'undefined'
        && window.matchMedia?.('(hover: hover) and (pointer: fine)').matches;
}

export const vReveal = {
    mounted(el, binding) {
        el.classList.add('lp-reveal');
        if (prefersReducedMotion() || typeof IntersectionObserver === 'undefined') {
            el.classList.add('is-in');
            binding.value?.(el);
            return;
        }
        const io = new IntersectionObserver((entries) => {
            for (const e of entries) {
                if (!e.isIntersecting) continue;
                el.classList.add('is-in');
                binding.value?.(el);
                io.disconnect();
            }
        }, { threshold: 0.18, rootMargin: '0px 0px -8% 0px' });
        io.observe(el);
        el._lpReveal = io;
    },
    unmounted(el) {
        el._lpReveal?.disconnect();
    },
};

export const vTilt = {
    mounted(el, binding) {
        if (!finePointer() || prefersReducedMotion()) return;
        const max = binding.value ?? 8;
        el.classList.add('lp-tilt');
        const move = (e) => {
            const r = el.getBoundingClientRect();
            const x = (e.clientX - r.left) / r.width - 0.5;
            const y = (e.clientY - r.top) / r.height - 0.5;
            el.style.setProperty('--rx', `${(-y * max).toFixed(2)}deg`);
            el.style.setProperty('--ry', `${(x * max).toFixed(2)}deg`);
            el.style.setProperty('--gx', `${((x + 0.5) * 100).toFixed(1)}%`);
            el.style.setProperty('--gy', `${((y + 0.5) * 100).toFixed(1)}%`);
        };
        const leave = () => {
            el.style.setProperty('--rx', '0deg');
            el.style.setProperty('--ry', '0deg');
        };
        el.addEventListener('pointermove', move);
        el.addEventListener('pointerleave', leave);
        el._lpTilt = { move, leave };
    },
    unmounted(el) {
        if (!el._lpTilt) return;
        el.removeEventListener('pointermove', el._lpTilt.move);
        el.removeEventListener('pointerleave', el._lpTilt.leave);
    },
};

export const HALF_MARATHON_KM = 21.1;

/** Lesefortschritt 0…1 und dieselbe Strecke in Kilometern. */
/** Höhe der Leselinie, an der ein Kapitel „erreicht“ ist (Anteil des Fensters). */
const READ_LINE = 0.35;

export function useRaceProgress() {
    const progress = ref(0);
    let frame = 0;

    /** Lage auf der Seite ohne Transformationen (die Einblend-Animation verschiebt sonst). */
    function pageTop(el) {
        let top = 0;
        for (let n = el; n; n = n.offsetParent) top += n.offsetTop;
        return top;
    }

    /** Stützpunkte [Scrollposition, km], aufsteigend, von 0 bis zum Seitenende. */
    function points(max) {
        const line = window.innerHeight * READ_LINE;
        const marks = [...document.querySelectorAll('[data-km]')]
            .map((el) => [pageTop(el) - line, Number(el.dataset.km)])
            .filter(([, k]) => k > 0 && k < HALF_MARATHON_KM)
            .sort((a, b) => a[1] - b[1]);
        const out = [[0, 0]];
        for (const [y, k] of marks) {
            const prev = out[out.length - 1][0];
            out.push([Math.min(max, Math.max(prev, y)), k]);
        }
        out.push([max, HALF_MARATHON_KM]);
        return out;
    }

    function measure() {
        frame = 0;
        const max = document.documentElement.scrollHeight - window.innerHeight;
        if (max <= 0) { progress.value = 0; return; }
        const y = Math.min(max, Math.max(0, window.scrollY));
        const pts = points(max);
        let km = HALF_MARATHON_KM;
        for (let i = 1; i < pts.length; i++) {
            const [y1, k1] = pts[i];
            if (y <= y1) {
                const [y0, k0] = pts[i - 1];
                km = y1 > y0 ? k0 + (k1 - k0) * ((y - y0) / (y1 - y0)) : k1;
                break;
            }
        }
        progress.value = km / HALF_MARATHON_KM;
    }
    function onScroll() {
        if (!frame) frame = requestAnimationFrame(measure);
    }

    onMounted(() => {
        measure();
        window.addEventListener('scroll', onScroll, { passive: true });
        window.addEventListener('resize', onScroll);
        window.addEventListener('load', onScroll);
    });
    onUnmounted(() => {
        window.removeEventListener('scroll', onScroll);
        window.removeEventListener('resize', onScroll);
        window.removeEventListener('load', onScroll);
        if (frame) cancelAnimationFrame(frame);
    });

    return progress;
}

/** Die Maus über dem Aufmacher als -0,5…0,5, für Parallaxe und Lichtfleck. */
export function useHeroPointer(target) {
    const x = ref(0);
    const y = ref(0);
    const px = ref(50);
    const py = ref(30);
    function move(e) {
        const r = target.value?.getBoundingClientRect();
        if (!r) return;
        x.value = (e.clientX - r.left) / r.width - 0.5;
        y.value = (e.clientY - r.top) / r.height - 0.5;
        px.value = ((e.clientX - r.left) / r.width) * 100;
        py.value = ((e.clientY - r.top) / r.height) * 100;
    }
    onMounted(() => {
        if (!finePointer() || prefersReducedMotion()) return;
        target.value?.addEventListener('pointermove', move);
    });
    onUnmounted(() => target.value?.removeEventListener('pointermove', move));
    return { x, y, px, py };
}

/** Zählt eine Zahl hoch bzw. runter, sobald `start()` gerufen wird. */
export function useCountTo(from, to, ms = 1600) {
    const value = ref(prefersReducedMotion() ? to : from);
    function start() {
        if (prefersReducedMotion()) { value.value = to; return; }
        const t0 = performance.now();
        const step = (t) => {
            const k = Math.min(1, (t - t0) / ms);
            const eased = 1 - Math.pow(1 - k, 4);
            value.value = from + (to - from) * eased;
            if (k < 1) requestAnimationFrame(step);
        };
        requestAnimationFrame(step);
    }
    return { value, start };
}
