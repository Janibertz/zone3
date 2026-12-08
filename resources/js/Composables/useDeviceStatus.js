import { computed, unref } from 'vue';
import { isAndroidApp, isIosApp } from '@/Composables/useNativeApp';

/**
 * Stand der Geräte & Apps aus `MoreController::devices()`, für die Kacheln
 * (`More/Devices.vue`) und die Zeile auf Mehr.
 *
 * Apple gibt es nur in der iOS-App (HealthKit, WorkoutKit) — im Browser nur,
 * solange eine Health-Einwilligung steht. Watch und Health sind eine Kachel.
 * Health Connect genauso, nur in der Android-App.
 */
export function useDeviceStatus(devices) {
    const nativeApp = isIosApp();
    const androidApp = isAndroidApp();

    return computed(() => {
        const d = unref(devices) ?? {};
        const watchOn = nativeApp && d.apple_watch === true;
        const apple = (nativeApp || d.apple_health) ? (d.apple_health || watchOn) : null;
        const appleDetail = d.apple_health && watchOn ? 'Plan & Health'
            : watchOn ? 'Plan auf der Uhr'
            : d.apple_health ? 'Health verbunden' : '';

        const healthConnect = (androidApp || d.health_connect) ? !!d.health_connect : null;

        const tiles = { garmin: !!d.garmin, coros: d.coros ?? null, polar: d.polar ?? null, whoop: d.whoop ?? null, suunto: d.suunto ?? null, intervals: d.intervals ?? null, rouvy: d.rouvy ?? null, strava: d.strava ?? null, apple, appleDetail, healthConnect };
        const connected = [tiles.garmin, tiles.coros, tiles.polar, tiles.whoop, tiles.suunto, tiles.intervals, tiles.rouvy, tiles.strava, tiles.apple, tiles.healthConnect].filter(v => v === true).length;

        return { tiles, connected };
    });
}
