/**
 * Probe für das schwebende Werte-Fenster (Jan, 23.12.2026): Chrome und Edge
 * können ein kleines Fenster öffnen, das über allen anderen liegt („Document
 * Picture-in-Picture“), auch über einem Film in einem anderen Tab.
 *
 * Das ist noch nicht das gestaltete Fenster aus R2, sondern die Antwort auf
 * zwei Fragen an Jans Windows-Laptop: bleibt es über Netflix im Vollbild
 * sichtbar, und kommen die Tasten an, wenn das Fenster den Fokus hat. Darum
 * schlichtes DOM ohne Vue: das Fenster hat ein eigenes Dokument ohne `app.css`.
 */
export const floatingWindowAvailable = () => typeof window !== 'undefined' && 'documentPictureInPicture' in window;

const STYLE = `
    html, body { margin: 0; height: 100%; background: #0B0B0F; color: #fff; overflow: hidden;
        font-family: 'Inter Variable', Inter, system-ui, -apple-system, 'Segoe UI', sans-serif; }
    .box { display: flex; flex-direction: column; justify-content: center; height: 100%; padding: 10px 16px; box-sizing: border-box; }
    .label { font-size: 12px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .row { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; }
    .watts { font-size: 58px; font-weight: 900; line-height: 1; letter-spacing: -.04em; font-variant-numeric: tabular-nums; }
    .watts small { font-size: 16px; font-weight: 800; letter-spacing: 0; color: #A1A1AA; margin-left: 4px; }
    .left { font-size: 34px; font-weight: 900; line-height: 1; font-variant-numeric: tabular-nums; }
    .sub { margin-top: 6px; font-size: 13px; font-weight: 600; color: #A1A1AA; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .sub b { color: #fff; font-weight: 800; }
    .hr { color: #FF453A; }
`;

/**
 * Öffnet das Fenster. Muss aus einem Klick heraus gerufen werden, sonst
 * lehnt der Browser ab. `onKey` bekommt Tastendrücke aus dem Fenster,
 * `onClose` meldet, wenn der Athlet es schließt.
 */
export async function openFloatingWindow({ onKey = null, onClose = null } = {}) {
    const pip = await window.documentPictureInPicture.requestWindow({ width: 340, height: 150 });
    const doc = pip.document;

    const style = doc.createElement('style');
    style.textContent = STYLE;
    doc.head.append(style);
    doc.title = 'Zone3 Ride';

    doc.body.innerHTML = `
        <div class="box">
            <div class="label" data-f="label"></div>
            <div class="row">
                <div class="watts"><span data-f="watts">–</span><small>W</small></div>
                <div class="left" data-f="left"></div>
            </div>
            <div class="sub">Ziel <b data-f="target">–</b> · <span class="hr" data-f="hr">–</span> bpm · <span data-f="cadence">–</span> rpm</div>
        </div>`;

    const field = (name) => doc.querySelector(`[data-f="${name}"]`);
    const fields = { label: field('label'), watts: field('watts'), left: field('left'), target: field('target'), hr: field('hr'), cadence: field('cadence') };

    if (onKey) doc.addEventListener('keydown', onKey);
    pip.addEventListener('pagehide', () => onClose?.());

    return {
        update({ label = '', color = '#A1A1AA', watts = null, left = '', target = null, heartRate = null, cadence = null }) {
            fields.label.textContent = label;
            fields.label.style.color = color;
            fields.left.style.color = color;
            fields.watts.textContent = watts ?? '–';
            fields.left.textContent = left;
            fields.target.textContent = target ? `${target} W` : '–';
            fields.hr.textContent = heartRate ?? '–';
            fields.cadence.textContent = cadence ?? '–';
        },
        close() {
            pip.close();
        },
    };
}
