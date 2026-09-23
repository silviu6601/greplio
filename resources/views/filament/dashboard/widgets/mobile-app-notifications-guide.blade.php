<x-filament-widgets::widget>
    <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5" data-mobile-app-guide>
        <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Mobile app notifications') }}</h2>
        <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
            {{ __('Your own device (:name). This is your personal mobile connection, not a workspace default.', ['name' => auth()->user()?->name ?? __('you')]) }}
        </p>

        <div id="greplio-mobile-status" class="mt-3 text-sm text-gray-700 dark:text-gray-300">{{ __('Checking connection…') }}</div>

        <div id="greplio-mobile-categories" class="mt-3 hidden">
            <p class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Alert types sent to your phone') }}</p>
            <div id="greplio-mobile-category-list" class="mt-2 grid gap-1.5 sm:grid-cols-2"></div>
        </div>

        <div id="greplio-mobile-actions" class="mt-3 flex flex-wrap gap-2">
            <button id="greplio-mobile-setup" type="button" class="hidden rounded-lg bg-sky-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-sky-500">{{ __('Set up mobile notifications') }}</button>
            <button id="greplio-mobile-test" type="button" class="hidden rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-emerald-500">{{ __('Send test notification') }}</button>
            <button id="greplio-mobile-reset" type="button" class="hidden rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">{{ __('Reset mobile connection') }}</button>
            <button id="greplio-mobile-disconnect" type="button" class="hidden rounded-lg border border-rose-200 px-3 py-1.5 text-xs font-medium text-rose-600 hover:bg-rose-50 dark:border-rose-800 dark:text-rose-300 dark:hover:bg-rose-950">{{ __('Disconnect mobile app') }}</button>
        </div>

        <div id="greplio-mobile-setup-details" class="mt-3 hidden rounded-lg bg-gray-50 p-4 text-xs text-gray-700 ring-1 ring-gray-200 dark:bg-white/5 dark:text-gray-200 dark:ring-gray-800">
            <p class="font-medium text-gray-950 dark:text-white">{{ __('Connect your phone (one-time setup)') }}</p>
            <ol class="mt-2 list-decimal space-y-1 pl-4">
                <li>{{ __('Install the free ntfy app from the App Store (iPhone) or Google Play / F-Droid (Android).') }}</li>
                <li id="greplio-mobile-server-step">{{ __('Open ntfy and add the Greplio notification server shown below.') }}</li>
                <li>{{ __('Add the private Greplio topic shown below.') }}</li>
                <li>{{ __('Sign in with the Greplio username and password shown below.') }}</li>
                <li>{{ __('Come back and tap “Send test notification” to confirm.') }}</li>
            </ol>
            <div class="mt-3 space-y-2">
                <div>
                    <span class="font-medium text-gray-950 dark:text-white">{{ __('Server address') }}</span>
                    <div id="greplio-mobile-server" class="mt-0.5 break-all font-mono"></div>
                </div>
                <div>
                    <span class="font-medium text-gray-950 dark:text-white">{{ __('Topic') }}</span>
                    <div id="greplio-mobile-topic" class="mt-0.5 break-all font-mono"></div>
                </div>
                <div>
                    <span class="font-medium text-gray-950 dark:text-white">{{ __('Username') }}</span>
                    <div id="greplio-mobile-username" class="mt-0.5 break-all font-mono"></div>
                </div>
                <div>
                    <span class="font-medium text-gray-950 dark:text-white">{{ __('Password') }}</span>
                    <div id="greplio-mobile-password" class="mt-0.5 break-all font-mono"></div>
                </div>
                <div id="greplio-mobile-rotate-note" class="hidden text-amber-700 dark:text-amber-300">
                    {{ __('Your password was reset. Existing phones must reconnect with the new password.') }}
                </div>
                <p class="text-amber-700 dark:text-amber-300">{{ __('Save these details now — for security they will not be shown again.') }}</p>
            </div>
        </div>
    </div>

    @push('scripts')
    <script>
    document.addEventListener('DOMContentLoaded', function () {
      var root = document.getElementById('greplio-mobile-status');
      var actions = document.getElementById('greplio-mobile-actions');
      var categoriesBox = document.getElementById('greplio-mobile-categories');
      var categoryList = document.getElementById('greplio-mobile-category-list');
      var details = document.getElementById('greplio-mobile-setup-details');
      var setupBtn = document.getElementById('greplio-mobile-setup');
      var testBtn = document.getElementById('greplio-mobile-test');
      var resetBtn = document.getElementById('greplio-mobile-reset');
      var disconnectBtn = document.getElementById('greplio-mobile-disconnect');
      var serverEl = document.getElementById('greplio-mobile-server');
      var serverStep = document.getElementById('greplio-mobile-server-step');
      var topicEl = document.getElementById('greplio-mobile-topic');
      var userEl = document.getElementById('greplio-mobile-username');
      var passEl = document.getElementById('greplio-mobile-password');
      var rotateNote = document.getElementById('greplio-mobile-rotate-note');
      if (!root) { return; }

      var tenantMatch = window.location.pathname.match(/\/dashboard\/([0-9a-f-]{36})\//);
      var tenant = tenantMatch ? tenantMatch[1] : '';
      var base = tenant ? '/dashboard/' + tenant + '/ntfy' : '';

      function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.content : '';
      }

      function post(path, body) {
        return fetch(base + path, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': csrfToken()
          },
          body: body ? JSON.stringify(body) : undefined
        }).then(function (response) {
          return response.json().then(function (data) {
            if (!response.ok) {
              throw new Error(data.error || 'request_failed');
            }
            return data;
          });
        });
      }

      function setStatus(text) {
        root.textContent = text;
      }

      function showCredentialForm(data, rotated) {
        if (data.display_base_url) {
          serverEl.textContent = data.display_base_url;
        } else {
          serverEl.textContent = data.server_hint || '';
        }
        topicEl.textContent = data.topic_name || '';
        userEl.textContent = data.credentials.username;
        passEl.textContent = data.credentials.password;
        if (rotated) { rotateNote.classList.remove('hidden'); } else { rotateNote.classList.add('hidden'); }
        details.classList.remove('hidden');
      }

      function renderCategories(list) {
        if (!list || !list.length) { categoriesBox.classList.add('hidden'); return; }
        categoriesBox.classList.remove('hidden');
        categoryList.textContent = '';
        list.forEach(function (item) {
          var label = document.createElement('label');
          label.className = 'flex items-center justify-between gap-2 rounded-md bg-gray-50 px-2.5 py-1.5 text-xs text-gray-700 dark:bg-white/5 dark:text-gray-200';
          label.textContent = item.label;
          var toggle = document.createElement('input');
          toggle.type = 'checkbox';
          toggle.checked = item.enabled;
          toggle.className = 'rounded border-gray-300 text-sky-600 focus:ring-sky-500';
          toggle.addEventListener('change', function () {
            post('/preference', { category: item.key, enabled: toggle.checked }).catch(function () {
              toggle.checked = !toggle.checked;
            });
          });
          label.appendChild(toggle);
          categoryList.appendChild(label);
        });
      }

      function loadState() {
        fetch(base + '/state', { headers: { 'Accept': 'application/json' } }).then(function (response) {
          return response.json();
        }).then(function (state) {
          if (!state.configured) {
            setStatus('Mobile app notifications are not available yet.');
            return;
          }
          if (!state.server_reachable) {
            setStatus('Greplio’s mobile notification service is temporarily unavailable. Please try again later.');
            return;
          }
          if (state.connected) {
            setStatus((state.readiness && state.readiness.label ? state.readiness.label : 'Connected') + '. ' + (state.readiness && state.readiness.hint ? state.readiness.hint : 'Important alerts can be sent to this phone.'));
            setupBtn.classList.add('hidden');
            testBtn.classList.remove('hidden');
            resetBtn.classList.remove('hidden');
            disconnectBtn.classList.remove('hidden');
          } else {
            setStatus((state.readiness && state.readiness.label ? state.readiness.label : 'Ready to connect') + '. ' + (state.readiness && state.readiness.hint ? state.readiness.hint : 'Connect a phone to receive Greplio alerts.'));
            setupBtn.classList.remove('hidden');
            testBtn.classList.add('hidden');
            resetBtn.classList.add('hidden');
            disconnectBtn.classList.add('hidden');
          }
          renderCategories(state.categories);
        }).catch(function () {
          setStatus('Mobile app notifications could not be checked right now.');
        });
      }

      if (!base) {
        setStatus('Mobile app notifications could not be checked right now.');
        return;
      }

      setupBtn.addEventListener('click', function () {
        setStatus('Creating your private mobile notification connection…');
        post('/setup').then(function (data) {
          setStatus('Mobile app connected. Follow the steps below to finish setup on your phone.');
          setupBtn.classList.add('hidden');
          testBtn.classList.remove('hidden');
          resetBtn.classList.remove('hidden');
          disconnectBtn.classList.remove('hidden');
          showCredentialForm(data, false);
          return fetch(base + '/state', { headers: { 'Accept': 'application/json' } }).then(function (r) { return r.json(); });
        }).then(function (state) {
          renderCategories(state.categories);
        }).catch(function (e) {
          setStatus(e.message === 'already_connected' ? 'Mobile app is already connected.' : 'Mobile app setup failed. Please try again.');
        });
      });

      testBtn.addEventListener('click', function () {
        setStatus('Sending a test message…');
        post('/test').then(function () {
          setStatus('Test message sent. Check your phone to confirm it arrived.');
        }).catch(function (e) {
          setStatus(e.message === 'rate_limited' ? 'Too many test messages were sent recently. Please try again later.' : 'The test message could not be sent. Please try again.');
        });
      });

      resetBtn.addEventListener('click', function () {
        if (!window.confirm('Reset the mobile app connection? Existing phones must reconnect with the new password.')) { return; }
        setStatus('Resetting your mobile connection…');
        post('/rotate').then(function (data) {
          setStatus('Mobile app connection reset. Reconnect your phone with the new password below.');
          showCredentialForm(data, true);
        }).catch(function () {
          setStatus('The mobile connection could not be reset. Please try again.');
        });
      });

      disconnectBtn.addEventListener('click', function () {
        if (!window.confirm('Disconnect the mobile app? Greplio will stop sending alerts to your phone until you set it up again.')) { return; }
        setStatus('Disconnecting…');
        post('/disconnect').then(function () {
          setStatus('Mobile app disconnected. You can set it up again at any time.');
          details.classList.add('hidden');
          loadState();
        }).catch(function () {
          setStatus('The mobile app could not be disconnected. Please try again.');
        });
      });

      loadState();
    });
    </script>
    @endpush
</x-filament-widgets::widget>
