import SwiftUI
import WidgetKit

/// Farben und Schrift wie in der App (`resources/css/app.css`, dunkle
/// Variante, und Inter aus `@fontsource-variable/inter`).
enum Z {
    static let ground = Color(red: 11 / 255, green: 11 / 255, blue: 13 / 255)

    static let success = Color(red: 48 / 255, green: 209 / 255, blue: 88 / 255)
    static let warn    = Color(red: 255 / 255, green: 159 / 255, blue: 10 / 255)
    static let danger  = Color(red: 255 / 255, green: 69 / 255, blue: 58 / 255)
    static let info    = Color(red: 94 / 255, green: 92 / 255, blue: 230 / 255)
    static let accent  = Color(red: 10 / 255, green: 132 / 255, blue: 255 / 255)
    static let neutral = Color(red: 142 / 255, green: 142 / 255, blue: 147 / 255)

    static func accent(_ name: String) -> Color {
        switch name {
        case "success": return success
        case "warn":    return warn
        case "danger":  return danger
        case "info":    return info
        case "accent":  return accent
        default:        return neutral
        }
    }

    /// Zonenfarben wie die Rundenbalken: Z1 grau, Z2 grün, Z3 blau, Z4 orange, Z5 rot.
    static func zone(_ seg: WidgetFeed.Segment) -> Color {
        guard seg.w else { return .white.opacity(0.45) }
        switch seg.z {
        case 2: return success
        case 3: return accent
        case 4: return warn
        case 5: return danger
        default: return .white.opacity(0.45)
        }
    }

    enum Weight { case semibold, bold, heavy }

    static func font(_ size: CGFloat, _ weight: Weight = .heavy) -> Font {
        switch weight {
        case .semibold: return .custom("Inter-SemiBold", size: size)
        case .bold:     return .custom("Inter-Bold", size: size)
        case .heavy:    return .custom("Inter-ExtraBold", size: size)
        }
    }
}

/// Das Foto zur Art der Einheit, unten dunkel, damit Weiß darauf steht.
struct PhotoBackground: View {
    let photo: String
    var align: UnitPoint = .center
    @Environment(\.widgetRenderingMode) private var mode

    var body: some View {
        if mode == .fullColor {
            ZStack {
                Image(photo)
                    .resizable()
                    .scaledToFill()
                LinearGradient(stops: [
                    .init(color: .black.opacity(0.35), location: 0),
                    .init(color: .clear, location: 0.3),
                    .init(color: .black.opacity(0.25), location: 0.52),
                    .init(color: .black.opacity(0.9), location: 1),
                ], startPoint: .top, endPoint: .bottom)
            }
        } else {
            Z.ground
        }
    }
}

struct Chip: View {
    let text: String
    let color: Color
    var glass = false
    var size: CGFloat = 11

    var body: some View {
        Text(text)
            .font(Z.font(size, .bold))
            .lineLimit(1)
            .foregroundStyle(glass || color == Z.neutral ? Color.white : Color.black)
            .padding(.horizontal, 8)
            .frame(height: size + 9)
            .background(glass ? Color.white.opacity(0.22) : color, in: Capsule())
    }
}

/// Der Ablauf als Band in Zonenfarben.
struct Band: View {
    let segments: [WidgetFeed.Segment]
    var height: CGFloat = 4

    var body: some View {
        GeometryReader { geo in
            let gap: CGFloat = 2
            let total = segments.reduce(0) { $0 + $1.f }
            let usable = max(0, geo.size.width - gap * CGFloat(max(0, segments.count - 1)))
            HStack(spacing: gap) {
                ForEach(Array(segments.enumerated()), id: \.offset) { _, seg in
                    Rectangle()
                        .fill(Z.zone(seg))
                        .frame(width: total > 0 ? usable * seg.f / total : 0)
                }
            }
        }
        .frame(height: height)
        .clipShape(Capsule())
    }
}

/// Zahl groß, Einheit klein und grau daneben.
struct Metric: View {
    let value: String
    let unit: String
    var size: CGFloat = 17

    var body: some View {
        HStack(alignment: .firstTextBaseline, spacing: 2) {
            Text(value).font(Z.font(size)).tracking(-0.03 * size).monospacedDigit()
            Text(unit).font(Z.font(max(10, size * 0.62), .semibold)).foregroundStyle(.white.opacity(0.7))
        }
        .lineLimit(1)
    }
}

extension WidgetFeed.Item {
    /// „Tempo · Z4“, beim großen Widget „Tempo · Zone 4“.
    func chip(long: Bool = false) -> String {
        guard let zone, !isRest else { return label }
        return "\(label) · \(long ? "Zone " : "Z")\(zone)"
    }

    /// Bis zu drei Zahlen: Strecke, Dauer, Pace.
    func metrics(max count: Int = 3) -> [(String, String)] {
        var out: [(String, String)] = []
        if let km { out.append((Fmt.num(km), "km")) }
        if let min { let d = Fmt.duration(min); out.append((d.value, d.unit)) }
        if let pace, run { out.append((pace, "/km")) }
        return Array(out.prefix(count))
    }

    /// Erledigt: die echten Werte, Strecke und Pace (Rad: Dauer).
    func actualMetrics() -> [(String, String)] {
        guard let actual else { return metrics(max: 2) }
        var out: [(String, String)] = []
        if let km = actual.km, run || label != "Rad" { out.append((Fmt.num(km), "km")) }
        if let pace = actual.pace { out.append((pace, "/km")) }
        else if let min = actual.min { let d = Fmt.duration(min); out.append((d.value, d.unit)) }
        return Array(out.prefix(2))
    }

    /// Rechte Spalte in „Als Nächstes“: km bei Läufen, sonst Minuten.
    var rowValue: String {
        if let km, run { return "\(Fmt.num(km)) km" }
        if let min { let d = Fmt.duration(min); return "\(d.value) \(d.unit)" }
        return ""
    }
}

// MARK: - „Zone3 mutig“ (24.12.2026)

extension Color {
    /// „#RRGGBB“, wie der Server die Farben schickt.
    init(hex: String) {
        var text = hex.trimmingCharacters(in: .whitespacesAndNewlines)
        if text.hasPrefix("#") { text.removeFirst() }
        var value: UInt64 = 0
        _ = Scanner(string: text).scanHexInt64(&value)
        self.init(
            red: Double((value >> 16) & 0xFF) / 255,
            green: Double((value >> 8) & 0xFF) / 255,
            blue: Double(value & 0xFF) / 255
        )
    }
}

extension Z {
    /// Grund „Nacht“ und Karte, wie `--z-*` in `resources/css/app.css`.
    static let night  = Color(hex: "#0B0B12")
    static let card   = Color(hex: "#1C1C26")
    static let race   = Color(hex: "#0A84FF")
    static let lime   = Color(hex: "#C6F432")
    static let orange = Color(hex: "#FF7A1A")

    /// Zonenfarbe eines Abschnitts im Profil, auch für Ein- und Auslaufen.
    static func zoneFill(_ z: Int) -> Color {
        switch z {
        case 2: return success
        case 3: return accent
        case 4: return warn
        case 5: return danger
        default: return .white.opacity(0.45)
        }
    }
}

/// Der Ablauf als Höhenprofil: Breite = Dauer, Höhe = Zone
/// (`ZONE_HEIGHT` in `useSessionTypes.js`). Mit `color` einfarbig (auf einer
/// Farbfläche), sonst in Zonenfarben.
struct StepProfile: View {
    let segments: [WidgetFeed.Segment]
    var height: CGFloat = 20
    var color: Color? = nil

    static func level(_ z: Int) -> CGFloat {
        switch z {
        case 2: return 0.45
        case 3: return 0.65
        case 4: return 0.85
        case 5: return 1
        default: return 0.3
        }
    }

    var body: some View {
        GeometryReader { geo in
            let gap: CGFloat = 2
            let total = segments.reduce(0) { $0 + $1.f }
            let usable = max(0, geo.size.width - gap * CGFloat(max(0, segments.count - 1)))
            HStack(alignment: .bottom, spacing: gap) {
                ForEach(Array(segments.enumerated()), id: \.offset) { _, seg in
                    RoundedRectangle(cornerRadius: 2, style: .continuous)
                        .fill(color ?? Z.zoneFill(seg.z))
                        .frame(
                            width: total > 0 ? usable * seg.f / total : 0,
                            height: max(3, height * StepProfile.level(seg.z))
                        )
                }
            }
            .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .bottomLeading)
        }
        .frame(height: height)
    }
}

/// Fläche mit schräger linker Kante (mittleres Widget).
struct SlantLeft: Shape {
    var inset: CGFloat

    func path(in rect: CGRect) -> Path {
        var p = Path()
        p.move(to: CGPoint(x: rect.minX + inset, y: rect.minY))
        p.addLine(to: CGPoint(x: rect.maxX, y: rect.minY))
        p.addLine(to: CGPoint(x: rect.maxX, y: rect.maxY))
        p.addLine(to: CGPoint(x: rect.minX, y: rect.maxY))
        p.closeSubpath()
        return p
    }
}

/// Fläche mit schräger oberer Kante (großes Widget).
struct SlantTop: Shape {
    var rise: CGFloat

    func path(in rect: CGRect) -> Path {
        var p = Path()
        p.move(to: CGPoint(x: rect.minX, y: rect.minY + rise))
        p.addLine(to: CGPoint(x: rect.maxX, y: rect.minY))
        p.addLine(to: CGPoint(x: rect.maxX, y: rect.maxY))
        p.addLine(to: CGPoint(x: rect.minX, y: rect.maxY))
        p.closeSubpath()
        return p
    }
}

/// „TEMPO · Z4“ als kleine Zeile in Versalien.
struct KindLine: View {
    let text: String
    var ink: Color = Z.night
    var size: CGFloat = 11

    var body: some View {
        Text(text)
            .font(Z.font(size))
            .tracking(0.4)
            .textCase(.uppercase)
            .lineLimit(1)
            .minimumScaleFactor(0.8)
            .foregroundStyle(ink)
    }
}

/// „Zone3.“ auf einer Farbfläche; der Punkt bleibt blau.
struct BoldWordmark: View {
    var ink: Color = Z.night

    var body: some View {
        HStack(spacing: 0) {
            Text("Zone3").foregroundStyle(ink)
            Text(".").foregroundStyle(Z.race)
        }
        .font(Z.font(12))
        .lineLimit(1)
        .fixedSize()
    }
}

/// Zahlen groß, die Einheit darunter. Die Reihe passt immer in ihre Breite:
/// reicht der Platz nicht (eine Pace-Spanne wie „5:17–6:00“ im mittleren
/// Widget), wird sie erst kleiner, dann fällt die letzte Zahl weg. Vorher
/// stand sie mit `fixedSize` in voller Größe da und schob die ganze Spalte
/// samt Marke und Profil aus dem Widget (Jan, 27.12.2026).
struct BoldMetrics: View {
    let list: [(String, String)]
    var size: CGFloat = 24
    var ink: Color = Z.night
    var spacing: CGFloat = 12

    var body: some View {
        let short = list.count > 2 ? Array(list.dropLast()) : list
        ViewThatFits(in: .horizontal) {
            row(list, 1)
            row(list, 0.86)
            row(list, 0.74)
            row(short, 0.86)
            row(short, 0.74)
            row(Array(short.prefix(1)), 0.74)
        }
        .foregroundStyle(ink)
    }

    private func row(_ items: [(String, String)], _ scale: CGFloat) -> some View {
        let s = size * scale
        return HStack(alignment: .bottom, spacing: spacing * scale) {
            ForEach(Array(items.enumerated()), id: \.offset) { _, m in
                VStack(alignment: .leading, spacing: 1) {
                    Text(m.0).font(Z.font(s)).tracking(-0.03 * s).monospacedDigit()
                    Text(m.1).font(Z.font(max(10, s * 0.42)))
                }
                .lineLimit(1)
                .fixedSize()
            }
        }
    }
}

/// Phasenstreifen des Rennens: geschafft gelbgrün, die laufende Phase orange.
struct PhaseStrip: View {
    let track: [WidgetFeed.Phase]
    var height: CGFloat = 6

    var body: some View {
        GeometryReader { geo in
            let gap: CGFloat = 3
            let total = CGFloat(max(1, track.reduce(0) { $0 + $1.d }))
            let usable = max(0, geo.size.width - gap * CGFloat(max(0, track.count - 1)))
            HStack(spacing: gap) {
                ForEach(Array(track.enumerated()), id: \.offset) { _, phase in
                    Capsule()
                        .fill(phase.s == "done" ? Z.lime : (phase.s == "current" ? Z.orange : Color.white.opacity(0.35)))
                        .frame(width: usable * CGFloat(phase.d) / total)
                }
            }
        }
        .frame(height: height)
    }
}
