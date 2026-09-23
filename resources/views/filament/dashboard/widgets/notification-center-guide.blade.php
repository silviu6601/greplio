<div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">Browser notifications</h2>
    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">Get important Greplio alerts even when this tab isn't open.</p>
<div id="greplio-browser-state" class="mt-3 text-sm text-gray-700 dark:text-gray-300">Checking this device…</div>
    <div id="greplio-ios-steps" class="mt-3 hidden rounded-lg bg-gray-50 p-3 text-xs text-gray-600 dark:bg-white/5 dark:text-gray-300">
        To receive Greplio notifications on this iPhone, add Greplio to your Home Screen first:
        <ol class="mt-1 list-decimal space-y-0.5 pl-4">
            <li>Open Greplio in your browser.</li>
            <li>Use Share.</li>
            <li>Choose Add to Home Screen.</li>
            <li>Open Greplio from the new Home Screen icon.</li>
            <li>Return to Notifications.</li>
            <li>Tap Enable notifications.</li>
        </ol>
    </div>
    <button id="greplio-enable-push" type="button" class="mt-3 hidden rounded-lg bg-sky-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-sky-500">Enable browser notifications</button>
</div>

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
  var box = document.getElementById('greplio-browser-state');
  var steps = document.getElementById('greplio-ios-steps');
  var button = document.getElementById('greplio-enable-push');
  if (!box || !('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
    box.textContent = "Browser notifications aren't supported here.";
    return;
  }
  function detect() {
    var ua = navigator.userAgent || '';
    var platform = ua.match(/iPhone|iPad|iPod/i) ? 'ios' : (ua.match(/Android/i) ? 'android' : (ua.match(/Windows/i) ? 'windows' : ''));
    return { browser: ua.match(/Edg/i) ? 'edge' : (ua.match(/Firefox/i) ? 'firefox' : (ua.match(/Chrome|CriOS/i) ? 'chrome' : (ua.match(/Safari/i) ? 'safari' : ''))), platform: platform };
  }
  var d = detect();
  /*
   * The state must always resolve. A failed, blocked or slow /web-push/state
   * request used to leave the panel on "Checking this device…" forever, so the
   * fallback below answers from the browser permission we already have.
   */
  function fallback() {
    if (Notification.permission === 'denied') {
      box.textContent = "Browser notifications are blocked in your browser settings.";
      return;
    }
    if (Notification.permission === 'granted') {
      box.textContent = 'Enabled on this device.';
      return;
    }
    box.textContent = 'Not enabled on this device.';
    button.classList.remove('hidden');
  }
  function requestState() {
    var controller = typeof AbortController === 'function' ? new AbortController() : null;
    var timer = setTimeout(function () { if (controller) controller.abort(); }, 6000);
    return fetch('/web-push/state', {
      headers: {
        'X-Browser-Family': d.browser,
        'X-Platform': d.platform,
        'X-Standalone': window.matchMedia('(display-mode: standalone)').matches ? 'true' : 'false',
        'X-Permission': Notification.permission,
        'Accept': 'application/json'
      },
      signal: controller ? controller.signal : undefined
    }).then(function (r) { if (! r.ok) throw new Error('state '+r.status); return r.json(); })
      .finally(function () { clearTimeout(timer); });
  }
  requestState().then(function (state) {
    if (state.ios_home_screen_guidance_required) {
      box.textContent = "To receive Greplio notifications on this iPhone, add Greplio to your Home Screen first.";
      steps.classList.remove('hidden');
      return;
    }
    if (state.platform_state === 'unsupported_browser') {
      box.textContent = "Browser notifications aren't supported here.";
      return;
    }
    if (Notification.permission === 'denied') {
      box.textContent = "Browser notifications are blocked in your browser settings.";
      return;
    }
    if (state.active_devices > 0 && Notification.permission === 'granted') {
      box.textContent = 'Enabled on ' + state.active_devices + ' device' + (state.active_devices === 1 ? '' : 's') + '.';
      return;
    }
    box.textContent = 'Enable notifications on this device.';
    button.classList.remove('hidden');
  }).catch(fallback);
  button.addEventListener('click', function () {
    Notification.requestPermission().then(function (permission) {
      if (permission !== 'granted') {
        box.textContent = "Browser notifications are blocked in your browser settings.";
        return;
      }
      navigator.serviceWorker.register('/greplio-sw.js').then(function () {
        return navigator.serviceWorker.ready;
      }).then(function (reg) {
        return fetch('/web-push/state', { headers: { 'Accept': 'application/json' } }).then(function (r) { return r.json(); });
      }).then(function (state) {
        if (!state.vapid_public_key) {
          box.textContent = 'Browser notifications are not ready yet.';
          return;
        }
        var key = state.vapid_public_key.replace(/-/g, '+').replace(/_/g, '/');
        while (key.length % 4) { key += '='; }
        var raw = atob(key);
        var bytes = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) { bytes[i] = raw.charCodeAt(i); }
        return navigator.serviceWorker.ready.then(function (reg) {
          return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: bytes });
        }).then(function (sub) {
          return fetch('/web-push/subscribe', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]') ? document.querySelector('meta[name="csrf-token"]').content : '', 'Accept': 'application/json' },
            body: JSON.stringify({ endpoint: sub.endpoint, p256dh: btoa(String.fromCharCode.apply(null, new Uint8Array(sub.getKey('p256dh')))), auth: btoa(String.fromCharCode.apply(null, new Uint8Array(sub.getKey('auth')))), device_label: 'This device' })
          });
        });
      }).then(function () {
        box.textContent = 'Enabled on this device.';
        button.classList.add('hidden');
      }).catch(function () {
        box.textContent = 'Browser notifications could not be enabled on this device.';
      });
    });
  });
});
</script>
@endpush
