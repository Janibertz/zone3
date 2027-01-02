import SwiftUI
import WidgetKit

/// Der Foto-Teil von „Heute“ (klein, links im mittleren, oben im großen),
/// wie `TodayHero.vue`: Chip oben, Titel, Zahlen, Band.
struct HeroContent: View {
    let day: DayView
    var large = false

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            HStack(spacing: 4) {
                chips
                // Readiness (seit 18.11.2026): klein nur die Zahl.
                if let r = day.readiness {
                    Chip(text: large ? "Readiness \(r.score)" : "\(r.score)", color: Z.accent(r.tone), size: large ? 12 : 11)
                }
                Spacer(minLength: 4)
                if large, let race = day.race, let w = race.week, let n = race.weeks, day.kind != .planStart {
                    Text("Heute · Woche \(w) von \(n)")
                        .font(Z.font(12, .bold))
                        .foregroundStyle(.white.opacity(0.85))
                        .lineLimit(1)
                }
            }
            Spacer(minLength: 0)
            content
        }
        .padding(large ? EdgeInsets(top: 14, leading: 16, bottom: 14, trailing: 16) : EdgeInsets(top: 12, leading: 12, bottom: 12, trailing: 12))
        .foregroundStyle(.white)
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
    }

    @ViewBuilder private var chips: some View {
        let size: CGFloat = large ? 12 : 11
        switch day.kind {
        case .planned:
            if let h = day.hero { Chip(text: h.chip(long: large), color: Z.accent(h.accent), size: size) }
        case .done:
            Chip(text: "Erledigt", color: Z.success, size: size)
        case .rest:
            Chip(text: "Ruhetag", color: Z.neutral, size: size)
        case .suggestion:
            if let h = day.hero { Chip(text: h.label, color: Z.accent(h.accent), size: size) }
            Chip(text: "Vorschlag", color: .white, glass: true, size: size)
        case .planStart:
            Chip(text: "Plan", color: .white, glass: true, size: size)
        case .free, .noPlan:
            Chip(text: "Heute", color: .white, glass: true, size: size)
        }
    }

    private var titleSize: CGFloat { large ? 26 : 17 }
    private var numberSize: CGFloat { large ? 22 : 17 }

    private func title(_ text: String) -> some View {
        Text(text)
            .font(Z.font(titleSize))
            .tracking(-0.035 * titleSize)
            .lineLimit(2)
            .minimumScaleFactor(0.8)
    }

    private func metrics(_ list: [(String, String)]) -> some View {
        HStack(spacing: large ? 18 : 10) {
            ForEach(Array(list.enumerated()), id: \.offset) { _, m in
                Metric(value: m.0, unit: m.1, size: numberSize)
            }
        }
        .padding(.top, 6)
    }

    private func line(_ text: String) -> some View {
        Text(text)
            .font(Z.font(large ? 13 : 11, .semibold))
            .foregroundStyle(.white.opacity(0.75))
            .lineLimit(1)
            .padding(.top, 6)
    }

    @ViewBuilder private var content: some View {
        switch day.kind {
        case .planned, .suggestion:
            if let h = day.hero {
                title(h.title)
                metrics(h.metrics(max: large ? 3 : 2))
                if !h.band.isEmpty {
                    Band(segments: h.band, height: large ? 5 : 4).padding(.top, large ? 10 : 8)
                } else if day.kind == .suggestion, let label = day.planStartLabel {
                    line("Plan startet am \(label)")
                }
            }
        case .done:
            if let h = day.hero {
                title(h.title)
                metrics(h.actualMetrics())
                if !large, let f = day.following { line("\(f.day) · \(f.item.title) \(f.item.rowValue)") }
            }
        case .rest, .free:
            title(day.kind == .rest ? (day.hero?.pause == true ? day.hero!.title : "Erholung gehört dazu") : day.weekEmptyTitleText)
            if let f = day.following {
                line("\(f.day) · \(f.item.title)").padding(.top, 2)
                metrics(f.item.metrics(max: 2)).padding(.top, -4)
            } else if day.kind == .free, let text = day.weekEmptyLines(short: !large) {
                line(text)
            }
        case .planStart:
            title("Plan startet in \(day.planStartDays ?? 0) Tagen")
            if let label = day.planStartLabel { line("Erste Einheit am \(label)") }
        case .noPlan:
            title("Noch kein Plan")
            line("In Zone3 ein Ziel eintragen")
        }
    }

    /// Welches Foto hinter „Heute“ steht.
    static func photo(for day: DayView) -> String {
        switch day.kind {
        case .planned, .done, .suggestion, .rest: return day.hero?.image ?? "field"
        case .planStart: return "race"
        case .free: return day.weekEmptyShown ? "rest" : "legs"
        case .noPlan: return "field"
        }
    }
}

/// Eine Zeile in „Als Nächstes“: Tag, Farbpunkt, Titel, km oder Minuten.
struct NextRow: View {
    let day: String
    let item: WidgetFeed.Item
    var large = false

    var body: some View {
        HStack(spacing: large ? 10 : 8) {
            Text(day)
                .font(Z.font(large ? 13 : 12, .semibold))
                .foregroundStyle(.white.opacity(0.55))
                .frame(width: large ? 42 : 38, alignment: .leading)
                .lineLimit(1)
                .minimumScaleFactor(0.8)
            Circle().fill(Z.accent(item.accent)).frame(width: large ? 9 : 8, height: large ? 9 : 8)
            Text(large && !item.run ? "\(item.label) · \(item.title)" : (large ? item.title : shortTitle))
                .font(Z.font(large ? 14 : 13, .semibold))
                .lineLimit(1)
            Spacer(minLength: 4)
            Text(large ? largeValue : item.rowValue)
                .font(Z.font(large ? 14 : 13, .bold))
                .monospacedDigit()
                .lineLimit(1)
            if large, item.run, let min = item.min {
                let d = Fmt.duration(min)
                Text("\(d.value) \(d.unit)")
                    .font(Z.font(13, .semibold))
                    .foregroundStyle(.white.opacity(0.55))
                    .frame(width: 48, alignment: .trailing)
                    .lineLimit(1)
            }
        }
        .foregroundStyle(.white)
    }

    /// Im mittleren Widget ist die Spalte schmal: der Typ statt des langen Titels.
    private var shortTitle: String { item.label }

    private var largeValue: String {
        if item.run, let km = item.km { return "\(Fmt.num(km)) km" }
        if !item.run, let min = item.min { let d = Fmt.duration(min); return "\(d.value) \(d.unit)" }
        return ""
    }
}

struct RaceFooter: View {
    let race: WidgetFeed.Race
    let days: Int
    var large = false

    var body: some View {
        HStack(spacing: 4) {
            Circle().fill(Z.accent).frame(width: 6, height: 6)
            Text(large && race.target != nil ? "\(race.name) · Ziel \(race.target!)" : "\(race.name) · \(days) Tage")
                .font(Z.font(large ? 12 : 11, .semibold))
                .foregroundStyle(.white.opacity(large ? 0.7 : 0.55))
                .lineLimit(1)
            if large {
                Spacer(minLength: 4)
                HStack(alignment: .firstTextBaseline, spacing: 3) {
                    Text("\(days)").font(Z.font(13)).monospacedDigit()
                    Text("Tage").font(Z.font(13, .semibold)).foregroundStyle(.white.opacity(0.7))
                }
                .foregroundStyle(.white)
            }
        }
    }
}

struct WeekFooter: View {
    let week: WidgetFeed.Week

    var body: some View {
        HStack(alignment: .firstTextBaseline, spacing: 3) {
            Text(Fmt.num(week.runKm)).font(Z.font(11)).foregroundStyle(.white)
            Text(week.plannedKm.map { "von \(Fmt.num($0)) km diese Woche" } ?? "km diese Woche")
                .font(Z.font(11, .semibold))
                .foregroundStyle(.white.opacity(0.55))
        }
        .lineLimit(1)
    }
}

// MARK: - Größen

struct TodaySmall: View {
    let day: DayView

    var body: some View {
        HeroContent(day: day)
            .containerBackground(for: .widget) { PhotoBackground(photo: HeroContent.photo(for: day)) }
            .widgetURL(day.heroURL)
    }
}

struct TodayMedium: View {
    let day: DayView

    var body: some View {
        GeometryReader { geo in
            HStack(spacing: 0) {
                HeroContent(day: day)
                    .frame(width: geo.size.height)
                    .background(PhotoBackground(photo: HeroContent.photo(for: day)))
                    .clipped()

                VStack(alignment: .leading, spacing: 0) {
                    // Vor dem Planstart steht der links schon im Foto; rechts
                    // dann das Rennen (Jan, 11.11.2026), sonst „Als Nächstes“.
                    Text(raceInstead.map { $0.0.name } ?? (day.kind == .planStart ? "Plan startet" : "Als Nächstes"))
                        .font(Z.font(12, .bold))
                        .lineLimit(1)
                        .foregroundStyle(.white.opacity(0.55))
                        .padding(.bottom, 9)

                    if let r = raceInstead {
                        HStack(alignment: .firstTextBaseline, spacing: 4) {
                            Text("\(r.1)").font(Z.font(44)).tracking(-2.2).monospacedDigit()
                            Text(r.1 == 1 ? "Tag" : "Tage").font(Z.font(13, .semibold)).foregroundStyle(.white.opacity(0.7))
                        }
                        .foregroundStyle(.white)
                        if let target = r.0.target {
                            Text("Ziel \(target)").font(Z.font(12, .semibold)).foregroundStyle(.white.opacity(0.7))
                        }
                    } else if day.kind == .planStart, let n = day.planStartDays {
                        HStack(alignment: .firstTextBaseline, spacing: 4) {
                            Text("\(n)").font(Z.font(44)).tracking(-2.2).monospacedDigit()
                            Text("Tage").font(Z.font(13, .semibold)).foregroundStyle(.white.opacity(0.7))
                        }
                        .foregroundStyle(.white)
                        if let label = day.planStartLabel {
                            Text(label).font(Z.font(12, .semibold)).foregroundStyle(.white.opacity(0.7))
                        }
                    } else if day.next.isEmpty {
                        Text("Nichts geplant").font(Z.font(13, .semibold)).foregroundStyle(.white.opacity(0.7))
                    } else {
                        VStack(alignment: .leading, spacing: 9) {
                            ForEach(Array(day.next.prefix(3).enumerated()), id: \.offset) { _, n in
                                Link(destination: day.url(n.item) ?? URL(string: "https://zone3.run/dashboard")!) {
                                    NextRow(day: n.short, item: n.item)
                                }
                            }
                        }
                    }

                    Spacer(minLength: 0)
                    footer
                }
                .padding(EdgeInsets(top: 12, leading: 14, bottom: 12, trailing: 14))
                .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
            }
        }
        .containerBackground(for: .widget) { Z.ground }
        .widgetURL(day.heroURL)
    }

    private var raceInstead: (WidgetFeed.Race, Int)? {
        guard day.kind == .planStart, let race = day.race, let d = day.raceDays, d >= 0 else { return nil }
        return (race, d)
    }

    /// Erledigt: die Woche statt des Rennens (Mockup „Mittel: Zustände“).
    @ViewBuilder private var footer: some View {
        if raceInstead != nil {
            EmptyView()
        } else if day.kind == .done, let week = day.week {
            WeekFooter(week: week)
        } else if let race = day.race, let d = day.raceDays {
            RaceFooter(race: race, days: d)
        }
    }
}

struct TodayLarge: View {
    let day: DayView

    var body: some View {
        GeometryReader { geo in
            VStack(spacing: 0) {
                HeroContent(day: day, large: true)
                    .frame(height: geo.size.height * 0.49)
                    .frame(maxWidth: .infinity)
                    .background(PhotoBackground(photo: HeroContent.photo(for: day), align: .top))
                    .clipped()

                VStack(alignment: .leading, spacing: 0) {
                    HStack(alignment: .firstTextBaseline) {
                        Text(day.kind == .planStart ? "Plan startet" : "Als Nächstes")
                            .font(Z.font(13, .bold))
                            .foregroundStyle(.white.opacity(0.55))
                        Spacer()
                        if let week = day.week {
                            HStack(alignment: .firstTextBaseline, spacing: 3) {
                                Text(Fmt.num(week.runKm)).font(Z.font(12)).foregroundStyle(.white)
                                Text(week.plannedKm.map { "von \(Fmt.num($0)) km" } ?? "km")
                                    .font(Z.font(12, .semibold))
                                    .foregroundStyle(.white.opacity(0.55))
                            }
                        }
                    }
                    .padding(.bottom, 10)

                    if day.next.isEmpty {
                        Text(day.kind == .planStart ? "Erste Einheit am \(day.planStartLabel ?? "")" : (day.weekEmptyShown ? (day.weekEmpty?.next ?? "Nichts geplant") : "Nichts geplant"))
                            .font(Z.font(14, .semibold))
                            .foregroundStyle(.white.opacity(0.7))
                    } else {
                        VStack(alignment: .leading, spacing: 9) {
                            ForEach(Array(day.next.prefix(4).enumerated()), id: \.offset) { _, n in
                                Link(destination: day.url(n.item) ?? URL(string: "https://zone3.run/dashboard")!) {
                                    NextRow(day: n.short, item: n.item, large: true)
                                }
                            }
                        }
                    }

                    Spacer(minLength: 0)

                    if let race = day.race, let d = day.raceDays {
                        Divider().overlay(Color.white.opacity(0.12)).padding(.bottom, 9)
                        RaceFooter(race: race, days: d, large: true)
                    }
                }
                .padding(EdgeInsets(top: 12, leading: 16, bottom: 12, trailing: 16))
                .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
            }
        }
        .containerBackground(for: .widget) { Z.ground }
        .widgetURL(day.heroURL)
    }
}

// MARK: - „Zone3 mutig“ (24.12.2026, Mockup „Widgets (Vorschlag)“)

extension DayView {
    /// Die Fläche trägt die Farbe der Einheit; ohne Einheit die Karte.
    /// Diese Woche nichts mehr geplant (Jan, 02.01.2027, Vorschlag B):
    /// gelbgrüne Fläche mit dunkler Schrift, wie nach einer geschafften Woche.
    /// Nur, wenn der Server den neuen Look schickt (`styled`, erst mit Vorschau).
    var weekEmptyShown: Bool { kind == .free && weekEmpty?.styled == true }
    static let weekEmptyTitle = "Nichts mehr geplant"

    /// Titel der leeren Woche: kurz im neuen Look, sonst der Satz vom Server.
    var weekEmptyTitleText: String { weekEmptyShown ? DayView.weekEmptyTitle : (weekEmpty?.title ?? "Heute frei") }

    /// Bilanz und nächste Woche untereinander; klein nur die nächste Woche.
    /// Ohne den neuen Look die Zeile vom Server.
    func weekEmptyLines(short: Bool) -> String? {
        guard let w = weekEmpty else { return nil }
        guard weekEmptyShown else { return w.line }
        let lines = (short ? [w.next] : [w.summary, w.next]).compactMap { $0 }.filter { !$0.isEmpty }
        return lines.isEmpty ? nil : lines.joined(separator: "\n")
    }

    var fill: Color { weekEmptyShown ? Z.lime : ((hero?.fill).map { Color(hex: $0) } ?? Z.card) }
    var ink: Color { weekEmptyShown ? Z.night : ((hero?.ink).map { Color(hex: $0) } ?? .white) }

    func kindLine(long: Bool = false) -> String {
        switch kind {
        case .planned: return hero?.chip(long: long) ?? ""
        case .done: return "Erledigt"
        case .rest: return hero?.label ?? "Ruhetag"
        case .suggestion: return "\(hero?.label ?? "") · Vorschlag"
        case .planStart: return "Plan"
        case .free: return weekEmptyShown ? "Diese Woche" : "Heute"
        case .noPlan: return "Heute"
        }
    }

    var boldTitle: String {
        switch kind {
        case .planned, .done, .suggestion: return hero?.title ?? ""
        case .rest: return hero?.pause == true ? (hero?.title ?? "Pause") : "Heute Ruhe"
        case .free: return weekEmptyTitleText
        case .planStart: return "Plan startet in \(planStartDays ?? 0) Tagen"
        case .noPlan: return "Noch kein Plan"
        }
    }

    func boldMetrics(max count: Int) -> [(String, String)] {
        switch kind {
        case .planned, .suggestion: return hero?.metrics(max: count) ?? []
        case .done: return hero?.actualMetrics() ?? []
        default: return []
        }
    }

    /// Wo keine Zahlen stehen: was als Nächstes kommt.
    var boldLine: String? {
        switch kind {
        case .rest, .free: return following.map { "\($0.day) · \($0.item.title)" } ?? (kind == .free ? weekEmptyLines(short: false) : nil)
        case .planStart: return planStartLabel.map { "Erste Einheit am \($0)" }
        case .noPlan: return "In Zone3 ein Ziel eintragen"
        default: return nil
        }
    }

    /// Das Höhenprofil der offenen Einheit. Ohne Abschnitte ein Balken in
    /// der Höhe ihrer Zone; Kraft hat keins.
    var profile: [WidgetFeed.Segment] {
        guard kind == .planned || kind == .suggestion, let h = hero else { return [] }
        if !h.band.isEmpty { return h.band }
        guard h.run || h.isCross else { return [] }
        let zone = h.zone.flatMap { $0.first }.flatMap { Int(String($0)) } ?? 2
        return [WidgetFeed.Segment(f: 1, z: zone, w: true)]
    }
}

/// Typ, Titel, Zahlen und Profil auf der Farbfläche.
struct BoldBody: View {
    let day: DayView
    var titleSize: CGFloat = 19
    var numberSize: CGFloat = 24
    var count = 2
    var profileHeight: CGFloat = 18
    var wordmark = false
    /// Klein: von der leeren Woche nur „Neue Woche: …“.
    var short = false

    var body: some View {
        let ink = day.ink
        let numbers = day.boldMetrics(max: count)
        let profile = day.profile

        VStack(alignment: .leading, spacing: 0) {
            HStack(spacing: 6) {
                KindLine(text: day.kindLine(), ink: ink)
                Spacer(minLength: 4)
                if wordmark { BoldWordmark(ink: ink) }
            }
            Spacer(minLength: 4)
            Text(day.boldTitle)
                .font(Z.font(titleSize))
                .tracking(-0.03 * titleSize)
                .lineLimit(2)
                .minimumScaleFactor(0.8)
                .foregroundStyle(ink)
            if !numbers.isEmpty {
                BoldMetrics(list: numbers, size: numberSize, ink: ink).padding(.top, 6)
            } else if let line = (short && day.weekEmptyShown) ? day.weekEmptyLines(short: true) : day.boldLine {
                Text(line)
                    .font(Z.font(12, .bold))
                    .foregroundStyle(ink.opacity(0.75))
                    .lineLimit(day.weekEmptyShown ? 3 : 2)
                    .minimumScaleFactor(day.weekEmptyShown ? 0.85 : 1)
                    .padding(.top, 4)
            }
            if !profile.isEmpty {
                Spacer(minLength: 6)
                StepProfile(segments: profile, height: profileHeight, color: ink)
            }
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
    }
}

/// Klein: die ganze Fläche in der Farbe der Einheit, ohne Foto.
struct BoldSmall: View {
    let day: DayView

    var body: some View {
        BoldBody(day: day, short: true)
            .padding(14)
            .containerBackground(for: .widget) { day.fill }
            .widgetURL(day.heroURL)
    }
}

/// Mittel: links das Foto, rechts die schräg angeschnittene Farbfläche.
struct BoldMedium: View {
    let day: DayView

    var body: some View {
        GeometryReader { geo in
            let w = geo.size.width
            let h = geo.size.height
            ZStack(alignment: .topLeading) {
                Image(HeroContent.photo(for: day))
                    .resizable()
                    .scaledToFill()
                    .frame(width: w * 0.48, height: h)
                    .clipped()
                SlantLeft(inset: w * 0.11)
                    .fill(day.fill)
                    .frame(width: w * 0.67, height: h)
                    .offset(x: w * 0.33)
                if let r = day.readiness {
                    Chip(text: "Bereit \(r.score)", color: Z.accent(r.tone))
                        .padding(.leading, 10)
                        .padding(.top, 12)
                }
                BoldBody(day: day, titleSize: 19, numberSize: 22, count: 3, profileHeight: 20, wordmark: true)
                    .padding(EdgeInsets(top: 14, leading: 0, bottom: 14, trailing: 14))
                    .frame(width: w * 0.53, height: h, alignment: .topLeading)
                    .clipped()
                    .offset(x: w * 0.47)
            }
            .frame(width: w, height: h, alignment: .topLeading)
        }
        .containerBackground(for: .widget) { day.fill }
        .widgetURL(day.heroURL)
    }
}

/// Eine Zeile in „Als Nächstes“ mit Farbkante.
struct BoldRow: View {
    let day: String
    let item: WidgetFeed.Item

    var body: some View {
        let color = item.fill.map { Color(hex: $0) } ?? Z.accent(item.accent)
        HStack(spacing: 10) {
            RoundedRectangle(cornerRadius: 3, style: .continuous)
                .fill(color)
                .frame(width: 6, height: 26)
            Text(day)
                .font(Z.font(12))
                .foregroundStyle(.white.opacity(0.6))
                .lineLimit(1)
                .minimumScaleFactor(0.7)
                .frame(width: 34, alignment: .leading)
            VStack(alignment: .leading, spacing: 0) {
                Text(item.title).font(Z.font(14)).foregroundStyle(.white).lineLimit(1)
                Text(item.label).font(Z.font(11, .bold)).foregroundStyle(color).lineLimit(1)
            }
            Spacer(minLength: 4)
            Text(item.rowValue)
                .font(Z.font(14))
                .monospacedDigit()
                .foregroundStyle(.white)
                .lineLimit(1)
        }
        .frame(height: 34)
    }
}

/// Groß: Foto oben, schräge Farbfläche, darunter „Als Nächstes“ und das Rennen.
struct BoldLarge: View {
    let day: DayView

    var body: some View {
        GeometryReader { geo in
            let w = geo.size.width
            let h = geo.size.height
            let head = h * 0.58
            VStack(spacing: 0) {
                ZStack(alignment: .topLeading) {
                    Image(HeroContent.photo(for: day))
                        .resizable()
                        .scaledToFill()
                        .frame(width: w, height: h * 0.32, alignment: .top)
                        .clipped()
                    SlantTop(rise: h * 0.07)
                        .fill(day.fill)
                        .frame(width: w, height: head - h * 0.22)
                        .offset(y: h * 0.22)
                    if let r = day.readiness {
                        Chip(text: "Bereit \(r.score)", color: Z.accent(r.tone))
                            .padding(.leading, 12)
                            .padding(.top, 12)
                    }
                    top
                        .padding(EdgeInsets(top: 0, leading: 16, bottom: 10, trailing: 16))
                        .frame(width: w, height: head - h * 0.30, alignment: .topLeading)
                        .offset(y: h * 0.30)
                }
                .frame(width: w, height: head, alignment: .topLeading)

                VStack(alignment: .leading, spacing: 0) {
                    if day.next.isEmpty {
                        Text(day.kind == .planStart ? "Erste Einheit am \(day.planStartLabel ?? "")" : (day.weekEmptyShown ? (day.weekEmpty?.next ?? "Nichts geplant") : "Nichts geplant"))
                            .font(Z.font(14, .bold))
                            .foregroundStyle(.white.opacity(0.7))
                    } else {
                        ForEach(Array(day.next.prefix(h > 340 ? 3 : 2).enumerated()), id: \.offset) { _, n in
                            Link(destination: day.url(n.item) ?? URL(string: "https://zone3.run/dashboard")!) {
                                BoldRow(day: n.short, item: n.item)
                            }
                        }
                    }
                    Spacer(minLength: 0)
                    if let race = day.race, let d = day.raceDays {
                        HStack(spacing: 8) {
                            RoundedRectangle(cornerRadius: 3, style: .continuous).fill(Z.race).frame(width: 10, height: 10)
                            Text(race.name).font(Z.font(12)).foregroundStyle(.white).lineLimit(1)
                            Spacer(minLength: 4)
                            Text(race.open ? "Block endet in \(d) Tagen" : "\(d) Tage")
                                .font(Z.font(12))
                                .foregroundStyle(.white.opacity(0.6))
                                .lineLimit(1)
                        }
                    }
                }
                .padding(EdgeInsets(top: 8, leading: 16, bottom: 12, trailing: 16))
                .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
            }
        }
        .containerBackground(for: .widget) { Z.night }
        .widgetURL(day.heroURL)
    }

    /// Typ und Marke, darunter Titel links und Zahlen rechts, dann das Profil.
    private var top: some View {
        let ink = day.ink
        let numbers = day.boldMetrics(max: 2)
        let profile = day.profile

        return VStack(alignment: .leading, spacing: 0) {
            HStack(spacing: 6) {
                KindLine(text: day.kindLine(long: true), ink: ink)
                Spacer(minLength: 4)
                BoldWordmark(ink: ink)
            }
            Spacer(minLength: 4)
            HStack(alignment: .bottom, spacing: 10) {
                VStack(alignment: .leading, spacing: 2) {
                    Text(day.boldTitle)
                        .font(Z.font(21))
                        .tracking(-0.63)
                        .lineLimit(1)
                        .minimumScaleFactor(0.7)
                    if numbers.isEmpty, let line = day.weekEmptyShown ? day.weekEmpty?.summary : day.boldLine {
                        Text(line).font(Z.font(12, .bold)).opacity(0.75).lineLimit(1)
                    }
                }
                .foregroundStyle(ink)
                Spacer(minLength: 4)
                if !numbers.isEmpty { BoldMetrics(list: numbers, size: 22, ink: ink) }
            }
            if !profile.isEmpty {
                Spacer(minLength: 6)
                StepProfile(segments: profile, height: 18, color: ink)
            }
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
    }
}

/// Rennen klein: blaue Fläche, Countdown, Phasenstreifen.
struct BoldRaceSmall: View {
    let day: DayView

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            if let race = day.race {
                KindLine(text: race.open ? "Ziel" : "Rennen", ink: .white)
                Spacer(minLength: 4)
                if race.open, let w = race.week, let n = race.weeks {
                    Text("\(w)").font(Z.font(50)).tracking(-2.5).monospacedDigit()
                    Text("von \(n) Wochen · \(race.name)").font(Z.font(13)).lineLimit(2).minimumScaleFactor(0.8)
                } else {
                    Text("\(day.raceDays ?? 0)").font(Z.font(50)).tracking(-2.5).monospacedDigit().minimumScaleFactor(0.6)
                    Text("Tage bis \(race.name)").font(Z.font(13)).lineLimit(2).minimumScaleFactor(0.8)
                }
                if let track = race.track, !track.isEmpty {
                    Spacer(minLength: 6)
                    PhaseStrip(track: track)
                }
            } else {
                KindLine(text: "Rennen", ink: .white)
                Spacer(minLength: 4)
                Text("Kein Rennen").font(Z.font(19)).tracking(-0.6)
                Text("In Zone3 ein Rennen eintragen").font(Z.font(12, .bold)).opacity(0.8).lineLimit(2).padding(.top, 4)
            }
        }
        .foregroundStyle(.white)
        .padding(14)
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
        .containerBackground(for: .widget) { Z.race }
        .widgetURL(URL(string: day.base + "/events"))
    }
}
