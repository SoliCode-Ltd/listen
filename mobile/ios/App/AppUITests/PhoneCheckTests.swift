import XCTest

/// What a phone does with the app, tried in the simulator on the build machine with the real
/// app and the live site, as a visitor (nothing signed in, nothing made, nothing paid):
/// - a long voice, started as the studio starts a made voice (by itself, a few seconds after a
///   tap), keeps playing when the app is left and the phone is locked;
/// - the lock screen and Control Centre show Listen's player, whose Pause and Play reach the
///   voice, also after a long pause (and, for comparison, what the phone shows for Safari's first
///   sound after the phone started);
/// - a notification opens the page it names;
/// - Save opens the phone's own sheet and saves the file; Share opens the share sheet with it;
/// - "Continue with Google" opens Google's page in the phone's sign-in sheet after the phone
///   asks (naming the app "Listen"); "Continue with Apple" starts Apple's sign-in without taking
///   the app down.
/// Every step leaves a picture in the test report (ci/phone-check.sh takes them out, with a
/// video of the whole run).
///
/// Debug builds only take the launch arguments used here (App/PhoneCheck.swift).
final class PhoneCheckTests: XCTestCase {
    private let springboard = XCUIApplication(bundleIdentifier: "com.apple.springboard")
    private let site = "https://listenai.studio"

    override func setUp() {
        continueAfterFailure = true
    }

    /// The app, opening `path`; `step` names one of App/PhoneCheck.swift's steps (play, save, share).
    private func app(path: String = "/en/voice-samples", step: String? = nil, notification: String? = nil) -> XCUIApplication {
        let app = XCUIApplication()
        app.launchArguments = ["-ListenOpenPath", path, "-AppleLanguages", "(en)", "-AppleLocale", "en_US"]
        if let step = step { app.launchArguments += ["-ListenCheck", step] }
        if let notification = notification { app.launchArguments += ["-ListenCheckNotification", notification] }
        return app
    }

    private func picture(_ name: String) {
        let attachment = XCTAttachment(screenshot: XCUIScreen.main.screenshot())
        attachment.name = name
        attachment.lifetime = .keepAlways
        add(attachment)
    }

    /// What was on the screen, as text (every label the phone could read), for when a step fails.
    private func screenText(_ app: XCUIApplication, _ name: String) {
        let attachment = XCTAttachment(string: app.debugDescription)
        attachment.name = name
        attachment.lifetime = .keepAlways
        add(attachment)
    }

    private func anything(_ app: XCUIApplication, saying text: String) -> XCUIElement {
        app.descendants(matching: .any).matching(NSPredicate(format: "label CONTAINS[c] %@", text)).firstMatch
    }

    /// A button by its label (the page's buttons are buttons to the phone too).
    private func button(_ app: XCUIApplication, saying text: String) -> XCUIElement {
        app.buttons.matching(NSPredicate(format: "label CONTAINS[c] %@", text)).firstMatch
    }

    /// A button whose whole label is `text` (the lock screen's Play and Pause).
    private func button(_ app: XCUIApplication, named text: String) -> XCUIElement {
        app.buttons.matching(NSPredicate(format: "label ==[c] %@", text)).firstMatch
    }

    private func lock() {
        XCUIDevice.shared.perform(NSSelectorFromString("pressLockButton"))
    }

    /// Starts the check's voice with a tap on the page's button (App/PhoneCheck.swift puts it there):
    /// "Start the check voice" plays it at once; "Make the check voice" starts it by itself a few
    /// seconds later, as the studio does with a made voice. With no button, the voice started alone.
    private func startVoice(_ app: XCUIApplication, button label: String? = "Make the check voice") -> Bool {
        if let label = label {
            let start = app.buttons[label]
            guard start.waitForExistence(timeout: 150) else { return false }
            start.tap()
        }
        // The app says when the voice is really playing (App/PhoneCheck.swift).
        return app.otherElements["listen-check-playing"].waitForExistence(timeout: 60)
    }

    /// Written to the test log as "PHONECHECK <variant> <stage>: <what was seen>" (ci/phone-check.sh
    /// reads these lines), and kept with the pictures.
    private func saw(_ variant: String, _ stage: String, _ what: String) {
        let line = "PHONECHECK \(variant) \(stage): \(what)"
        print(line)
        let attachment = XCTAttachment(string: line)
        attachment.name = "PHONECHECK \(variant) \(stage)"
        attachment.lifetime = .keepAlways
        add(attachment)
    }

    private struct Seen {
        var shown = false
        var pauseShowsPlay = false
        var playShowsPause = false
        var controlCentre = false
    }

    /// The voice plays; the app is left and the phone locked. Looks for the player on the lock
    /// screen, presses Pause, waits, presses Play; then unlocks, opens Control Centre if asked, and
    /// goes back to the app (ci/phone-check.sh reads how far the voice got while the app was away).
    private func lockScreen(_ app: XCUIApplication, _ variant: String, pauseFor seconds: UInt32, controlCentre: Bool) -> Seen {
        var seen = Seen()
        XCUIDevice.shared.press(.home)
        sleep(6)
        picture("\(variant)-1-app-left")
        lock()
        sleep(4)
        seen.shown = anything(springboard, saying: "Clockmaker").waitForExistence(timeout: 10)
        let somePlayer = springboard.otherElements["UIA.MediaControls.LockscreenView"].exists
        picture("\(variant)-2-lock-screen")
        screenText(springboard, "\(variant)-2-lock-screen-text")
        saw(variant, "lock screen", seen.shown ? "the player, with the voice's title" : (somePlayer ? "a player without the voice's title" : "no player"))

        let pause = button(springboard, named: "Pause")
        if pause.waitForExistence(timeout: 5) {
            pause.tap()
            sleep(seconds)
            // A long wait can turn the screen dark: a tap on the clock wakes it.
            if seconds > 10 { springboard.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.15)).tap(); sleep(2) }
            let play = button(springboard, named: "Play")
            seen.pauseShowsPlay = play.waitForExistence(timeout: 5)
            picture("\(variant)-3-after-pause")
            if !seen.pauseShowsPlay { screenText(springboard, "\(variant)-3-after-pause-text") }
            saw(variant, "after Pause and \(seconds) s", seen.pauseShowsPlay ? "the player shows Play" : "no Play button (the player went away)")
            if seen.pauseShowsPlay {
                play.tap()
                sleep(4)
                seen.playShowsPause = pause.waitForExistence(timeout: 8)
                picture("\(variant)-4-after-play")
                saw(variant, "after Play", seen.playShowsPause ? "the player shows Pause" : "no Pause button")
            }
        } else {
            saw(variant, "Pause", "no Pause button on the lock screen")
        }

        XCUIDevice.shared.press(.home)
        sleep(2)
        springboard.swipeUp()
        sleep(2)
        if controlCentre {
            let corner = springboard.coordinate(withNormalizedOffset: CGVector(dx: 0.92, dy: 0.005))
            corner.press(forDuration: 0.1, thenDragTo: springboard.coordinate(withNormalizedOffset: CGVector(dx: 0.92, dy: 0.7)))
            sleep(3)
            seen.controlCentre = anything(springboard, saying: "Clockmaker").waitForExistence(timeout: 8)
            picture("\(variant)-5-control-centre")
            if !seen.controlCentre { screenText(springboard, "\(variant)-5-control-centre-text") }
            saw(variant, "Control Centre", seen.controlCentre ? "the player, with the voice's title" : "no player")
            XCUIDevice.shared.press(.home)
            sleep(2)
        }
        app.activate()
        sleep(4)
        picture("\(variant)-6-back-in-the-app")
        return seen
    }

    /// For comparison, first in the run: the first sound since the phone started, in Safari (the same
    /// long voice, opened by its address). Does the lock screen show a player for it? This tells a
    /// first-sound-after-start-up quirk of the simulator from something about the app's first voice.
    /// Nothing is asserted; ci/phone-check.sh reports what was seen.
    func test0_SafarisFirstSoundOnTheLockScreen() {
        let safari = XCUIApplication(bundleIdentifier: "com.apple.mobilesafari")
        let address = URL(string: site + "/audio/long-form/long-en-clockmaker.mp3")!
        if #available(iOS 16.4, *) { XCUIDevice.shared.system.open(address) } else { return }
        sleep(8)
        let play = button(safari, named: "Play")
        if play.waitForExistence(timeout: 20) { play.tap() }
        sleep(6)
        picture("safari-0-playing")
        saw("safari", "sound", safari.state == .runningForeground ? "opened in Safari" : "Safari did not open")
        XCUIDevice.shared.press(.home)
        sleep(6)
        lock()
        sleep(4)
        let shown = anything(springboard, saying: "clockmaker").waitForExistence(timeout: 10)
            || springboard.otherElements["UIA.MediaControls.LockscreenView"].exists
        picture("safari-1-lock-screen")
        if !shown { screenText(springboard, "safari-1-lock-screen-text") }
        saw("safari", "lock screen", shown ? "a player" : "no player")
        XCUIDevice.shared.press(.home)
        sleep(2)
        springboard.swipeUp()
        sleep(2)
        safari.terminate()
        sleep(3)
    }

    /// As in the studio: a tap ("Make the check voice", like "Generate Voice Now"), and the voice
    /// starts by itself a few seconds later. It goes on when the app is left and the phone is locked;
    /// the lock screen and Control Centre show Listen's player with the voice's title (the page tells
    /// the phone through Media Session), and its Pause and Play reach the voice (the review notes
    /// promise both).
    func test1_VoiceKeepsPlayingAndShowsOnTheLockScreen() {
        let app = app(step: "studio")
        app.launch()
        let started = startVoice(app)
        XCTAssertTrue(started, "The voice did not start playing in the app.")
        sleep(3)
        picture("studio-0-voice-playing-in-the-app")
        let seen = lockScreen(app, "studio", pauseFor: 3, controlCentre: true)
        XCTAssertTrue(seen.shown, "The lock screen does not show Listen's player with the voice's title.")
        XCTAssertTrue(seen.pauseShowsPlay, "After Pause, the lock screen's player went away (no Play button).")
        XCTAssertTrue(seen.playShowsPause, "Play on the lock screen did not start the voice again.")
        XCTAssertTrue(seen.controlCentre, "Control Centre does not show Listen's player.")
    }

    /// A notification opens the page it names (the site's "your voice is ready" opens the voice).
    func test2_NotificationOpensItsPage() {
        let app = app(notification: site + "/en/privacy-policy")
        app.launch()
        let allow = springboard.alerts.buttons["Allow"]
        if allow.waitForExistence(timeout: 40) {
            picture("6-notifications-asked")
            allow.tap()
        }
        let banner = anything(springboard, saying: "Your voice is ready")
        XCTAssertTrue(banner.waitForExistence(timeout: 30), "The notification did not show.")
        picture("7-notification")
        banner.tap()
        sleep(8)
        picture("8-notification-opened-its-page")
    }

    /// Save: the phone's own "save to" sheet opens with the file (a place, the file's name and
    /// Save), and Save writes it there and closes the sheet (the app writes down what it saved).
    func test3_SaveOpensThePhonesSheet() {
        let app = app(step: "save")
        app.launch()
        XCTAssertTrue(app.otherElements["listen-check-script-ran"].waitForExistence(timeout: 120), "The page did not ask the app to save.")
        let save = app.buttons["Save"]
        let opened = save.waitForExistence(timeout: 60)
        sleep(2)
        picture("9-save-sheet")
        if !opened { screenText(app, "9-save-sheet-text") }
        XCTAssertTrue(opened, "The save sheet did not open.")
        if opened {
            save.tap()
            sleep(4)
            XCTAssertFalse(save.exists, "The save sheet did not close after Save.")
            XCTAssertEqual(app.state, .runningForeground, "The app is not on the screen after saving.")
            picture("10-after-save")
        }
    }

    /// Share: the phone's share sheet opens with the file.
    func test4_ShareOpensThePhonesSheet() {
        let app = app(step: "share")
        app.launch()
        XCTAssertTrue(app.otherElements["listen-check-script-ran"].waitForExistence(timeout: 120), "The page did not ask the app to share.")
        let sheet = app.otherElements["ActivityListView"]
        let opened = sheet.waitForExistence(timeout: 60) || anything(app, saying: "Save to Files").waitForExistence(timeout: 5)
            || anything(app, saying: "Copy").waitForExistence(timeout: 5)
        sleep(2)
        picture("11-share-sheet")
        screenText(app, "11-share-sheet-text")
        XCTAssertTrue(opened, "The share sheet did not open.")
    }

    /// "Continue with Google" opens Google's sign-in in the phone's own sign-in sheet. The phone
    /// asks first, naming the app ("Listen" wants to use listenai.studio to sign in). Nothing is
    /// typed there: the sheet is closed again.
    func test5_GoogleSignInOpensItsSheet() {
        let app = app(path: "/en/login")
        app.launch()
        let google = button(app, saying: "Continue with Google")
        XCTAssertTrue(google.waitForExistence(timeout: 150), "The sign-in page did not show Continue with Google.")
        sleep(2)
        picture("12-sign-in-page")
        google.tap()
        var proceed = springboard.buttons["Continue"]
        if !proceed.waitForExistence(timeout: 20) { proceed = app.buttons["Continue"] }
        let asked = proceed.waitForExistence(timeout: 5)
        picture("13-phone-asks-before-signing-in")
        screenText(springboard, "13-phone-asks-text")
        XCTAssertTrue(asked, "The phone did not ask to open the sign-in sheet.")
        if asked {
            let question = [anything(springboard, saying: "to Sign In"), anything(app, saying: "to Sign In")].first { $0.exists }
            let words = question?.label ?? ""
            XCTAssertTrue(words.contains("Listen"), "The phone's question does not name the app Listen: \(words)")
            proceed.tap()
        }
        sleep(12)
        picture("14-google-sign-in-sheet")
        screenText(app, "14-google-sign-in-sheet-text")
        let cancel = app.buttons["Cancel"]
        if cancel.waitForExistence(timeout: 5) { cancel.tap() }
        sleep(3)
        XCTAssertEqual(app.state, .runningForeground, "The app is not on the screen after the sign-in sheet closed.")
        picture("15-after-the-sheet-closed")
    }

    /// "Continue with Apple" opens Apple's own sign-in. This simulator has no Apple ID, so Apple
    /// cannot finish (the app writes how it ended); the app must stay up and usable.
    func test6_AppleSignInStartsAndTheAppStaysUp() {
        let app = app(path: "/en/login")
        app.launch()
        let apple = button(app, saying: "Continue with Apple")
        XCTAssertTrue(apple.waitForExistence(timeout: 150), "The sign-in page did not show Continue with Apple.")
        apple.tap()
        sleep(8)
        picture("16-apple-sign-in")
        screenText(springboard, "16-apple-sign-in-text")
        for label in ["Cancel", "Close", "Not Now", "OK"] {
            let button = springboard.buttons[label]
            if button.exists { button.tap(); break }
            let own = app.buttons[label]
            if own.exists { own.tap(); break }
        }
        sleep(3)
        XCTAssertEqual(app.state, .runningForeground, "The app did not stay up after Sign in with Apple.")
        XCTAssertTrue(button(app, saying: "Continue with Google").waitForExistence(timeout: 20), "The sign-in page is not usable after Sign in with Apple.")
        picture("17-after-apple-sign-in")
    }

    /// Later, from the lock screen: Play still works after the voice has been paused 45 seconds
    /// (the phone may put the app to sleep meanwhile).
    func test7_PlayAfterALongPause() {
        let app = app(step: "studio")
        app.launch()
        XCTAssertTrue(startVoice(app), "Second voice: it did not start playing in the app.")
        let seen = lockScreen(app, "studio-later", pauseFor: 45, controlCentre: false)
        XCTAssertTrue(seen.shown, "Second voice: the lock screen does not show the player.")
        XCTAssertTrue(seen.pauseShowsPlay, "Second voice: after 45 seconds paused, the player went away.")
        XCTAssertTrue(seen.playShowsPause, "Second voice: Play after a long pause did not start the voice again.")
    }
}
