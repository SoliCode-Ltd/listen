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

        if let script = defaults.string(forKey: "ListenCheckScript") {
            webView.evaluateJavaScript(script) { _, error in
                ShellViewController.note("check script " + (error.map { "failed: \($0.localizedDescription)" } ?? "ran"))
            }
        }
        if let address = defaults.string(forKey: "ListenCheckNotification") {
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
