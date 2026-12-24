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

            for (const delay of RECONNECT_DELAYS) {
                await new Promise((r) => setTimeout(r, delay));
                if (holder.closing) return;
                try {
                    await open();

                    return;
                } catch {
                    // weiter versuchen
                }
            }

            on.state(part, 'off', '');
        });
    }

    return {
        kind: 'bluetooth',

        async connectTrainer() {
            const device = await navigator.bluetooth.requestDevice({
                filters: [{ services: [UUID.FTMS] }, { services: [UUID.CYCLING_POWER] }],
                optionalServices: [UUID.FTMS, UUID.CYCLING_POWER],
            });
            trainer.device = device;
            trainer.closing = false;
            on.state('trainer', 'connecting', device.name ?? 'Smart-Trainer');
            watch('trainer', trainer, openTrainer);
            await openTrainer();
        },

        async connectHeartRate() {
            const device = await navigator.bluetooth.requestDevice({ filters: [{ services: [UUID.HEART_RATE] }] });
            strap.device = device;
            strap.closing = false;
            on.state('heartRate', 'connecting', device.name ?? 'Pulsgurt');
            watch('heartRate', strap, openStrap);
            await openStrap();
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
