import Capacitor
import CoreBluetooth
import Foundation
import UIKit

/// Bluetooth für Zone3 Ride in der App (seit 24.12.2026).
///
/// Safari und WKWebView kennen kein Web Bluetooth. Dieses Plugin ist darum
/// nur eine dünne Brücke zu CoreBluetooth, in derselben Form wie
/// `navigator.bluetooth`: Gerät wählen, verbinden, Werte lesen, schreiben,
/// Benachrichtigungen. Was die Bytes bedeuten (FTMS, Heart Rate, Cycling
/// Power), entscheidet die Seite (`resources/js/ride/ftms.js`) — so gibt es
/// die Übersetzung nur einmal, für Browser und App.
///
/// - `requestDevice({ services, title })` sucht Geräte mit einem der
///   Dienste und zeigt eine eigene Auswahl (wie die Geräteauswahl in Chrome).
///   Abbrechen → Fehler mit Code `cancelled`.
/// - `connect({ id })` verbindet und sucht alle Dienste und Merkmale.
/// - `startNotifications`, `read`, `write` (immer mit Antwort) über
///   `{ id, service, characteristic, value }`, Werte als Hex-Text.
/// - Ereignisse: `notification` `{ id, service, characteristic, value }`,
///   `disconnected` `{ id }`.
/// - `keepAwake({ on })` hält den Bildschirm während der Fahrt an.
///
/// UUIDs kommen als kurzer Hex-Text (`1826`) oder als volle UUID.
@objc(RideBluetoothPlugin)
public class RideBluetoothPlugin: CAPPlugin, CAPBridgedPlugin, CBCentralManagerDelegate, CBPeripheralDelegate {
    public let identifier = "RideBluetoothPlugin"
    public let jsName = "RideBluetooth"
    public let pluginMethods: [CAPPluginMethod] = [
        CAPPluginMethod(name: "requestDevice", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "connect", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "disconnect", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "startNotifications", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "read", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "write", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "keepAwake", returnType: CAPPluginReturnPromise),
    ]

    /// Wie lange `connect` auf das Gerät wartet.
    private static let connectTimeout: TimeInterval = 15
    /// Wie lange ein einzelnes Lesen, Schreiben oder Einschalten dauern darf.
    private static let callTimeout: TimeInterval = 8

    private let queue = DispatchQueue(label: "run.zone3.ride-bluetooth")
    private var central: CBCentralManager?
    private var whenPoweredOn: [(CBManagerState) -> Void] = []

    private var peripherals: [UUID: CBPeripheral] = [:]
    /// Verbindungen, die die Seite selbst getrennt hat: kein `disconnected`.
    private var closing: Set<UUID> = []

    private var pendingConnect: [UUID: CAPPluginCall] = [:]
    /// Wie viele Dienste beim Verbinden noch ihre Merkmale suchen.
    private var discovering: [UUID: Int] = [:]
    /// Lesen, Schreiben, Einschalten je Gerät und Merkmal.
    private var pendingRead: [String: CAPPluginCall] = [:]
    private var pendingWrite: [String: CAPPluginCall] = [:]
    private var pendingNotify: [String: CAPPluginCall] = [:]

    // Auswahl
    private var picker: DevicePickerController?
    private var pickerCall: CAPPluginCall?
    private var pickerServices: [CBUUID] = []

    // MARK: - Aufrufe aus der Seite

    @objc func requestDevice(_ call: CAPPluginCall) {
        let services = (call.getArray("services", String.self) ?? []).compactMap(Self.uuid)
        let title = call.getString("title") ?? "Gerät wählen"
        guard !services.isEmpty else {
            call.reject("Keine Dienste angegeben.", "invalid")
            return
        }

        queue.async {
            if let open = self.pickerCall {
                open.reject("Eine neue Auswahl wurde geöffnet.", "cancelled")
            }
            self.pickerCall = call
            self.pickerServices = services

            self.ready { state in
                guard state == .poweredOn else {
                    self.pickerCall = nil
                    call.reject(Self.stateMessage(state), Self.stateCode(state))
                    return
                }

                DispatchQueue.main.async { self.showPicker(title: title) }
                // Schon verbundene Geräte (z. B. von einer anderen App gehalten)
                // tauchen in keiner Suche auf: gleich mit anbieten.
                for p in self.central?.retrieveConnectedPeripherals(withServices: services) ?? [] {
                    self.found(p, rssi: nil)
                }
                self.central?.scanForPeripherals(withServices: services, options: [CBCentralManagerScanOptionAllowDuplicatesKey: false])
            }
        }
    }

    @objc func connect(_ call: CAPPluginCall) {
        guard let id = call.getString("id").flatMap(UUID.init(uuidString:)) else {
            call.reject("Unbekanntes Gerät.", "invalid")
            return
        }

        queue.async {
            self.ready { state in
                guard state == .poweredOn else {
                    call.reject(Self.stateMessage(state), Self.stateCode(state))
                    return
                }
                guard let p = self.peripherals[id] ?? self.central?.retrievePeripherals(withIdentifiers: [id]).first else {
                    call.reject("Das Gerät ist nicht mehr da.", "not_found")
                    return
                }
                self.peripherals[id] = p
                p.delegate = self
                self.closing.remove(id)
                self.pendingConnect[id]?.reject("Neuer Verbindungsversuch.", "failed")
                self.pendingConnect[id] = call

                if p.state == .connected {
                    self.discover(p)
                } else {
                    self.central?.connect(p, options: nil)
                }

                self.queue.asyncAfter(deadline: .now() + Self.connectTimeout) {
                    guard let open = self.pendingConnect[id], open === call else { return }
                    self.pendingConnect[id] = nil
                    self.central?.cancelPeripheralConnection(p)
                    call.reject("Das Gerät antwortet nicht.", "timeout")
                }
            }
        }
    }

    @objc func disconnect(_ call: CAPPluginCall) {
        let id = call.getString("id").flatMap(UUID.init(uuidString:))
        queue.async {
            let targets = id.map { [$0] } ?? Array(self.peripherals.keys)
            for key in targets {
                guard let p = self.peripherals[key] else { continue }
                self.closing.insert(key)
                self.central?.cancelPeripheralConnection(p)
            }
            call.resolve()
        }
    }

    @objc func startNotifications(_ call: CAPPluginCall) {
        queue.async {
            guard let (p, c) = self.characteristic(call) else { return }
            let key = Self.key(p, c)
            self.pendingNotify[key]?.reject("Neuer Aufruf.", "failed")
            self.pendingNotify[key] = call
            p.setNotifyValue(true, for: c)
            self.expire(call, in: \.pendingNotify, key: key)
        }
    }

    @objc func read(_ call: CAPPluginCall) {
        queue.async {
            guard let (p, c) = self.characteristic(call) else { return }
            let key = Self.key(p, c)
            self.pendingRead[key]?.reject("Neuer Aufruf.", "failed")
            self.pendingRead[key] = call
            p.readValue(for: c)
            self.expire(call, in: \.pendingRead, key: key)
        }
    }

    @objc func write(_ call: CAPPluginCall) {
        guard let data = call.getString("value").flatMap(Self.bytes) else {
            call.reject("Kein Wert.", "invalid")
            return
        }
        queue.async {
            guard let (p, c) = self.characteristic(call) else { return }
            let key = Self.key(p, c)
            self.pendingWrite[key]?.reject("Neuer Aufruf.", "failed")
            self.pendingWrite[key] = call
            p.writeValue(data, for: c, type: .withResponse)
            self.expire(call, in: \.pendingWrite, key: key)
        }
    }

    @objc func keepAwake(_ call: CAPPluginCall) {
        let on = call.getBool("on") ?? false
        DispatchQueue.main.async {
            UIApplication.shared.isIdleTimerDisabled = on
            call.resolve()
        }
    }

    // MARK: - Hilfen

    /// Läuft `then`, sobald Bluetooth einen festen Zustand hat. Legt den
    /// Manager erst beim ersten Aufruf an, denn damit fragt iOS nach der
    /// Erlaubnis — nicht schon beim Start der App.
    private func ready(_ then: @escaping (CBManagerState) -> Void) {
        if central == nil {
            whenPoweredOn.append(then)
            central = CBCentralManager(delegate: self, queue: queue)
            return
        }
        let state = central!.state
        if state == .unknown || state == .resetting {
            whenPoweredOn.append(then)
        } else {
            then(state)
        }
    }

    private func characteristic(_ call: CAPPluginCall) -> (CBPeripheral, CBCharacteristic)? {
        guard let id = call.getString("id").flatMap(UUID.init(uuidString:)),
              let p = peripherals[id], p.state == .connected else {
            call.reject("Das Gerät ist nicht verbunden.", "not_connected")
            return nil
        }
        guard let service = call.getString("service").flatMap(Self.uuid),
              let wanted = call.getString("characteristic").flatMap(Self.uuid),
              let s = p.services?.first(where: { $0.uuid == service }) else {
            call.reject("Den Dienst hat das Gerät nicht.", "not_found")
            return nil
        }
        guard let c = s.characteristics?.first(where: { $0.uuid == wanted }) else {
            call.reject("Das Merkmal hat das Gerät nicht.", "not_found")
            return nil
        }
        return (p, c)
    }

    private func expire(_ call: CAPPluginCall, in path: ReferenceWritableKeyPath<RideBluetoothPlugin, [String: CAPPluginCall]>, key: String) {
        queue.asyncAfter(deadline: .now() + Self.callTimeout) {
            guard let open = self[keyPath: path][key], open === call else { return }
            self[keyPath: path][key] = nil
            call.reject("Das Gerät antwortet nicht.", "timeout")
        }
    }

    private func discover(_ p: CBPeripheral) {
        p.discoverServices(nil)
    }

    private func finishConnect(_ p: CBPeripheral) {
        guard let call = pendingConnect.removeValue(forKey: p.identifier) else { return }
        call.resolve([
            "id": p.identifier.uuidString,
            "name": p.name ?? "",
            "services": (p.services ?? []).map { $0.uuid.uuidString },
        ])
    }

    /// Alles Offene eines Geräts abbrechen, wenn die Verbindung fällt.
    private func failPending(_ p: CBPeripheral, _ message: String) {
        let prefix = p.identifier.uuidString + "|"
        for path in [\RideBluetoothPlugin.pendingRead, \.pendingWrite, \.pendingNotify] {
            for (key, call) in self[keyPath: path] where key.hasPrefix(prefix) {
                call.reject(message, "not_connected")
                self[keyPath: path][key] = nil
            }
        }
        discovering[p.identifier] = nil
        if let call = pendingConnect.removeValue(forKey: p.identifier) {
            call.reject(message, "failed")
        }
    }

    private static func key(_ p: CBPeripheral, _ c: CBCharacteristic) -> String {
        "\(p.identifier.uuidString)|\(c.service?.uuid.uuidString ?? "")|\(c.uuid.uuidString)"
    }

    static func uuid(_ text: String) -> CBUUID? {
        let clean = text.trimmingCharacters(in: .whitespaces).uppercased()
        guard !clean.isEmpty else { return nil }
        let short = clean.hasPrefix("0X") ? String(clean.dropFirst(2)) : clean
        if short.count == 4 || short.count == 8 {
            guard short.allSatisfy(\.isHexDigit) else { return nil }
            return CBUUID(string: short)
        }
        guard UUID(uuidString: clean) != nil else { return nil }
        return CBUUID(string: clean)
    }

    static func hex(_ data: Data?) -> String {
        (data ?? Data()).map { String(format: "%02x", $0) }.joined()
    }

    static func bytes(_ hex: String) -> Data? {
        let chars = Array(hex)
        guard chars.count % 2 == 0, chars.count <= 1024 else { return nil }
        var out = Data(capacity: chars.count / 2)
        var i = 0
        while i < chars.count {
            guard let b = UInt8(String(chars[i...i + 1]), radix: 16) else { return nil }
            out.append(b)
            i += 2
        }
        return out
    }

    private static func stateCode(_ state: CBManagerState) -> String {
        switch state {
        case .unauthorized: return "unauthorized"
        case .poweredOff: return "off"
        case .unsupported: return "unsupported"
        default: return "unavailable"
        }
    }

    private static func stateMessage(_ state: CBManagerState) -> String {
        switch state {
        case .unauthorized: return "Zone3 darf Bluetooth nicht benutzen. Erlaube es in den Einstellungen unter Zone3."
        case .poweredOff: return "Bluetooth ist aus. Schalte es im Kontrollzentrum ein."
        case .unsupported: return "Dieses Gerät kann kein Bluetooth LE."
        default: return "Bluetooth ist gerade nicht bereit."
        }
    }

    // MARK: - Auswahl

    private func showPicker(title: String) {
        guard let host = bridge?.viewController else {
            queue.async { self.closePicker(rejectWith: "Keine Ansicht.", code: "failed") }
            return
        }
        let controller = DevicePickerController(title: title)
        controller.onPick = { [weak self] id in
            self?.queue.async { self?.picked(id) }
        }
        controller.onCancel = { [weak self] in
            self?.queue.async { self?.closePicker(rejectWith: "Abgebrochen.", code: "cancelled") }
        }
        let nav = UINavigationController(rootViewController: controller)
        nav.modalPresentationStyle = .formSheet
        if let sheet = nav.sheetPresentationController {
            sheet.detents = [.medium(), .large()]
            sheet.prefersGrabberVisible = true
        }
        nav.presentationController?.delegate = controller
        picker = controller
        host.present(nav, animated: true)
    }

    private func found(_ p: CBPeripheral, rssi: NSNumber?) {
        guard pickerCall != nil else { return }
        peripherals[p.identifier] = p
        let entry = DevicePickerController.Entry(id: p.identifier, name: p.name ?? "", rssi: rssi?.intValue)
        DispatchQueue.main.async { self.picker?.add(entry) }
    }

    private func picked(_ id: UUID) {
        central?.stopScan()
        guard let call = pickerCall else { return }
        pickerCall = nil
        let name = peripherals[id]?.name ?? ""
        DispatchQueue.main.async {
            self.picker?.navigationController?.dismiss(animated: true)
            self.picker = nil
        }
        call.resolve(["id": id.uuidString, "name": name])
    }

    private func closePicker(rejectWith message: String, code: String) {
        central?.stopScan()
        let call = pickerCall
        pickerCall = nil
        DispatchQueue.main.async {
            self.picker?.navigationController?.dismiss(animated: true)
            self.picker = nil
        }
        call?.reject(message, code)
    }

    // MARK: - CBCentralManagerDelegate

    public func centralManagerDidUpdateState(_ central: CBCentralManager) {
        let state = central.state
        if state == .unknown || state == .resetting { return }
        let waiting = whenPoweredOn
        whenPoweredOn = []
        waiting.forEach { $0(state) }

        if state != .poweredOn {
            if pickerCall != nil {
                closePicker(rejectWith: Self.stateMessage(state), code: Self.stateCode(state))
            }
            for p in peripherals.values where p.state != .disconnected || pendingConnect[p.identifier] != nil {
                failPending(p, Self.stateMessage(state))
            }
        }
    }

    public func centralManager(_ central: CBCentralManager, didDiscover peripheral: CBPeripheral, advertisementData: [String: Any], rssi RSSI: NSNumber) {
        found(peripheral, rssi: RSSI)
    }

    public func centralManager(_ central: CBCentralManager, didConnect peripheral: CBPeripheral) {
        peripheral.delegate = self
        discover(peripheral)
    }

    public func centralManager(_ central: CBCentralManager, didFailToConnect peripheral: CBPeripheral, error: Error?) {
        failPending(peripheral, error?.localizedDescription ?? "Verbinden fehlgeschlagen.")
    }

    public func centralManager(_ central: CBCentralManager, didDisconnectPeripheral peripheral: CBPeripheral, error: Error?) {
        let id = peripheral.identifier
        failPending(peripheral, "Die Verbindung ist abgerissen.")
        if closing.remove(id) != nil { return }
        notifyListeners("disconnected", data: ["id": id.uuidString])
    }

    // MARK: - CBPeripheralDelegate

    public func peripheral(_ peripheral: CBPeripheral, didDiscoverServices error: Error?) {
        let services = peripheral.services ?? []
        if let error = error {
            failPending(peripheral, error.localizedDescription)
            return
        }
        if services.isEmpty {
            finishConnect(peripheral)
            return
        }
        discovering[peripheral.identifier] = services.count
        for s in services {
            peripheral.discoverCharacteristics(nil, for: s)
        }
    }

    public func peripheral(_ peripheral: CBPeripheral, didDiscoverCharacteristicsFor service: CBService, error: Error?) {
        let left = (discovering[peripheral.identifier] ?? 1) - 1
        discovering[peripheral.identifier] = left
        if left <= 0 {
            discovering[peripheral.identifier] = nil
            finishConnect(peripheral)
        }
    }

    public func peripheral(_ peripheral: CBPeripheral, didUpdateValueFor characteristic: CBCharacteristic, error: Error?) {
        let key = Self.key(peripheral, characteristic)
        if let call = pendingRead.removeValue(forKey: key) {
            if let error = error {
                call.reject(error.localizedDescription, "failed")
            } else {
                call.resolve(["value": Self.hex(characteristic.value)])
            }
            return
        }
        guard error == nil else { return }
        notifyListeners("notification", data: [
            "id": peripheral.identifier.uuidString,
            "service": characteristic.service?.uuid.uuidString ?? "",
            "characteristic": characteristic.uuid.uuidString,
            "value": Self.hex(characteristic.value),
        ])
    }

    public func peripheral(_ peripheral: CBPeripheral, didWriteValueFor characteristic: CBCharacteristic, error: Error?) {
        guard let call = pendingWrite.removeValue(forKey: Self.key(peripheral, characteristic)) else { return }
        if let error = error {
            call.reject(error.localizedDescription, "failed")
        } else {
            call.resolve()
        }
    }

    public func peripheral(_ peripheral: CBPeripheral, didUpdateNotificationStateFor characteristic: CBCharacteristic, error: Error?) {
        guard let call = pendingNotify.removeValue(forKey: Self.key(peripheral, characteristic)) else { return }
        if let error = error {
            call.reject(error.localizedDescription, "failed")
        } else {
            call.resolve()
        }
    }
}

/// Die Geräteauswahl: eine Liste, die sich füllt, während gesucht wird.
final class DevicePickerController: UITableViewController, UIAdaptivePresentationControllerDelegate {
    struct Entry {
        let id: UUID
        let name: String
        let rssi: Int?
    }

    var onPick: ((UUID) -> Void)?
    var onCancel: (() -> Void)?

    private var entries: [Entry] = []
    private var finished = false

    init(title: String) {
        super.init(style: .insetGrouped)
        self.title = title
    }

    required init?(coder: NSCoder) {
        fatalError("init(coder:) has not been implemented")
    }

    override func viewDidLoad() {
        super.viewDidLoad()
        navigationItem.leftBarButtonItem = UIBarButtonItem(title: "Abbrechen", style: .plain, target: self, action: #selector(cancel))
        tableView.register(UITableViewCell.self, forCellReuseIdentifier: "device")
    }

    func add(_ entry: Entry) {
        if let index = entries.firstIndex(where: { $0.id == entry.id }) {
            if entry.name.isEmpty && !entries[index].name.isEmpty { return }
            entries[index] = entry
        } else {
            entries.append(entry)
        }
        tableView.reloadData()
    }

    @objc private func cancel() {
        guard !finished else { return }
        finished = true
        onCancel?()
    }

    func presentationControllerDidDismiss(_ presentationController: UIPresentationController) {
        cancel()
    }

    override func tableView(_ tableView: UITableView, numberOfRowsInSection section: Int) -> Int {
        max(entries.count, 1)
    }

    override func tableView(_ tableView: UITableView, titleForFooterInSection section: Int) -> String? {
        "Der Trainer bzw. Gurt muss an sein und darf mit keiner anderen App verbunden sein."
    }

    override func tableView(_ tableView: UITableView, cellForRowAt indexPath: IndexPath) -> UITableViewCell {
        let cell = tableView.dequeueReusableCell(withIdentifier: "device", for: indexPath)
        var content = cell.defaultContentConfiguration()
        if entries.isEmpty {
            content.text = "Suche Geräte …"
            content.textProperties.color = .secondaryLabel
            cell.selectionStyle = .none
            let spinner = UIActivityIndicatorView(style: .medium)
            spinner.startAnimating()
            cell.accessoryView = spinner
        } else {
            let entry = entries[indexPath.row]
            content.text = entry.name.isEmpty ? "Unbenanntes Gerät" : entry.name
            if let rssi = entry.rssi {
                content.secondaryText = rssi > -60 ? "ganz nah" : (rssi > -80 ? "in der Nähe" : "weiter weg")
            }
            cell.selectionStyle = .default
            cell.accessoryView = nil
        }
        cell.contentConfiguration = content
        return cell
    }

    override func tableView(_ tableView: UITableView, didSelectRowAt indexPath: IndexPath) {
        tableView.deselectRow(at: indexPath, animated: true)
        guard !entries.isEmpty, !finished else { return }
        finished = true
        onPick?(entries[indexPath.row].id)
    }
}
