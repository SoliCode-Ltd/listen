import XCTest

/// What a phone does with the app, tried in the simulator on the build machine with the real
/// app and the live site, as a visitor (nothing signed in, nothing made, nothing paid):
/// a long voice keeps playing when the app is left and the phone is locked, and shows on the
/// lock screen; a notification opens the page it names; Save and Share open the phone's own
/// sheets with the file. Every step leaves a picture in the test report (ci/phone-check.sh
/// takes them out, with a video of the whole run).
///
/// Debug builds only take the launch arguments used here (App/PhoneCheck.swift).
final class PhoneCheckTests: XCTestCase {
    private let springboard = XCUIApplication(bundleIdentifier: "com.apple.springboard")
    private let site = "https://listenai.studio"
    /// A long voice of the voices page (6.8 MB, several minutes), so it is still playing after the steps.
    private let longVoice = "/audio/long-form/long-en-clockmaker.mp3"

    override func setUp() {
        continueAfterFailure = true
    }

    private func app(script: String? = nil, notification: String? = nil) -> XCUIApplication {
        let app = XCUIApplication()
        app.launchArguments = ["-ListenOpenPath", "/en/voice-samples", "-AppleLanguages", "(en)", "-AppleLocale", "en_US"]
        if let script = script { app.launchArguments += ["-ListenCheckScript", script] }
        if let notification = notification { app.launchArguments += ["-ListenCheckNotification", notification] }
        return app
    }

    private func picture(_ name: String) {
        let attachment = XCTAttachment(screenshot: XCUIScreen.main.screenshot())
        attachment.name = name
        attachment.lifetime = .keepAlways
        add(attachment)
    }

    private func anything(_ app: XCUIApplication, saying text: String) -> XCUIElement {
        app.descendants(matching: .any).matching(NSPredicate(format: "label CONTAINS[c] %@", text)).firstMatch
    }

    private func lock() {
        XCUIDevice.shared.perform(NSSelectorFromString("pressLockButton"))
    }

    /// The voice goes on when the app is left and when the phone is locked, and the lock screen
    /// shows Listen's player with the voice's title (the page tells the phone through Media Session).
    func test1_VoiceKeepsPlayingAndShowsOnTheLockScreen() {
        let play = "(function(){var a=document.createElement('audio');a.src='\(longVoice)';a.setAttribute('data-check','1');"
            + "a.setAttribute('title','The Clockmaker');document.body.appendChild(a);a.play();})()"
        let app = app(script: play)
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
        XCTAssertTrue(player.waitForExistence(timeout: 10), "The lock screen does not show Listen's player with the voice's title.")
        picture("4-lock-screen-player")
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

    /// Save: the phone's own "save to" sheet opens with the file, and Cancel closes it quietly.
    func test3_SaveOpensThePhonesSheet() {
        let save = "(function(){var c=window.Capacitor;var args={url:'/audio/long-form/long-ar-stars.mp3',fileName:'listen-check.mp3',mimeType:'audio/mpeg'};"
            + "(c.Plugins&&c.Plugins.ListenShell?c.Plugins.ListenShell.saveAudio(args):c.nativePromise('ListenShell','saveAudio',args));})()"
        let app = app(script: save)
        app.launch()
        XCTAssertTrue(app.otherElements["listen-check-script-ran"].waitForExistence(timeout: 120), "The page did not ask the app to save.")
        let cancel = app.buttons["Cancel"]
        XCTAssertTrue(cancel.waitForExistence(timeout: 60), "The save sheet did not open.")
        sleep(2)
        picture("9-save-sheet")
        cancel.tap()
        sleep(2)
        picture("10-after-save-cancelled")
    }

    /// Share: the phone's share sheet opens with the file.
    func test4_ShareOpensThePhonesSheet() {
        let share = "(function(){var c=window.Capacitor;var args={url:'/audio/long-form/long-ar-stars.mp3',fileName:'listen-check.mp3',mimeType:'audio/mpeg',title:'Listen check'};"
            + "(c.Plugins&&c.Plugins.ListenShell?c.Plugins.ListenShell.shareAudio(args):c.nativePromise('ListenShell','shareAudio',args));})()"
        let app = app(script: share)
        app.launch()
        XCTAssertTrue(app.otherElements["listen-check-script-ran"].waitForExistence(timeout: 120), "The page did not ask the app to share.")
        let sheet = app.otherElements["ActivityListView"]
        let files = anything(app, saying: "Save to Files")
        let opened = sheet.waitForExistence(timeout: 60) || files.waitForExistence(timeout: 5) || anything(app, saying: "Copy").waitForExistence(timeout: 5)
        XCTAssertTrue(opened, "The share sheet did not open.")
        sleep(2)
        picture("11-share-sheet")
    }
}
