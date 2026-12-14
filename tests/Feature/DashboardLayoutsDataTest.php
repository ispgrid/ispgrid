<?php

use App\Enums\DashboardLayout;
use App\Enums\Permission;
use App\Models\Account;
use App\Models\AdvanceRenewal;
use App\Models\Invoice;
use App\Models\Ip;
use App\Models\IpRange;
use App\Models\Nas;
use App\Models\OnlineSnapshot;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Radacct;
use App\Models\Radpostauth;
use App\Models\Recharge;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/**
 * One small network: a NAS down and two online on the other, one customer expiring today and one with a renewal set,
 * a plan sold, usage today and yesterday, a refused login, a half-full IP range, and money with invoicing on.
 */
beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-10 12:00:00'));
    turnInvoicingOn();
    $plan = Plan::factory()->create(['name' => 'Fiber 100']);
    $soon = Account::factory()->create(['username' => 'soonuser', 'expiry' => '2026-10-10 18:00:00', 'plan_id' => $plan->id]);
    AdvanceRenewal::factory()->for(Account::factory()->create(['username' => 'renewuser', 'expiry' => '2026-10-12 09:00:00']))->create(['plan_id' => $plan->id]);
    Recharge::factory()->for($soon)->create(['plan_id' => $plan->id, 'amount' => 777, 'old_expiry' => '2026-10-11 00:00:00', 'created_at' => '2026-10-09 10:00:00']);
    Nas::factory()->create(['nasname' => '10.0.0.1', 'shortname' => 'corenas', 'last_heard_at' => '2026-10-10 11:59:00']);
    Nas::factory()->create(['nasname' => '10.0.0.2', 'shortname' => 'towernas', 'down_since' => '2026-10-10 10:00:00']);
    Radacct::factory()->count(2)->create(['nasipaddress' => '10.0.0.1', 'acctstarttime' => '2026-10-10 08:00:00']);
    Radpostauth::factory()->create(['username' => 'badlogin', 'reply' => 'Access-Reject', 'authdate' => '2026-10-10 09:00:00']);
    usageDay('soonuser', '2026-10-10', 3_000_000_000);
    usageDay('soonuser', '2026-10-09', 1_000_000_000, 1_000_000_000);
    $range = IpRange::factory()->create(['name' => 'MainRange', 'network' => '10.9.0.0/30']);
    Ip::factory()->for($range, 'range')->create(['address' => '10.9.0.1', 'is_used' => true]);
    OnlineSnapshot::query()->insert(['nas_id' => Nas::query()->first()->id, 'taken_at' => '2026-10-10 11:05:00', 'online' => 2]);
    $invoice = Invoice::factory()->create(['total' => '1600.00', 'issue_date' => '2026-10-02']);
    Payment::factory()->create(['invoice_id' => $invoice->id, 'amount' => '1234.00', 'paid_at' => '2026-10-10 10:00:00', 'payment_method_id' => PaymentMethod::query()->where('name', 'UPI')->value('id')]);
    $last = Invoice::factory()->create(['total' => '900.00', 'issue_date' => '2026-09-05']);
    Payment::factory()->create(['invoice_id' => $last->id, 'amount' => '900.00', 'paid_at' => '2026-09-06 10:00:00']);
    $this->actingAs(staffHolding(...Permission::cases()));
});

it('shows the same numbers in every layout', function (DashboardLayout $layout, array $texts) {
    auth()->user()->forceFill(['dashboard_layout' => $layout->value])->save();

    Livewire::test('pages::dashboard')->assertSeeTextInOrder($texts);
})->with([
    'command' => [DashboardLayout::Command, ['Online now', '2', 'Collected this month', '1,234.00', 'Dues', '200.00', 'NAS down', 'towernas (10.0.0.2)',
        'Oct: Invoiced 1,600.00, Collected 1,234.00', 'Expiring today', '1', 'corenas (10.0.0.1)', '2 online', 'Fiber 100', '777.00',
        'Data usage', '2.79 GB', 'Top 5 users', 'soonuser', '4.66 GB', 'badlogin']],
    'inbox' => [DashboardLayout::Inbox, ['NAS down', 'towernas (10.0.0.2)', '200.00', 'Online now', '2', 'Expiring today', '1', '1,234.00', 'Collected today', 'badlogin']],
    'money' => [DashboardLayout::Money, ['Collected this month', '1,234.00', 'Invoiced this month', '1,600.00', 'Collected of invoiced', '77%',
        'Oct: Invoiced 1,600.00, Collected 1,234.00', 'Collected this month by method', 'UPI', '1,234.00', 'Fiber 100', '777.00', 'Data used', '2.79 GB']],
    'network' => [DashboardLayout::Network, ['Online now', '2', 'Sessions today', '2', 'Refused logins today', '1', 'Data today', '2.79 GB',
        'Data yesterday', '1.86 GB', '50% more than yesterday', 'towernas (10.0.0.2)', 'corenas (10.0.0.1)', '2 online',
        'MainRange (10.9.0.0/30)', '1 of 2 used', 'Top users today', 'soonuser', '2.79 GB', 'badlogin']],
    'renewals' => [DashboardLayout::Renewals, ['Expiring within 7 days', '2', 'Busiest day: Sat 10, 1 expires.', 'Sat 10: 1 expires, 1 without a renewal', 'Sun 11: nobody expires', 'Mon 12: 1 expires, 0 without a renewal',
        'Renewed on time', '100%', 'Of 1 renewal in Oct', 'Expiring today', 'soonuser', 'Fiber 100', '18:00', '1,234.00']],
    'briefing' => [DashboardLayout::Briefing, ['1,234.00 collected', 'towernas (10.0.0.2)', 'Collected', '1,234.00', '0.00', '1,234.00', '900.00', '137%',
        'Invoiced', '1,600.00', '900.00', '178%', 'Data used', '2.79 GB', '1.86 GB', '+50%', 'Fiber 100', '777.00', 'Online now', '2']],
    'classic' => [DashboardLayout::Classic, ['Expiring within 7 days', '2', 'Online now', '2', 'Collected this month', '1,234.00', 'UPI 1,234.00',
        'Invoiced this month', '1,600.00', 'Fiber 100', '777.00', 'Top 5 users', 'soonuser', 'towernas (10.0.0.2)', 'badlogin']],
]);
