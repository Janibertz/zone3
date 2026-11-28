import Foundation
#if canImport(ActivityKit)
import ActivityKit
#endif

/// Meldet dem Server die Tokens der Live Activity „Heute steht an“.
///
/// Zwei Sorten: das **Start-Token** (ab iOS 17.2), mit dem der Server die
/// Activity per Push startet, auch bei geschlossener App, und je laufender
/// Activity ein **Update-Token**, mit dem er sie auf „Erledigt“ stellt und
/// beendet. Startet der Server sie, weckt iOS die App kurz im Hintergrund,
/// damit sie das Update-Token abholen kann — die Seite (WKWebView) läuft
/// dann nicht. Darum schickt die App die Tokens selbst, an dieselbe
/// Adresse wie das Widget (`/widget/{token}/live-activity`), ohne Session.
///
/// Gibt es die Widget-Adresse noch nicht (App nie geöffnet, abgemeldet),
/// merkt sie sich die Tokens und schickt sie nach `flush()`.
enum LiveActivityRegistrar {
    private static let pendingKey = "zone3.liveActivity.pending"
    private static var started = false
    /// Jede Activity nur einmal beobachten: beim Aufwachen nach einem
    /// Start-Push liefern `activityUpdates` und `activities` dieselbe.
    private static var observed = Set<String>()
    private static let lock = NSLock()

    static func start() {
        #if canImport(ActivityKit)
        guard #available(iOS 17.2, *), !started else { return }
        started = true

        Task {
            for await data in Activity<TrainingActivityAttributes>.pushToStartTokenUpdates {
                // `replaces`: dieser Build räumt eine abgelaufene Activity
                // weg, wenn der Server eine neue startet (siehe unten).
                send(["kind": "start", "token": hex(data), "replaces": "1"])
            }
        }
        Task {
            for await activity in Activity<TrainingActivityAttributes>.activityUpdates {
                observe(activity)
                // Eine neue ist da: alles andere von heute ist überholt.
                await dismissAll(except: activity.id)
            }
        }
        for activity in Activity<TrainingActivityAttributes>.activities {
            observe(activity)
        }
        // Beim Öffnen: steht neben einer laufenden noch eine abgelaufene,
        // fliegt die abgelaufene.
        Task {
            let all = Activity<TrainingActivityAttributes>.activities
            if let live = all.first(where: { $0.activityState == .active }) {
                await dismissAll(except: live.id)
            }
        }
        #endif
    }

    #if canImport(ActivityKit)
    /// Apple lässt eine Activity nur 8 Stunden laufen. Danach beendet iOS
    /// sie, lässt die Karte aber bis zu 4 Stunden mit dem alten Stand stehen,
    /// und der Server erreicht sie nicht mehr (`410 ExpiredToken`). Ändert
    /// sich die Einheit dann, startet der Server eine neue — und die alte
    /// muss weg, sonst stehen zwei Karten untereinander (28.11.2026).
    @available(iOS 17.2, *)
    private static func dismissAll(except id: String) async {
        for other in Activity<TrainingActivityAttributes>.activities where other.id != id {
            await other.end(nil, dismissalPolicy: .immediate)
        }
    }
    #endif

    #if canImport(ActivityKit)
    @available(iOS 17.2, *)
    private static func observe(_ activity: Activity<TrainingActivityAttributes>) {
        lock.lock()
        let isNew = observed.insert(activity.id).inserted
        lock.unlock()
        guard isNew else { return }
        Task {
            for await data in activity.pushTokenUpdates {
                send([
                    "kind": "update",
                    "token": hex(data),
                    "activity_id": activity.id,
                    "day": activity.attributes.day,
                ])
            }
        }
    }
    #endif

    /// Wenn die Seite die Widget-Adresse neu gesetzt hat.
    static func flush() {
        let pending = UserDefaults.standard.array(forKey: pendingKey) as? [[String: String]] ?? []
        UserDefaults.standard.removeObject(forKey: pendingKey)
        pending.forEach { send($0) }
    }

    private static func endpoint() -> URL? {
        guard let feed = WidgetFeedStore.load(), feed.hasSuffix(".json") else { return nil }
        return URL(string: String(feed.dropLast(5)) + "/live-activity")
    }

    private static func send(_ body: [String: String]) {
        guard let url = endpoint() else {
            remember(body)
            return
        }
        var request = URLRequest(url: url, timeoutInterval: 20)
        request.httpMethod = "POST"
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        request.setValue("application/json", forHTTPHeaderField: "Accept")
        request.httpBody = try? JSONSerialization.data(withJSONObject: body)

        URLSession.shared.dataTask(with: request) { _, response, error in
            let status = (response as? HTTPURLResponse)?.statusCode ?? 0
            // Netz weg oder Server gestört: beim nächsten Öffnen noch einmal.
            if error != nil || status >= 500 { remember(body) }
        }.resume()
    }

    private static func remember(_ body: [String: String]) {
        var pending = UserDefaults.standard.array(forKey: pendingKey) as? [[String: String]] ?? []
        pending.removeAll { $0["kind"] == body["kind"] && $0["activity_id"] == body["activity_id"] }
        pending.append(body)
        UserDefaults.standard.set(Array(pending.suffix(10)), forKey: pendingKey)
    }

    private static func hex(_ data: Data) -> String {
        data.map { String(format: "%02x", $0) }.joined()
    }
}
