import Capacitor
import Network
import UIKit
import WebKit

/// Die Bridge der App mit den eigenen Plugins, die nicht aus npm kommen.
/// Plugins im App-Target findet Capacitor nicht von selbst; sie werden hier
/// angemeldet.
///
/// Dazu die Startdecke (29.12.2026, Jan: im Flugmodus blieb die App zweimal
/// schwarz, auch mit Ersatzseite und mit einer Ansicht, die erst nach einer
/// Prüfung kam). Jetzt liegt ab dem ersten Bild eine native Ansicht über der
/// WebView und geht erst weg, wenn dort wirklich eine Seite steht. Ohne Netz
/// zeigt sie den zuletzt gespeicherten Stand von Heute als Bild (`StartSnapshot`)
/// mit „Kein Netz“ darauf, ohne Stand nur die Meldung. Was beim Start passiert,
/// schreibt `StartLog` mit und schickt es beim nächsten Start mit Netz an den
/// Server, damit ein Fehler am Gerät eine Spur hinterlässt.
class ZoneBridgeViewController: CAPBridgeViewController {
    private let pathMonitor = NWPathMonitor()
    private var networkUp = true
    private var cover: StartCover?
    private var coverSince = Date()
    private var polling = false
    private var lastSnapshot = Date.distantPast

    override open func capacitorDidLoad() {
        bridge?.registerPluginInstance(WatchWorkoutsPlugin())
        bridge?.registerPluginInstance(AppleSignInPlugin())
        bridge?.registerPluginInstance(ZoneWidgetPlugin())
        bridge?.registerPluginInstance(StoreReviewPlugin())
        bridge?.registerPluginInstance(WorkoutSoundsPlugin())
        bridge?.registerPluginInstance(RideBluetoothPlugin())

        StartLog.begin()
        pathMonitor.pathUpdateHandler = { [weak self] path in
            DispatchQueue.main.async { self?.networkChanged(up: path.status == .satisfied) }
        }
        pathMonitor.start(queue: DispatchQueue(label: "run.zone3.netz"))

        NotificationCenter.default.addObserver(
            self, selector: #selector(becameActive),
            name: UIApplication.didBecomeActiveNotification, object: nil
        )
    }

    override open func viewDidAppear(_ animated: Bool) {
        super.viewDidAppear(animated)
        // Ohne Netz liegt die Decke ab dem ersten Bild. Mit Netz bleibt das
        // Ladebild der Seite (Bahnrunde) stehen; erst wenn nach 3 s keine Seite
        // dasteht, kommt die Decke.
        guard !StartLog.coveredOnce else { return }
        StartLog.coveredOnce = true
        DispatchQueue.main.asyncAfter(deadline: .now() + 0.3) { [weak self] in
            guard let self = self, self.cover == nil, !self.networkUp else { return }
            StartLog.add("ohne netz: decke beim start")
            self.showCover()
        }
        DispatchQueue.main.asyncAfter(deadline: .now() + 3) { [weak self] in
            guard let self = self, self.cover == nil else { return }
            self.probePage(log: true) { ok in
                if ok {
                    // Normaler Start: Heute merken und ein liegengebliebenes Protokoll schicken.
                    self.saveSnapshotSoon()
                    StartLog.sendIfPossible()
                } else {
                    StartLog.add("nach 3 s keine seite: decke")
                    self.showCover()
                }
            }
        }
    }

    @objc private func becameActive() {
        // Zurück aus dem Hintergrund: die WebView kann leer sein (iOS hat ihren
        // Prozess beendet, Neuladen ohne Netz scheitert). Kurz prüfen.
        guard cover == nil, StartLog.coveredOnce, Date().timeIntervalSince(StartLog.startedAt) > 3 else { return }
        DispatchQueue.main.asyncAfter(deadline: .now() + 0.6) { [weak self] in
            guard let self = self, self.cover == nil else { return }
            self.probePage(log: true) { ok in
                if !ok {
                    StartLog.add("aktiv: keine seite")
                    self.showCover()
                } else {
                    self.saveSnapshotSoon()
                    StartLog.sendIfPossible()
                }
            }
        }
    }

    private func networkChanged(up: Bool) {
        let cameBack = up && !networkUp
        if up != networkUp { StartLog.add(up ? "netz an" : "netz aus") }
        networkUp = up
        cover?.update(networkUp: up, waited: Date().timeIntervalSince(coverSince))
        // Netz wieder da und die Decke liegt: Zone3 laden.
        if cameBack && cover != nil { reload() }
        if cameBack && cover == nil { StartLog.sendIfPossible() }
    }

    // MARK: - Decke

    private func showCover() {
        guard cover == nil else { return }
        let host: UIView = view.window ?? view
        let c = StartCover(frame: host.bounds, snapshot: StartSnapshot.load())
        c.autoresizingMask = [.flexibleWidth, .flexibleHeight]
        c.onRetry = { [weak self] in self?.reload() }
        host.addSubview(c)
        cover = c
        coverSince = Date()
        c.update(networkUp: networkUp, waited: 0)
        poll()
    }

    private func removeCover() {
        guard let c = cover else { return }
        cover = nil
        StartLog.add(String(format: "seite steht, decke weg nach %.1f s", Date().timeIntervalSince(coverSince)))
        UIView.animate(withDuration: 0.2, animations: { c.alpha = 0 }, completion: { _ in c.removeFromSuperview() })
        saveSnapshotSoon()
        StartLog.sendIfPossible()
    }

    /// Solange die Decke liegt: jede Sekunde nachsehen.
    private func poll() {
        guard !polling else { return }
        polling = true
        DispatchQueue.main.asyncAfter(deadline: .now() + 1) { [weak self] in
            guard let self = self else { return }
            self.polling = false
            guard self.cover != nil else { return }
            self.probePage(log: Date().timeIntervalSince(self.coverSince) > 3) { ok in
                if ok {
                    self.removeCover()
                } else {
                    self.cover?.update(networkUp: self.networkUp, waited: Date().timeIntervalSince(self.coverSince))
                    self.poll()
                }
            }
        }
    }

    /// Steht eine Seite da? Antwortet die WebView 1,5 s nicht (hängende
    /// Navigation), gilt das als nein.
    private func probePage(log: Bool = false, _ done: @escaping (Bool) -> Void) {
        guard let webView = webView else {
            StartLog.addOnce("keine webview")
            done(false)
            return
        }
        // Eine Seite gilt als da, wenn Vue etwas gezeichnet hat (#app hat Kinder)
        // oder eine Seite ohne #app Text zeigt (Wartung, Cloudflare). Die Ersatzseiten
        // fehler.html und offline.html (`data-zone3-offline`) zählen nicht: über ihnen
        // bleibt die Decke mit dem gespeicherten Stand liegen (Build 59 blieb dort
        // schwarz). Das Ladebild steht außerhalb von #app und zählt nicht.
        let probe = "(function(){if(location.host!=='zone3.run'||(document.body&&document.body.hasAttribute('data-zone3-offline')))return 'ersatz';"
            + "var a=document.getElementById('app');"
            + "if(a)return a.childElementCount>0?'ok':'leer';"
            + "return (document.body&&document.body.innerText.trim().length>0)?'ok':'leer';})()"
        var answered = false
        DispatchQueue.main.asyncAfter(deadline: .now() + 1.5) {
            if !answered {
                answered = true
                if log { StartLog.addOnce("prüfung: keine antwort") }
                done(false)
            }
        }
        webView.evaluateJavaScript(probe) { result, error in
            if answered { return }
            answered = true
            let r = (result as? String) ?? (error.map { "fehler \(($0 as NSError).code)" } ?? "nichts")
            if r != "ok" && log {
                // Nur Herkunft und erster Pfadteil: Adressen können Anmelde-Codes tragen.
                let u = webView.url
                let first = u?.pathComponents.dropFirst().first ?? ""
                StartLog.addOnce("prüfung: \(r) \(u?.scheme ?? "")://\(u?.host ?? "")/\(first)")
            }
            done(r == "ok")
        }
    }

    private func reload() {
        guard let webView = webView else { return }
        // Die Adresse, die gerade lädt (Universal Link, /tagesform), sonst Heute.
        let current = webView.url
        let target = (current?.host == "zone3.run") ? current! : URL(string: "https://zone3.run/dashboard")!
        StartLog.add("neu laden")
        coverSince = Date()
        cover?.update(networkUp: networkUp, waited: 0)
        webView.load(URLRequest(url: target))
        poll()
    }

    // MARK: - Gespeicherter Stand

    /// Heute als Bild merken, höchstens alle 10 Minuten und nur mit Netz.
    private func saveSnapshotSoon() {
        guard networkUp, Date().timeIntervalSince(lastSnapshot) > 600 else { return }
        DispatchQueue.main.asyncAfter(deadline: .now() + 3) { [weak self] in
            guard let self = self, self.cover == nil, let webView = self.webView,
                  webView.url?.host == "zone3.run", webView.url?.path == "/dashboard" else { return }
            // Nur ein ruhiges Heute: kein Ladebild, kein offenes Blatt, keine Übernahme
            // durch einen Admin (dann gehört das Bild einem anderen Konto).
            let calm = "(function(){var b=document.getElementById('boot-loader');"
                + "if(b&&getComputedStyle(b).display!=='none')return 'nein';"
                + "if(document.querySelector('meta[name=zone3-saved],[data-impersonating],[role=dialog],[aria-modal=true]'))return 'nein';"
                + "var a=document.getElementById('app');return a&&a.childElementCount>0?'ja':'nein';})()"
            webView.evaluateJavaScript(calm) { result, _ in
                guard (result as? String) == "ja" else { return }
                self.lastSnapshot = Date()
                webView.takeSnapshot(with: nil) { image, _ in
                    if let image = image { StartSnapshot.save(image) }
                }
            }
        }
    }

    deinit {
        pathMonitor.cancel()
        NotificationCenter.default.removeObserver(self)
    }
}

/// Die native Decke: mit gespeichertem Stand das Bild von Heute und unten eine
/// Karte „Kein Netz“, sonst die Meldung in der Mitte. Mit Netz in den ersten
/// Sekunden nur „Zone3 lädt …“.
final class StartCover: UIView {
    var onRetry: (() -> Void)?

    private let ink = UIColor(red: 0.96, green: 0.945, blue: 0.918, alpha: 1)
    private let grey = UIColor(red: 0.725, green: 0.714, blue: 0.776, alpha: 1)
    private let night = UIColor(red: 0.043, green: 0.043, blue: 0.071, alpha: 1)
    private let orange = UIColor(red: 1, green: 0.478, blue: 0.102, alpha: 1)

    private let kicker = UILabel()
    private let title = UILabel()
    private let text = UILabel()
    private let button = UIButton(type: .system)
    private let spinner = UIActivityIndicatorView(style: .medium)
    private let card = UIView()
    private let hasSnapshot: Bool
    private var snapshotViews: [UIView] = []
    private let savedAt: Date?

    init(frame: CGRect, snapshot: (image: UIImage, at: Date)?) {
        hasSnapshot = snapshot != nil
        savedAt = snapshot?.at
        super.init(frame: frame)
        backgroundColor = night

        if let snapshot = snapshot {
            let image = UIImageView(image: snapshot.image)
            image.contentMode = .scaleAspectFill
            image.clipsToBounds = true
            image.frame = bounds
            image.autoresizingMask = [.flexibleWidth, .flexibleHeight]
            addSubview(image)
            // Etwas abgedunkelt: es ist ein Bild, kein bedienbarer Stand.
            let dim = UIView(frame: bounds)
            dim.backgroundColor = UIColor.black.withAlphaComponent(0.25)
            dim.autoresizingMask = [.flexibleWidth, .flexibleHeight]
            addSubview(dim)
            snapshotViews = [image, dim]
        }

        kicker.font = .systemFont(ofSize: 13, weight: .black)
        kicker.textColor = grey
        kicker.textAlignment = .center
        kicker.numberOfLines = 0
        title.font = .systemFont(ofSize: hasSnapshot ? 26 : 34, weight: .black)
        title.textColor = ink
        title.numberOfLines = 0
        title.textAlignment = .center
        text.font = .systemFont(ofSize: 16)
        text.textColor = grey
        text.numberOfLines = 0
        text.textAlignment = .center
        spinner.color = grey

        button.setTitle("Erneut versuchen", for: .normal)
        button.titleLabel?.font = .systemFont(ofSize: 16, weight: .black)
        button.setTitleColor(night, for: .normal)
        button.backgroundColor = orange
        button.layer.cornerRadius = 26
        button.addTarget(self, action: #selector(retryTapped), for: .touchUpInside)

        let stack = UIStackView(arrangedSubviews: [spinner, kicker, title, text, button])
        stack.axis = .vertical
        stack.alignment = .center
        stack.spacing = 10
        stack.setCustomSpacing(22, after: text)
        stack.translatesAutoresizingMaskIntoConstraints = false
        button.translatesAutoresizingMaskIntoConstraints = false

        let build = UILabel()
        let info = Bundle.main.infoDictionary
        build.text = "Zone3 \(info?["CFBundleShortVersionString"] as? String ?? "") (\(info?["CFBundleVersion"] as? String ?? ""))"
        build.font = .systemFont(ofSize: 11)
        build.textColor = UIColor(red: 0.42, green: 0.41, blue: 0.47, alpha: 1)
        build.translatesAutoresizingMaskIntoConstraints = false

        card.translatesAutoresizingMaskIntoConstraints = false
        addSubview(card)
        card.addSubview(stack)
        card.addSubview(build)

        var constraints = [
            stack.leadingAnchor.constraint(equalTo: card.leadingAnchor, constant: 24),
            stack.trailingAnchor.constraint(equalTo: card.trailingAnchor, constant: -24),
            stack.topAnchor.constraint(equalTo: card.topAnchor, constant: 24),
            build.topAnchor.constraint(equalTo: stack.bottomAnchor, constant: 14),
            build.centerXAnchor.constraint(equalTo: card.centerXAnchor),
            build.bottomAnchor.constraint(equalTo: card.bottomAnchor, constant: -16),
            { let h = button.heightAnchor.constraint(equalToConstant: 52); h.priority = UILayoutPriority(999); return h }(),
            button.widthAnchor.constraint(equalTo: stack.widthAnchor),
            card.leadingAnchor.constraint(equalTo: leadingAnchor, constant: hasSnapshot ? 14 : 4),
            card.trailingAnchor.constraint(equalTo: trailingAnchor, constant: hasSnapshot ? -14 : -4),
        ]
        if hasSnapshot {
            // Karte unten über dem Bild, wie der Chip „Nicht erreichbar“ in der App.
            card.backgroundColor = night.withAlphaComponent(0.94)
            card.layer.cornerRadius = 28
            constraints.append(card.bottomAnchor.constraint(equalTo: safeAreaLayoutGuide.bottomAnchor, constant: -12))
        } else {
            constraints.append(card.centerYAnchor.constraint(equalTo: centerYAnchor))
        }
        NSLayoutConstraint.activate(constraints)
    }

    required init?(coder: NSCoder) { fatalError("init(coder:) has not been implemented") }

    @objc private func retryTapped() { onRetry?() }

    /// Ohne Netz sofort „Kein Netz“. Mit Netz erst „lädt“, nach 8 s „lädt nicht“.
    func update(networkUp: Bool, waited: TimeInterval) {
        let loading = networkUp && waited < 8
        // Das Bild von Heute nur, wenn Zone3 nicht lädt: mit Netz wäre es ein alter Stand.
        snapshotViews.forEach { $0.isHidden = loading }
        spinner.isHidden = !loading
        if loading { spinner.startAnimating() } else { spinner.stopAnimating() }
        button.isHidden = loading

        if loading {
            kicker.text = "ZONE3"
            title.text = "Lädt …"
            text.text = nil
            text.isHidden = true
            return
        }
        text.isHidden = false
        let stand = savedAt.map { "STAND VON " + Self.when($0).uppercased() }
        if networkUp {
            kicker.text = stand ?? "ZONE3"
            title.text = "Zone3 lädt nicht."
            text.text = "Zone3 antwortet gerade nicht. Versuch es gleich noch einmal."
        } else {
            kicker.text = stand.map { "KEINE VERBINDUNG · " + $0 } ?? "KEINE VERBINDUNG"
            title.text = "Kein Netz."
            text.text = hasSnapshot
                ? "Das ist dein letzter gespeicherter Stand. Sobald du wieder Netz hast, geht es von selbst weiter."
                : "Zone3 lädt, sobald du wieder Netz hast. Schalte den Flugmodus aus oder such dir WLAN, dann geht es von selbst weiter."
        }
    }

    private static func when(_ date: Date) -> String {
        let f = DateFormatter()
        f.locale = Locale(identifier: "de_DE")
        f.timeZone = TimeZone(identifier: "Europe/Berlin")
        if Calendar.current.isDateInToday(date) {
            f.dateFormat = "'heute' HH:mm"
        } else if Calendar.current.isDateInYesterday(date) {
            f.dateFormat = "'gestern' HH:mm"
        } else {
            f.dateFormat = "dd.MM. HH:mm"
        }
        return f.string(from: date)
    }
}

/// Der zuletzt gesehene Stand von Heute als Bild, nur auf dem Gerät.
/// Abmelden löscht ihn (`ZoneWidgetPlugin.clear`).
enum StartSnapshot {
    private static let atKey = "zone3.stand.at"

    private static var url: URL? {
        FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask).first?
            .appendingPathComponent("zone3-stand.jpg")
    }

    static func save(_ image: UIImage) {
        guard let url = url, let data = image.jpegData(compressionQuality: 0.75) else { return }
        try? FileManager.default.createDirectory(at: url.deletingLastPathComponent(), withIntermediateDirectories: true)
        guard (try? data.write(to: url, options: [.atomic, .completeFileProtectionUntilFirstUserAuthentication])) != nil else { return }
        var values = URLResourceValues()
        values.isExcludedFromBackup = true
        var target = url
        try? target.setResourceValues(values)
        UserDefaults.standard.set(Date(), forKey: atKey)
        StartLog.add("stand gespeichert")
    }

    static func load() -> (image: UIImage, at: Date)? {
        guard let url = url, let at = UserDefaults.standard.object(forKey: atKey) as? Date,
              let data = try? Data(contentsOf: url), let image = UIImage(data: data) else { return nil }
        return (image, at)
    }

    static func clear() {
        if let url = url { try? FileManager.default.removeItem(at: url) }
        UserDefaults.standard.removeObject(forKey: atKey)
    }
}

/// Was beim Start passiert, in kurzen Zeilen ohne Inhalt. Beim nächsten Mal
/// mit Netz geht es an /wartung/app-start (steht dann im Log „App-Start-Protokoll“).
enum StartLog {
    private static let key = "zone3.startlog"
    private static var started = Date()
    static var startedAt: Date { started }
    private static var once = Set<String>()
    static var coveredOnce = false

    static func begin() {
        started = Date()
        add("start")
    }

    static func add(_ event: String) {
        let line = String(format: "%.1f s ", Date().timeIntervalSince(started)) + event
        var lines = UserDefaults.standard.stringArray(forKey: key) ?? []
        lines.append(String(line.prefix(150)))
        UserDefaults.standard.set(Array(lines.suffix(50)), forKey: key)
    }

    static func addOnce(_ event: String) {
        guard !once.contains(event) else { return }
        once.insert(event)
        add(event)
    }

    /// Nur wenn im Protokoll mehr steht als ein glatter Start.
    static func sendIfPossible() {
        let lines = UserDefaults.standard.stringArray(forKey: key) ?? []
        let smooth = lines.allSatisfy { $0.hasSuffix(" start") || $0.contains("stand gespeichert") }
        if smooth {
            UserDefaults.standard.removeObject(forKey: key)
            return
        }
        guard let url = URL(string: "https://zone3.run/wartung/app-start") else { return }
        let info = Bundle.main.infoDictionary
        let body: [String: Any] = [
            "build": info?["CFBundleVersion"] as? String ?? "",
            "version": info?["CFBundleShortVersionString"] as? String ?? "",
            "events": lines,
        ]
        var request = URLRequest(url: url)
        request.httpMethod = "POST"
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        request.setValue("application/json", forHTTPHeaderField: "Accept")
        request.httpBody = try? JSONSerialization.data(withJSONObject: body)
        URLSession.shared.dataTask(with: request) { _, response, _ in
            if (response as? HTTPURLResponse)?.statusCode == 200 {
                DispatchQueue.main.async { UserDefaults.standard.removeObject(forKey: key) }
            }
        }.resume()
    }
}
