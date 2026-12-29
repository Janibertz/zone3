import Capacitor
import Network
import WebKit

/// Die Bridge der App mit den eigenen Plugins, die nicht aus npm kommen.
/// Plugins im App-Target findet Capacitor nicht von selbst; sie werden hier
/// angemeldet.
class ZoneBridgeViewController: CAPBridgeViewController {
    private let pathMonitor = NWPathMonitor()
    private var networkUp = true
    private var fallbackShown = false

    override open func capacitorDidLoad() {
        bridge?.registerPluginInstance(WatchWorkoutsPlugin())
        bridge?.registerPluginInstance(AppleSignInPlugin())
        bridge?.registerPluginInstance(ZoneWidgetPlugin())
        bridge?.registerPluginInstance(StoreReviewPlugin())
        bridge?.registerPluginInstance(WorkoutSoundsPlugin())
        bridge?.registerPluginInstance(RideBluetoothPlugin())

        pathMonitor.pathUpdateHandler = { [weak self] path in
            DispatchQueue.main.async { self?.networkUp = path.status == .satisfied }
        }
        pathMonitor.start(queue: DispatchQueue(label: "run.zone3.netz"))

        // Start ohne Netz (Jan, 29.12.2026: im Flugmodus blieb die App schwarz).
        // Ohne Netz nach 5 s, sonst nach 20 s: steht dann noch keine Seite da,
        // zeigt die App die Seite „Kein Netz“ statt Schwarz.
        DispatchQueue.main.asyncAfter(deadline: .now() + 5) { [weak self] in self?.checkStart(force: false) }
        DispatchQueue.main.asyncAfter(deadline: .now() + 20) { [weak self] in self?.checkStart(force: true) }
    }

    private func checkStart(force: Bool) {
        guard !fallbackShown, let webView = webView else { return }
        if !force && networkUp { return }
        let probe = "(function(){var a=document.getElementById('app');"
            + "return (location.protocol==='capacitor:'||document.querySelector('[data-zone3-offline]')"
            + "||(a&&a.childElementCount>0)||(document.body&&document.body.innerText.trim().length>0))?'ok':'leer';})()"
        webView.evaluateJavaScript(probe) { [weak self] result, _ in
            guard let self = self, (result as? String) != "ok" else { return }
            self.showOfflinePage()
        }
    }

    private func showOfflinePage() {
        guard let webView = webView,
              let file = Bundle.main.url(forResource: "fehler", withExtension: "html", subdirectory: "public"),
              let html = try? String(contentsOf: file, encoding: .utf8) else { return }
        fallbackShown = true
        webView.stopLoading()
        // Mit zone3.run als Herkunft: liegt in den App-Bound Domains, und
        // „Erneut versuchen“ ist eine gewöhnliche Navigation dorthin.
        webView.loadHTMLString(html, baseURL: URL(string: "https://zone3.run/offline-start"))
    }

    deinit { pathMonitor.cancel() }
}
