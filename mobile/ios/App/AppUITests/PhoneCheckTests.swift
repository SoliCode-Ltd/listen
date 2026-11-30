import XCTest

/// What a phone does with the app, tried in the simulator on the build machine with the real
/// app and the live site, as a visitor (nothing signed in, nothing made, nothing paid):
/// - a long voice keeps playing when the app is left and the phone is locked;
/// - the lock screen and Control Centre show Listen's player, whose Pause and Play reach the
///   voice, also after a long pause;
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

    /// The voice goes on when the app is left and when the phone is locked; the lock screen shows
    /// Listen's player with the voice's title (the page tells the phone through Media Session),
    /// and its Pause and Play reach the voice (the review notes promise both).
    func test1_VoiceKeepsPlayingAndShowsOnTheLockScreen() {
        let app = app(step: "play")
        app.launch()
        // The app says when the voice is really playing (App/PhoneCheck.swift); the first page of a
        // new simulator can take a minute.
        let playing = app.otherElements["listen-check-playing"]
        XCTAssertTrue(playing.waitForExistence(timeout: 150), "The voice did not start playing in the app.")
        sleep(3)
        picture("1-voice-playing-in-the-app")

        XCUIDevice.shared.press(.home)
        sleep(6)
        picture("2-app-left-voice-should-go-on")

        lock()
        sleep(4)
        picture("3-lock-screen")
        let player = anything(springboard, saying: "Clockmaker")
        let shown = player.waitForExistence(timeout: 10)
        screenText(springboard, "3-lock-screen-text")
        XCTAssertTrue(shown, "The lock screen does not show Listen's player with the voice's title.")
        picture("4-lock-screen-player")

        // The player's own buttons: Pause stops the voice, Play starts it again.
        let pause = button(springboard, named: "Pause")
        let hasPause = shown && pause.waitForExistence(timeout: 5)
        XCTAssertTrue(hasPause, "The lock screen's player has no Pause button.")
        if hasPause {
            pause.tap()
            sleep(3)
            picture("4b-lock-screen-paused")
            let resume = button(springboard, named: "Play")
            let paused = resume.waitForExistence(timeout: 5)
            if !paused { screenText(springboard, "4b-lock-screen-paused-text") }
            XCTAssertTrue(paused, "Pause on the lock screen did not pause the voice.")
            if paused {
                resume.tap()
                sleep(3)
                picture("4c-lock-screen-playing-again")
                XCTAssertTrue(pause.waitForExistence(timeout: 5), "Play on the lock screen did not start the voice again.")
            }
        }
        sleep(4)

        // Back to the app: ci/phone-check.sh reads how far the voice got while the app was away.
        XCUIDevice.shared.press(.home)
        sleep(2)
        springboard.swipeUp()
        sleep(2)
        app.activate()
        sleep(4)
        picture("5-back-in-the-app")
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

    /// Later, from the lock screen: Play still works after the voice has been paused a while (the
    /// phone may put the app to sleep meanwhile), and Control Centre shows the same player.
    func test7_PlayAfterALongPauseAndControlCentre() {
        let app = app(step: "play")
        app.launch()
        XCTAssertTrue(app.otherElements["listen-check-playing"].waitForExistence(timeout: 150), "The second voice did not start.")
        XCUIDevice.shared.press(.home)
        sleep(3)
        lock()
        sleep(3)
        let pause = button(springboard, named: "Pause")
        let hasPause = pause.waitForExistence(timeout: 10)
        XCTAssertTrue(hasPause, "No Pause on the lock screen the second time.")
        guard hasPause else { return }
        pause.tap()
        let resume = button(springboard, named: "Play")
        let paused = resume.waitForExistence(timeout: 5)
        XCTAssertTrue(paused, "The second Pause on the lock screen had no effect.")
        guard paused else { return }
        sleep(45)
        picture("18-lock-screen-after-a-long-pause")
        resume.tap()
        sleep(4)
        picture("19-lock-screen-playing-after-a-long-pause")
        XCTAssertTrue(pause.waitForExistence(timeout: 8), "Play after a long pause left the voice paused.")

        // Control Centre, with the phone unlocked: the same player.
        XCUIDevice.shared.press(.home)
        sleep(2)
        springboard.swipeUp()
        sleep(2)
        let corner = springboard.coordinate(withNormalizedOffset: CGVector(dx: 0.92, dy: 0.005))
        corner.press(forDuration: 0.1, thenDragTo: springboard.coordinate(withNormalizedOffset: CGVector(dx: 0.92, dy: 0.7)))
        sleep(3)
        picture("20-control-centre")
        let shown = anything(springboard, saying: "Clockmaker").waitForExistence(timeout: 8)
        if !shown { screenText(springboard, "20-control-centre-text") }
        XCTAssertTrue(shown, "Control Centre does not show Listen's player.")
        XCUIDevice.shared.press(.home)
        sleep(2)
    }
}
