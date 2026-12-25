/*
 * Which device the free characters are used from, so that one person's accounts share one allowance
 * (App\Services\DemoSamePerson, App\Services\DemoLinkedAccounts). One file for the demo page and the
 * studio's free voices: both must send exactly the same, or a second account could start again in the other.
 *
 *   ListenDemoDevice.headers()   a promise of the headers to send with a free voice or its allowance
 */
(function () {
    'use strict';

    // Browser fingerprint for quota abuse prevention
    const fingerprintComponents = {};
    const deviceSignals = { id: '', touch: false };

    async function sha256(str) {
      if (!window.crypto?.subtle || !window.TextEncoder) return str;
      const digest = await window.crypto.subtle.digest('SHA-256', new TextEncoder().encode(str));
      return Array.from(new Uint8Array(digest)).map((v) => v.toString(16).padStart(2, '0')).join('');
    }

    function getCanvasFingerprint() {
      try {
        const canvas = document.createElement('canvas');
        canvas.width = 200; canvas.height = 50;
        const ctx = canvas.getContext('2d');
        if (!ctx) return '';
        ctx.textBaseline = 'top';
        ctx.font = '14px Arial';
        ctx.fillStyle = '#f60';
        ctx.fillRect(125, 1, 62, 20);
        ctx.fillStyle = '#069';
        ctx.fillText('Listen Demo FP 🎵', 2, 15);
        ctx.fillStyle = 'rgba(102, 204, 0, 0.7)';
        ctx.fillText('Listen Demo FP 🎵', 4, 17);
        ctx.strokeStyle = '#2a4';
        ctx.arc(50, 25, 20, 0, Math.PI * 2, true);
        ctx.stroke();
        return canvas.toDataURL();
      } catch (e) { return ''; }
    }

    function getWebGLFingerprint() {
      try {
        const canvas = document.createElement('canvas');
        const gl = canvas.getContext('webgl') || canvas.getContext('experimental-webgl');
        if (!gl) return '';
        const debugInfo = gl.getExtension('WEBGL_debug_renderer_info');
        const vendor = debugInfo ? gl.getParameter(debugInfo.UNMASKED_VENDOR_WEBGL) : '';
        const renderer = debugInfo ? gl.getParameter(debugInfo.UNMASKED_RENDERER_WEBGL) : '';
        const version = gl.getParameter(gl.VERSION) || '';
        const shadingVersion = gl.getParameter(gl.SHADING_LANGUAGE_VERSION) || '';
        const extensions = (gl.getSupportedExtensions() || []).sort().join(',');
        return [vendor, renderer, version, shadingVersion, extensions].join('|');
      } catch (e) { return ''; }
    }

    function getAudioFingerprint() {
      return new Promise((resolve) => {
        try {
          const AudioContext = window.OfflineAudioContext || window.webkitOfflineAudioContext;
          if (!AudioContext) { resolve(''); return; }
          const ctx = new AudioContext(1, 44100, 44100);
          const oscillator = ctx.createOscillator();
          const compressor = ctx.createDynamicsCompressor();
          oscillator.type = 'triangle';
          oscillator.frequency.setValueAtTime(10000, ctx.currentTime);
          compressor.threshold.setValueAtTime(-50, ctx.currentTime);
          compressor.knee.setValueAtTime(40, ctx.currentTime);
          compressor.ratio.setValueAtTime(12, ctx.currentTime);
          compressor.attack.setValueAtTime(0, ctx.currentTime);
          compressor.release.setValueAtTime(0.25, ctx.currentTime);
          oscillator.connect(compressor);
          compressor.connect(ctx.destination);
          oscillator.start(0);
          ctx.startRendering();
          ctx.oncomplete = (event) => {
            try {
              const data = event.renderedBuffer.getChannelData(0);
              let sum = 0;
              for (let i = 4500; i < 5000; i++) sum += Math.abs(data[i]);
              resolve(sum.toString());
            } catch (e) { resolve(''); }
          };
          setTimeout(() => resolve(''), 1000);
        } catch (e) { resolve(''); }
      });
    }

    function getFontsFingerprint() {
      const testFonts = ['Arial', 'Arial Black', 'Calibri', 'Cambria', 'Comic Sans MS', 'Courier New', 'Georgia', 'Helvetica', 'Impact', 'Lucida Console', 'Tahoma', 'Times New Roman', 'Trebuchet MS', 'Verdana', 'Wingdings'];
      const testString = 'mmmmmmmmmmlli';
      const testSize = '72px';
      const baseFonts = ['monospace', 'sans-serif', 'serif'];
      const span = document.createElement('span');
      span.style.cssText = 'position:absolute;left:-9999px;font-size:' + testSize;
      span.textContent = testString;
      document.body.appendChild(span);
      const baseWidths = {};
      for (const base of baseFonts) {
        span.style.fontFamily = base;
        baseWidths[base] = span.offsetWidth;
      }
      const detected = [];
      for (const font of testFonts) {
        let found = false;
        for (const base of baseFonts) {
          span.style.fontFamily = `'${font}',${base}`;
          if (span.offsetWidth !== baseWidths[base]) { found = true; break; }
        }
        if (found) detected.push(font);
      }
      document.body.removeChild(span);
      return detected.join(',');
    }

    function getHardwareFingerprint() {
      return [
        String(navigator.hardwareConcurrency || ''),
        String(navigator.deviceMemory || ''),
        String(navigator.maxTouchPoints || ''),
        navigator.platform || '',
        String(screen.width) + 'x' + String(screen.height),
        String(screen.colorDepth || ''),
        String(window.devicePixelRatio || ''),
        String(screen.availWidth) + 'x' + String(screen.availHeight),
        String(window.outerWidth) + 'x' + String(window.outerHeight),
      ].join('|');
    }

    function getScreenFingerprint() {
      return [
        String(screen.width) + 'x' + String(screen.height),
        String(screen.availWidth) + 'x' + String(screen.availHeight),
        String(screen.colorDepth || ''),
        String(screen.pixelDepth || ''),
        String(window.devicePixelRatio || ''),
        window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light',
        window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'reduced' : 'normal',
      ].join('|');
    }

    function getTimezoneFingerprint() {
      const tz = Intl.DateTimeFormat().resolvedOptions();
      return [
        tz.timeZone || '',
        String(new Date().getTimezoneOffset()),
        tz.locale || '',
      ].join('|');
    }

    // The kind of browser and system, without version numbers.
    function browserFamily() {
      const ua = navigator.userAgent || '';
      const browser = /Edg\//.test(ua) ? 'edge' : /OPR\/|Opera/.test(ua) ? 'opera' : /Firefox\//.test(ua) ? 'firefox'
        : /Chrome\/|CriOS\//.test(ua) ? 'chrome'
        // The iPhone app's web view is Safari's engine, though it does not say "Safari": the same
        // iPhone in Safari and in the app is one device.
        : /Safari\//.test(ua) || /ListenApp\/[^ ]+ \(iOS\)/.test(ua) ? 'safari' : 'other';
      const system = /Windows/.test(ua) ? 'windows' : /Android/.test(ua) ? 'android' : /iPhone|iPad|iPod/.test(ua) ? 'ios'
        : /Mac OS X|Macintosh/.test(ua) ? 'mac' : /CrOS/.test(ua) ? 'chromeos' : /Linux/.test(ua) ? 'linux' : 'other';
      return browser + ':' + system;
    }

    function detectWebDriver() {
      return !!(navigator.webdriver || window.callPhantom || window._phantom || window.__nightmare || document.__selenium_evaluate || document.__webdriver_evaluate || document.__driver_evaluate);
    }

    async function buildFingerprint() {
      // Collect all fingerprint components
      const timezone = getTimezoneFingerprint();
      const hardware = getHardwareFingerprint();
      const screenFp = getScreenFingerprint();
      const canvas = getCanvasFingerprint();
      const webgl = getWebGLFingerprint();
      const fonts = getFontsFingerprint();
      let audio = '';
      try { audio = await getAudioFingerprint(); } catch (e) {}

      // Store components for sending to server
      fingerprintComponents.timezone = timezone;
      fingerprintComponents.hardware = hardware;
      fingerprintComponents.screen = screenFp;
      fingerprintComponents.canvas = await sha256(canvas);
      fingerprintComponents.webgl = await sha256(webgl);
      fingerprintComponents.fonts = await sha256(fonts);
      fingerprintComponents.audio = await sha256(audio);
      fingerprintComponents.webdriver = detectWebDriver() ? 'true' : 'false';

      // The device itself, the same in an incognito window (App\Services\DemoLinkedAccounts):
      // not the window's size, the zoom, the sound test (it can time out) or the
      // browser's version, which change by themselves.
      deviceSignals.touch = (navigator.maxTouchPoints || 0) > 0 || /Mobi|Android|iPhone|iPad|iPod/i.test(navigator.userAgent || '');
      deviceSignals.id = await sha256([
        fingerprintComponents.canvas,
        fingerprintComponents.webgl,
        fingerprintComponents.fonts,
        String(navigator.hardwareConcurrency || ''),
        String(navigator.deviceMemory || ''),
        String(navigator.maxTouchPoints || ''),
        navigator.platform || '',
        Intl.DateTimeFormat().resolvedOptions().timeZone || '',
        browserFamily(),
      ].join('|'));

      // Build primary fingerprint (combination of most stable signals)
      const raw = [
        fingerprintComponents.canvas,
        fingerprintComponents.webgl,
        fingerprintComponents.audio,
        fingerprintComponents.fonts,
        timezone,
        hardware,
        navigator.userAgent || '',
        navigator.language || '',
        Array.isArray(navigator.languages) ? navigator.languages.join(',') : '',
      ].join('|');

      return await sha256(raw);
    }

    async function ensureFingerprint() {
      if (clientFingerprint) return clientFingerprint;
      if (!fingerprintPromise) {
        fingerprintPromise = buildFingerprint()
          .then((fp) => {
            clientFingerprint = String(fp || '').slice(0, 256);
            if (clientFingerprint) {
              // Store full fingerprint data as base64 JSON
              const fpData = btoa(JSON.stringify(fingerprintComponents));
              document.cookie = `listen_demo_fp=${encodeURIComponent(fpData)}; Max-Age=31536000; Path=/; SameSite=Lax`;
              // Also store in localStorage as backup
              try { localStorage.setItem('listen_demo_fp', fpData); } catch (e) {}
              // Also store in IndexedDB as backup
              try {
                const req = indexedDB.open('listen_demo', 1);
                req.onupgradeneeded = () => req.result.createObjectStore('fp');
                req.onsuccess = () => { try { req.result.transaction('fp', 'readwrite').objectStore('fp').put(fpData, 'fingerprint'); } catch (e) {} };
              } catch (e) {}
            }
            return clientFingerprint;
          })
          .catch(() => { clientFingerprint = ''; return ''; });
      }
      return fingerprintPromise;
    }

    // Restore fingerprint from storage on load
    (function restoreFingerprint() {
      try {
        let stored = '';
        // Try localStorage first
        try { stored = localStorage.getItem('listen_demo_fp') || ''; } catch (e) {}
        // Try cookie
        if (!stored) {
          const match = document.cookie.match(/listen_demo_fp=([^;]+)/);
          if (match) stored = decodeURIComponent(match[1]);
        }
        // Parse and restore components
        if (stored) {
          try {
            const data = JSON.parse(atob(stored));
            if (data && typeof data === 'object') {
              Object.assign(fingerprintComponents, data);
            }
          } catch (e) {}
        }
      } catch (e) {}
    })();

    // Build fingerprint on load
    let clientFingerprint = '';
    let fingerprintPromise = null;
    ensureFingerprint();

    window.ListenDemoDevice = {
      headers: async function () {
        try { await ensureFingerprint(); } catch (_e) { /* sent without it */ }
        const headers = {};
        if (clientFingerprint) headers['X-Client-FP'] = clientFingerprint;
        if (deviceSignals.id) {
          headers['X-Client-Device'] = deviceSignals.id;
          headers['X-Client-Device-Touch'] = deviceSignals.touch ? '1' : '0';
        }
        return headers;
      },
    };
})();
