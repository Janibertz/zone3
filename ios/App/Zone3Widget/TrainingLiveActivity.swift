import ActivityKit
import SwiftUI
import WidgetKit

/// Sperrbildschirm und Dynamic Island für `TrainingActivityAttributes`.
/// Aufbau wie im Mockup: Chip mit Typ und Zone, Titel, drei große Zahlen,
/// das Band in Zonenfarben, darunter eine Zeile, die sagt, was ein Tipp tut.
struct TrainingLiveActivity: Widget {
    var body: some WidgetConfiguration {
        ActivityConfiguration(for: TrainingActivityAttributes.self) { context in
            // „Zone3 mutig“: schickt der Server die Farbe mit, ist die ganze
            // Karte in der Farbe der Einheit; sonst die dunkle wie bisher.
            if let fill = context.state.fill {
                let ink = Color(hex: context.state.ink ?? "#0B0B12")
                BoldLockView(state: context.state, fill: Color(hex: fill), ink: ink)
                    .activityBackgroundTint(Color(hex: fill))
                    .activitySystemActionForegroundColor(ink)
                    .widgetURL(URL(string: context.state.url))
            } else {
                TrainingLockView(state: context.state)
                    .activityBackgroundTint(Color(red: 28 / 255, green: 28 / 255, blue: 30 / 255).opacity(0.78))
                    .activitySystemActionForegroundColor(.white)
                    .widgetURL(URL(string: context.state.url))
            }
        } dynamicIsland: { context in
            let s = context.state
            return DynamicIsland {
                DynamicIslandExpandedRegion(.leading) {
                    LiveChip(state: s).padding(.leading, 4)
                }
                DynamicIslandExpandedRegion(.trailing) {
                    LiveWordmark().padding(.trailing, 4)
                }
                DynamicIslandExpandedRegion(.bottom) {
                    VStack(alignment: .leading, spacing: 8) {
                        Text(s.title)
                            .font(Z.font(16, .bold))
                            .lineLimit(1)
                        LiveMetrics(metrics: s.metrics, size: 22)
                        if !s.band.isEmpty {
                            // Die Insel bleibt schwarz; im neuen Look steht dort das Profil in Zonenfarben.
                            if s.fill != nil {
                                StepProfile(segments: s.band.map { WidgetFeed.Segment(f: $0.f, z: $0.z, w: $0.w) }, height: 18)
                            } else {
                                Band(segments: s.band.map { WidgetFeed.Segment(f: $0.f, z: $0.z, w: $0.w) }, height: 6)
                            }
                        }
                        if let foot = s.foot {
                            Text(foot)
                                .font(Z.font(11, .semibold))
                                .foregroundStyle(.white.opacity(0.7))
                                .lineLimit(1)
                        }
                    }
                    .padding(.horizontal, 4)
                    .padding(.top, 2)
                }
            } compactLeading: {
                HStack(spacing: 5) {
                    LiveDot(state: s, size: 10)
                    Text(s.done ? "Erledigt" : s.label)
                        .font(Z.font(12, .bold))
                        .lineLimit(1)
                }
            } compactTrailing: {
                Text(s.metrics.first.map { "\($0.v) \($0.u)" } ?? "")
                    .font(Z.font(12, .bold))
                    .monospacedDigit()
                    .lineLimit(1)
            } minimal: {
                LiveDot(state: s, size: 10)
            }
            .widgetURL(URL(string: s.url))
            .keylineTint(s.fill.map { Color(hex: $0) } ?? (s.done ? Z.success : Z.accent(s.accent)))
        }
    }
}

struct TrainingLockView: View {
    let state: TrainingActivityAttributes.ContentState

    var body: some View {
        VStack(alignment: .leading, spacing: 8) {
            HStack(spacing: 8) {
                LiveChip(state: state)
                if state.done {
                    Text(state.name).font(Z.font(12, .bold)).foregroundStyle(.white.opacity(0.85))
                } else if let zone = state.zone {
                    Text("Zone \(zone)").font(Z.font(12, .bold)).foregroundStyle(.white.opacity(0.85))
                }
                if !state.done, let r = state.readiness {
                    Text("Readiness \(r)")
                        .font(Z.font(11, .bold))
                        .lineLimit(1)
                        .foregroundStyle(Z.accent(state.readinessTone ?? ""))
                }
                Spacer(minLength: 4)
                LiveWordmark()
            }
            Text(state.title)
                .font(Z.font(16, .bold))
                .lineLimit(1)
            LiveMetrics(metrics: state.metrics, size: 22)
            if !state.band.isEmpty {
                Band(segments: state.band.map { WidgetFeed.Segment(f: $0.f, z: $0.z, w: $0.w) }, height: 6)
            }
            if let foot = state.foot {
                Text(foot)
                    .font(Z.font(11, .semibold))
                    .foregroundStyle(.white.opacity(0.7))
                    .lineLimit(1)
            }
        }
        .foregroundStyle(.white)
        .padding(14)
    }
}

/// „Tempolauf“ in Typfarbe, erledigt „✓ Erledigt“ in Grün — Farbe blass
/// hinterlegt, Schrift in der Farbe, wie im Mockup.
struct LiveChip: View {
    let state: TrainingActivityAttributes.ContentState

    var body: some View {
        if let fill = state.fill {
            // Im neuen Look: volle Farbe der Einheit mit der Schrift, die darauf steht.
            Text(state.boldKind)
                .font(Z.font(11))
                .lineLimit(1)
                .foregroundStyle(Color(hex: state.ink ?? "#0B0B12"))
                .padding(.horizontal, 9)
                .frame(height: 22)
                .background(Color(hex: fill), in: Capsule())
        } else {
            old
        }
    }

    @ViewBuilder private var old: some View {
        let color = state.done ? Z.success : Z.accent(state.accent)
        Text(state.done ? "✓ Erledigt" : state.name)
            .font(Z.font(11, .bold))
            .lineLimit(1)
            .foregroundStyle(color)
            .padding(.horizontal, 8)
            .frame(height: 20)
            .background(color.opacity(0.2), in: Capsule())
    }
}

struct LiveWordmark: View {
    var body: some View {
        HStack(spacing: 0) {
            Text("Zone3").foregroundStyle(.white.opacity(0.6))
            Text(".").foregroundStyle(Z.accent)
        }
        .font(Z.font(12, .heavy))
    }
}

struct LiveMetrics: View {
    let metrics: [TrainingActivityAttributes.Metric]
    var size: CGFloat = 22

    var body: some View {
        HStack(spacing: 16) {
            ForEach(Array(metrics.prefix(3).enumerated()), id: \.offset) { _, m in
                Metric(value: m.v, unit: m.u, size: size)
            }
        }
    }
}

// MARK: - „Zone3 mutig“ (24.12.2026, Mockup „Live Activity (Vorschlag)“)

extension TrainingActivityAttributes.ContentState {
    /// „Tempolauf · Z4“, erledigt nur der Name.
    var boldKind: String {
        if done { return name }
        guard let zone else { return name }
        return "\(name) · Z\(zone)"
    }
}

/// Punkt in der schmalen Insel: im neuen Look ein Quadrat in der Farbe der Einheit.
struct LiveDot: View {
    let state: TrainingActivityAttributes.ContentState
    var size: CGFloat = 10

    var body: some View {
        if let fill = state.fill {
            RoundedRectangle(cornerRadius: 3, style: .continuous)
                .fill(Color(hex: fill))
                .frame(width: size, height: size)
        } else {
            Circle()
                .fill(state.done ? Z.success : Z.accent(state.accent))
                .frame(width: size, height: size)
        }
    }
}

/// Sperrbildschirm: die ganze Karte in der Farbe der Einheit, Schrift
/// darauf dunkel (auf Lila und Blau weiß). iOS lässt der Karte höchstens
/// 160 pt Höhe, darum sind Zahlen und Profil etwas kleiner als im Mockup.
struct BoldLockView: View {
    let state: TrainingActivityAttributes.ContentState
    let fill: Color
    let ink: Color

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            HStack(spacing: 8) {
                KindLine(text: state.boldKind, ink: ink, size: 12)
                Spacer(minLength: 4)
                if !state.done, let r = state.readiness {
                    Text("Bereit \(r)")
                        .font(Z.font(11))
                        .lineLimit(1)
                        .foregroundStyle(.white)
                        .padding(.horizontal, 8)
                        .frame(height: 20)
                        .background(Z.night, in: Capsule())
                }
                BoldWordmark(ink: ink)
            }
            Text(state.title)
                .font(Z.font(17))
                .tracking(-0.5)
                .lineLimit(1)
                .minimumScaleFactor(0.8)
                .foregroundStyle(ink)
                .padding(.top, 5)
            HStack(alignment: .bottom, spacing: 8) {
                BoldMetrics(list: state.metrics.prefix(3).map { ($0.v, $0.u) }, size: 22, ink: ink, spacing: 14)
                Spacer(minLength: 4)
                if state.done {
                    Text("Erledigt")
                        .font(Z.font(13))
                        .foregroundStyle(fill)
                        .padding(.horizontal, 11)
                        .padding(.vertical, 5)
                        .background(Z.night, in: RoundedRectangle(cornerRadius: 9, style: .continuous))
                        .rotationEffect(.degrees(-5))
                }
            }
            .padding(.top, 5)
            if !state.done, !state.band.isEmpty {
                StepProfile(segments: state.band.map { WidgetFeed.Segment(f: $0.f, z: $0.z, w: $0.w) }, height: 14, color: ink)
                    .padding(.top, 7)
            }
            if let foot = state.foot {
                Text(foot)
                    .font(Z.font(11, .bold))
                    .foregroundStyle(ink.opacity(0.75))
                    .lineLimit(1)
                    .padding(.top, 6)
            }
        }
        .padding(14)
    }
}
