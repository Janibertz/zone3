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
 *  - `useRaceProgress()`: wie weit die Seite gelesen ist, als Kilometer eines
 *    Halbmarathons für die Laufleiste oben.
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
export function useRaceProgress() {
    const progress = ref(0);
    let frame = 0;

    function measure() {
        frame = 0;
        const max = document.documentElement.scrollHeight - window.innerHeight;
        progress.value = max > 0 ? Math.min(1, Math.max(0, window.scrollY / max)) : 0;
    }
    function onScroll() {
        if (!frame) frame = requestAnimationFrame(measure);
    }

    onMounted(() => {
        measure();
        window.addEventListener('scroll', onScroll, { passive: true });
        window.addEventListener('resize', onScroll);
    });
    onUnmounted(() => {
        window.removeEventListener('scroll', onScroll);
        window.removeEventListener('resize', onScroll);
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
