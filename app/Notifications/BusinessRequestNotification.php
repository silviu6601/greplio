<?php

namespace App\Notifications;

use App\Models\BusinessRequestRecipient;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

class BusinessRequestNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly BusinessRequestRecipient $recipient,
        public readonly string $actionUrl,
        public readonly bool $isReminder = false,
    ) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $request = $this->recipient->request;
        $location = $request->location;
        $optOutUrl = URL::temporarySignedRoute(
            'notification-preferences.business-requests.show',
            now()->addDays(90),
            ['user' => $notifiable->getKey()],
        );
        $subject = $this->isReminder
            ? "A quick reminder about {$location?->name}"
            : "I need your help with {$location?->name}";

        return (new MailMessage)
            ->subject($subject)
            ->greeting('Hello,')
            ->line($request->reason)
            ->line(data_get($request->requested_information, 'details', 'I have prepared one quick action for you.'))
            ->action($this->isReminder ? 'Review request again' : 'Review request', $this->actionUrl)
            ->line('This secure link expires with the request. You can complete it without signing in.')
            ->line("If you no longer want these profile questions by email, you can [change your preference]({$optOutUrl}).");
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'business_request_id' => $this->recipient->business_request_id,
            'recipient_id' => $this->recipient->getKey(),
            'reminder' => $this->isReminder,
        ];
    }
}
