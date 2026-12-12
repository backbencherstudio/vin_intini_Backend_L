<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Subscription;
use App\Models\Transaction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * The email a member gets when their subscription changes: started, renewed, set to end,
 * resumed, payment failed, ended or refunded. Every event uses the shared Mind Unite email design.
 */
class SubscriptionUpdateNotification extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    public const STARTED = 'started';

    public const RENEWED = 'renewed';

    public const CANCELLATION_SCHEDULED = 'cancellation_scheduled';

    public const RESUMED = 'resumed';

    public const PAYMENT_FAILED = 'payment_failed';

    public const ENDED = 'ended';

    public const REFUNDED = 'refunded';

    /** Who or what caused the change. */
    public const BY_MEMBER = 'member';

    public const BY_ADMIN = 'admin';

    public const BY_STORE = 'store';

    public const BY_SYSTEM = 'system';

    /** Why a subscription ended. */
    public const ENDED_PERIOD_OVER = 'period_over';

    public const ENDED_BY_ADMIN = 'admin';

    public const ENDED_PAYMENT_FAILED = 'payment_failed';

    public const ENDED_REFUNDED = 'refunded';

    /**
     * @param  array{by?: string, reason?: string}  $context
     */
    public function __construct(
        public string $event,
        public Subscription $subscription,
        public ?Transaction $transaction = null,
        public array $context = [],
    ) {
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $content = $this->content();

        return (new MailMessage)
            ->subject($content['subject'].' - Mind Unite')
            ->view('emails.subscription_update', [
                ...$content,
                'name' => $notifiable->first_name ?: 'there',
            ]);
    }

    /**
     * @return array{subject: string, heading: string, paragraphs: list<string>, rows: array<string, string>, badge: ?string, tone: string, buttonLabel: ?string, buttonUrl: ?string, note: ?string}
     */
    public function content(): array
    {
        $plan = $this->subscription->plan?->name ?? 'Mind Unite';
        $isStore = $this->subscription->platform === 'revenuecat';
        $storeName = strtoupper((string) $this->subscription->store) === 'PLAY_STORE' ? 'Google Play' : 'the App Store';
        $billingUrl = $this->frontendUrl('/mu/settings/billing-history');
        $plansUrl = $this->frontendUrl('/mu/subscription');
        $renewsOn = $this->date($this->subscription->current_period_end);
        $endsOn = $this->date($this->subscription->ends_at ?? $this->subscription->current_period_end);
        $manageNote = $isStore
            ? "You can manage or cancel this subscription anytime in your {$storeName} subscription settings."
            : 'You can cancel anytime from Settings → Billing History. You keep your benefits until the end of the period you paid for.';

        $base = [
            'rows' => [],
            'badge' => null,
            'tone' => 'success',
            'buttonLabel' => null,
            'buttonUrl' => null,
            'note' => null,
        ];

        return match ($this->event) {
            self::STARTED => [
                ...$base,
                'subject' => "Welcome to {$plan}",
                'heading' => "Welcome to {$plan}!",
                'paragraphs' => [
                    "Thank you for subscribing. Your payment went through and your {$plan} plan is now active, so all of its features are unlocked on your account.",
                ],
                'rows' => array_filter([
                    'Plan' => $plan,
                    'Price' => $this->price(),
                    'Payment method' => $this->paymentMethod(),
                    'Started on' => $this->date($this->subscription->current_period_start ?? now()),
                    'Renews on' => $this->subscription->cancel_at_period_end ? null : $renewsOn,
                ]),
                'badge' => 'Active',
                'buttonLabel' => 'View billing history',
                'buttonUrl' => $billingUrl,
                'note' => 'Your subscription renews automatically at the price above until you cancel. '.$manageNote,
            ],
            self::RENEWED => [
                ...$base,
                'subject' => "Payment received for {$plan}",
                'heading' => 'Your subscription has renewed',
                'paragraphs' => [
                    "We received your payment and your {$plan} plan continues without interruption. Here is your receipt summary.",
                ],
                'rows' => array_filter([
                    'Invoice' => $this->transaction?->invoiceNumber(),
                    'Plan' => $plan,
                    'Amount paid' => $this->money($this->transaction?->amount),
                    'Payment method' => $this->paymentMethod(),
                    'Paid on' => $this->date($this->transaction?->paid_at ?? now()),
                    'Billing period' => $this->period(),
                    'Next renewal' => $this->subscription->cancel_at_period_end ? null : $renewsOn,
                ]),
                'badge' => 'Paid',
                'buttonLabel' => $isStore ? null : 'View receipt',
                'buttonUrl' => $isStore ? null : $billingUrl,
                'note' => $manageNote,
            ],
            self::CANCELLATION_SCHEDULED => [
                ...$base,
                'subject' => "Your {$plan} subscription will end on {$endsOn}",
                'heading' => ($this->context['by'] ?? null) === self::BY_ADMIN
                    ? 'Your subscription has been canceled'
                    : 'Your cancellation is confirmed',
                'paragraphs' => [
                    match ($this->context['by'] ?? null) {
                        self::BY_ADMIN => "Our team has canceled your {$plan} subscription. You won't be charged again, and you keep your benefits until {$endsOn}.",
                        self::BY_STORE => "You turned off auto-renew in {$storeName}. You won't be charged again, and you keep your benefits until {$endsOn}.",
                        default => "Your {$plan} subscription won't renew. You won't be charged again, and you keep your benefits until {$endsOn}.",
                    },
                ],
                'rows' => [
                    'Plan' => $plan,
                    'Benefits until' => $endsOn,
                    'Next charge' => 'None',
                ],
                'badge' => "Won't renew",
                'tone' => 'warning',
                'buttonLabel' => $isStore ? null : 'Keep my subscription',
                'buttonUrl' => $isStore ? null : $billingUrl,
                'note' => ($this->context['by'] ?? null) === self::BY_ADMIN
                    ? 'If you think this is a mistake, reply to this email or contact us and we will look into it.'
                    : ($isStore
                        ? "Changed your mind? Turn auto-renew back on in your {$storeName} subscription settings before {$endsOn}."
                        : "Changed your mind? Choose \"Keep Subscription\" in Settings → Billing History before {$endsOn}."),
            ],
            self::RESUMED => [
                ...$base,
                'subject' => "Your {$plan} subscription will continue",
                'heading' => 'Your subscription will continue',
                'paragraphs' => [
                    "Good news: your {$plan} subscription is active again and will renew as usual. Nothing else changes.",
                ],
                'rows' => array_filter([
                    'Plan' => $plan,
                    'Price' => $this->price(),
                    'Next renewal' => $renewsOn,
                ]),
                'badge' => 'Active',
                'buttonLabel' => $isStore ? null : 'View billing',
                'buttonUrl' => $isStore ? null : $billingUrl,
                'note' => $manageNote,
            ],
            self::PAYMENT_FAILED => [
                ...$base,
                'subject' => "Action needed: we couldn't renew your {$plan} subscription",
                'heading' => "We couldn't process your payment",
                'paragraphs' => [
                    "We tried to charge you for your {$plan} renewal, but the payment didn't go through. Your benefits stay on for now while we try again.",
                    $isStore
                        ? "Please check the payment method in your {$storeName} account so the next attempt succeeds."
                        : 'We will retry automatically over the next few days. Please make sure your card has enough funds and has not expired, or contact your bank if it keeps being declined.',
                ],
                'rows' => array_filter([
                    'Plan' => $plan,
                    'Amount due' => $this->subscription->plan ? $this->money((float) $this->subscription->plan->billing_rate) : null,
                    'Payment method' => $this->paymentMethod(),
                ]),
                'badge' => 'Payment failed',
                'tone' => 'danger',
                'buttonLabel' => $isStore ? null : 'Go to billing',
                'buttonUrl' => $isStore ? null : $billingUrl,
                'note' => 'If every retry fails, the subscription ends and premium features are turned off. Your profile and content are not affected.',
            ],
            self::ENDED => [
                ...$base,
                'subject' => "Your {$plan} subscription has ended",
                'heading' => 'Your subscription has ended',
                'paragraphs' => [
                    match ($this->context['reason'] ?? null) {
                        self::ENDED_BY_ADMIN => "Our team has ended your {$plan} subscription, effective immediately. You won't be charged again.",
                        self::ENDED_PAYMENT_FAILED => "We couldn't collect payment for your {$plan} subscription after several attempts, so it has ended. You won't be charged again.",
                        self::ENDED_REFUNDED => "Your payment for {$plan} was refunded, so the subscription has ended.",
                        default => "Your {$plan} subscription reached the end of its paid period and was not renewed.",
                    },
                ],
                'rows' => [
                    'Plan' => $plan,
                    'Ended on' => $this->date($this->subscription->ends_at ?? now()),
                ],
                'badge' => 'Ended',
                'tone' => 'neutral',
                'buttonLabel' => 'View plans',
                'buttonUrl' => $plansUrl,
                'note' => 'Your account, profile and content stay exactly as they are; only the premium features are turned off. You can subscribe again anytime.'
                    .(($this->context['reason'] ?? null) === self::ENDED_BY_ADMIN ? ' If you think this is a mistake, please contact us.' : ''),
            ],
            self::REFUNDED => [
                ...$base,
                'subject' => 'Your refund is on its way',
                'heading' => 'Your refund is on its way',
                'paragraphs' => [
                    "We've refunded {$this->money($this->transaction?->refunded_amount)} for your {$plan} payment.",
                ],
                'rows' => array_filter([
                    'Amount refunded' => $this->money($this->transaction?->refunded_amount),
                    'Original payment' => $this->money($this->transaction?->amount),
                    'Paid on' => $this->date($this->transaction?->paid_at),
                    'Refunded to' => $this->paymentMethod(),
                ]),
                'badge' => $this->transaction?->status === 'partially_refunded' ? 'Partially refunded' : 'Refunded',
                'tone' => 'neutral',
                'note' => $isStore
                    ? "Refunds from {$storeName} follow its own timeline."
                    : 'Refunds usually appear on your statement within 5–10 business days, depending on your bank.',
            ],
            default => throw new \InvalidArgumentException("Unknown subscription event [{$this->event}]."),
        };
    }

    private function price(): ?string
    {
        $plan = $this->subscription->plan;

        if (! $plan) {
            return null;
        }

        $cycle = match (strtolower((string) $plan->billing_cycle)) {
            'yearly' => 'year',
            'weekly' => 'week',
            default => 'month',
        };

        return $this->money((float) $plan->billing_rate)." / {$cycle}";
    }

    private function paymentMethod(): ?string
    {
        if ($this->subscription->platform === 'revenuecat') {
            return strtoupper((string) $this->subscription->store) === 'PLAY_STORE' ? 'Google Play' : 'App Store';
        }

        $payment = $this->transaction
            ?? $this->subscription->transactions()->whereNotNull('card_last4')->latest('id')->first();

        if (! $payment?->card_last4) {
            return null;
        }

        return ucfirst((string) ($payment->card_brand ?: 'Card')).' ending in '.$payment->card_last4;
    }

    private function period(): ?string
    {
        $start = $this->transaction?->period_start;
        $end = $this->transaction?->period_end;

        return $start && $end ? $this->date($start).' – '.$this->date($end) : null;
    }

    private function money(mixed $amount): string
    {
        return '$'.number_format((float) $amount, 2);
    }

    private function date(?Carbon $date): ?string
    {
        return $date?->format('M j, Y');
    }

    private function frontendUrl(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/').$path;
    }
}
