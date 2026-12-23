/** Umrisse je Fach für die Shop-Kacheln (viewBox 0 0 60 48, aus dem Mockup „Shop“). */
const JERSEY = 'M18 6c4-2 8-3 9-3 1 4 2 6 3 6s2-2 3-6c1 0 5 1 9 3l6 6-2 34H14l-2-34z';
const SHOE = 'M4 32c0-9 7-16 16-16 5 6 14 8 24 7 7 0 12 4 12 10 0 4-3 6-7 6H10c-4 0-6-2-6-7z';
const CAP = 'M8 34c0-15 9-24 22-24s20 9 20 22c-12-4-30-4-42 2zM30 32c10-3 20-2 28 3-6 4-18 3-28 0z';
const GLASS = 'M4 16h52c0 11-6 18-15 18-7 0-8-5-11-5s-4 5-11 5C10 34 4 27 4 16z';
const WHEEL = 'M30 2a22 22 0 1 0 0.01 0zM30 12a12 12 0 1 1-0.01 0z';
const SHORTS = 'M14 8h32l4 34H34l-4-18-4 18H10z';
const WATCH = 'M22 2h16v10H22zM22 36h16v10H22zM18 12h24a4 4 0 0 1 4 4v16a4 4 0 0 1-4 4H18a4 4 0 0 1-4-4V16a4 4 0 0 1 4-4z';
const BAR = 'M6 18h48a6 6 0 0 1 0 12H6a6 6 0 0 1 0-12z';
const FIN = 'M10 8h22l20 30-4 6H22L10 36z';

const ICONS = {
    jersey: JERSEY, suit: JERSEY,
    shoes: SHOE, socks: SHOE,
    cap: CAP, helmet: CAP,
    glasses: GLASS, goggles: GLASS,
    wheels: WHEEL, frame: WHEEL,
    shorts: SHORTS,
    watch: WATCH, computer: WATCH,
    tape: BAR, paddles: BAR, buoy: BAR,
    fins: FIN,
};

export const slotIcon = (slot) => ICONS[slot] ?? BAR;
