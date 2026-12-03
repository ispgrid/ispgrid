<?php

namespace App\Notifications;

use App\Billing\Pdf\ReceiptView;
use App\Enums\NotificationStatus;
use App\Jobs\SendNotification;
use App\Jobs\SendWahaMessage;
use App\Models\Account;
use App\Models\AppSetting;
use App\Models\CustomerService;
use App\Models\NotificationLog;
use App\Models\NotificationProvider;
use App\Models\NotificationRule;
use App\Models\Payment;
use App\Models\Recharge;
use App\Notifications\Contracts\PaymentTrigger;
use App\Notifications\Contracts\SendsFiles;
use App\Notifications\Contracts\SendsRuleText;
use App\Notifications\Contracts\ServiceTrigger;
use App\Notifications\Contracts\Trigger;
use App\Notifications\Providers\WahaWhatsApp;
use App\Notifications\Waha\Pacer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;

/**
 * Decides who gets which message. It writes one notification_log row per message (the unique once-key stops a
 * second one) and queues SendNotification for it. Providers never see any of this.
 */
final class Notifier
{
    public function __construct(private NotificationRegistry $registry, private Placeholders $placeholders) {}

    /**
     * Rows for every enabled scheduled rule's due customers. Outside the sending hours nothing is made; the next
     * run inside them picks the same customers up, since the triggers work by calendar day.
     */
    public function dispatchScheduled(CarbonImmutable $now): int
    {
        if (! self::withinHours($now)) {
            return 0;
        }

        $queued = 0;
        $enabledProviders = NotificationProvider::enabledKeys();

        foreach (NotificationRule::query()->where('enabled', true)->orderBy('id')->get() as $rule) {
            $trigger = $this->registry->trigger($rule->trigger);

            if ($trigger === null || ! $trigger::scheduled() || ! in_array($rule->provider, $enabledProviders, true)) {
                continue;
            }

            if ($trigger instanceof ServiceTrigger) {
                $trigger->dueServices($rule->trigger_settings ?? [], $now)
                    ->whereHas('account', fn (Builder $query) => $this->filtered($query, $rule)->where('notifications_off', false))
                    ->with('account.plan', 'item', 'ip')
                    ->chunkById(200, function (Collection $services) use ($rule, $trigger, $now, &$queued): void {
                        foreach ($services as $service) {
                            if ($this->queue($rule, $trigger, $service->account, null, $now, service: $service, scheduled: true)?->status === NotificationStatus::Queued) {
                                $queued++;
                            }
                        }
                    });

                continue;
            }

            $this->filtered($trigger->due($rule->trigger_settings ?? [], $now), $rule)
                ->where('notifications_off', false)
                ->with('plan')
                ->chunkById(200, function (Collection $accounts) use ($rule, $trigger, $now, &$queued): void {
                    foreach ($accounts as $account) {
                        if ($this->queue($rule, $trigger, $account, null, $now, scheduled: true)?->status === NotificationStatus::Queued) {
                            $queued++;
                        }
                    }
                });
        }

        return $queued;
    }

    /**
     * An event happened (a recharge, a new customer): message the customer for every enabled rule on it.
     * Called inside the caller's transaction; the job is queued after the commit. A secret (a new password) is held
     * encrypted on each message, apart from its values, until that message is sent. $paymentIds are the payments the
     * message is about, so a provider that sends files can attach their receipts.
     *
     * @param  list<int>  $paymentIds
     */
    public function fire(string $triggerKey, Account $account, ?Recharge $recharge = null, ?PaymentNotice $payment = null, ?string $secret = null, array $paymentIds = []): void
    {
        $trigger = $this->registry->trigger($triggerKey);

        if ($trigger === null) {
            return;
        }

        $now = CarbonImmutable::now();
        $account->loadMissing('plan');

        foreach ($this->rulesFor($triggerKey, $account) as $rule) {
            $this->queue($rule, $trigger, $account, $recharge, $now, $payment, $secret, paymentIds: $paymentIds);
        }
    }

    /**
     * The enabled rules on this trigger, with an enabled provider, whose filters take this customer.
     *
     * @return Collection<int, NotificationRule>
     */
    public function rulesFor(string $triggerKey, Account $account): Collection
    {
        $enabledProviders = NotificationProvider::enabledKeys();

        return NotificationRule::query()->where('enabled', true)->where('trigger', $triggerKey)->orderBy('id')->get()
            ->filter(fn (NotificationRule $rule): bool => in_array($rule->provider, $enabledProviders, true)
                && $this->filtered(Account::query()->whereKey($account->id), $rule)->exists())
            ->values();
    }

    /**
     * The saved rule to one number, with a real customer's values when there is one. Logged without a once-key.
     * A password is never a real one: the test sends NotificationLog::SAMPLE_SECRET.
     */
    public function sendTest(NotificationRule $rule, string $to): NotificationLog
    {
        $provider = $this->registry->providerClass($rule->provider);
        $result = $this->placeholders->values($rule->values ?? [], self::sample(), null, CarbonImmutable::now(),
            new PaymentNotice('test', '590.00', 'RCPT-1', 'INV-1', __('Online (Paytm)'), '0.00'), maxLength: Placeholders::maxLengthFor($provider));
        $hasSecret = array_intersect(Placeholders::SECRETS, $rule->values ?? []) !== [];

        $log = NotificationLog::query()->create([
            'notification_rule_id' => $rule->id,
            'provider' => $rule->provider,
            'channel' => $provider::channel(),
            'to' => $to,
            'template' => $rule->template ?? [],
            'values' => $result['values'],
            'values_trimmed' => $result['trimmed'],
            'preview' => Placeholders::preview($rule->approved_text, $result['values']),
            'status' => NotificationStatus::Queued,
            'user_id' => auth()->id(),
            'secret' => $hasSecret ? NotificationLog::SAMPLE_SECRET : null,
            'has_secret' => $hasSecret,
        ]);

        SendNotification::dispatchSync($log->id);
        $log->refresh();

        // A test goes at once, without the gap, but the next real WhatsApp message keeps its distance from it.
        if ($rule->provider === WahaWhatsApp::key() && $log->status === NotificationStatus::Sent) {
            Pacer::recordSend(CarbonImmutable::now());
        }

        // A test runs once, here: a retryable failure is not tried again, so it is final (and holds no password).
        if ($log->status === NotificationStatus::Queued) {
            $log->update(['status' => NotificationStatus::Failed, 'secret' => null]);
        }

        return $log;
    }

    /**
     * Sends a failed message again, with the template its rule has now (the usual fix is a corrected template ID).
     */
    public function retry(NotificationLog $log): void
    {
        if (! $log->canRetry()) {
            return;
        }

        $rule = $log->rule;
        $template = $rule !== null && ! $rule->trashed() && $rule->provider === $log->provider ? $rule->template : $log->template;

        $log->update(['status' => NotificationStatus::Queued, 'attempts' => 0, 'error' => null, 'template' => $template, 'user_id' => auth()->id()]);

        $this->dispatchSend($log);
    }

    /**
     * Queues the send of a log row: WAHA rows go to its own paced worker, instant messages ahead of scheduled
     * reminders; every other provider to the notifications queue. After the caller's transaction commits.
     */
    public function dispatchSend(NotificationLog $log): void
    {
        if ($log->provider === WahaWhatsApp::key()) {
            SendWahaMessage::dispatch($log->id, CarbonImmutable::now()->addDay()->getTimestamp())->onQueue($log->scheduled ? 'whatsapp-later' : 'whatsapp-now')->afterCommit();

            return;
        }

        SendNotification::dispatch($log->id)->afterCommit();
    }

    /**
     * Date reminders go out only between notify_hours_from (inclusive) and notify_hours_to (exclusive).
     */
    public static function withinHours(CarbonImmutable $now): bool
    {
        $time = $now->format('H:i');

        return $time >= AppSetting::valueOf('notify_hours_from', '09:00') && $time < AppSetting::valueOf('notify_hours_to', '21:00');
    }

    /**
     * The customer previews and Send test take values from.
     */
    public static function sample(): ?Account
    {
        return Account::query()->with('plan')->whereNotNull('expiry')->whereNotNull('plan_id')->orderBy('id')->first();
    }

    /**
     * @param  Builder<Account>  $query
     * @return Builder<Account>
     */
    private function filtered(Builder $query, NotificationRule $rule): Builder
    {
        $plans = $rule->filters['plans'] ?? [];
        $serviceTypes = $rule->filters['service_types'] ?? [];
        $statuses = $rule->filters['statuses'] ?? [];

        return $query
            ->when($plans !== [], fn (Builder $q) => $q->whereIn('plan_id', $plans))
            ->when($serviceTypes !== [], fn (Builder $q) => $q->whereIn('service_type', $serviceTypes))
            ->when($statuses !== [], fn (Builder $q) => $q->whereIn('status_id', $statuses));
    }

    /**
     * @param  list<int>  $paymentIds
     */
    private function queue(NotificationRule $rule, Trigger $trigger, Account $account, ?Recharge $recharge, CarbonImmutable $now, ?PaymentNotice $payment = null, ?string $secret = null, ?CustomerService $service = null, array $paymentIds = [], bool $scheduled = false): ?NotificationLog
    {
        $provider = $this->registry->providerClass($rule->provider);
        $key = match (true) {
            $trigger instanceof ServiceTrigger && $service !== null => $trigger->serviceOnceKey($rule->id, $service),
            $trigger instanceof PaymentTrigger && $payment !== null => $trigger->paymentOnceKey($rule->id, $account, $payment),
            default => $trigger->onceKey($rule->id, $account, $recharge),
        };

        if ($provider === null || NotificationLog::query()->where('once_key', $key)->exists()) {
            return null;
        }

        sort($paymentIds);
        $receiptsApart = is_subclass_of($provider, SendsFiles::class) && $rule->attach_document && count($paymentIds) > 1;

        $raw = PhoneNumber::rawFor($account, $provider::channel());
        $to = PhoneNumber::fromSettings($raw);
        $result = $this->placeholders->values($rule->values ?? [], $account, $recharge, $now, $payment, $service, Placeholders::maxLengthFor($provider));
        [$status, $error] = match (true) {
            trim((string) $raw) === '' => [NotificationStatus::Skipped, __('No mobile number.')],
            $to === null => [NotificationStatus::Skipped, __('Invalid number: :number', ['number' => $raw])],
            default => [NotificationStatus::Queued, null],
        };

        try {
            $log = NotificationLog::query()->create([
                'notification_rule_id' => $rule->id,
                'account_id' => $account->id,
                'recharge_id' => $recharge?->id,
                'payment_ids' => $paymentIds === [] ? null : ($receiptsApart ? [$paymentIds[0]] : $paymentIds),
                'provider' => $rule->provider,
                'channel' => $provider::channel(),
                'to' => $to ?? mb_substr((string) $raw, 0, 30),
                'template' => $rule->template ?? [],
                'values' => $result['values'],
                'values_trimmed' => $result['trimmed'],
                'preview' => Placeholders::preview(self::wording($rule, $provider), $result['values']),
                'scheduled' => $scheduled,
                'status' => $status,
                'error' => $error,
                'once_key' => $key,
                // A message that is not going out (no number) never holds the password.
                'secret' => $secret !== null && $status === NotificationStatus::Queued ? $secret : null,
                'has_secret' => $secret !== null,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null; // another run made it a moment ago
        }

        if ($status === NotificationStatus::Queued) {
            $this->dispatchSend($log);

            foreach ($receiptsApart ? $this->furtherReceipts($log, array_slice($paymentIds, 1)) : [] as $receipt) {
                $this->dispatchSend($receipt);
            }
        }

        return $log;
    }

    /**
     * A message that sends files carries one receipt; each further one goes as its own message (captioned with its
     * number), so WAHA's pacing and the per-number limit count every message WhatsApp sees.
     *
     * @param  list<int>  $paymentIds
     * @return list<NotificationLog>
     */
    private function furtherReceipts(NotificationLog $log, array $paymentIds): array
    {
        $logs = [];

        foreach (Payment::query()->whereIn('id', $paymentIds)->orderBy('id')->get() as $payment) {
            $logs[] = NotificationLog::query()->create([
                ...$log->only(['notification_rule_id', 'account_id', 'provider', 'channel', 'to', 'template', 'scheduled']),
                'payment_ids' => [$payment->id],
                'values' => [],
                'preview' => __('Receipt :number', ['number' => ReceiptView::number($payment)]),
                'status' => NotificationStatus::Queued,
                'once_key' => $log->once_key.':receipt:'.$payment->id,
                'has_secret' => false,
            ]);
        }

        return $logs;
    }

    /**
     * The text a message is made from. A provider that sends the rule's own text gets one of its wordings at random
     * (WAHA's guide: vary what you send); the others log the approved text.
     *
     * @param  class-string<Contracts\Provider>  $provider
     */
    private static function wording(NotificationRule $rule, string $provider): ?string
    {
        if (! is_subclass_of($provider, SendsRuleText::class)) {
            return $rule->approved_text;
        }

        $wordings = array_values(array_filter([$rule->approved_text, ...($rule->other_texts ?? [])], fn (?string $text): bool => trim((string) $text) !== ''));

        return $wordings === [] ? $rule->approved_text : Arr::random($wordings);
    }
}
