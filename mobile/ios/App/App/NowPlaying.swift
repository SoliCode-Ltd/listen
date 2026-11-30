import UIKit
import MediaPlayer

/// The player on the lock screen and in Control Centre for a long sound the page plays (an
/// `<audio>` element in the web view).
///
/// The web view plays the sound, and keeps playing it with the app left and the phone locked
/// (the app's "audio" background mode), but the phone shows no player for it by itself: the
/// simulator's phone check saw the lock screen empty while the voice played on. So the app
/// shows the player, as the Android app does: the page says what plays (`mediaUpdate`,
/// `mediaStop`, mobile/BRIDGE.md) and the player's buttons go back to the page (`mediaAction`),
/// which plays, pauses or moves the sound and then says so again.
///
/// Everything here runs on the main thread.
final class NowPlaying {
    static let shared = NowPlaying()

    struct Track {
        var playing: Bool
        var title: String
        var subtitle: String
        /// Seconds.
        var position: Double
        /// Seconds; 0 when not known (no seek bar then).
        var duration: Double
    }

    /// Sends a button to the page: play, pause, forward, rewind, or seek with a position in seconds.
    var send: ((_ action: String, _ position: Double?) -> Void)?

    private(set) var track: Track?
    private var targets: [(command: MPRemoteCommand, target: Any)] = []

    /// Listen's logo, the player's picture.
    private lazy var artwork: MPMediaItemArtwork? = {
        guard let image = UIImage(named: "NowPlayingArtwork") else { return nil }
        return MPMediaItemArtwork(boundsSize: image.size) { _ in image }
    }()

    #if DEBUG
    /// The phone check switches this player off (-ListenNativePlayerOff) to see what the phone
    /// shows by itself for the page's sound.
    private let switchedOff = ProcessInfo.processInfo.arguments.contains("-ListenNativePlayerOff")
    #endif

    /// What the page plays now, and whether it plays.
    func update(_ track: Track) {
        #if DEBUG
        if switchedOff { return }
        #endif
        self.track = track
        wire()
        let knownLength = track.duration.isFinite && track.duration > 0
        var info: [String: Any] = [
            MPMediaItemPropertyTitle: track.title,
            MPMediaItemPropertyArtist: track.subtitle,
            MPNowPlayingInfoPropertyElapsedPlaybackTime: max(0, track.position.isFinite ? track.position : 0),
            MPNowPlayingInfoPropertyPlaybackRate: track.playing ? 1.0 : 0.0,
            MPNowPlayingInfoPropertyDefaultPlaybackRate: 1.0,
            MPNowPlayingInfoPropertyMediaType: MPNowPlayingInfoMediaType.audio.rawValue,
        ]
        if knownLength { info[MPMediaItemPropertyPlaybackDuration] = track.duration }
        if let artwork = artwork { info[MPMediaItemPropertyArtwork] = artwork }
        MPNowPlayingInfoCenter.default().nowPlayingInfo = info
        MPRemoteCommandCenter.shared().changePlaybackPositionCommand.isEnabled = knownLength
    }

    /// Nothing plays any more (the sound ended, or the page was left): the player goes away.
    func stop() {
        guard track != nil || !targets.isEmpty else { return }
        track = nil
        MPNowPlayingInfoCenter.default().nowPlayingInfo = nil
        for (command, target) in targets {
            command.removeTarget(target)
            command.isEnabled = false
        }
        targets.removeAll()
    }

    /// The player's buttons: play, pause, the headphones' button, 10 seconds back and forward,
    /// and the seek bar. There is no previous or next: the page plays one sound at a time.
    private func wire() {
        guard targets.isEmpty else { return }
        let commands = MPRemoteCommandCenter.shared()
        add(commands.playCommand) { [weak self] _ in self?.press("play") ?? .commandFailed }
        add(commands.pauseCommand) { [weak self] _ in self?.press("pause") ?? .commandFailed }
        add(commands.togglePlayPauseCommand) { [weak self] _ in
            self?.press(self?.track?.playing == true ? "pause" : "play") ?? .commandFailed
        }
        commands.skipForwardCommand.preferredIntervals = [10]
        add(commands.skipForwardCommand) { [weak self] _ in self?.press("forward") ?? .commandFailed }
        commands.skipBackwardCommand.preferredIntervals = [10]
        add(commands.skipBackwardCommand) { [weak self] _ in self?.press("rewind") ?? .commandFailed }
        add(commands.changePlaybackPositionCommand) { [weak self] event in
            guard let event = event as? MPChangePlaybackPositionCommandEvent else { return .commandFailed }
            return self?.press("seek", event.positionTime) ?? .commandFailed
        }
        commands.nextTrackCommand.isEnabled = false
        commands.previousTrackCommand.isEnabled = false
    }

    private func add(_ command: MPRemoteCommand, _ handler: @escaping (MPRemoteCommandEvent) -> MPRemoteCommandHandlerStatus) {
        command.isEnabled = true
        targets.append((command: command, target: command.addTarget(handler: handler)))
    }

    private func press(_ action: String, _ position: Double? = nil) -> MPRemoteCommandHandlerStatus {
        guard track != nil, let send = send else { return .noActionableNowPlayingItem }
        send(action, position)
        return .success
    }
}
