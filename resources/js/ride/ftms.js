/**
 * Bluetooth FTMS (Fitness Machine Service) für Zone3 Ride: reine Übersetzung
 * zwischen Bytes und Zahlen, ohne Bluetooth. Geprüft von
 * `scripts/check-ftms.mjs`.
 *
 * Quelle: Bluetooth SIG, Fitness Machine Service 1.0 und GATT Specification
 * Supplement (Indoor Bike Data, Heart Rate Measurement, Cycling Power
 * Measurement). Alle Zahlen sind Little Endian.
 */

export const UUID = {
    FTMS: 0x1826,
    INDOOR_BIKE_DATA: 0x2ad2,
    CONTROL_POINT: 0x2ad9,
    POWER_RANGE: 0x2ad8,
    MACHINE_STATUS: 0x2ada,
    CYCLING_POWER: 0x1818,
    POWER_MEASUREMENT: 0x2a63,
    HEART_RATE: 0x180d,
    HEART_RATE_MEASUREMENT: 0x2a37,
};

/** Opcodes des Control Point. */
export const OP = {
    REQUEST_CONTROL: 0x00,
    RESET: 0x01,
    SET_TARGET_POWER: 0x05,
    START: 0x07,
    STOP: 0x08,
    SET_SIMULATION: 0x11,
    RESPONSE: 0x80,
};

/** Ergebniscodes in der Antwort des Control Point. */
export const RESULT = { 1: 'ok', 2: 'not_supported', 3: 'invalid', 4: 'failed', 5: 'not_permitted' };

const view = (data) => (data instanceof DataView ? data : new DataView(data.buffer ?? data, data.byteOffset ?? 0, data.byteLength));

/**
 * Indoor Bike Data (0x2AD2). Welche Felder folgen, sagen die Flags; die
 * Reihenfolge ist fest. Bit 0 ist verdreht: 0 heißt „Geschwindigkeit ist da“.
 *
 * @returns {{ speed?: number, cadence?: number, power?: number, heartRate?: number, distance?: number }}
 *          speed in m/s, cadence in U/min, power in Watt, distance in m
 */
export function parseIndoorBikeData(data) {
    const v = view(data);
    if (v.byteLength < 2) return {};

    const flags = v.getUint16(0, true);
    const out = {};
    let o = 2;
    const has = (n) => o + n <= v.byteLength;

    if (!(flags & 0x0001)) {
        if (!has(2)) return out;
        out.speed = (v.getUint16(o, true) * 0.01) / 3.6;
        o += 2;
    }
    if (flags & 0x0002) o += 2; // Durchschnittsgeschwindigkeit
    if (flags & 0x0004) {
        if (!has(2)) return out;
        out.cadence = v.getUint16(o, true) * 0.5;
        o += 2;
    }
    if (flags & 0x0008) o += 2; // Durchschnittskadenz
    if (flags & 0x0010) {
        if (!has(3)) return out;
        out.distance = v.getUint16(o, true) + (v.getUint8(o + 2) << 16);
        o += 3;
    }
    if (flags & 0x0020) o += 2; // Widerstandsstufe
    if (flags & 0x0040) {
        if (!has(2)) return out;
        out.power = v.getInt16(o, true);
        o += 2;
    }
    if (flags & 0x0080) o += 2; // Durchschnittsleistung
    if (flags & 0x0100) o += 5; // Energie gesamt, je Stunde, je Minute
    if (flags & 0x0200) {
        if (!has(1)) return out;
        const hr = v.getUint8(o);
        if (hr > 0) out.heartRate = hr;
        o += 1;
    }

    return out;
}

/** Heart Rate Measurement (0x2A37): Bit 0 der Flags sagt, ob der Puls 8 oder 16 Bit hat. */
export function parseHeartRate(data) {
    const v = view(data);
    if (v.byteLength < 2) return null;

    const wide = v.getUint8(0) & 0x01;
    if (wide && v.byteLength < 3) return null;

    const hr = wide ? v.getUint16(1, true) : v.getUint8(1);

    return hr > 0 ? hr : null;
}

/** Cycling Power Measurement (0x2A63): nach den Flags (16 Bit) die Leistung als sint16. */
export function parseCyclingPower(data) {
    const v = view(data);

    return v.byteLength >= 4 ? v.getInt16(2, true) : null;
}

/** Supported Power Range (0x2AD8): Minimum, Maximum, Schritt in Watt. */
export function parsePowerRange(data) {
    const v = view(data);
    if (v.byteLength < 6) return null;

    return { min: v.getInt16(0, true), max: v.getInt16(2, true), step: v.getUint16(4, true) };
}

/** Antwort des Control Point: 0x80, der beantwortete Opcode, das Ergebnis. */
export function parseControlResponse(data) {
    const v = view(data);
    if (v.byteLength < 3 || v.getUint8(0) !== OP.RESPONSE) return null;

    return { op: v.getUint8(1), result: RESULT[v.getUint8(2)] ?? 'unknown' };
}

export const requestControl = () => Uint8Array.of(OP.REQUEST_CONTROL);
export const start = () => Uint8Array.of(OP.START);
/** 1 = Stopp, 2 = Pause. */
export const stop = (pause = false) => Uint8Array.of(OP.STOP, pause ? 2 : 1);

/** ERG: Zielleistung in Watt (sint16, 1 W). */
export function setTargetPower(watts) {
    const out = new DataView(new ArrayBuffer(3));
    out.setUint8(0, OP.SET_TARGET_POWER);
    out.setInt16(1, Math.max(0, Math.min(4000, Math.round(watts))), true);

    return new Uint8Array(out.buffer);
}

/**
 * Simulation: Wind in m/s (0,001), Steigung in % (0,01), Rollwiderstand
 * (0,0001), Luftwiderstand in kg/m (0,01). Zone3 nutzt sie nur für „ERG aus“:
 * flache Strecke, der Trainer verhält sich wie ein Rad auf der Straße.
 */
export function setSimulation({ grade = 0, wind = 0, crr = 0.004, cw = 0.51 } = {}) {
    const out = new DataView(new ArrayBuffer(7));
    out.setUint8(0, OP.SET_SIMULATION);
    out.setInt16(1, Math.round(wind * 1000), true);
    out.setInt16(3, Math.round(grade * 100), true);
    out.setUint8(5, Math.max(0, Math.min(255, Math.round(crr * 10000))));
    out.setUint8(6, Math.max(0, Math.min(255, Math.round(cw * 100))));

    return new Uint8Array(out.buffer);
}
