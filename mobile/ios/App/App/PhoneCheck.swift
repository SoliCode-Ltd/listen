#if DEBUG
import UIKit
import WebKit
import UserNotifications

/// Debug builds only: the steps the build machine's phone check asks for (ci/phone-check.sh and
/// AppUITests), given as launch arguments. A released app has none of this: the archive step
/// of the build fails if any of it is found in the release build.
///
///   -ListenCheck <step>              runs that step once on the first page that finishes (the page
///                                    named by -ListenOpenPath, when there is one): play, studio,
///                                    now, save or share (see `steps`)
///   -ListenCheckNotification <url>   asks to send notifications, then sends one with that address
///
/// Steps are named, not given as scripts: on the second run of the check, every script given as
/// a launch argument failed as a JavaScript exception, while the same kind of script written
/// here ran. The scripts are therefore here.
///
/// It also writes what the page's sound is doing whenever the app leaves or comes back to the
/// screen, to the debug record (ShellViewController.note), which the build machine reads.
enum PhoneCheck {
    private static var started = false
    private static var observers: [NSObjectProtocol] = []

    /// "play": a long voice of the voices page in an audio element in the page, with a title, as the
    /// studio has a made voice; a "Start the check voice" button on the page plays it, so a person's
    /// tap starts it, as in the studio (the phone treats sound a person started differently).
    /// "save" and "share": the app is asked to save or share a voice, as the page's own buttons ask it.
    private static let play: String = "var a=document.createElement('audio');a.src='/audio/long-form/long-en-clockmaker.mp3';"
        + "a.setAttribute('data-check','1');a.setAttribute('title','The Clockmaker');a.preload='auto';document.body.appendChild(a);"
        + "var b=document.createElement('button');b.type='button';b.textContent='Start the check voice';b.setAttribute('aria-label','Start the check voice');"
        + "b.style.cssText='position:fixed;left:16px;right:16px;top:140px;height:64px;z-index:2147483647;font-size:20px;background:#5b3df5;color:#fff;border:0;border-radius:12px';"
        + "b.addEventListener('click',function(){var p=a.play();if(p&&p.catch){p.catch(function(e){a.setAttribute('data-check-error',String(e));});}b.remove();});"
        + "document.body.appendChild(b);"
    /// "studio": as the studio does with a made voice: a tap on a button ("Make the check voice",
    /// like "Generate Voice Now"), and the voice starts by itself a few seconds later, once it can
    /// play through, with no tap of its own.
    private static let studio: String = "var a=document.createElement('audio');a.setAttribute('data-check','1');a.setAttribute('title','The Clockmaker');"
        + "a.preload='none';document.body.appendChild(a);"
        + "var b=document.createElement('button');b.type='button';b.textContent='Make the check voice';b.setAttribute('aria-label','Make the check voice');"
        + "b.style.cssText='position:fixed;left:16px;right:16px;top:140px;height:64px;z-index:2147483647;font-size:20px;background:#5b3df5;color:#fff;border:0;border-radius:12px';"
        + "b.addEventListener('click',function(){b.remove();setTimeout(function(){a.src='/audio/long-form/long-en-clockmaker.mp3';a.load();"
        + "a.addEventListener('canplaythrough',function h(){a.removeEventListener('canplaythrough',h);var p=a.play();"
        + "if(p&&p.catch){p.catch(function(e){a.setAttribute('data-check-error',String(e));});}});},4000);});"
        + "document.body.appendChild(b);"
    /// "now": the voice starts with no tap on the page at all (for comparison).
    private static let now: String = "var a=document.createElement('audio');a.src='/audio/long-form/long-en-clockmaker.mp3';"
        + "a.setAttribute('data-check','1');a.setAttribute('title','The Clockmaker');document.body.appendChild(a);"
        + "var p=a.play();if(p&&p.catch){p.catch(function(e){a.setAttribute('data-check-error',String(e));});}"
    private static let save: String = "var c=window.Capacitor,args={url:'/audio/long-form/long-ar-stars.mp3',fileName:'listen-check.mp3',mimeType:'audio/mpeg'};"
        + "var p=c.Plugins&&c.Plugins.ListenShell?c.Plugins.ListenShell.saveAudio(args):c.nativePromise('ListenShell','saveAudio',args);"
        + "if(p&&p.catch){p.catch(function(){});}"
    private static let share: String = "var c=window.Capacitor,args={url:'/audio/long-form/long-ar-stars.mp3',fileName:'listen-check.mp3',mimeType:'audio/mpeg',title:'Listen check'};"
        + "var p=c.Plugins&&c.Plugins.ListenShell?c.Plugins.ListenShell.shareAudio(args):c.nativePromise('ListenShell','shareAudio',args);"
        + "if(p&&p.catch){p.catch(function(){});}"
    private static let steps: [String: String] = ["play": play, "studio": studio, "now": now, "save": save, "share": share]

    /// A launch argument's value as given. Not through UserDefaults: it reads a value that starts
    /// with "(" as a list (seen on the first run of the check).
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

        if let step = argument("ListenCheck") {
            run(step, in: shell, webView: webView)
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

    /// Runs a step's script. It answers "ran", or "threw: <the error>" when the script itself
    /// threw; a failure of the call is written with the page's own message.
    private static func run(_ step: String, in shell: ShellViewController, webView: WKWebView) {
        guard let body = steps[step] else {
            ShellViewController.note("check \(step): no such step")
            return
        }
        let script: String = "(function(){try{" + body + "return 'ran';}catch(e){return 'threw: '+e;}})()"
        webView.evaluateJavaScript(script) { [weak shell] result, error in
            if let error = error {
                let details = (error as NSError).userInfo
                let message = details["WKJavaScriptExceptionMessage"] as? String ?? error.localizedDescription
                ShellViewController.note("check \(step) failed: \(message)")
                return
            }
            let answer = result as? String ?? "-"
            ShellViewController.note("check \(step) \(answer)")
            guard let shell = shell, answer == "ran" else { return }
            shell.view.accessibilityIdentifier = "listen-check-script-ran"
            if ["play", "studio", "now"].contains(step) { watchAudio(shell, tries: 0) }
        }
    }

    /// Waits until the check's sound really plays (more than two seconds in), then says so where
    /// the UI test can see it (the screen's accessibility identifier) and in the record. A sound
    /// the page refused or could not load is written down as such.
    private static func watchAudio(_ shell: ShellViewController, tries: Int) {
        guard tries < 150 else {
            ShellViewController.note("check audio never played")
            return
        }
        let script: String = "(function(){var a=document.querySelector('audio[data-check]');if(!a)return 'none';"
            + "var refused=a.getAttribute('data-check-error');if(refused)return 'refused: '+refused;"
            + "if(a.error)return 'error '+a.error.code;"
            + "return a.currentTime>2&&!a.paused?'playing':'waiting';})()"
        shell.webView?.evaluateJavaScript(script) { [weak shell] result, _ in
            guard let shell = shell else { return }
            let state = result as? String ?? "-"
            if state == "playing" {
                ShellViewController.note("check audio playing")
                shell.view.accessibilityIdentifier = "listen-check-playing"
            } else if state.hasPrefix("refused") || state.hasPrefix("error") || state == "none" {
                ShellViewController.note("check audio \(state)")
            } else {
                DispatchQueue.main.asyncAfter(deadline: .now() + 1) { watchAudio(shell, tries: tries + 1) }
            }
        }
    }

    /// What the page tells the app about its long sound (mediaUpdate), written down when it
    /// changes: how the check sees the lock screen's Pause and Play reach the page.
    private static var pagePlaying: Bool?
    static func pageSays(playing: Bool, at position: Double) {
        guard playing != pagePlaying else { return }
        pagePlaying = playing
        ShellViewController.note("check page says playing: \(playing) at \(Int(position)) s")
    }

    /// How "Sign in with Apple" ended (the simulator has no Apple ID, so it cannot succeed there).
    static func appleSignInEnded(_ result: Result<AppleSignIn.Answer, AppleSignIn.Failure>) {
        switch result {
        case .success: ShellViewController.note("check apple sign-in answered")
        case .failure(let failure): ShellViewController.note("check apple sign-in ended: \(failure.code) (\(failure.message))")
        }
    }

    /// The check's own sound (the audio element marked data-check): where it is and whether it plays.
    private static func report(_ shell: ShellViewController, _ moment: String) {
        let script: String = "(function(){var a=document.querySelector('audio[data-check]');"
            + "return a?JSON.stringify({t:Math.round(a.currentTime*10)/10,paused:a.paused,d:Math.round(a.duration||0)}):'none';})()"
        shell.webView?.evaluateJavaScript(script) { result, _ in
            ShellViewController.note("check audio \(moment) \(result as? String ?? "-")")
        }
    }
}
#endif
