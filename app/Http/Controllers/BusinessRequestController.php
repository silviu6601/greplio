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
        $allowedFields = $this->requestedFields($businessRequest);
        $inputType = (string) data_get($businessRequest->requested_information, 'input_type', 'text');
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
}
