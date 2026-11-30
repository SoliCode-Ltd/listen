#!/usr/bin/env python3
"""Fills the App Store page of the iPhone app through Apple's App Store Connect API.

Everything it sends comes from mobile/ios/APP-STORE-LISTING.md and the pictures in
mobile/ios/store/, so the page says what the guide says. Run by the "App Store page"
workflow (.github/workflows/app-store-page.yml), with the "GitHub build" key that the
iPhone build already uses.

  check  reads what App Store Connect holds and prints what would change. Writes nothing.
  fill   makes those changes, then reads everything back and compares.
  --offline  (with check) reads only the guide and the pictures: no Apple account needed.

What it fills, in English (U.S.) and Arabic: the name, subtitle and privacy policy link;
the description, keywords, promotional text, support and marketing links; pictures 1 to 7
in the large iPhone size Apple requires; the version number, copyright and manual release;
the categories, content rights and age rating; the notes for Apple's reviewer; a free
price; every country except China mainland. It also reads the newest build of the version:
Apple's state for it and what Apple signed into it (notifications, Sign in with Apple, links
into the app); once Apple has processed it and it carries all three, it is chosen for the
version.

What Apple's API cannot do, so the owner does it on the website (START-HERE.md): create
the app's record, answer the App Privacy questions, turn off Mac and Vision Pro, type the
reviewer's sign-in and the contact details, and press Submit. This script never submits.

Request bodies follow Apple's published API specification (version 4.6.1).
"""
import base64
import hashlib
import json
import os
import re
import struct
import sys
import time
import urllib.error
import urllib.request
from pathlib import Path

BUNDLE_ID = 'studio.listenai.app'
LOCALES = {'en': 'en-US', 'ar': 'ar-SA'}
# The large iPhone display with Dynamic Island (6.9"): the size Apple requires.
DISPLAY_TYPE, PICTURE_SIZE = 'APP_IPHONE_67', (1320, 2868)
PICTURES = 7  # picture 8 promises languages the studio does not make yet
EDITABLE = ['PREPARE_FOR_SUBMISSION', 'DEVELOPER_REJECTED', 'REJECTED', 'METADATA_REJECTED', 'INVALID_BINARY']
HERE = Path(__file__).resolve().parent
LISTING = HERE.parent / 'APP-STORE-LISTING.md'

# The age rating questionnaire, as section 4 of APP-STORE-LISTING.md answers it.
AGE_RATING = {
    'parentalControls': False, 'ageAssurance': False, 'unrestrictedWebAccess': False,
    'userGeneratedContent': False, 'socialMedia': False, 'messagingAndChat': False,
    'sharedLocation': False, 'datingAndRelationships': False, 'advertising': False,
    'gambling': False, 'lootBox': False, 'healthOrWellnessTopics': False,
    'alcoholTobaccoOrDrugUseOrReferences': 'NONE', 'contests': 'NONE', 'gamblingSimulated': 'NONE',
    'gunsOrOtherWeapons': 'NONE', 'medicalOrTreatmentInformation': 'NONE', 'profanityOrCrudeHumor': 'NONE',
    'sexualContentGraphicAndNudity': 'NONE', 'sexualContentOrNudity': 'NONE', 'horrorOrFearThemes': 'NONE',
    'matureOrSuggestiveThemes': 'NONE', 'violenceCartoonOrFantasy': 'NONE',
    'violenceRealisticProlongedGraphicOrSadistic': 'NONE', 'violenceRealistic': 'NONE',
}
CATEGORIES = {'primaryCategory': 'PRODUCTIVITY', 'secondaryCategory': 'UTILITIES'}
# What the signed app must carry (mobile/ios/App/App/App.entitlements, as Apple signs it for the store).
BUILD_ENTITLEMENTS = {
    'aps-environment': 'production',                                       # notifications
    'com.apple.developer.applesignin': 'Default',                          # Sign in with Apple
    'com.apple.developer.associated-domains': 'applinks:listenai.studio',  # links open in the app
}


# ---------------------------------------------------------------- the guide

def read_listing(text):
    """Every value of the page, read from the guide's own tables and boxes."""
    def block(title):
        m = re.search(r'\*\*' + re.escape(title) + r'\*\*[^\n]*\n\n```\n(.*?)\n```', text, re.S)
        if not m:
            raise SystemExit(f'APP-STORE-LISTING.md: the box "{title}" was not found.')
        return m.group(1).strip()

    def row(label):
        line = re.search(r'^\| ' + re.escape(label) + r' \|.*$', text, re.M)
        if not line:
            raise SystemExit(f'APP-STORE-LISTING.md: the row "{label}" was not found.')
        cells = [c.strip() for c in re.split(r'(?<!\\)\|', line.group(0))[2:-1]]

        def value(cell):
            m = re.match(r'`(.*?)`', cell)
            return (m.group(1) if m else cell).replace('\\|', '|')
        return [value(c) for c in cells[:2]]

    def keywords(language):
        m = re.search(r'^- ' + language + r': `(.*?)`$', text, re.M)
        if not m:
            raise SystemExit(f'APP-STORE-LISTING.md: the {language} keywords were not found.')
        return m.group(1)

    name, subtitle = row('Name (30)'), row('Subtitle (30)')
    support, marketing = row('Support URL'), row('Marketing URL')
    privacy = row('Privacy Policy URL (App Privacy page)')
    notes = re.search(r'- \*\*Notes\*\*: paste this as it is\.\n\n```\n(.*?)\n```', text, re.S)
    if not notes:
        raise SystemExit('APP-STORE-LISTING.md: the review notes were not found.')
    return {
        'version': row('Version')[0],
        'copyright': row('Copyright')[0],
        'notes': notes.group(1).strip(),
        'en': {'name': name[0], 'subtitle': subtitle[0], 'privacyPolicyUrl': privacy[0],
               'promotionalText': block('Promotional text (170). English'), 'description': block('Description. English'),
               'keywords': keywords('English'), 'supportUrl': support[0], 'marketingUrl': marketing[0]},
        'ar': {'name': name[1], 'subtitle': subtitle[1], 'privacyPolicyUrl': privacy[1],
               'promotionalText': block('Promotional text. Arabic'), 'description': block('Description. Arabic'),
               'keywords': keywords('Arabic'), 'supportUrl': support[1], 'marketingUrl': marketing[1]},
    }


def jpeg_size(path):
    data = path.read_bytes()
    i = 2
    while i < len(data):
        if data[i] != 0xFF:
            i += 1
            continue
        marker = data[i + 1]
        if marker in (0xC0, 0xC1, 0xC2):
            h, w = struct.unpack('>HH', data[i + 5:i + 9])
            return w, h
        i += 2 + struct.unpack('>H', data[i + 2:i + 4])[0]
    return None


def pictures(lang):
    found = []
    for n in range(1, PICTURES + 1):
        files = sorted(HERE.glob(f'iphone-{lang}-{PICTURE_SIZE[0]}x{PICTURE_SIZE[1]}-{n}-*.jpg'))
        if len(files) != 1:
            raise SystemExit(f'Picture {n} ({lang}): expected one file, found {len(files)}.')
        found.append(files[0])
    return found


def check_listing(page):
    """Apple's limits, and the owner's rule: no price and no other company in the words."""
    problems = []
    limits = {'name': 30, 'subtitle': 30, 'promotionalText': 170, 'keywords': 100, 'description': 4000}
    for lang in LOCALES:
        for field, limit in limits.items():
            if len(page[lang][field]) > limit:
                problems.append(f'{lang} {field}: {len(page[lang][field])} characters, Apple takes {limit}')
        for field in ('privacyPolicyUrl', 'supportUrl', 'marketingUrl'):
            if not re.fullmatch(r'https://listenai\.studio/' + lang + r'(/[a-z-]+)?', page[lang][field]):
                problems.append(f'{lang} {field}: unexpected link {page[lang][field]}')
        words = ' '.join(page[lang][f] for f in limits).lower()
        for word in ('android', 'google', 'play store', 'gemini', 'price', '$', 'discount', 'free', 'مجان', 'خصم', 'جوجل', 'أندرويد'):
            if word in words:
                problems.append(f'{lang}: the words contain "{word}"')
        for path in pictures(lang):
            if jpeg_size(path) != PICTURE_SIZE:
                problems.append(f'{path.name}: {jpeg_size(path)}, expected {PICTURE_SIZE}')
    if len(page['notes']) > 4000:
        problems.append(f'review notes: {len(page["notes"])} characters, Apple takes 4000')
    if not re.fullmatch(r'\d+\.\d+\.\d+', page['version']):
        problems.append(f'version: {page["version"]}')
    return problems


# ---------------------------------------------------------------- Apple's API

class Apple:
    def __init__(self, key_id, issuer, key_pem, base='https://api.appstoreconnect.apple.com'):
        from cryptography.hazmat.primitives import serialization
        self.key = serialization.load_pem_private_key(key_pem.encode(), password=None)
        self.key_id, self.issuer, self.base = key_id, issuer, base.rstrip('/')
        self.writes = 0

    def token(self):
        from cryptography.hazmat.primitives import hashes
        from cryptography.hazmat.primitives.asymmetric import ec
        from cryptography.hazmat.primitives.asymmetric.utils import decode_dss_signature

        def b64(raw):
            return base64.urlsafe_b64encode(raw).rstrip(b'=').decode()
        now = int(time.time())
        head = b64(json.dumps({'alg': 'ES256', 'kid': self.key_id, 'typ': 'JWT'}).encode())
        body = b64(json.dumps({'iss': self.issuer, 'iat': now, 'exp': now + 900, 'aud': 'appstoreconnect-v1'}).encode())
        r, s = decode_dss_signature(self.key.sign(f'{head}.{body}'.encode(), ec.ECDSA(hashes.SHA256())))
        return f'{head}.{body}.{b64(r.to_bytes(32, "big") + s.to_bytes(32, "big"))}'

    def call(self, method, path, body=None, ok_missing=False):
        url = path if path.startswith('http') else self.base + path
        data = json.dumps(body).encode() if body is not None else None
        for attempt in range(5):
            request = urllib.request.Request(url, data=data, method=method, headers={
                'Authorization': 'Bearer ' + self.token(), 'Content-Type': 'application/json'})
            try:
                with urllib.request.urlopen(request, timeout=60) as response:
                    raw = response.read()
                    if method != 'GET':
                        self.writes += 1
                    return json.loads(raw) if raw else {}
            except urllib.error.HTTPError as error:
                text = error.read().decode(errors='replace')
                if error.code == 404 and ok_missing:
                    return None
                if error.code in (429, 500, 502, 503, 504) and attempt < 4:
                    time.sleep(5 * (attempt + 1))
                    continue
                raise SystemExit(f'Apple answered {error.code} to {method} {path}:\n{apple_errors(text)}')
            except urllib.error.URLError as error:
                if attempt < 4:
                    time.sleep(5 * (attempt + 1))
                    continue
                raise SystemExit(f'Apple could not be reached ({method} {path}): {error.reason}')

    def get(self, path, ok_missing=False):
        return self.call('GET', path, ok_missing=ok_missing)

    def all(self, path):
        """Every page of a list."""
        items, url = [], path
        while url:
            page = self.get(url)
            items += page.get('data', [])
            url = (page.get('links') or {}).get('next')
        return items


def apple_errors(text):
    try:
        errors = json.loads(text).get('errors', [])
        return '\n'.join(f"  {e.get('title', '')}: {e.get('detail', '')} {json.dumps(e.get('source', ''))}" for e in errors) or text[:800]
    except ValueError:
        return text[:800]


def rel(kind, ident):
    return {'data': {'type': kind, 'id': ident}}


# ---------------------------------------------------------------- the work

class Page:
    def __init__(self, apple, page, write):
        self.apple, self.page, self.write = apple, page, write
        self.changes = []
        self.problems = []

    def note(self, what, before, after):
        if before == after:
            print(f'  same      {what}')
            return False
        shown = lambda v: (repr(v)[:70] + '…') if len(repr(v)) > 72 else repr(v)
        print(f'  {"changing" if self.write else "would set"} {what}: {shown(before)} -> {shown(after)}')
        self.changes.append(what)
        return True

    def update(self, kind, item, wanted, label):
        """PATCH the attributes of an existing item that differ from what the guide says."""
        have = item.get('attributes') or {}
        diff = {k: v for k, v in wanted.items() if self.note(f'{label} {k}', have.get(k), v)}
        if diff and self.write:
            self.apple.call('PATCH', f'/v1/{kind}/{item["id"]}', {'data': {'type': kind, 'id': item['id'], 'attributes': diff}})

    def run(self):
        a = self.apple
        apps = a.get(f'/v1/apps?filter[bundleId]={BUNDLE_ID}').get('data', [])
        apps = [x for x in apps if x['attributes'].get('bundleId') == BUNDLE_ID]
        if not apps:
            raise SystemExit(f'There is no app with the bundle ID {BUNDLE_ID} in App Store Connect yet. '
                             "Create its record first (START-HERE.md, step 3, \"The app's record\").")
        app = apps[0]
        print(f'App: {app["attributes"].get("name")} ({app["id"]})')
        self.update('apps', app, {'contentRightsDeclaration': 'DOES_NOT_USE_THIRD_PARTY_CONTENT'}, 'content rights:')

        self.app_info(app)
        version = self.version(app)
        self.build(app, version)
        self.review(version)
        self.price(app)
        self.availability(app)
        return app

    def app_info(self, app):
        a = self.apple
        infos = a.all(f'/v1/apps/{app["id"]}/appInfos')
        info = next((i for i in infos if (i['attributes'].get('state') or i['attributes'].get('appStoreState')) in EDITABLE + ['PREPARE_FOR_SUBMISSION']), None)
        if not info:
            raise SystemExit('No app information can be edited now (is a version in review?).')
        print('App information:')
        full = a.get(f'/v1/appInfos/{info["id"]}?include=primaryCategory,secondaryCategory')
        rels = full['data'].get('relationships', {})
        for key, wanted in CATEGORIES.items():
            have = ((rels.get(key) or {}).get('data') or {}).get('id')
            if self.note(f'category {key}', have, wanted) and self.write:
                a.call('PATCH', f'/v1/appInfos/{info["id"]}', {'data': {'type': 'appInfos', 'id': info['id'], 'relationships': {key: rel('appCategories', wanted)}}})
        locs = {l['attributes']['locale']: l for l in a.all(f'/v1/appInfos/{info["id"]}/appInfoLocalizations')}
        for lang, locale in LOCALES.items():
            wanted = {k: self.page[lang][k] for k in ('name', 'subtitle', 'privacyPolicyUrl')}
            if locale in locs:
                self.update('appInfoLocalizations', locs[locale], wanted, f'{locale}')
            else:
                self.note(f'{locale} name, subtitle and privacy link (new language)', None, wanted)
                if self.write:
                    a.call('POST', '/v1/appInfoLocalizations', {'data': {
                        'type': 'appInfoLocalizations', 'attributes': {'locale': locale, **wanted},
                        'relationships': {'appInfo': rel('appInfos', info['id'])}}})
        rating = a.get(f'/v1/appInfos/{info["id"]}/ageRatingDeclaration')['data']
        self.update('ageRatingDeclarations', rating, AGE_RATING, 'age rating:')

    def version(self, app):
        a = self.apple
        states = ','.join(EDITABLE)
        versions = a.all(f'/v1/apps/{app["id"]}/appStoreVersions?filter[platform]=IOS&filter[appVersionState]={states}')
        if not versions:
            raise SystemExit('No iOS version can be edited now: App Store Connect makes one with the app record.')
        version = versions[0]
        print(f'Version {version["attributes"].get("versionString")} ({version["attributes"].get("appVersionState")}):')
        self.update('appStoreVersions', version, {'versionString': self.page['version'], 'copyright': self.page['copyright'],
                                                  'releaseType': 'MANUAL'}, 'version:')
        locs = {l['attributes']['locale']: l for l in a.all(f'/v1/appStoreVersions/{version["id"]}/appStoreVersionLocalizations')}
        for lang, locale in LOCALES.items():
            wanted = {k: self.page[lang][k] for k in ('description', 'keywords', 'promotionalText', 'supportUrl', 'marketingUrl')}
            if locale in locs:
                loc = locs[locale]
                self.update('appStoreVersionLocalizations', loc, wanted, f'{locale}')
            else:
                self.note(f'{locale} page texts (new language)', None, '(all of them)')
                if not self.write:
                    print(f'  would upload {PICTURES} pictures for {locale}')
                    continue
                loc = a.call('POST', '/v1/appStoreVersionLocalizations', {'data': {
                    'type': 'appStoreVersionLocalizations', 'attributes': {'locale': locale, **wanted},
                    'relationships': {'appStoreVersion': rel('appStoreVersions', version['id'])}}})['data']
            self.screenshots(loc, lang, locale)
        return version

    def screenshots(self, loc, lang, locale):
        a = self.apple
        files = pictures(lang)
        sums = [hashlib.md5(p.read_bytes()).hexdigest() for p in files]
        sets = a.all(f'/v1/appStoreVersionLocalizations/{loc["id"]}/appScreenshotSets?filter[screenshotDisplayType]={DISPLAY_TYPE}')
        shots = a.all(f'/v1/appScreenshotSets/{sets[0]["id"]}/appScreenshots') if sets else []
        have = [s['attributes'].get('sourceFileChecksum') for s in shots]
        if not self.note(f'{locale} pictures ({DISPLAY_TYPE}, {PICTURE_SIZE[0]}x{PICTURE_SIZE[1]})', have, sums) or not self.write:
            return
        if sets:
            pset = sets[0]
            for shot in shots:
                a.call('DELETE', f'/v1/appScreenshots/{shot["id"]}')
        else:
            pset = a.call('POST', '/v1/appScreenshotSets', {'data': {
                'type': 'appScreenshotSets', 'attributes': {'screenshotDisplayType': DISPLAY_TYPE},
                'relationships': {'appStoreVersionLocalization': rel('appStoreVersionLocalizations', loc['id'])}}})['data']
        for path, checksum in zip(files, sums):
            raw = path.read_bytes()
            shot = a.call('POST', '/v1/appScreenshots', {'data': {
                'type': 'appScreenshots', 'attributes': {'fileName': path.name, 'fileSize': len(raw)},
                'relationships': {'appScreenshotSet': rel('appScreenshotSets', pset['id'])}}})['data']
            for op in shot['attributes'].get('uploadOperations') or []:
                part = raw[op['offset']:op['offset'] + op['length']]
                headers = {h['name']: h['value'] for h in op.get('requestHeaders') or []}
                request = urllib.request.Request(op['url'], data=part, method=op['method'], headers=headers)
                with urllib.request.urlopen(request, timeout=120) as response:
                    response.read()
            a.call('PATCH', f'/v1/appScreenshots/{shot["id"]}', {'data': {
                'type': 'appScreenshots', 'id': shot['id'], 'attributes': {'uploaded': True, 'sourceFileChecksum': checksum}}})
            print(f'    sent {path.name}')
        # Apple checks each picture after the upload: wait for its answer.
        for _ in range(40):
            states = [(s['attributes'].get('assetDeliveryState') or {}) for s in a.all(f'/v1/appScreenshotSets/{pset["id"]}/appScreenshots')]
            failed = [s for s in states if s.get('state') == 'FAILED']
            if failed:
                raise SystemExit(f'{locale}: Apple refused a picture: {json.dumps(failed)[:800]}')
            if states and all(s.get('state') == 'COMPLETE' for s in states):
                print(f'    Apple accepted all {len(states)} pictures for {locale}')
                return
            time.sleep(6)
        raise SystemExit(f'{locale}: Apple had not finished checking the pictures after four minutes. Run the job again later with "check".')

    def build(self, app, version):
        """The newest build of this version: its state and what Apple signed into it; once Apple
        has processed it and it carries everything, it is chosen for the version."""
        a = self.apple
        print('The build:')
        found = a.get(f'/v1/builds?filter[app]={app["id"]}&filter[preReleaseVersion.version]={self.page["version"]}'
                      '&filter[expired]=false&sort=-uploadedDate&limit=5&include=buildBundles&limit[buildBundles]=10')
        builds = found.get('data', [])
        if not builds:
            print(f'  none uploaded yet for version {self.page["version"]}')
            return
        newest = builds[0]
        attrs = newest['attributes']
        state = attrs.get('processingState')
        print(f'  build {attrs.get("version")}: {state}, uploaded {attrs.get("uploadedDate")}, minimum iOS {attrs.get("minOsVersion")}, '
              f'declares non-exempt encryption: {attrs.get("usesNonExemptEncryption")}')
        mine = {r['id'] for r in ((newest.get('relationships') or {}).get('buildBundles') or {}).get('data') or []}
        bundles = [i for i in found.get('included', []) if i['type'] == 'buildBundles' and (not mine or i['id'] in mine)]
        app_bundles = [b for b in bundles if (b.get('attributes') or {}).get('bundleType') in (None, 'APP')] or bundles
        signed = {}
        for bundle in app_bundles:
            for values in ((bundle.get('attributes') or {}).get('entitlements') or {}).values():
                if isinstance(values, dict):
                    signed.update(values)
        missing = []
        if not signed:
            print('  Apple has not listed what it signed into the build yet' + (' (still processing)' if state == 'PROCESSING' else ''))
        for key, wanted in BUILD_ENTITLEMENTS.items():
            if not signed:
                break
            value = str(signed.get(key, ''))
            ok = wanted in value
            print(f'  {"ok      " if ok else "MISSING "} {key}: {value or "(not in the build)"}')
            if not ok:
                missing.append(key)
        if missing:
            self.problems.append('the build lacks ' + ', '.join(missing))
        if state != 'VALID' or missing or not signed:
            if state == 'PROCESSING':
                print('  Apple is still processing it: run the job again in a few minutes to choose it for the version.')
            return
        chosen = (a.get(f'/v1/appStoreVersions/{version["id"]}/build') or {}).get('data') or {}
        if self.note('build chosen for the version', chosen.get('id') and f'build {(chosen.get("attributes") or {}).get("version")}',
                     f'build {attrs.get("version")}') and self.write:
            a.call('PATCH', f'/v1/appStoreVersions/{version["id"]}/relationships/build', {'data': {'type': 'builds', 'id': newest['id']}})

    def review(self, version):
        a = self.apple
        print('Notes for Apple\'s reviewer:')
        wanted = {'notes': self.page['notes'], 'demoAccountRequired': True}
        detail = a.get(f'/v1/appStoreVersions/{version["id"]}/appStoreReviewDetail', ok_missing=True)
        detail = (detail or {}).get('data')
        if detail:
            self.update('appStoreReviewDetails', detail, wanted, 'review:')
            have = detail.get('attributes') or {}
            missing = [k for k in ('demoAccountName', 'demoAccountPassword', 'contactFirstName', 'contactLastName', 'contactPhone', 'contactEmail') if not have.get(k)]
            if missing:
                print(f'  for you on the website (App Review Information): {", ".join(missing)}')
        else:
            self.note('review notes (new)', None, f'{len(self.page["notes"])} characters')
            print('  for you on the website (App Review Information): the reviewer\'s sign-in and your contact details')
            if self.write:
                a.call('POST', '/v1/appStoreReviewDetails', {'data': {
                    'type': 'appStoreReviewDetails', 'attributes': wanted,
                    'relationships': {'appStoreVersion': rel('appStoreVersions', version['id'])}}})

    def price(self, app):
        a = self.apple
        print('Price:')
        schedule = a.get(f'/v1/apps/{app["id"]}/appPriceSchedule', ok_missing=True)
        if schedule and schedule.get('data'):
            prices = a.get(f'/v1/appPriceSchedules/{schedule["data"]["id"]}/manualPrices?include=appPricePoint&limit=50')
            points = [i['attributes'].get('customerPrice') for i in prices.get('included', []) if i['type'] == 'appPricePoints']
            if points and all(float(p) == 0 for p in points):
                print('  same      free')
                return
            print(f'  already set by hand to {points}: left as it is. Set it to Free on the website.')
            return
        self.note('price', None, 'free')
        if not self.write:
            return
        points = a.all(f'/v1/apps/{app["id"]}/appPricePoints?filter[territory]=USA&limit=200')
        free = next((p for p in points if float(p['attributes'].get('customerPrice') or 1) == 0), None)
        if not free:
            raise SystemExit('Apple offered no free price point for the United States.')
        a.call('POST', '/v1/appPriceSchedules', {
            'data': {'type': 'appPriceSchedules', 'relationships': {
                'app': rel('apps', app['id']), 'baseTerritory': rel('territories', 'USA'),
                'manualPrices': {'data': [{'type': 'appPrices', 'id': '${free}'}]}}},
            'included': [{'type': 'appPrices', 'id': '${free}', 'attributes': {'startDate': None},
                          'relationships': {'appPricePoint': rel('appPricePoints', free['id'])}}]})

    def availability(self, app):
        a = self.apple
        print('Countries (every one except China mainland):')
        current = a.get(f'/v1/apps/{app["id"]}/appAvailabilityV2', ok_missing=True)
        if current and current.get('data'):
            items = a.all(f'/v2/appAvailabilities/{current["data"]["id"]}/territoryAvailabilities?include=territory&limit=200')
            wrong = [t for t in items if bool((t.get('attributes') or {}).get('available')) != (territory_of(t) != 'CHN')]
            if not wrong:
                print(f'  same      offered in {sum(1 for t in items if (t.get("attributes") or {}).get("available"))} of {len(items)} countries: every one except China mainland')
                return
            for t in wrong:
                wanted = territory_of(t) != 'CHN'
                self.note(f'available in {territory_of(t)}', not wanted, wanted)
                if self.write:
                    a.call('PATCH', f'/v1/territoryAvailabilities/{t["id"]}', {'data': {
                        'type': 'territoryAvailabilities', 'id': t['id'], 'attributes': {'available': wanted}}})
            return
        territories = [t['id'] for t in a.all('/v1/territories?limit=200')]
        self.note('countries', None, f'{len(territories) - 1} of {len(territories)} (all but CHN)')
        if not self.write:
            return
        a.call('POST', '/v2/appAvailabilities', {
            'data': {'type': 'appAvailabilities', 'attributes': {'availableInNewTerritories': True},
                     'relationships': {'app': rel('apps', app['id']), 'territoryAvailabilities': {
                         'data': [{'type': 'territoryAvailabilities', 'id': f'${{{t}}}'} for t in territories]}}},
            'included': [{'type': 'territoryAvailabilities', 'id': f'${{{t}}}', 'attributes': {'available': t != 'CHN'},
                          'relationships': {'territory': rel('territories', t)}} for t in territories]})


def territory_of(item):
    return (((item.get('relationships') or {}).get('territory') or {}).get('data') or {}).get('id')


def key_text(raw):
    """The key file as pasted, or as base64 on one line."""
    if 'BEGIN PRIVATE KEY' in raw:
        return raw.replace('\r', '').strip() + '\n'
    try:
        text = base64.b64decode(re.sub(r'\s', '', raw)).decode()
    except ValueError:
        text = ''
    if 'BEGIN PRIVATE KEY' not in text:
        raise SystemExit('APPSTORE_API_KEY_P8_BASE64 is not the key file of the "GitHub build" key.')
    return text


def main(argv):
    mode = argv[1] if len(argv) > 1 else 'check'
    if mode not in ('check', 'fill'):
        raise SystemExit('Use: app_store_page.py check|fill [--offline]')
    page = read_listing(LISTING.read_text(encoding='utf-8'))
    problems = check_listing(page)
    for lang in LOCALES:
        print(f'{LOCALES[lang]}: name "{page[lang]["name"]}", subtitle "{page[lang]["subtitle"]}", '
              f'keywords {len(page[lang]["keywords"])}/100, description {len(page[lang]["description"])}/4000, '
              f'{PICTURES} pictures of {PICTURE_SIZE[0]}x{PICTURE_SIZE[1]}')
    print(f'Version {page["version"]}, copyright "{page["copyright"]}", review notes {len(page["notes"])}/4000 characters')
    if problems:
        raise SystemExit('The guide has problems, nothing was sent:\n  ' + '\n  '.join(problems))
    if '--offline' in argv:
        print('Offline: the guide and the pictures are ready. Nothing was sent.')
        return
    missing = [n for n in ('APPSTORE_API_KEY_ID', 'APPSTORE_API_ISSUER_ID', 'APPSTORE_API_KEY_P8_BASE64') if not os.environ.get(n, '').strip()]
    if missing:
        raise SystemExit('Missing repository secret(s): ' + ', '.join(missing) + ' (START-HERE.md, step 4).')
    apple = Apple(os.environ['APPSTORE_API_KEY_ID'].strip(), os.environ['APPSTORE_API_ISSUER_ID'].strip(),
                  key_text(os.environ['APPSTORE_API_KEY_P8_BASE64']),
                  os.environ.get('APP_STORE_CONNECT_API', 'https://api.appstoreconnect.apple.com'))
    work = Page(apple, page, write=(mode == 'fill'))
    work.run()
    if work.problems:
        raise SystemExit('Problems found: ' + '; '.join(work.problems))
    if mode == 'check':
        print(f'\n{len(work.changes)} change(s) to make. Nothing was sent: run with "fill" to make them.')
        return
    print(f'\nMade {len(work.changes)} change(s). Reading everything back:')
    again = Page(apple, page, write=False)
    again.run()
    if again.changes:
        raise SystemExit(f'After filling, {len(again.changes)} item(s) still differ: ' + '; '.join(again.changes))
    print('The App Store page says what APP-STORE-LISTING.md says.')


if __name__ == '__main__':
    main(sys.argv)
