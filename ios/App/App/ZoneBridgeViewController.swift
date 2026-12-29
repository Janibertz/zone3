import Capacitor
import Network
import UIKit
import WebKit

/// Die Bridge der App mit den eigenen Plugins, die nicht aus npm kommen.
/// Plugins im App-Target findet Capacitor nicht von selbst; sie werden hier
/// angemeldet.
class ZoneBridgeViewController: CAPBridgeViewController {
    private let pathMonitor = NWPathMonitor()
    private var networkUp = true
    private var overlay: UIView?
    private var overlayText: UILabel?
    private var overlayTitle: UILabel?
    private var overlayKicker: UILabel?

    override open func capacitorDidLoad() {
        bridge?.registerPluginInstance(WatchWorkoutsPlugin())
        bridge?.registerPluginInstance(AppleSignInPlugin())
        bridge?.registerPluginInstance(ZoneWidgetPlugin())
        bridge?.registerPluginInstance(StoreReviewPlugin())
        bridge?.registerPluginInstance(WorkoutSoundsPlugin())
        bridge?.registerPluginInstance(RideBluetoothPlugin())

        pathMonitor.pathUpdateHandler = { [weak self] path in
            DispatchQueue.main.async { self?.networkChanged(up: path.status == .satisfied) }
        }
        pathMonitor.start(queue: DispatchQueue(label: "run.zone3.netz"))

        // Start ohne Netz (Jan, 29.12.2026: im Flugmodus blieb die App schwarz,
        // auch mit einer Ersatzseite in der WebView). Steht nach dem Start keine
        // Seite da, legt sich eine native Ansicht darüber: sie hängt an nichts,
        // was die WebView laden muss. Ohne Netz nach 2 und 5 s, sonst nach 20 s.
        for delay in [2.0, 5.0] {
            DispatchQueue.main.asyncAfter(deadline: .now() + delay) { [weak self] in self?.checkStart(force: false) }
        }
        DispatchQueue.main.asyncAfter(deadline: .now() + 20) { [weak self] in self?.checkStart(force: true) }
    }

    private func networkChanged(up: Bool) {
        let cameBack = up && !networkUp
        networkUp = up
        updateOverlayText()
        // Netz wieder da und die Ansicht „Kein Netz“ liegt: Zone3 laden.
        if cameBack && overlay != nil { retry() }
    }

    private func checkStart(force: Bool) {
        guard overlay == nil else { return }
        if !force && networkUp { return }
        probePage { [weak self] ok in if !ok { self?.showOverlay() } }
    }

    /// Steht eine Seite da? Antwortet die WebView 1,5 s nicht (hängende
    /// Navigation, Skript auf dieser Seite nicht erlaubt), gilt das als nein.
    private func probePage(_ done: @escaping (Bool) -> Void) {
        guard let webView = webView else { return }
        // Eine Seite gilt als da, wenn Vue etwas gezeichnet hat (#app hat Kinder)
        // oder eine Seite ohne #app Text zeigt (Wartung, offline.html). Die Ersatzseite
        // fehler.html zählt nicht: über ihr liegt die native Ansicht, das schadet nicht. Der Text
        // des Ladebilds steht außerhalb von #app und zählt nicht.
        let probe = "(function(){var a=document.getElementById('app');"
            + "if(a)return a.childElementCount>0?'ok':'leer';"
            + "return (document.body&&document.body.innerText.trim().length>0)?'ok':'leer';})()"
        var answered = false
        DispatchQueue.main.asyncAfter(deadline: .now() + 1.5) {
            if !answered { answered = true; done(false) }
        }
        webView.evaluateJavaScript(probe) { result, _ in
            if answered { return }
            answered = true
            done((result as? String) == "ok")
        }
    }

    /// Solange die Ansicht liegt: alle 2 s nachsehen. Steht doch eine Seite da
    /// (gespeicherter Stand kam später, langsames Netz), geht sie weg.
    private func watchOverlay() {
        DispatchQueue.main.asyncAfter(deadline: .now() + 2) { [weak self] in
            guard let self = self, self.overlay != nil else { return }
            self.probePage { [weak self] ok in
                guard let self = self else { return }
                if ok { self.removeOverlay() } else { self.watchOverlay() }
            }
        }
    }

    private func removeOverlay() {
        overlay?.removeFromSuperview()
        overlay = nil
        overlayText = nil
        overlayTitle = nil
        overlayKicker = nil
    }

    /// Ohne Netz „Kein Netz.“, mit Netz (Server antwortet nicht, Seite hängt)
    /// kein Rat zum Flugmodus.
    private func updateOverlayText() {
        overlayKicker?.text = networkUp ? "ZONE3" : "KEINE VERBINDUNG"
        overlayTitle?.text = networkUp ? "Zone3 lädt nicht." : "Kein Netz."
        overlayText?.text = networkUp
            ? "Zone3 antwortet gerade nicht. Versuch es gleich noch einmal."
            : "Zone3 lädt, sobald du wieder Netz hast. Schalte den Flugmodus aus oder such dir WLAN, dann geht es von selbst weiter."
    }

    private func showOverlay() {
        guard overlay == nil else { return }
        let ink = UIColor(red: 0.96, green: 0.945, blue: 0.918, alpha: 1)
        let grey = UIColor(red: 0.725, green: 0.714, blue: 0.776, alpha: 1)

        // Über die WebView, nicht in sie hinein: Capacitors view ist die WebView.
        let host: UIView = self.view.window ?? self.view
        let view = UIView(frame: host.bounds)
        view.autoresizingMask = [.flexibleWidth, .flexibleHeight]
        view.backgroundColor = UIColor(red: 0.043, green: 0.043, blue: 0.071, alpha: 1)

        let kicker = UILabel()
        kicker.text = "KEINE VERBINDUNG"
        kicker.font = .systemFont(ofSize: 13, weight: .black)
        kicker.textColor = UIColor(red: 0.604, green: 0.592, blue: 0.659, alpha: 1)

        let title = UILabel()
        title.font = .systemFont(ofSize: 34, weight: .black)
        title.numberOfLines = 0
        title.textAlignment = .center
        title.textColor = ink

        let text = UILabel()
        text.font = .systemFont(ofSize: 16)
        text.textColor = grey
        text.numberOfLines = 0
        text.textAlignment = .center

        let button = UIButton(type: .system)
        button.setTitle("Erneut versuchen", for: .normal)
        button.titleLabel?.font = .systemFont(ofSize: 16, weight: .black)
        button.setTitleColor(UIColor(red: 0.043, green: 0.043, blue: 0.071, alpha: 1), for: .normal)
        button.backgroundColor = UIColor(red: 1, green: 0.478, blue: 0.102, alpha: 1)
        button.layer.cornerRadius = 26
        button.addTarget(self, action: #selector(retryTapped), for: .touchUpInside)

        let stack = UIStackView(arrangedSubviews: [kicker, title, text, button])
        stack.axis = .vertical
        stack.alignment = .center
        stack.spacing = 12
        stack.setCustomSpacing(26, after: text)
        stack.translatesAutoresizingMaskIntoConstraints = false
        button.translatesAutoresizingMaskIntoConstraints = false
        view.addSubview(stack)
        NSLayoutConstraint.activate([
            stack.centerYAnchor.constraint(equalTo: view.centerYAnchor),
            stack.leadingAnchor.constraint(equalTo: view.leadingAnchor, constant: 28),
            stack.trailingAnchor.constraint(equalTo: view.trailingAnchor, constant: -28),
            button.heightAnchor.constraint(equalToConstant: 52),
            button.widthAnchor.constraint(equalTo: stack.widthAnchor),
        ])

        host.addSubview(view)
        overlay = view
        overlayTitle = title
        overlayKicker = kicker
        overlayText = text
        updateOverlayText()
        watchOverlay()
    }

    @objc private func retryTapped() { retry() }

    private func retry() {
        guard let webView = webView else { return }
        // Die Adresse, die gerade lädt (Universal Link, /tagesform), sonst Heute.
        let current = webView.url
        let target = (current?.host == "zone3.run" && current?.path != "/offline-start")
            ? current! : URL(string: "https://zone3.run/dashboard")!
        removeOverlay()
        webView.load(URLRequest(url: target))
        // Klappt es wieder nicht, liegt die Ansicht nach ein paar Sekunden erneut da.
        for delay in [3.0, 8.0] {
            DispatchQueue.main.asyncAfter(deadline: .now() + delay) { [weak self] in self?.checkStart(force: false) }
        }
        DispatchQueue.main.asyncAfter(deadline: .now() + 20) { [weak self] in self?.checkStart(force: true) }
    }

    deinit { pathMonitor.cancel() }
}
