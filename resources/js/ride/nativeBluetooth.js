/**
 * Zone3 Ride in der iOS-App (iPhone und iPad): Smart-Trainer und Pulsgurt über
 * das Plugin `RideBluetooth` (`ios/App/App/RideBluetoothPlugin.swift`).
 *
 * WKWebView kennt kein Web Bluetooth. Das Plugin ist nur die Brücke zu
 * CoreBluetooth (wählen, verbinden, lesen, schreiben, Benachrichtigungen,
 * Werte als Hex-Text); was die Bytes bedeuten, sagt wie im Browser `ftms.js`.
 * Der Treiber hat genau die Form von `createWebBluetoothDriver()`:
 * `connectTrainer`, `connectHeartRate`, `setTargetPower`, `release(grade)`,
 * `disconnect` und die Rückrufe `data`, `state`, `erg`, `error`.
 */
import { nativePlugin } from '../Composables/useNativeApp.js';
import {
    OP, UUID, parseControlResponse, parseCyclingPower, parseHeartRate, parseIndoorBikeData, parsePowerRange,
    requestControl, setSimulation, setTargetPower, start,
} from './ftms.js';

const RECONNECT_DELAYS = [1000, 2000, 4000, 8000, 15000];

/** Das Plugin, wenn der installierte App-Build es hat, sonst null. */
export const nativeBluetooth = () => nativePlugin('RideBluetooth');

/** 0x1826 → "1826", wie CoreBluetooth kurze UUIDs schreibt. */
export const shortUuid = (n) => n.toString(16).padStart(4, '0').toUpperCase();

/** "2AD2" oder "00002AD2-0000-1000-8000-00805F9B34FB" → "2AD2". */
export function normalizeUuid(text) {
    const t = String(text ?? '').toUpperCase();
    const m = t.match(/^0000([0-9A-F]{4})-0000-1000-8000-00805F9B34FB$/);

    return m ? m[1] : t;
}

export function hexToView(hex) {
    const clean = String(hex ?? '');
    const bytes = new Uint8Array(Math.floor(clean.length / 2));
    for (let i = 0; i < bytes.length; i++) bytes[i] = parseInt(clean.substr(i * 2, 2), 16);

    return new DataView(bytes.buffer);
}

export function bytesToHex(bytes) {
    const u8 = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes.buffer ?? bytes, bytes.byteOffset ?? 0, bytes.byteLength);

    return Array.from(u8, (b) => b.toString(16).padStart(2, '0')).join('');
}

/**
 * Abbrechen in der Auswahl sieht aus wie im Browser (`NotFoundError`),
 * damit die Seite nur eine Regel kennt (`isCancelled`).
 */
function translate(e) {
    if (e?.code === 'cancelled') {
        const err = new Error(e.message || 'Abgebrochen.');
        err.name = 'NotFoundError';

        return err;
    }

    return e;
}

export function createNativeBluetoothDriver(on, plugin = nativeBluetooth()) {
    const trainer = { id: null, name: '', control: false, erg: false, range: null, closing: false, ftms: false };
    const strap = { id: null, name: '', closing: false };

    // Benachrichtigungen je Gerät und Merkmal, Abrisse je Gerät.
    const handlers = new Map();
    const lost = new Map();
    let listening = null;

    function listen() {
        if (listening) return listening;
        listening = Promise.all([
            plugin.addListener('notification', ({ id, characteristic, value }) => {
                handlers.get(`${id}|${normalizeUuid(characteristic)}`)?.(hexToView(value));
            }),
            plugin.addListener('disconnected', ({ id }) => lost.get(id)?.()),
        ]);

        return listening;
    }

    const notify = (id, service, characteristic, handler) => {
        handlers.set(`${id}|${shortUuid(characteristic)}`, handler);

        return plugin.startNotifications({ id, service: shortUuid(service), characteristic: shortUuid(characteristic) });
    };

    const hasService = (services, uuid) => (services ?? []).some((s) => normalizeUuid(s) === shortUuid(uuid));

    // Der Control Point verträgt nur einen Auftrag zur Zeit.
    let queue = Promise.resolve();
    // Was der Trainer zuletzt halten sollte: nach einem Abriss wieder senden.
    let last = null;

    const write = (bytes) => {
        queue = queue
            .then(async () => {
                if (!trainer.control || !trainer.id) return;
                await plugin.write({
                    id: trainer.id,
                    service: shortUuid(UUID.FTMS),
                    characteristic: shortUuid(UUID.CONTROL_POINT),
                    value: bytesToHex(bytes),
                });
            })
            .catch((e) => on.error?.('write', e));

        return queue;
    };

    async function openTrainer() {
        const { services } = await plugin.connect({ id: trainer.id });
        trainer.control = false;
        trainer.erg = false;
        trainer.ftms = hasService(services, UUID.FTMS);

        if (trainer.ftms) {
            await notify(trainer.id, UUID.FTMS, UUID.INDOOR_BIKE_DATA, (v) => on.data(parseIndoorBikeData(v)));

            try {
                const { value } = await plugin.read({ id: trainer.id, service: shortUuid(UUID.FTMS), characteristic: shortUuid(UUID.POWER_RANGE) });
                trainer.range = parsePowerRange(hexToView(value));
            } catch {
                trainer.range = null;
            }

            try {
                await notify(trainer.id, UUID.FTMS, UUID.CONTROL_POINT, (v) => {
                    const answer = parseControlResponse(v);
                    if (!answer) return;
                    if (answer.op === OP.SET_TARGET_POWER) {
                        trainer.erg = answer.result === 'ok';
                        on.erg?.(trainer.erg, answer.result);
                    }
                });
                trainer.control = true;
                await write(requestControl());
                await write(start());
            } catch (e) {
                // Leistung ja, Steuerung nein: fahren geht, ERG nicht.
                trainer.control = false;
                on.error?.('control', e);
            }
        } else {
            // Kein FTMS: ein reiner Leistungsmesser liefert nur Watt.
            await notify(trainer.id, UUID.CYCLING_POWER, UUID.POWER_MEASUREMENT, (v) => {
                const watts = parseCyclingPower(v);
                if (watts !== null) on.data({ power: watts });
            });
        }

        on.state('trainer', 'connected', trainer.name || 'Smart-Trainer', { controllable: trainer.control, range: trainer.range });

        if (last && trainer.control) {
            await write(last);
        }
    }

    async function openStrap() {
        await plugin.connect({ id: strap.id });
        await notify(strap.id, UUID.HEART_RATE, UUID.HEART_RATE_MEASUREMENT, (v) => {
            const heartRate = parseHeartRate(v);
            if (heartRate !== null) on.data({ heartRate });
        });

        on.state('heartRate', 'connected', strap.name || 'Pulsgurt');
    }

    /** Nach einem Abriss wieder verbinden, mit wachsendem Abstand. */
    function watch(part, holder, open) {
        let retrying = false;
        lost.set(holder.id, async () => {
            if (holder.closing || retrying) return;
            retrying = true;
            on.state(part, 'lost', holder.name);

            for (const delay of RECONNECT_DELAYS) {
                await new Promise((r) => setTimeout(r, delay));
                if (holder.closing) {
                    retrying = false;

                    return;
                }
                try {
                    await open();
                    retrying = false;

                    return;
                } catch {
                    // weiter versuchen
                }
            }

            retrying = false;
            on.state(part, 'off', '');
        });
    }

    async function choose(services, title) {
        try {
            return await plugin.requestDevice({ services: services.map(shortUuid), title });
        } catch (e) {
            throw translate(e);
        }
    }

    return {
        kind: 'bluetooth',

        async connectTrainer() {
            await listen();
            const device = await choose([UUID.FTMS, UUID.CYCLING_POWER], 'Smart-Trainer wählen');
            if (trainer.id && trainer.id !== device.id) lost.delete(trainer.id);
            trainer.id = device.id;
            trainer.name = device.name || '';
            trainer.closing = false;
            on.state('trainer', 'connecting', trainer.name || 'Smart-Trainer');
            watch('trainer', trainer, openTrainer);
            plugin.keepAwake?.({ on: true }).catch(() => {});
            await openTrainer();
        },

        async connectHeartRate() {
            await listen();
            const device = await choose([UUID.HEART_RATE], 'Pulsgurt wählen');
            if (strap.id && strap.id !== device.id) lost.delete(strap.id);
            strap.id = device.id;
            strap.name = device.name || '';
            strap.closing = false;
            on.state('heartRate', 'connecting', strap.name || 'Pulsgurt');
            watch('heartRate', strap, openStrap);
            await openStrap();
        },

        /** ERG: der Trainer hält die Leistung, egal wie schnell man tritt. */
        setTargetPower(watts) {
            last = setTargetPower(watts);

            return write(last);
        },

        /** ERG aus: Strecke mit Steigung, die Leistung kommt aus Gang und Trittfrequenz. */
        release(grade = 0) {
            last = setSimulation({ grade });

            return write(last);
        },

        async disconnect() {
            trainer.closing = true;
            strap.closing = true;
            plugin.keepAwake?.({ on: false }).catch(() => {});
            try {
                await plugin.disconnect({});
            } catch {
                // schon getrennt
            }
        },
    };
}
