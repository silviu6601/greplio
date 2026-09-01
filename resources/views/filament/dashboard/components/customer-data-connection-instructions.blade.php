<div class="space-y-4 text-sm">
    @php
        $revealedToken = session()->pull('customer_data_created_token');
        $endpoint = route('customer-data.ingest');
        $examplePayload = json_encode([
            'events' => [
                [
                    'external_event_id' => 'visit-12345',
                    'event_type' => 'visit_completed',
                    'external_location_key' => 'main-branch',
                    'first_name' => 'Ana',
                    'last_name' => 'Popescu',
                    'email' => 'ana@example.com',
                    'occurred_at' => '2026-09-01T10:00:00+00:00',
                    'email_permission_state' => 'granted',
                    'sms_permission_state' => 'not_provided',
                    'permission_source' => 'booking_software_checkout',
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    @endphp

    @if ($revealedToken !== null)
        <div class="rounded-xl border border-warning-300 bg-warning-50 p-4">
            <p class="font-semibold text-warning-700">Integration token — copy it now. It will never be shown again.</p>
            <div class="mt-2 flex items-center gap-2" x-data="{ copied: false }">
                <code class="break-all rounded bg-white px-3 py-2 text-xs">{{ $revealedToken }}</code>
                <button type="button" class="btn btn-sm" @click="navigator.clipboard.writeText('{{ $revealedToken }}'); copied = true"
                    x-text="copied ? 'Copied' : 'Copy'"></button>
            </div>
        </div>
    @endif

    <div>
        <p class="font-semibold">Endpoint</p>
        <p class="mt-1">Send an authenticated POST request to:</p>
        <pre class="mt-2 overflow-x-auto rounded bg-gray-100 p-3 text-xs">{{ $endpoint }}</pre>
        <p class="mt-2 text-gray-600">Header: <code>Authorization: Bearer &lt;token&gt;</code> · Content-Type: <code>application/json</code></p>
    </div>

    <div>
        <p class="font-semibold">Example payload</p>
        <pre class="mt-2 overflow-x-auto rounded bg-gray-100 p-3 text-xs">{{ $examplePayload }}</pre>
        <ul class="mt-2 list-disc space-y-1 pl-5 text-gray-600">
            <li>Only completed interaction types are accepted (visit_completed, appointment_completed, service_completed, purchase_completed, stay_completed, manual_customer_event).</li>
            <li>external_event_id makes delivery idempotent — replays never duplicate recipients.</li>
            <li>Locations resolve via <code>location_id</code> or an <code>external_location_key</code> mapped above. Unmapped events are stored as unresolved.</li>
            <li>Clinical, financial, or purchase-content fields are rejected and never stored.</li>
            <li>SMS requires explicit <code>sms_permission_state: "granted"</code> — an unknown permission is never SMS-eligible.</li>
        </ul>
    </div>

    <div>
        <p class="font-semibold">Ingestion status</p>
        <dl class="mt-2 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div><dt class="text-gray-500">Events received</dt><dd class="text-lg font-semibold">{{ number_format((int) ($connection->events_received ?? 0)) }}</dd></div>
            <div><dt class="text-gray-500">Accepted</dt><dd class="text-lg font-semibold">{{ number_format((int) ($connection->events_accepted ?? 0)) }}</dd></div>
            <div><dt class="text-gray-500">Duplicates</dt><dd class="text-lg font-semibold">{{ number_format((int) ($connection->events_duplicate ?? 0)) }}</dd></div>
            <div><dt class="text-gray-500">Invalid / unresolved</dt><dd class="text-lg font-semibold">{{ number_format((int) ($connection->events_invalid ?? 0) + (int) ($connection->events_unresolved ?? 0)) }}</dd></div>
            <div><dt class="text-gray-500">Recipients created</dt><dd class="text-lg font-semibold">{{ number_format((int) ($connection->recipients_created ?? 0)) }}</dd></div>
            <div><dt class="text-gray-500">Recipients updated</dt><dd class="text-lg font-semibold">{{ number_format((int) ($connection->recipients_updated ?? 0)) }}</dd></div>
            <div><dt class="text-gray-500">Last ingestion</dt><dd class="text-lg font-semibold">{{ $connection?->last_ingestion_at?->toDateTimeString() ?? 'Never' }}</dd></div>
        </dl>
    </div>
</div>
