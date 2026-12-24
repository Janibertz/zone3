/**
 * Zone3 Ride im Browser: Smart-Trainer und Pulsgurt über Web Bluetooth
 * (Chrome und Edge am Laptop, Chrome auf Android; Safari und die iOS-App
 * können es nicht — dort folgt ein eigenes Plugin).
 *
 * Ein Treiber meldet Messwerte über `on.data({ power, cadence, speed,
 * heartRate })` und seinen Zustand über `on.state(part, state, name)` mit
 * `part` = trainer | heartRate und `state` = connecting | connected | lost |
 * off. Dieselbe Form hat der Simulator (`simulator.js`).
 */
import {
    OP, UUID, parseControlResponse, parseCyclingPower, parseHeartRate, parseIndoorBikeData, parsePowerRange,
    requestControl, setSimulation, setTargetPower, start,
} from './ftms.js';

export const webBluetoothAvailable = () => typeof navigator !== 'undefined' && !!navigator.bluetooth;

/** Der Athlet hat die Geräteauswahl des Browsers geschlossen. */
export const isCancelled = (e) => e?.name === 'NotFoundError';

const RECONNECT_DELAYS = [1000, 2000, 4000, 8000, 15000];
/** Danach weiter in diesem Abstand, solange die Fahrt läuft: ein Gurt meldet sich oft erst nach einer Minute wieder. */
const RECONNECT_EVERY = 15000;
/** Ein gemerktes Gerät muss sich so schnell melden, sonst fragt die Seite neu. */
const KNOWN_TIMEOUT = 8000;

const STORE = { trainer: 'zone3.ride.trainer', heartRate: 'zone3.ride.strap' };

function remembered(part) {
    try {
        return JSON.parse(localStorage.getItem(STORE[part]) ?? 'null');
    } catch {
        return null;
    }
}

function remember(part, device) {
    try {
        localStorage.setItem(STORE[part], JSON.stringify({ id: device.id, name: device.name ?? '' }));
    } catch {
        // privater Modus: dann fragt die Seite beim nächsten Mal wieder
    }
}

/**
 * Geräte, die dieser Browser der Seite schon einmal erlaubt hat (Jan,
 * 24.12.2026: „damit ich nicht immer wieder neu suchen muss“). Die Erlaubnis
 * gehört dem Browser, nicht dem Konto: `getDevices()` liefert sie nur dort,
 * wo gekoppelt wurde, und nur in Browsern, die sie dauerhaft speichern.
 *
 * @returns {Promise<{trainer: ?{id:string,name:string}, heartRate: ?{id:string,name:string}}>}
 */
export async function knownDevices() {
    const none = { trainer: null, heartRate: null };
    if (typeof navigator === 'undefined' || !navigator.bluetooth?.getDevices) return none;
    try {
        const ids = new Set((await navigator.bluetooth.getDevices()).map((d) => d.id));
        const pick = (part) => {
            const r = remembered(part);

            return r && ids.has(r.id) ? r : null;
        };

        return { trainer: pick('trainer'), heartRate: pick('heartRate') };
    } catch {
        return none;
    }
}

async function knownDevice(part) {
    const r = remembered(part);
    if (!r || !navigator.bluetooth?.getDevices) return null;

    return (await navigator.bluetooth.getDevices()).find((d) => d.id === r.id) ?? null;
}

const within = (promise, ms) => Promise.race([
    promise,
    new Promise((_, reject) => setTimeout(() => reject(new Error('timeout')), ms)),
]);

export function createWebBluetoothDriver(on) {
    const trainer = { device: null, control: null, hasControl: false, erg: false, range: null, closing: false };
    const strap = { device: null, closing: false };

    // Der Control Point verträgt nur einen Auftrag zur Zeit.
    let queue = Promise.resolve();
    // Was der Trainer zuletzt halten sollte: nach einem Abriss wieder senden.
    let last = null;

    const write = (bytes) => {
        queue = queue
            .then(async () => {
                if (!trainer.control) return;
                await trainer.control.writeValueWithResponse(bytes);
            })
            .catch((e) => on.error?.('write', e));

        return queue;
    };

    async function openTrainer() {
        const server = await trainer.device.gatt.connect();
        trainer.control = null;
        trainer.hasControl = false;
        trainer.erg = false;

        let ftms = null;
        try {
            ftms = await server.getPrimaryService(UUID.FTMS);
        } catch {
            ftms = null;
        }

        if (ftms) {
            const bike = await ftms.getCharacteristic(UUID.INDOOR_BIKE_DATA);
            bike.addEventListener('characteristicvaluechanged', (e) => on.data(parseIndoorBikeData(e.target.value)));
            await bike.startNotifications();

            try {
                trainer.range = parsePowerRange(await (await ftms.getCharacteristic(UUID.POWER_RANGE)).readValue());
            } catch {
                trainer.range = null;
            }

            try {
                const control = await ftms.getCharacteristic(UUID.CONTROL_POINT);
                control.addEventListener('characteristicvaluechanged', (e) => {
                    const answer = parseControlResponse(e.target.value);
                    if (!answer) return;
                    if (answer.op === OP.REQUEST_CONTROL) trainer.hasControl = answer.result === 'ok';
                    if (answer.op === OP.SET_TARGET_POWER) {
                        trainer.erg = answer.result === 'ok';
                        on.erg?.(trainer.erg, answer.result);
                    }
                });
                await control.startNotifications();
                trainer.control = control;
                await write(requestControl());
                await write(start());
            } catch (e) {
                // Leistung ja, Steuerung nein: fahren geht, ERG nicht.
                trainer.control = null;
                on.error?.('control', e);
            }
        } else {
            // Kein FTMS: ein reiner Leistungsmesser liefert nur Watt.
            const power = await server.getPrimaryService(UUID.CYCLING_POWER);
            const measurement = await power.getCharacteristic(UUID.POWER_MEASUREMENT);
            measurement.addEventListener('characteristicvaluechanged', (e) => {
                const watts = parseCyclingPower(e.target.value);
                if (watts !== null) on.data({ power: watts });
            });
            await measurement.startNotifications();
        }

        on.state('trainer', 'connected', trainer.device.name ?? 'Smart-Trainer', { controllable: !!trainer.control, range: trainer.range });

        if (last && trainer.control) {
            await write(last);
        }
    }

    async function openStrap() {
        const server = await strap.device.gatt.connect();
        const service = await server.getPrimaryService(UUID.HEART_RATE);
        const measurement = await service.getCharacteristic(UUID.HEART_RATE_MEASUREMENT);
        measurement.addEventListener('characteristicvaluechanged', (e) => {
            const heartRate = parseHeartRate(e.target.value);
            if (heartRate !== null) on.data({ heartRate });
        });
        await measurement.startNotifications();

        on.state('heartRate', 'connected', strap.device.name ?? 'Pulsgurt');
    }

    /** Nach einem Abriss wieder verbinden, mit wachsendem Abstand. */
    function watch(part, holder, open) {
        holder.device.addEventListener('gattserverdisconnected', async () => {
            if (holder.closing) return;
            on.state(part, 'lost', holder.device.name ?? '');

            // Erst schnell, dann alle 15 s, bis die Fahrt endet oder ein anderes Gerät gewählt wird.
            const device = holder.device;
            for (let attempt = 0; ; attempt++) {
                await new Promise((r) => setTimeout(r, RECONNECT_DELAYS[attempt] ?? RECONNECT_EVERY));
                if (holder.closing || holder.device !== device) return;
                try {
                    await open();

                    return;
                } catch {
                    // weiter versuchen
                }
            }
        });
    }

    /** Ein Gerät wählen: das gemerkte ohne Auswahlfenster, sonst über den Browser. */
    async function choose(part, holder, open, request, known) {
        let device = known ? await knownDevice(part) : null;
        const fromMemory = !!device;
        if (!device) device = await request();

        // Ein anderes Gerät als bisher: das alte loslassen, sein Wiederverbinden endet von selbst.
        if (holder.device && holder.device !== device) {
            try {
                holder.device.gatt?.disconnect();
            } catch {
                // schon getrennt
            }
        }

        const fresh = holder.device !== device;
        holder.device = device;
        holder.closing = false;
        on.state(part, 'connecting', device.name ?? '');
        if (fresh) watch(part, holder, open);

        // Ein gemerktes Gerät, das gerade aus ist, hängt sonst ewig im Verbinden.
        await (fromMemory ? within(open(), KNOWN_TIMEOUT) : open());
        remember(part, device);
    }

    return {
        kind: 'bluetooth',

        /** `known`: das gemerkte Gerät nehmen, ohne das Auswahlfenster des Browsers. */
        connectTrainer({ known = false } = {}) {
            return choose('trainer', trainer, openTrainer, () => navigator.bluetooth.requestDevice({
                filters: [{ services: [UUID.FTMS] }, { services: [UUID.CYCLING_POWER] }],
                optionalServices: [UUID.FTMS, UUID.CYCLING_POWER],
            }), known);
        },

        connectHeartRate({ known = false } = {}) {
            return choose('heartRate', strap, openStrap, () => navigator.bluetooth.requestDevice({
                filters: [{ services: [UUID.HEART_RATE] }],
            }), known);
        },

        /** ERG: der Trainer hält die Leistung, egal wie schnell man tritt. */
        setTargetPower(watts) {
            last = setTargetPower(watts);

            return write(last);
        },

        /** ERG aus: flache Strecke, die Leistung kommt aus Gang und Trittfrequenz. */
        release(grade = 0) {
            last = setSimulation({ grade });

            return write(last);
        },

        async disconnect() {
            trainer.closing = true;
            strap.closing = true;
            try {
                trainer.device?.gatt?.disconnect();
                strap.device?.gatt?.disconnect();
            } catch {
                // schon getrennt
            }
        },
    };
}
