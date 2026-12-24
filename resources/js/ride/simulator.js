/**
 * Ein Trainer ohne Trainer: fährt die Einheit ab, als säße jemand darauf.
 * Zum Ansehen der Bühne ohne Rad und für die Browser-Tests. Dieselbe Form
 * wie `webBluetooth.js`.
 *
 * @param {object} on       Rückrufe wie beim Bluetooth-Treiber
 * @param {object} options  `max`: mehr Watt schafft der Fahrer nicht (so endet ein Rampentest),
 *                          `offset`: so viel Watt neben dem Ziel (Test für „zu wenig“),
 *                          `speed`: Zeitraffer der Fahrt. Der Trainer zieht in Fahrzeit zum Ziel,
 *                          sonst wäre im Zeitraffer jede Pause „zu hart“.
 */
export function createSimulatorDriver(on, { offset = 0, speed = 1, max = 0 } = {}) {
    let target = 120;
    let erg = true;
    let grade = 0;
    let power = 0;
    let heartRate = 95;
    let timer = null;
    let strap = false;

    const tick = () => {
        // Der Trainer zieht in zwei, drei Sekunden zum Ziel und schwankt leicht.
        // Frei gefahren: 150 W in der Ebene, je Prozent Steigung 30 W mehr.
        const free = Math.max(0, 150 + grade * 30);
        const wish = erg ? target + offset : free;
        const want = max > 0 ? Math.min(max, wish) : wish;
        power += (want - power) * (1 - Math.pow(0.55, Math.max(1, speed)));
        const noisy = Math.max(0, Math.round(power + Math.sin(Date.now() / 700) * 3));

        // Der Puls folgt träge der Leistung.
        heartRate += (95 + noisy * 0.26 - heartRate) * 0.02;

        on.data({
            power: noisy,
            cadence: 88 + Math.round(Math.sin(Date.now() / 2100) * 2),
            // Flache Strecke, grob: 200 W ≈ 32 km/h.
            speed: Math.cbrt(Math.max(0, noisy) / 0.29) / 1.0,
            ...(strap ? { heartRate: Math.round(heartRate) } : {}),
        });
    };

    return {
        kind: 'simulator',

        async connectTrainer() {
            on.state('trainer', 'connected', 'Simulator', { controllable: true, range: { min: 0, max: 2000, step: 1 } });
            timer = setInterval(tick, 250);
        },

        async connectHeartRate() {
            strap = true;
            on.state('heartRate', 'connected', 'Simulierter Pulsgurt');
        },

        async setTargetPower(watts) {
            target = watts;
            erg = true;
            on.erg?.(true, 'ok');
        },

        async release(to = 0) {
            grade = to;
            erg = false;
        },

        async disconnect() {
            clearInterval(timer);
        },
    };
}
