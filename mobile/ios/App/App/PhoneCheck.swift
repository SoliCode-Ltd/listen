#if DEBUG
import UIKit
import WebKit
import UserNotifications

/// Debug builds only: the steps the build machine's phone check asks for (ci/phone-check.sh and
/// AppUITests), given as launch arguments. A released app has none of this: the archive step
/// of the build fails if any of it is found in the release build.
///
///   -ListenCheckScript <js>          runs once on the first page that finishes (the page named
///                                    by -ListenOpenPath, when there is one)
///   -ListenCheckNotification <url>   asks to send notifications, then sends one with that address
///
/// It also writes what the page's sound is doing whenever the app leaves or comes back to the
/// screen, to the debug record (ShellViewController.note), which the build machine reads.
enum PhoneCheck {
    private static var started = false
    private static var observers: [NSObjectProtocol] = []

    /// A launch argument's value as given. Not through UserDefaults: it reads a value that starts
    /// with "(" as a list, so a script would never arrive (seen on the first run of the check).
    private static func argument(_ name: String) -> String? {
        let arguments = ProcessInfo.processInfo.arguments
        guard let index = arguments.firstIndex(of: "-" + name), index + 1 < arguments.count else { return nil }
        return arguments[index + 1]
    }

    static func pageFinished(_ shell: ShellViewController) {
        guard !started, let webView = shell.webView else { return }
        let defaults = UserDefaults.standard
        if let wanted = defaults.string(forKey: "ListenOpenPath"), webView.url?.path != wanted { return }
        started = true

        let center = NotificationCenter.default
        observers.append(center.addObserver(forName: UIApplication.willResignActiveNotification, object: nil, queue: .main) { [weak shell] _ in
            if let shell = shell { report(shell, "leaving") }
        })
        observers.append(center.addObserver(forName: UIApplication.didBecomeActiveNotification, object: nil, queue: .main) { [weak shell] _ in
            if let shell = shell { report(shell, "back") }
        })

        if let script = argument("ListenCheckScript") {
            webView.evaluateJavaScript(script) { [weak shell] _, error in
                ShellViewController.note("check script " + (error.map { "failed: \($0.localizedDescription)" } ?? "ran"))
                guard let shell = shell else { return }
                if error == nil { shell.view.accessibilityIdentifier = "listen-check-script-ran" }
                if script.contains("data-check") { watchAudio(shell, tries: 0) }
            }
        }
        if let address = argument("ListenCheckNotification") {
            let notifications = UNUserNotificationCenter.current()
            notifications.requestAuthorization(options: [.alert, .sound]) { granted, _ in
                ShellViewController.note("check notifications allowed: \(granted)")
                guard granted else { return }
                let content = UNMutableNotificationContent()
                content.title = "Your voice is ready"
                content.body = "Tap to open it in Listen."
                content.userInfo = ["url": address]
                let trigger = UNTimeIntervalNotificationTrigger(timeInterval: 6, repeats: false)
                notifications.add(UNNotificationRequest(identifier: "listen-check", content: content, trigger: trigger)) { error in
                    ShellViewController.note("check notification " + (error.map { "failed: \($0.localizedDescription)" } ?? "in 6 s"))
                }
            }
        }
    }

    /// Waits until the check's sound really plays (more than two seconds in), then says so where
    /// the UI test can see it (the screen's accessibility identifier) and in the record.
    private static func watchAudio(_ shell: ShellViewController, tries: Int) {
        guard tries < 150 else {
            ShellViewController.note("check audio never played")
            return
        }
        let script = "(function(){var a=document.querySelector('audio[data-check]');return !!(a&&a.currentTime>2&&!a.paused);})()"
        shell.webView?.evaluateJavaScript(script) { [weak shell] result, _ in
            guard let shell = shell else { return }
            if (result as? Bool) == true {
                ShellViewController.note("check audio playing")
                shell.view.accessibilityIdentifier = "listen-check-playing"
            } else {
                DispatchQueue.main.asyncAfter(deadline: .now() + 1) { watchAudio(shell, tries: tries + 1) }
            }
        }
    }

    /// The check's own sound (the audio element marked data-check): where it is and whether it plays.
    private static func report(_ shell: ShellViewController, _ moment: String) {
        let script = "(function(){var a=document.querySelector('audio[data-check]');"
            + "return a?JSON.stringify({t:Math.round(a.currentTime*10)/10,paused:a.paused,d:Math.round(a.duration||0)}):'none';})()"
        shell.webView?.evaluateJavaScript(script) { result, _ in
            ShellViewController.note("check audio \(moment) \(result as? String ?? "-")")
        }
    }
}
#endif
