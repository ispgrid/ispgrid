<?php

use App\Actions\Customers\CorrectRecharge;
use App\Actions\Customers\RechargeAccount;
use App\Billing\ChargeOptions;
use App\Billing\PaymentInput;
use App\Billing\RefundInput;
use App\Enums\AccountStatus;
use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Exceptions\CannotCorrectRecharge;
use App\Exceptions\ExpiryChangedMeanwhile;
use App\Jobs\DisconnectAccount;
use App\Models\Account;
use App\Models\AdvanceRenewal;
use App\Models\AppSetting;
use App\Models\Invoice;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Radacct;
use App\Models\Recharge;
use App\Models\Refund;
use App\Support\ActivityTimeline;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-10 14:30:00'));
    $this->actingAs(staffHolding(...Permission::cases()));
    $this->cash = PaymentMethod::query()->where('name', 'Cash')->sole();
    $this->fiber = Plan::factory()->create(['slug' => 'fiber', 'name' => 'Fiber 100', 'price' => 900]);
    $this->home = Plan::factory()->create(['slug' => 'home', 'name' => 'Home 50', 'price' => 500]);
    $this->account = Account::factory()->create([
        'username' => 'alice', 'plan_id' => $this->home->id, 'expiry' => '2026-10-01 00:00:00',
        'status_id' => AccountStatus::Inactive, 'usage_since' => '2026-09-01 00:00:00',
    ]);
});

function rechargeWrong(Plan $plan, ?string $paid = null): Recharge
{
    $payment = $paid === null ? null : new PaymentInput(test()->cash->id, $paid, null, now(), null);

    return app(RechargeAccount::class)->handle(test()->account->id, $plan->id, Carbon::parse('2026-11-10 00:00'), (string) $plan->price, null,
        charge: new ChargeOptions(payment: $payment));
}

function correctTo(Recharge $recharge, Plan $plan, ?RefundInput $refund = null): bool
{
    return app(CorrectRecharge::class)->handle($recharge->id, $plan->id, null, 'Wanted 50 Mbps',
        RechargeAccount::expiryKey(test()->account->fresh()), $refund);
}

it('corrects a paid 100 Mbps recharge to 50 Mbps and refunds the difference', function () {
    turnInvoicingOn();
    $wrong = rechargeWrong($this->fiber, '1062');
    $usageSince = $this->account->fresh()->usage_since;
    $this->travel(3)->days();

    $disconnect = correctTo($wrong, $this->home, new RefundInput($this->cash->id, '472.00', 'Cash back'));

    $new = Recharge::query()->latest('id')->first();
    $invoice = Invoice::query()->where('number', 'INV-2')->sole();
    expect($disconnect)->toBeTrue()
        ->and($this->account->fresh())
        ->plan_id->toBe($this->home->id)
        ->expiry->format('Y-m-d H:i')->toBe('2026-11-10 00:00')
        ->usage_since->equalTo($usageSince)->toBeTrue()
        ->status_id->toBe(AccountStatus::Active)
        ->and($wrong->fresh())
        ->cancelled_at->not->toBeNull()
        ->cancel_reason->toBe('Corrected: Wanted 50 Mbps')
        ->and($new)
        ->plan_id->toBe($this->home->id)
        ->corrects_id->toBe($wrong->id)
        ->old_expiry->format('Y-m-d H:i')->toBe('2026-10-01 00:00')
        ->old_status->toBe(AccountStatus::Inactive)
        ->amount->toBe('590.00')
        ->invoice_id->toBe($invoice->id)
        ->and($invoice)
        ->total->toBe('590.00')
        ->status->toBe(InvoiceStatus::Paid)
        ->paid_total->toBe('590.00')
        ->period_from->format('Y-m-d H:i')->toBe('2026-10-10 14:30')
        ->period_to->format('Y-m-d H:i')->toBe('2026-11-10 00:00')
        ->and($invoice->payments()->sole()->amount)->toBe('1062.00')
        ->and(Refund::query()->sole())
        ->amount->toBe('472.00')
        ->invoice_id->toBe($invoice->id)
        ->reference->toBe('Cash back')
        ->and(Invoice::query()->where('number', 'INV-1')->sole())
        ->status->toBe(InvoiceStatus::Cancelled)
        ->and(DB::table('radusergroup')->where('username', 'alice')->value('groupname'))->toBe('home');

    $entry = Activity::query()->where('event', 'recharge-corrected')->sole();
    expect($entry->attribute_changes['old'])->toEqual(['plan' => 'Fiber 100', 'expiry' => '2026-11-10 00:00', 'amount' => '1062.00'])
        ->and($entry->attribute_changes['attributes'])->toEqual([
            'plan' => 'Home 50', 'expiry' => '2026-11-10 00:00', 'amount' => '590.00', 'reason' => 'Wanted 50 Mbps',
            'payments_moved' => '1062.00', 'refund' => '472.00', 'refund_method' => 'Cash',
        ]);
});

it('works the expiry out from the wrong recharge\'s start', function () {
    $short = Plan::factory()->create(['slug' => 'short', 'name' => 'Home 15 days', 'price' => 250, 'validity' => 15]);
    $wrong = rechargeWrong($this->fiber);
    $this->travel(3)->days();

    correctTo($wrong, $short);

    expect($this->account->fresh()->expiry->format('Y-m-d H:i'))->toBe('2026-10-26 00:00');
});

it('keeps the first start when a correction is corrected again', function () {
    $short = Plan::factory()->create(['slug' => 'short', 'name' => 'Home 15 days', 'price' => 250, 'validity' => 15]);
    $wrong = rechargeWrong($this->fiber);
    $this->travel(3)->days();
    correctTo($wrong, $short);
    $this->travel(2)->days();

    correctTo(Recharge::query()->latest('id')->first(), $this->home);

    expect($this->account->fresh()->expiry->format('Y-m-d H:i'))->toBe('2026-11-10 00:00')
        ->and(Recharge::query()->latest('id')->first()->old_expiry->format('Y-m-d H:i'))->toBe('2026-10-01 00:00');
});

it('leaves the rest owed when the right plan costs more', function () {
    turnInvoicingOn();
    $wrong = rechargeWrong($this->home, '590');

    correctTo($wrong, $this->fiber);

    expect(Invoice::query()->where('number', 'INV-2')->sole())
        ->total->toBe('1062.00')
        ->paid_total->toBe('590.00')
        ->balance->toBe('472.00')
        ->status->toBe(InvoiceStatus::PartlyPaid)
        ->and(Refund::query()->count())->toBe(0);
});

it('records the right amount without invoicing', function () {
    $wrong = rechargeWrong($this->fiber);

    correctTo($wrong, $this->home);

    expect(Recharge::query()->latest('id')->first())->amount->toBe('500.00')->invoice_id->toBeNull()
        ->and(Invoice::query()->count())->toBe(0);
});

it('refuses and changes nothing', function (Closure $setup, string $why) {
    turnInvoicingOn();
    $recharge = $setup();
    $before = $this->account->fresh();

    try {
        correctTo($recharge, $this->home);
        $this->fail('Correct recharge was not refused.');
    } catch (CannotCorrectRecharge $refused) {
        expect($refused->why)->toBe($why);
    }

    expect($this->account->fresh()->plan_id)->toBe($before->plan_id)
        ->and($recharge->fresh()->cancelled_at)->toBeNull()
        ->and(Refund::query()->count())->toBe(0)
        ->and(Invoice::query()->where('status', InvoiceStatus::Cancelled)->count())->toBe(0);
})->with([
    'not the newest' => [function () {
        $first = rechargeWrong(test()->fiber);
        app(RechargeAccount::class)->handle(test()->account->id, test()->fiber->id, Carbon::parse('2026-12-10 00:00'), '900', null);

        return $first;
    }, 'not-latest'],
    'advance renewal waiting' => [function () {
        $recharge = rechargeWrong(test()->fiber);
        AdvanceRenewal::factory()->for(test()->account)->create();

        return $recharge;
    }, 'advance-waiting'],
    'refund due but not given' => [fn () => rechargeWrong(test()->fiber, '1062'), 'refund-needed'],
]);

it('refuses a refund of a different amount than is due', function () {
    turnInvoicingOn();
    $wrong = rechargeWrong($this->fiber, '1062');

    correctTo($wrong, $this->home, new RefundInput($this->cash->id, '400.00', null));
})->throws(CannotCorrectRecharge::class);

it('refuses when the expiry changed meanwhile', function () {
    $wrong = rechargeWrong($this->fiber);

    app(CorrectRecharge::class)->handle($wrong->id, $this->home->id, null, 'Wanted 50 Mbps', '2026-10-01 00:00:00');
})->throws(ExpiryChangedMeanwhile::class);

it('writes the correction in the timeline', function () {
    AppSetting::put('date_format', 'd/m/Y');
    correctTo(rechargeWrong($this->fiber), $this->home);

    $entry = ActivityTimeline::entry(Activity::query()->where('event', 'recharge-corrected')->sole(), 'd/m/Y');

    expect($entry['sentence'])->toBe('Recharge corrected: Fiber 100 to Home 50, expiry 10/11/2026 00:00, 500.00.')
        ->and($entry['note'])->toBe('Wanted 50 Mbps');
});

it('corrects from the Recharges tab, refunding with a tick, and disconnects', function () {
    Queue::fake();
    turnInvoicingOn();
    $wrong = rechargeWrong($this->fiber, '1062');
    Radacct::factory()->create(['username' => 'alice']);

    Livewire::test('pages::customers.show', ['account' => $this->account->id, 'tab' => 'recharges'])
        ->assertSeeHtml('wire:click="openCorrectRecharge('.$wrong->id.')"')
        ->call('openCorrectRecharge', $wrong->id)
        ->assertDispatched('modal-open', name: 'correct-recharge')
        ->set('correct_plan_id', (string) $this->home->id)
        ->assertSee('Refund')
        ->assertSee('472.00')
        ->set('correct_reason', 'Wanted 50 Mbps')
        ->call('correctRecharge')
        ->assertHasErrors('correct_refund_returned')
        ->set('correct_refund_returned', true)
        ->call('correctRecharge')
        ->assertHasNoErrors()
        ->assertDispatched('toast');

    Queue::assertPushed(DisconnectAccount::class);
    expect(Refund::query()->sole()->amount)->toBe('472.00')
        ->and($this->account->fresh()->plan_id)->toBe($this->home->id);
});

it('needs Cancel recharges and Recharge customers, and Record payments for a refund', function () {
    turnInvoicingOn();
    $wrong = rechargeWrong($this->fiber, '1062');

    $this->actingAs(staffHolding(Permission::ViewCustomers, Permission::CancelRecharges));
    Livewire::test('pages::customers.show', ['account' => $this->account->id, 'tab' => 'recharges'])
        ->assertDontSeeHtml('openCorrectRecharge')
        ->call('openCorrectRecharge', $wrong->id)
        ->assertForbidden();

    $this->actingAs(staffHolding(Permission::ViewCustomers, Permission::CancelRecharges, Permission::RechargeCustomers));
    Livewire::test('pages::customers.show', ['account' => $this->account->id, 'tab' => 'recharges'])
        ->call('openCorrectRecharge', $wrong->id)
        ->set('correct_plan_id', (string) $this->home->id)
        ->set('correct_reason', 'Wanted 50 Mbps')
        ->set('correct_refund_returned', true)
        ->call('correctRecharge')
        ->assertHasErrors('correct_refund_returned');

    expect($wrong->fresh()->cancelled_at)->toBeNull();
});
