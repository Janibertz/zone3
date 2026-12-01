import AVFoundation
import Capacitor
import Foundation

/// Töne fürs geführte Krafttraining in der App (seit 01.12.2026).
///
/// Web Audio im WKWebView reicht dafür nicht: Jan hörte am iPhone keinen Ton,
/// und laufende Musik stoppte beim Start. Hier spielt die App die Töne selbst
/// über eine eigene Audio-Session:
///
/// - `.playback` → der Stummschalter schaltet die Töne nicht stumm,
/// - `.duckOthers` → Musik läuft weiter und wird nur für den Ton leiser,
/// - danach `setActive(false, .notifyOthersOnDeactivation)` → die Musik kommt
///   wieder auf volle Lautstärke.
///
/// Die Seite bestimmt die Töne (`tones`: Frequenz, Beginn, Länge, Lautstärke,
/// Sekunden bzw. 0–1, dieselbe Liste wie im Browser in `useWorkoutSounds.js`);
/// hier werden sie nur als Sinus gerendert. Keine Audiodateien im Bundle.
@objc(WorkoutSoundsPlugin)
public class WorkoutSoundsPlugin: CAPPlugin, CAPBridgedPlugin {
    public let identifier = "WorkoutSoundsPlugin"
    public let jsName = "WorkoutSounds"
    public let pluginMethods: [CAPPluginMethod] = [
        CAPPluginMethod(name: "play", returnType: CAPPluginReturnPromise),
    ]

    private struct Tone {
        let freq: Double
        let start: Double
        let length: Double
        let gain: Double
    }

    private let queue = DispatchQueue(label: "run.zone3.workout-sounds")
    private let engine = AVAudioEngine()
    private let player = AVAudioPlayerNode()
    private let format = AVAudioFormat(standardFormatWithSampleRate: 44_100, channels: 1)!
    private var wired = false
    private var pendingRelease: DispatchWorkItem?

    @objc func play(_ call: CAPPluginCall) {
        let raw = (call.options["tones"] as? [Any]) ?? []
        let tones: [Tone] = raw.compactMap { item -> Tone? in
            guard let t = item as? [String: Any],
                  let freq = (t["freq"] as? NSNumber)?.doubleValue,
                  let length = (t["length"] as? NSNumber)?.doubleValue else { return nil }
            let start = (t["start"] as? NSNumber)?.doubleValue ?? 0
            let gain = (t["gain"] as? NSNumber)?.doubleValue ?? 0.32
            return Tone(
                freq: min(max(freq, 50), 5_000),
                start: min(max(start, 0), 3),
                length: min(max(length, 0.02), 2),
                gain: min(max(gain, 0), 1)
            )
        }
        guard !tones.isEmpty else {
            call.resolve()
            return
        }

        queue.async {
            do {
                let buffer = self.render(tones)
                self.pendingRelease?.cancel()
                try self.activate()
                self.player.scheduleBuffer(buffer, at: nil, options: .interrupts, completionHandler: nil)
                if !self.player.isPlaying { self.player.play() }

                // Session nach dem Ton freigeben, damit die Musik wieder laut wird.
                let seconds = Double(buffer.frameLength) / self.format.sampleRate + 0.35
                let work = DispatchWorkItem { [weak self] in self?.deactivate() }
                self.pendingRelease = work
                self.queue.asyncAfter(deadline: .now() + seconds, execute: work)
                call.resolve()
            } catch {
                call.reject("Ton nicht abspielbar: \(error.localizedDescription)")
            }
        }
    }

    private func activate() throws {
        let session = AVAudioSession.sharedInstance()
        try session.setCategory(.playback, mode: .default, options: [.duckOthers])
        try session.setActive(true)
        if !wired {
            engine.attach(player)
            engine.connect(player, to: engine.mainMixerNode, format: format)
            wired = true
        }
        // Nach einem Routenwechsel (Kopfhörer) steht die Engine still.
        if !engine.isRunning {
            engine.prepare()
            try engine.start()
        }
    }

    private func deactivate() {
        player.stop()
        engine.pause()
        try? AVAudioSession.sharedInstance().setActive(false, options: .notifyOthersOnDeactivation)
    }

    /// Sinustöne mit weichem Ein- und Ausklang (kein Knacken), wie im Browser.
    private func render(_ tones: [Tone]) -> AVAudioPCMBuffer {
        let rate = format.sampleRate
        let total = (tones.map { $0.start + $0.length }.max() ?? 0) + 0.05
        let frames = AVAudioFrameCount(total * rate)
        let buffer = AVAudioPCMBuffer(pcmFormat: format, frameCapacity: frames)!
        buffer.frameLength = frames
        let out = buffer.floatChannelData![0]
        for i in 0..<Int(frames) { out[i] = 0 }

        let attack = 0.015
        let floor = 0.0001
        for tone in tones {
            let first = Int(tone.start * rate)
            let count = Int(tone.length * rate)
            for n in 0..<count where first + n < Int(frames) {
                let t = Double(n) / rate
                let env: Double
                if t < attack {
                    env = tone.gain * t / attack
                } else {
                    let p = (t - attack) / max(tone.length - attack, 0.001)
                    env = tone.gain * pow(floor / max(tone.gain, floor), p)
                }
                out[first + n] += Float(sin(2 * Double.pi * tone.freq * t) * env)
            }
        }
        return buffer
    }
}
