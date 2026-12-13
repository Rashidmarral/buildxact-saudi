<?php

namespace App\Notifications;

use App\Support\NotificationCategory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A single reusable notification: every trigger point (payment received,
 * subscription expiring, team member joined, ...) just supplies
 * title/body/url instead of each needing its own class + view.
 *
 * Which channels it uses is the recipient's choice, per category (see
 * User::wantsNotification()): the in-app bell by default, email if they
 * switch it on. The bell is written immediately; email goes through the
 * queue so a slow mail server never holds up the request.
 */
class GenericNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public readonly string $category;

    public function __construct(
        public readonly string $title,
        public readonly string $body,
        public readonly ?string $url = null,
        public readonly string $icon = 'bell',
        ?string $category = null,
    ) {
        $this->category = NotificationCategory::normalize($category);
    }

    public function via(object $notifiable): array
    {
        if (! method_exists($notifiable, 'wantsNotification')) {
            return ['database'];
        }

        $channels = [];
        if ($notifiable->wantsNotification($this->category, 'app')) {
            $channels[] = 'database';
        }
        if ($notifiable->wantsNotification($this->category, 'email') && ! empty($notifiable->email)) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /** The bell is written inline; only email is queued. */
    public function viaConnections(): array
    {
        return ['database' => 'sync', 'mail' => config('queue.default')];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)->subject($this->title)->line($this->body);

        if ($this->url) {
            $message->action(__('Open'), $this->url);
        }

        return $message;
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'body' => $this->body,
            'url' => $this->url,
            'icon' => $this->icon,
            'category' => $this->category,
        ];
    }
}
