<?php

use App\Enums\Permission;
use App\Models\Account;
use App\Models\AdvanceRenewal;
use App\Models\AppSetting;
use App\Models\Invoice;
use App\Models\Ip;
use App\Models\IpRange;
use App\Models\Nas;
use App\Models\OnlineSnapshot;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Radacct;
use App\Models\Radpostauth;
use App\Models\Recharge;
use App\Models\Refund;
use App\Models\User;
use App\Support\Addons\DashboardCards;
use App\Support\Dashboard\Comparison;
use App\Support\Dashboard\MoneyFigures;
use App\Support\Dashboard\NetworkFigures;
use App\Support\Dashboard\RenewalFigures;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(fn () => $this->travelTo(Carbon::parse('2026-10-10 12:00:00')));

it('counts who expires on each of the next 14 days and who has no renewal set', function () {
    $plan = Plan::factory()->create();
    Account::factory()->create(['expiry' => '2026-10-10 18:00:00']);
    Account::factory()->create(['expiry' => '2026-10-10 20:00:00', 'auto_renew' => true]);
    AdvanceRenewal::factory()->for(Account::factory()->create(['expiry' => '2026-10-12 09:00:00']))->create(['plan_id' => $plan->id]);
    Account::factory()->create(['expiry' => '2026-10-23 23:59:00']);
    Account::factory()->create(['expiry' => '2026-10-24 00:00:00']);
    Account::factory()->create(['expiry' => '2026-10-10 11:00:00']);
    Account::factory()->suspended()->create(['expiry' => '2026-10-11 10:00:00']);

    $days = RenewalFigures::forecast();

    expect($days)->toHaveCount(14)
        ->and($days[0])->toMatchArray(['label' => 'Sat 10', 'short' => '10', 'total' => 2, 'none' => 1])
        ->and($days[2])->toMatchArray(['total' => 1, 'none' => 0])
        ->and($days[13])->toMatchArray(['total' => 1, 'none' => 1])
        ->and(array_sum(array_column($days, 'total')))->toBe(4);
});

it('gives the share of renewals made before the old expiry, per month', function () {
    $account = Account::factory()->create();
    Recharge::factory()->for($account)->create(['old_expiry' => '2026-09-10 00:00:00', 'created_at' => '2026-09-09 10:00:00']);
    Recharge::factory()->for($account)->create(['old_expiry' => '2026-09-10 00:00:00', 'created_at' => '2026-09-12 10:00:00']);
    Recharge::factory()->for($account)->create(['old_expiry' => '2026-09-20 00:00:00', 'created_at' => '2026-09-19 10:00:00']);
    Recharge::factory()->for($account)->create(['old_expiry' => '2026-09-25 00:00:00', 'created_at' => '2026-09-20 10:00:00', 'cancelled_at' => '2026-09-21 10:00:00']);
    Recharge::factory()->for($account)->create(['old_expiry' => null, 'created_at' => '2026-09-01 10:00:00']);
    Recharge::factory()->for($account)->create(['old_expiry' => '2026-10-11 00:00:00', 'created_at' => '2026-10-09 10:00:00']);

    $months = RenewalFigures::onTime();

    expect($months)->toHaveCount(6)
        ->and(end($months))->toMatchArray(['percent' => 100])
        ->and($months[4])->toMatchArray(['percent' => 67])
        ->and($months[0])->toMatchArray(['percent' => null]);
});

it('lists who expires today with their plan and renewal, for staff who see customers', function () {
    $plan = Plan::factory()->create(['name' => 'Fiber 100']);
    $soon = Account::factory()->create(['username' => 'soon', 'expiry' => '2026-10-10 18:00:00', 'plan_id' => $plan->id]);
    Account::factory()->create(['username' => 'auto', 'expiry' => '2026-10-10 15:00:00', 'auto_renew' => true]);
    Account::factory()->create(['username' => 'tomorrow', 'expiry' => '2026-10-11 09:00:00']);

    $rows = RenewalFigures::expiringToday(staffHolding(Permission::ViewCustomers));

    expect(array_column($rows, 'username'))->toBe(['auto', 'soon'])
        ->and($rows[1])->toMatchArray(['plan' => 'Fiber 100', 'expires' => '18:00', 'renewal' => false, 'href' => route('customers.show', $soon)])
        ->and($rows[0]['renewal'])->toBeTrue()
        ->and(RenewalFigures::expiringToday(staffHolding(Permission::ViewSales)))->toBe([]);
});

it('shows each NAS as up or down with who is online on it', function () {
    Nas::factory()->create(['nasname' => '10.0.0.1', 'shortname' => 'core', 'last_heard_at' => '2026-10-10 11:59:00']);
    Nas::factory()->create(['nasname' => '10.0.0.2', 'shortname' => 'tower', 'down_since' => '2026-10-10 10:00:00']);
    Radacct::factory()->count(2)->create(['nasipaddress' => '10.0.0.1']);
    Radacct::factory()->closed()->create(['nasipaddress' => '10.0.0.1']);

    $routers = NetworkFigures::routers(staffHolding(Permission::ViewNetwork));

    expect(array_column($routers, 'name'))->toBe(['tower (10.0.0.2)', 'core (10.0.0.1)'])
        ->and($routers[0])->toMatchArray(['up' => false, 'online' => 0])
        ->and($routers[1])->toMatchArray(['up' => true, 'online' => 2, 'href' => route('routers.index')])
        ->and(NetworkFigures::routers(staffHolding(Permission::ViewSales))[0]['href'])->toBeNull();
});

it('counts the day on the network against yesterday', function () {
    Radacct::factory()->create(['acctstarttime' => '2026-10-10 08:00:00']);
    Radacct::factory()->create(['acctstarttime' => '2026-10-09 08:00:00']);
    Radpostauth::factory()->create(['reply' => 'Access-Reject', 'authdate' => '2026-10-10 09:00:00']);
    Radpostauth::factory()->create(['reply' => 'Access-Accept', 'authdate' => '2026-10-10 09:00:00']);
    usageDay('alice', '2026-10-10', 3_000_000_000);
    usageDay('alice', '2026-10-09', 1_000_000_000, 1_000_000_000);

    expect(NetworkFigures::today())->toMatchArray([
        'sessions' => 1, 'refused' => 1, 'data_today' => '2.79 GB', 'data_yesterday' => '1.86 GB',
    ]);
});

it('gives every IP range with how full it is, fullest first', function () {
    $range = IpRange::factory()->create(['name' => 'Main', 'network' => '10.9.0.0/30']);
    Ip::factory()->for($range, 'range')->create(['address' => '10.9.0.1', 'is_used' => true]);
    IpRange::factory()->create(['name' => 'Spare', 'network' => '10.8.0.0/30']);

    $ranges = NetworkFigures::ranges();

    expect(array_column($ranges, 'range'))->toBe(['Main (10.9.0.0/30)', 'Spare (10.8.0.0/30)'])
        ->and($ranges[0])->toMatchArray(['used' => 1, 'total' => 2, 'percent' => 50]);
});

it('takes a snapshot of who is online per NAS and keeps 7 days', function () {
    $core = Nas::factory()->create(['nasname' => '10.0.0.1']);
    $tower = Nas::factory()->create(['nasname' => '10.0.0.2']);
    Radacct::factory()->count(3)->create(['nasipaddress' => '10.0.0.1']);
    OnlineSnapshot::query()->insert(['nas_id' => $core->id, 'taken_at' => '2026-10-03 11:59:00', 'online' => 9]);
    OnlineSnapshot::query()->insert(['nas_id' => $core->id, 'taken_at' => '2026-10-03 12:01:00', 'online' => 8]);

    $this->artisan('dashboard:snapshot-online')->assertSuccessful();

    expect(OnlineSnapshot::query()->where('taken_at', '2026-10-10 12:00:00')->pluck('online', 'nas_id')->all())
        ->toBe([$core->id => 3, $tower->id => 0])
        ->and(OnlineSnapshot::query()->count())->toBe(3);
});

it('gives the highest online count per hour for the last 24 hours, overall and per NAS', function () {
    $core = Nas::factory()->create();
    $tower = Nas::factory()->create();
    foreach ([['2026-10-10 11:05:00', 5, 2], ['2026-10-10 11:50:00', 7, 1], ['2026-10-10 09:10:00', 4, 4], ['2026-10-09 11:30:00', 99, 99]] as [$at, $a, $b]) {
        OnlineSnapshot::query()->insert([['nas_id' => $core->id, 'taken_at' => $at, 'online' => $a], ['nas_id' => $tower->id, 'taken_at' => $at, 'online' => $b]]);
    }

    $series = NetworkFigures::onlineByHour();

    expect($series['total'])->toHaveCount(24)
        ->and($series['labels'][23])->toBe('12:00')
        ->and($series['total'][22])->toBe(8.0)
        ->and($series['total'][20])->toBe(8.0)
        ->and($series['total'][21])->toBeNull()
        ->and($series['total'][0])->toBeNull()
        ->and($series['nas'][$core->id][22])->toBe(7.0);
});

it('gives invoiced and collected for the last 6 months and collected per day this month', function () {
    turnInvoicingOn();
    $invoice = Invoice::factory()->create(['total' => '800.00', 'issue_date' => '2026-09-01']);
    Payment::factory()->create(['invoice_id' => $invoice->id, 'amount' => '300.00', 'paid_at' => '2026-09-15 10:00:00']);
    Payment::factory()->create(['invoice_id' => $invoice->id, 'amount' => '500.00', 'paid_at' => '2026-10-02 10:00:00']);
    Refund::factory()->create(['invoice_id' => $invoice->id, 'amount' => '50.00', 'refunded_at' => '2026-10-02 11:00:00']);
    $user = staffHolding(Permission::ViewSales);

    $months = MoneyFigures::months($user);
    $days = MoneyFigures::perDay($user);

    expect($months)->toHaveCount(6)
        ->and($months[4])->toMatchArray(['invoiced' => 800.0, 'collected' => 300.0])
        ->and($months[5])->toMatchArray(['invoiced' => 0.0, 'collected' => 450.0])
        ->and($days)->toHaveCount(10)
        ->and($days[1])->toBe(450.0)
        ->and(MoneyFigures::methods($user))->toHaveCount(1)
        ->and(MoneyFigures::methods($user)[0]['value'])->toBe(450.0)
        ->and(MoneyFigures::months(staffHolding(Permission::ViewCustomers)))->toBe([]);
});

it('gives sales per month when invoicing is off', function () {
    Recharge::factory()->create(['amount' => 599, 'created_at' => '2026-10-05 10:00:00']);

    $months = MoneyFigures::months(staffHolding(Permission::ViewSales));

    expect($months[5])->toMatchArray(['sales' => 599.0])
        ->and($months[5])->not->toHaveKey('invoiced');
});

it('compares today with yesterday and this month with last month', function () {
    Recharge::factory()->create(['amount' => 500, 'created_at' => '2026-10-10 09:00:00']);
    Recharge::factory()->create(['amount' => 200, 'created_at' => '2026-10-09 09:00:00']);
    Recharge::factory()->create(['amount' => 1000, 'created_at' => '2026-09-20 09:00:00']);

    $rows = collect(MoneyFigures::comparison(staffHolding(Permission::ViewSales)))->keyBy('key');

    expect($rows['sales']['today'])->toEndWith('500.00')
        ->and($rows['sales']['yesterday'])->toEndWith('200.00')
        ->and($rows['sales']['month'])->toEndWith('700.00')
        ->and($rows['sales']['last_month'])->toEndWith('1,000.00')
        ->and($rows['sales']['change'])->toBe(150);
});

it('puts everything that needs attention in one list, red first', function () {
    AppSetting::put('backup.last_finished_at', now()->subHour()->toIso8601String());
    Nas::factory()->create(['shortname' => 'tower', 'nasname' => '10.0.0.2', 'down_since' => '2026-10-10 10:00:00']);
    Account::factory()->create(['expiry' => '2026-10-08 00:00:00']);
    Account::factory()->count(2)->create(['expiry' => '2026-10-12 00:00:00']);
    app(DashboardCards::class)->register('kyc-missing', 'attention', fn (User $user): array => ['label' => 'KYC missing', 'value' => 4, 'tone' => 'amber']);
    app(DashboardCards::class)->register('kyc-done', 'attention', fn (User $user): array => ['label' => 'KYC done', 'value' => 0, 'tone' => 'neutral']);
    $this->actingAs(staffHolding(...Permission::cases()));

    $items = collect(Livewire::test('pages::dashboard')->instance()->attentionItems)->keyBy('key');

    expect($items->keys()->all())->toBe(['nas-down', 'expired', 'expiring', 'addon-kyc-missing'])
        ->and($items['nas-down'])->toMatchArray(['value' => '1', 'tone' => 'red', 'area' => 'network', 'href' => route('routers.index')])
        ->and($items['nas-down']['detail'])->toContain('tower (10.0.0.2)')
        ->and($items['expiring'])->toMatchArray(['value' => '2', 'tone' => 'amber', 'area' => 'renewals'])
        ->and($items['expiring']['detail'])->toBe('2 without a renewal')
        ->and($items['addon-kyc-missing'])->toMatchArray(['title' => 'KYC missing', 'value' => '4', 'area' => 'addon']);
});

it('leaves the attention list empty when nothing needs attention', function () {
    AppSetting::put('backup.last_finished_at', now()->subHour()->toIso8601String());
    $this->actingAs(staffHolding(...Permission::cases()));

    expect(Livewire::test('pages::dashboard')->instance()->attentionItems)->toBe([]);
});

it('says when the backup is late', function () {
    $this->actingAs(staffHolding(Permission::ManageAppSettings));

    expect(array_column(Livewire::test('pages::dashboard')->instance()->attentionItems, 'key'))->toBe(['backup']);
});

it('compares new customers, renewals and data for the briefing, for staff who see customers', function () {
    $old = Account::factory()->create(['created_at' => '2026-08-01 10:00:00']);
    $older = Account::factory()->create(['created_at' => '2026-08-01 10:00:00']);
    Account::factory()->count(2)->create(['created_at' => '2026-10-10 08:00:00']);
    Account::factory()->create(['created_at' => '2026-10-09 08:00:00']);
    Account::factory()->create(['created_at' => '2026-09-15 08:00:00']);
    Recharge::factory()->for($old)->create(['created_at' => '2026-10-10 09:00:00']);
    Recharge::factory()->for($old)->create(['created_at' => '2026-10-09 09:00:00']);
    Recharge::factory()->for($older)->create(['created_at' => '2026-10-09 10:00:00']);
    usageDay('alice', '2026-10-10', 3_000_000_000);
    usageDay('alice', '2026-10-09', 1_000_000_000, 1_000_000_000);

    $rows = collect(Comparison::rows(staffHolding(Permission::ViewSales, Permission::ViewCustomers)))->keyBy('key');

    expect($rows->keys()->all())->toBe(['sales', 'new', 'renewed', 'data'])
        ->and($rows['new'])->toMatchArray(['today' => '2', 'yesterday' => '1', 'change' => 100, 'month' => '3', 'last_month' => '1', 'so_far' => 300])
        ->and($rows['renewed'])->toMatchArray(['today' => '1', 'yesterday' => '2', 'change' => -50, 'month' => '2', 'last_month' => '0', 'so_far' => null])
        ->and($rows['data'])->toMatchArray(['today' => '2.79 GB', 'yesterday' => '1.86 GB', 'month' => '4.66 GB', 'last_month' => '0 B', 'so_far' => null]);
    expect(array_column(Comparison::rows(staffHolding(Permission::ViewSales)), 'key'))->toBe(['sales']);
});
