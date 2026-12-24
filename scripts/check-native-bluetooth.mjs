/**
 * Prüft den App-Treiber von Zone3 Ride (`resources/js/ride/nativeBluetooth.js`)
 * gegen ein nachgebautes Plugin `RideBluetooth`: gleiche Rückrufe wie der
 * Browser-Treiber, Befehle als Hex an den Control Point, Abbrechen wie im
 * Browser, Wiederverbinden nach einem Abriss mit erneutem Ziel.
 *
 * Läuft in der CI neben `check-ftms.mjs`; lokal `node scripts/check-native-bluetooth.mjs`.
 */
import assert from 'node:assert/strict';
import { bytesToHex, createNativeBluetoothDriver, hexToView, normalizeUuid, shortUuid } from '../resources/js/ride/nativeBluetooth.js';
import { isCancelled } from '../resources/js/ride/webBluetooth.js';

assert.equal(shortUuid(0x1826), '1826');
assert.equal(shortUuid(0x2ad2), '2AD2');
assert.equal(normalizeUuid('00002ad2-0000-1000-8000-00805f9b34fb'), '2AD2');
assert.equal(normalizeUuid('2ad2'), '2AD2');
assert.equal(bytesToHex(Uint8Array.from([0x05, 0xc8, 0x00])), '05c800');
assert.equal(hexToView('05c800').getUint16(1, true), 200);

function fakePlugin({ ftms = true, cancel = false } = {}) {
    const listeners = {};
    const log = { writes: [], notified: [], keepAwake: [] };
    const plugin = {
        log,
        emit: (event, data) => listeners[event]?.(data),
        async addListener(event, fn) { listeners[event] = fn; return { remove() {} }; },
        async requestDevice({ services }) {
            if (cancel) throw Object.assign(new Error('Abgebrochen.'), { code: 'cancelled' });
            return services.includes('180D') ? { id: 'HR-1', name: 'HRM-Pro' } : { id: 'T-1', name: 'DIRETO XR' };
        },
        async connect({ id }) {
            return { id, services: id === 'HR-1' ? ['180D'] : (ftms ? ['1826', '180A'] : ['1818']) };
        },
        async startNotifications(args) { log.notified.push(`${args.id}|${args.service}|${args.characteristic}`); },
        async read({ characteristic }) {
            assert.equal(characteristic, '2AD8');
            // Leistungsbereich 0–2000 W, Schritt 1.
            return { value: '0000d0070100' };
        },
        async write({ characteristic, value }) {
            assert.equal(characteristic, '2AD9');
            log.writes.push(value);
            // Der Trainer bestätigt den Befehl.
            plugin.emit('notification', { id: 'T-1', service: '1826', characteristic: '2ad9', value: `80${value.slice(0, 2)}01` });
        },
        async disconnect() {},
        async keepAwake({ on }) { log.keepAwake.push(on); },
    };
    return plugin;
}

function events() {
    const got = { data: [], state: [], erg: [] };
    return {
        got,
        on: {
            data: (d) => got.data.push(d),
            state: (part, state, name, extra) => got.state.push([part, state, name, extra]),
            erg: (ok, r) => got.erg.push([ok, r]),
            error: () => {},
        },
    };
}

// FTMS-Trainer: Steuerung holen, starten, Ziel setzen, Werte lesen.
{
    const plugin = fakePlugin();
    const { got, on } = events();
    const driver = createNativeBluetoothDriver(on, plugin);
    await driver.connectTrainer();

    assert.deepEqual(plugin.log.writes, ['00', '07']);
    const connected = got.state.find(([p, s]) => p === 'trainer' && s === 'connected');
    assert.equal(connected[2], 'DIRETO XR');
    assert.equal(connected[3].controllable, true);
    assert.equal(connected[3].range.max, 2000);
    assert.ok(plugin.log.notified.includes('T-1|1826|2AD2'));
    assert.deepEqual(plugin.log.keepAwake, [true]);

    await driver.setTargetPower(200);
    assert.equal(plugin.log.writes.at(-1), '05c800');
    assert.deepEqual(got.erg.at(-1), [true, 'ok']);

    // 245 W, 90 U/min aus Indoor Bike Data.
    plugin.emit('notification', { id: 'T-1', service: '1826', characteristic: '2AD2', value: '4400b80bb400f500' });
    assert.equal(got.data.at(-1).power, 245);
    assert.equal(got.data.at(-1).cadence, 90);

    await driver.release(2);
    assert.equal(plugin.log.writes.at(-1).slice(0, 2), '11');

    // Abriss: wieder verbinden und das letzte Ziel neu senden.
    const before = plugin.log.writes.length;
    plugin.emit('disconnected', { id: 'T-1' });
    assert.equal(got.state.at(-1)[1], 'lost');
    await new Promise((r) => setTimeout(r, 1100));
    assert.equal(got.state.at(-1)[1], 'connected');
    assert.deepEqual(plugin.log.writes.slice(before), ['00', '07', plugin.log.writes.at(before - 1)]);

    // Pulsgurt.
    await driver.connectHeartRate();
    plugin.emit('notification', { id: 'HR-1', service: '180D', characteristic: '2A37', value: '008c' });
    assert.equal(got.data.at(-1).heartRate, 140);

    await driver.disconnect();
    assert.deepEqual(plugin.log.keepAwake, [true, false]);
}

// Nur Leistungsmesser: fahren ja, ERG nein.
{
    const plugin = fakePlugin({ ftms: false });
    const { got, on } = events();
    await createNativeBluetoothDriver(on, plugin).connectTrainer();
    assert.equal(got.state.at(-1)[3].controllable, false);
    assert.deepEqual(plugin.log.writes, []);
    // Cycling Power: Flags 0, 180 W.
    plugin.emit('notification', { id: 'T-1', service: '1818', characteristic: '2A63', value: '0000b400' });
    assert.equal(got.data.at(-1).power, 180);
}

// Auswahl geschlossen: dieselbe Regel wie im Browser.
{
    const { on } = events();
    await assert.rejects(createNativeBluetoothDriver(on, fakePlugin({ cancel: true })).connectTrainer(), (e) => isCancelled(e));
}

console.log('nativeBluetooth: ok');
