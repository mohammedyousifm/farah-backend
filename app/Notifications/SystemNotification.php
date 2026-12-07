<?php

namespace App\Notifications;

use App\Enums\UserType;
use App\Filament\Provider\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Services\Integrations\Contracts\PushSender;
use Filament\Actions\Action;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * One notification type for everything the platform tells a user
 * (order confirmed, provider approved, document expiring, ...).
 * Stored in the in-app notification centre and pushed to the user's devices.
 * Text is resolved from lang/{ar,en}/notifications.php using the recipient's locale.
 */
class SystemNotification extends Notification
{
    use Queueable;

    public function __construct(
        public string $key,
        public array $params = [],
        public array $data = [],
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'key' => $this->key,
            'title_ar' => __("notifications.{$this->key}.title", $this->params, 'ar'),
            'title_en' => __("notifications.{$this->key}.title", $this->params, 'en'),
            'body_ar' => __("notifications.{$this->key}.body", $this->params, 'ar'),
            'body_en' => __("notifications.{$this->key}.body", $this->params, 'en'),
            'data' => $this->data,
            // The same row shows in the bell of the admin and provider dashboards (Filament's own format).
            'format' => 'filament',
            'title' => __("notifications.{$this->key}.title", $this->params, $locale = $notifiable->locale ?? 'ar'),
            'body' => __("notifications.{$this->key}.body", $this->params, $locale),
            'duration' => 'persistent',
            'actions' => $this->panelActions($notifiable),
            'icon' => 'heroicon-o-bell',
            'iconColor' => 'primary',
            'status' => null,
            'color' => null,
            'view' => null,
            'viewData' => [],
        ];
    }

    /** Store in-app and push to devices. */
    /**
     * In the provider panel's bell a notification about an order opens that order. (The customer app reads
     * `data` and opens its own screens; the admin bell has its own links.)
     */
    private function panelActions(object $notifiable): array
    {
        $orderId = $this->data['order_id'] ?? null;
        if (! $orderId || ($notifiable->type ?? null) !== UserType::Provider) {
            return [];
        }

        try {
            $order = Order::with('provider')->find($orderId);
            if (! $order?->provider) {
                return [];
            }

            return [Action::make('open')
                ->label(__('provider.nav.open_order', [], $notifiable->locale ?? 'ar'))
                ->url(OrderResource::getUrl('view', ['record' => $order->id], panel: 'provider', tenant: $order->provider))
                ->markAsRead()
                ->toArray()];
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    public static function send(object $user, string $key, array $params = [], array $data = []): void
    {
        $notification = new self($key, $params, $data);
        $user->notify($notification);

        // Decisions about a store also reach its owner by e-mail (queued): the bell alone is seen only by
        // someone who is already inside the dashboard. A mail problem never stops the decision itself.
        if (in_array($key, ProviderDecisionMail::KEYS, true) && filled($user->email ?? null)) {
            try {
                $user->notify(new ProviderDecisionMail($key, $params));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $tokens = method_exists($user, 'deviceTokens') ? $user->deviceTokens()->pluck('token')->all() : [];
        if ($tokens !== []) {
            $locale = $user->locale ?? 'ar';
            $title = __("notifications.{$key}.title", $params, $locale);
            $body = __("notifications.{$key}.body", $params, $locale);
            // After the reply has gone out: the push service must not slow the action that triggered it.
            defer(fn () => app(PushSender::class)->send($tokens, $title, $body, $data + ['key' => $key]));
        }
    }
}
