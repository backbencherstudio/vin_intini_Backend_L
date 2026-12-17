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

    /** An admin gave the member a plan without payment. */
    public const COMPLIMENTARY_GRANTED = 'complimentary_granted';

    /** Who or what caused the change. */
    public const BY_MEMBER = 'member';

    public const BY_ADMIN = 'admin';

    public const BY_STORE = 'store';

    public const BY_SYSTEM = 'system';

    /** The member subscribed in the App Store or Google Play, so the web subscription stops renewing. */
    public const BY_STORE_SWITCH = 'store_switch';

    /** Why a subscription ended. */
    public const ENDED_PERIOD_OVER = 'period_over';

    public const ENDED_BY_ADMIN = 'admin';

    public const ENDED_PAYMENT_FAILED = 'payment_failed';

    public const ENDED_REFUNDED = 'refunded';

    /** The member canceled while a renewal was unpaid, so it ended at once with nothing charged. */
    public const ENDED_BY_MEMBER_UNPAID = 'member_unpaid';

    /** The member subscribed in the App Store or Google Play while a web renewal was unpaid. */
    public const ENDED_REPLACED_BY_STORE = 'replaced_by_store';

    /** A complimentary plan reached the end date the admin set. */
    public const ENDED_COMPLIMENTARY_OVER = 'complimentary_over';

    /**
     * @param  array{by?: string, reason?: string, store?: string}  $context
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
        $isComplimentary = $this->subscription->isComplimentary();
        if ($isComplimentary) {
            // A gift is the plan itself, not a billing cycle: "Premium", not "Premium Monthly".
            $plan = (string) preg_replace('/\s+(monthly|yearly)$/i', '', $plan);
        }
        $isStore = $this->subscription->platform === 'revenuecat';
        $storeName = strtoupper((string) $this->subscription->store) === 'PLAY_STORE' ? 'Google Play' : 'the App Store';
        // For "your App Store subscription settings" (not "your the App Store").
        $storeAccount = strtoupper((string) $this->subscription->store) === 'PLAY_STORE' ? 'Google Play' : 'App Store';
        $billingUrl = $this->frontendUrl('/mu/settings/billing-history');
        $plansUrl = $this->frontendUrl('/mu/subscription');
        $renewsOn = $this->date($this->subscription->current_period_end);
        $endsOn = $this->date($this->subscription->ends_at ?? $this->subscription->current_period_end);
        $by = $this->context['by'] ?? null;
        $isStoreSwitch = $by === self::BY_STORE_SWITCH;
        $newStore = $this->context['store'] ?? 'the app';
        $manageNote = $isStore
            ? "You can manage or cancel this subscription anytime in your {$storeAccount} subscription settings."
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
                    "Thank you for subscribing. Your payment was successful, your {$plan} Membership is active, and all features are now unlocked. Thank you!",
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
                'note' => $isStore
                    ? 'Your subscription will renew automatically on the date listed above. '.$manageNote
                    : 'Your subscription will renew automatically on the date listed above. You may cancel your subscription at any time by clicking your profile picture at the top of any page and selecting Billing History. You will keep your subscription benefits until the end of the period for which you paid.',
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
                'heading' => match ($by) {
                    self::BY_ADMIN => 'Your subscription has been canceled',
                    self::BY_STORE_SWITCH => "Your web subscription won't renew",
                    default => 'Your cancellation is confirmed',
                },
                'paragraphs' => [
                    match ($by) {
                        self::BY_ADMIN => "Our team has canceled your {$plan} subscription. You won't be charged again, and you keep your benefits until {$endsOn}.",
                        self::BY_STORE_SWITCH => "You subscribed to Mind Unite in {$newStore}, so we turned off renewal of your {$plan} subscription on the website so that you are not billed twice. You won't be charged for it again, and you keep its benefits until {$endsOn}.",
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
                'buttonLabel' => $isStore || $isStoreSwitch ? null : 'Keep my subscription',
                'buttonUrl' => $isStore || $isStoreSwitch ? null : $billingUrl,
                'note' => match (true) {
                    $by === self::BY_ADMIN => 'If you think this is a mistake, reply to this email or contact us and we will look into it.',
                    $isStoreSwitch => "Your plan now continues through {$newStore}, where you can manage or cancel it.",
                    default => ($isStore
                        ? "Changed your mind? Turn auto-renew back on in your {$storeAccount} subscription settings before {$endsOn}."
                        : "Changed your mind? Choose \"Keep Subscription\" in Settings → Billing History before {$endsOn}."),
                },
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
                    "We tried to charge you for your {$plan} renewal, but the payment didn't go through. Your benefits stay on until {$this->date($this->subscription->graceEndsAt() ?? now()->addDays(Subscription::paymentGraceDays()))} while we try again.",
                    $isStore
                        ? "Please check the payment method in your {$storeAccount} account so the next attempt succeeds."
                        : 'You can add a different card on your Billing page and we will charge it right away. Otherwise we will retry the same card over the next few days, so please make sure it has enough funds and has not expired.',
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
                'note' => 'If the payment is still not through by then, premium features pause until it is. Your profile and content are not affected.',
            ],
            self::COMPLIMENTARY_GRANTED => [
                ...$base,
                'subject' => "You've been given {$plan} on Mind Unite",
                'heading' => "Enjoy {$plan}, on us",
                'paragraphs' => [
                    "Good news: the Mind Unite team has upgraded your account to {$plan} at no charge. All of its features are now unlocked for you.",
                ],
                'rows' => [
                    'Plan' => $plan,
                    'Price' => 'Free (complimentary)',
                    'Access until' => $this->date($this->subscription->current_period_end) ?? 'Until our team turns it off',
                ],
                'badge' => 'Complimentary',
                'buttonLabel' => 'View my plan',
                'buttonUrl' => $billingUrl,
                'note' => 'No payment details are needed and you will not be charged for this. When it ends, your account simply returns to the free Basic plan, with your profile and content unchanged.',
            ],
            self::ENDED => [
                ...$base,
                'subject' => $isComplimentary ? "Your complimentary {$plan} access has ended" : "Your {$plan} subscription has ended",
                'heading' => $isComplimentary ? "Your complimentary {$plan} has ended" : 'Your subscription has ended',
                'paragraphs' => [
                    $isComplimentary ? "The complimentary {$plan} access the Mind Unite team gave you has ended, and your account is back on the free Basic plan. You were not charged for it." : match ($this->context['reason'] ?? null) {
                        self::ENDED_BY_ADMIN => "Our team has ended your {$plan} subscription, effective immediately. You won't be charged again.",
                        self::ENDED_PAYMENT_FAILED => "We couldn't collect payment for your {$plan} subscription after several attempts, so it has ended. You won't be charged again.",
                        self::ENDED_REFUNDED => "Your payment for {$plan} was refunded, so the subscription has ended.",
                        self::ENDED_BY_MEMBER_UNPAID => "You canceled your {$plan} subscription. Your last renewal payment hadn't gone through, so it ended right away and the unpaid amount was dropped. You won't be charged.",
                        self::ENDED_REPLACED_BY_STORE => "You subscribed to Mind Unite in {$newStore}, so we ended your {$plan} subscription on the website. Its last renewal payment hadn't gone through, and that unpaid amount was dropped, so you won't be charged for it.",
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
                'paragraphs' => array_values(array_filter([
                    "We've refunded {$this->money($this->transaction?->refunded_amount)} for your {$plan} payment.",
                    $this->transaction?->status === 'refunded' && $this->subscription->status === 'canceled'
                        ? "As the payment was refunded in full, your {$plan} plan has ended and your account is back on the free Basic plan. You won't be charged again, and you can subscribe again at any time."
                        : null,
                ])),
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
        return $date?->copy()->setTimezone(config('billing.display_timezone', 'America/New_York'))->format('M j, Y');
    }

    private function frontendUrl(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/').$path;
    }
}
