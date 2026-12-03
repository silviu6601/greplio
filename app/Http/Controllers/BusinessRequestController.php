<?php

namespace App\Http\Controllers;

use App\Models\BusinessRequest;
use App\Models\BusinessRequestRecipient;
use App\Services\BusinessManager\BusinessRequestService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class BusinessRequestController extends Controller
{
    public function show(string $requestUuid, string $recipientUuid, BusinessRequestService $requests): View
    {
        [$request, $recipient] = $this->resolve($requestUuid, $recipientUuid);
        $displayStatus = $request->isPending()
            ? 'pending'
            : ($request->status === 'pending' && $request->expires_at?->isPast() ? 'expired' : $request->status);

        return view('business-requests.show', compact('request', 'recipient', 'displayStatus'));
    }

    public function submit(
        Request $request,
        string $requestUuid,
        string $recipientUuid,
        BusinessRequestService $requests,
    ): View {
        [$businessRequest, $recipient] = $this->resolve($requestUuid, $recipientUuid);

        if ($businessRequest->status === 'pending' && $businessRequest->expires_at?->isPast()) {
            $requests->expire($businessRequest);

            return view('business-requests.show', [
                'request' => $businessRequest->refresh(),
                'recipient' => $recipient,
                'displayStatus' => 'expired',
            ]);
        }

        $inputType = (string) data_get($businessRequest->requested_information, 'input_type', 'text');

        if ($inputType === 'adaptive_review') {
            $items = $this->validatedAdaptiveItems($request, $businessRequest);
            $merged = array_replace(
                (array) data_get($businessRequest->response, 'items', []),
                $items,
            );

            if ($businessRequest->isPending()) {
                if ($request->input('intent') === 'progress') {
                    $requests->saveAdaptiveProgress($recipient, $merged);

                    return view('business-requests.show', [
                        'request' => $businessRequest->refresh(),
                        'recipient' => $recipient,
                        'displayStatus' => 'pending',
                        'progressSaved' => true,
                    ]);
                }

                $requests->complete($recipient, [
                    'items' => $merged,
                    'submitted_at' => now()->toIso8601String(),
                ]);
            }

            return view('business-requests.completed', [
                'request' => $businessRequest->refresh(),
            ]);
        }

        $allowedFields = $this->requestedFields($businessRequest);
        $validated = $request->validate([
            'fields' => ['required', 'array', 'min:1'],
            'fields.*' => ['nullable', 'string', 'max:1000'],
            'fields.decision' => match ($inputType) {
                'profile_change_approval' => ['required', 'in:approve,request_changes'],
                'yes_no_not_sure' => ['required', 'in:yes,no,not_sure'],
                'hours_confirmation' => ['required', 'in:confirm,correct'],
                default => ['nullable', 'string'],
            },
        ]);
        $fields = array_intersect_key(
            array_filter($validated['fields'], fn ($value): bool => filled($value)),
            array_flip($allowedFields),
        );

        if ($fields === []) {
            throw ValidationException::withMessages([
                'fields' => __('Please provide at least one of the requested details.'),
            ]);
        }

        if ($inputType === 'profile_change_approval'
            && $fields['decision'] === 'request_changes'
            && blank($fields['comment'] ?? null)) {
            throw ValidationException::withMessages([
                'fields.comment' => __('Please tell me what you would like changed.'),
            ]);
        }

        if ($inputType === 'hours_confirmation'
            && $fields['decision'] === 'correct'
            && blank($fields['opening_hours'] ?? null)) {
            throw ValidationException::withMessages([
                'fields.opening_hours' => __('Please tell me the correct opening hours.'),
            ]);
        }

        if ($businessRequest->isPending()) {
            $requests->complete($recipient, [
                'fields' => $fields,
                'submitted_at' => now()->toIso8601String(),
            ]);
        }

        return view('business-requests.completed', [
            'request' => $businessRequest->refresh(),
        ]);
    }

    /**
     * @return array{0: BusinessRequest, 1: BusinessRequestRecipient}
     */
    private function resolve(string $requestUuid, string $recipientUuid): array
    {
        $businessRequest = BusinessRequest::query()
            ->where('uuid', $requestUuid)
            ->with(['location', 'recipients'])
            ->firstOrFail();
        $recipient = $businessRequest->recipients
            ->firstWhere('uuid', $recipientUuid);

        abort_unless($recipient instanceof BusinessRequestRecipient, 404);

        return [$businessRequest, $recipient];
    }

    /**
     * @return array<int, string>
     */
    private function requestedFields(BusinessRequest $request): array
    {
        return collect(data_get($request->requested_information, 'fields', []))
            ->filter(fn ($field): bool => is_string($field) && $field !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<string, array{decision: string, comment: string, correction: string}>
     */
    private function validatedAdaptiveItems(Request $request, BusinessRequest $businessRequest): array
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.decision' => ['nullable', 'string', 'max:30'],
            'items.*.comment' => ['nullable', 'string', 'max:1000'],
            'items.*.correction' => ['nullable', 'string', 'max:2000'],
            'items.*.value' => ['nullable', 'string', 'max:750'],
            'items.*.values' => ['nullable', 'array'],
            'items.*.values.*' => ['nullable', 'string', 'max:200'],
            'items.*.url' => ['nullable', 'url:http,https', 'max:2048'],
            'items.*.phone' => ['nullable', 'string', 'regex:/^\+?[1-9]\d{6,14}$/'],
            'items.*.hours' => ['nullable', 'array'],
            'items.*.media' => ['nullable', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:10240'],
        ]);
        $definitions = collect((array) data_get($businessRequest->requested_information, 'items', []))
            ->filter(fn ($item): bool => is_array($item) && filled($item['id'] ?? null))
            ->keyBy('id');
        $items = [];

        foreach ((array) $validated['items'] as $itemId => $submitted) {
            $definition = $definitions->get((string) $itemId);
            $decision = (string) ($submitted['decision'] ?? '');

            if (! is_array($definition) || ! in_array($decision, (array) ($definition['options'] ?? []), true)) {
                continue;
            }

            if ($decision === 'request_changes' && blank($submitted['comment'] ?? null)) {
                throw ValidationException::withMessages([
                    'items.'.$itemId.'.comment' => __('Please tell me what you would like changed.'),
                ]);
            }

            if ($decision === 'correct' && blank($submitted['correction'] ?? null)) {
                throw ValidationException::withMessages([
                    'items.'.$itemId.'.correction' => __('Please provide the correct information.'),
                ]);
            }

            $inputType = (string) ($definition['input_type'] ?? 'text');

            if ($inputType === 'phone' && $decision === 'yes' && blank($submitted['phone'] ?? null)) {
                throw ValidationException::withMessages([
                    'items.'.$itemId.'.phone' => __('Please enter a valid public phone number.'),
                ]);
            }

            if ($inputType === 'url' && $decision === 'yes' && blank($submitted['url'] ?? null)) {
                throw ValidationException::withMessages([
                    'items.'.$itemId.'.url' => __('Please enter a valid website URL, or choose No website.'),
                ]);
            }

            if ($inputType === 'media' && $decision === 'yes' && blank($submitted['media'] ?? null)) {
                throw ValidationException::withMessages([
                    'items.'.$itemId.'.media' => __('Please upload a real photograph before saving this item.'),
                ]);
            }

            if ($inputType === 'hours' && $decision === 'confirm') {
                foreach ((array) ($submitted['hours'] ?? []) as $day => $interval) {
                    if (! is_array($interval) || blank($interval['open_time'] ?? null) || blank($interval['close_time'] ?? null)) {
                        throw ValidationException::withMessages([
                            'items.'.$itemId.'.hours.'.$day => __('Each open day needs an opening and closing time.'),
                        ]);
                    }
                }
            }

            if (in_array($inputType, ['enum', 'multi_enum'], true) && filled($definition['allowed_values'] ?? null)) {
                $allowed = array_map('strval', (array) $definition['allowed_values']);
                $selected = $inputType === 'enum'
                    ? [(string) ($submitted['value'] ?? '')]
                    : array_map('strval', (array) ($submitted['values'] ?? []));
                $invalid = array_values(array_diff(array_filter($selected, fn ($v): bool => $v !== ''), $allowed));

                if ($invalid !== []) {
                    throw ValidationException::withMessages([
                        'items.'.$itemId.'.value' => __('One or more selected values are not currently supported.'),
                    ]);
                }
            }

            $items[(string) $itemId] = [
                'decision' => $decision,
                'comment' => (string) ($submitted['comment'] ?? ''),
                'correction' => (string) ($submitted['correction'] ?? ''),
                'value' => (string) ($submitted['value'] ?? ''),
                'values' => array_values((array) ($submitted['values'] ?? [])),
                'url' => (string) ($submitted['url'] ?? ''),
                'phone' => (string) ($submitted['phone'] ?? ''),
                'hours' => (array) ($submitted['hours'] ?? []),
                'media' => $request->file('items.'.$itemId.'.media') ? $request->file('items.'.$itemId.'.media')->store('business-requests/media', 'local') : null,
            ];
        }

        if ($items === []) {
            throw ValidationException::withMessages([
                'items' => __('Please record at least one decision, or choose Save for later on every item.'),
            ]);
        }

        return $items;
    }
}
