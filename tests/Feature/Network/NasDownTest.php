<?php

use App\Enums\DashboardLayout;
use App\Jobs\SendOperatorAlert;
use App\Models\Nas;
use App\Models\NotificationProvider;
use App\Models\Radacct;
use App\Models\Radpostauth;
use App\Models\User;
use App\Notifications\OperatorAlerts;
use App\Support\NasWatch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-02 12:00:00'));
    NotificationProvider::query()->create(['provider' => OperatorAlerts::PROVIDER, 'enabled' => true,
        'settings' => ['bot_token' => '123:abc', 'chat_id' => '-100200', 'nas_down' => '1', 'nas_up' => '1']]);
});

function checkNas(): array
{
    return app(NasWatch::class)->check(CarbonImmutable::now());
}

it('marks a NAS with customers online down after 10 quiet minutes and alerts once', function () {
    Queue::fake([SendOperatorAlert::class]);
    $nas = Nas::factory()->create(['shortname' => 'tower1', 'nasname' => '10.9.0.1']);
    Radacct::factory()->count(2)->create(['nasipaddress' => '10.9.0.1', 'acctstarttime' => '2026-12-02 08:00:00', 'acctupdatetime' => '2026-12-02 11:50:00']);

    checkNas();
    checkNas();

    expect($nas->fresh()->down_since->toDateTimeString())->toBe('2026-12-02 11:50:00')
        ->and(Activity::query()->where('event', 'went-down')->sole()->attribute_changes['attributes'])->toEqual(['last_heard' => '02/12/2026 11:50', 'online' => 2]);
    Queue::assertPushed(SendOperatorAlert::class, 1);
    Queue::assertPushed(SendOperatorAlert::class, fn (SendOperatorAlert $job): bool => $job->text === 'NAS tower1 (10.9.0.1) is down. Nothing heard since 02/12/2026 11:50; 2 customers were online.');
});

it('reads the session table through indexed lookups only', function () {
    Queue::fake([SendOperatorAlert::class]);
    Nas::factory()->create(['nasname' => '10.9.0.10']);
    Radacct::factory()->create(['nasipaddress' => '10.9.0.10', 'acctstarttime' => '2026-12-01 08:00:00', 'acctupdatetime' => '2026-12-01 09:00:00']);

    DB::enableQueryLog();
    checkNas();
    $radacct = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_contains($query, 'radacct'));

    expect($radacct)->not->toBeEmpty()
        ->and($radacct->filter(fn (string $query): bool => str_contains(strtolower($query), ' or ') || str_contains($query, 'acctupdatetime` >')))->toBeEmpty();
});

it('leaves a NAS up while it was heard less than 10 minutes ago', function () {
    $nas = Nas::factory()->create(['nasname' => '10.9.0.2']);
    Radacct::factory()->create(['nasipaddress' => '10.9.0.2', 'acctstarttime' => '2026-12-02 08:00:00', 'acctupdatetime' => '2026-12-02 11:51:00']);

    checkNas();

    expect($nas->fresh()->down_since)->toBeNull()
        ->and($nas->fresh()->last_heard_at->toDateTimeString())->toBe('2026-12-02 11:51:00');
});

it('does not call a NAS down when its customers all logged off', function () {
    $nas = Nas::factory()->create(['nasname' => '10.9.0.3']);
    Radacct::factory()->closed()->create(['nasipaddress' => '10.9.0.3', 'acctstarttime' => '2026-12-02 08:00:00', 'acctstoptime' => '2026-12-02 10:00:00']);

    checkNas();

    expect($nas->fresh()->down_since)->toBeNull();
});

it('counts the sessions closed as stale when the NAS stopped talking as customers online', function () {
    Queue::fake([SendOperatorAlert::class]);
    $nas = Nas::factory()->create(['shortname' => 'tower4', 'nasname' => '10.9.0.4']);
    Radacct::factory()->count(3)->create(['nasipaddress' => '10.9.0.4', 'acctstarttime' => '2026-12-02 08:00:00', 'acctupdatetime' => '2026-12-02 11:30:00',
        'acctstoptime' => '2026-12-02 11:30:00', 'acctterminatecause' => 'Stale-Session']);
    Radacct::factory()->create(['nasipaddress' => '10.9.0.4', 'acctstarttime' => '2026-12-02 08:00:00', 'acctstoptime' => '2026-12-02 11:00:00', 'acctterminatecause' => 'Stale-Session']);

    checkNas();

    expect($nas->fresh()->down_since->toDateTimeString())->toBe('2026-12-02 11:30:00');
    Queue::assertPushed(SendOperatorAlert::class, fn (SendOperatorAlert $job): bool => str_contains($job->text, '3 customers were online'));
});

it('brings a NAS back up when it is heard again and says for how long it was down', function () {
    Queue::fake([SendOperatorAlert::class]);
    $nas = Nas::factory()->create(['shortname' => 'tower5', 'nasname' => '10.9.0.5']);
    Nas::query()->whereKey($nas->id)->update(['down_since' => '2026-12-02 11:00:00', 'last_heard_at' => '2026-12-02 11:00:00']);
    Radpostauth::factory()->create(['nasipaddress' => '10.9.0.5', 'authdate' => '2026-12-02 11:47:00']);

    $changes = checkNas();

    expect($changes)->toHaveCount(1)
        ->and($changes[0]['event'])->toBe('up')
        ->and($nas->fresh()->down_since)->toBeNull()
        ->and(Activity::query()->where('event', 'came-back')->sole()->attribute_changes['attributes'])->toBe(['down_for' => '47 minutes']);
    Queue::assertPushed(SendOperatorAlert::class, fn (SendOperatorAlert $job): bool => $job->text === 'NAS tower5 (10.9.0.5) is back up after 47 minutes.');
});

it('keeps a NAS down past a day without anything heard', function () {
    $nas = Nas::factory()->create(['nasname' => '10.9.0.6']);
    Nas::query()->whereKey($nas->id)->update(['down_since' => '2026-11-30 09:00:00', 'last_heard_at' => '2026-11-30 09:00:00']);

    checkNas();

    expect($nas->fresh()->down_since->toDateTimeString())->toBe('2026-11-30 09:00:00');
});

it('leaves the NAS edit time alone, so the NAS page still knows when it was last saved', function () {
    Queue::fake([SendOperatorAlert::class]);
    $nas = Nas::factory()->create(['nasname' => '10.9.0.7', 'updated_at' => '2026-12-01 09:00:00']);
    Radacct::factory()->create(['nasipaddress' => '10.9.0.7', 'acctstarttime' => '2026-12-02 08:00:00', 'acctupdatetime' => '2026-12-02 11:00:00']);

    checkNas();

    expect($nas->fresh()->updated_at->toDateTimeString())->toBe('2026-12-01 09:00:00')
        ->and($nas->fresh()->down_since)->not->toBeNull();
});

it('sends no alert when operator alerts are off or that alert is switched off', function (array $change) {
    Queue::fake([SendOperatorAlert::class]);
    NotificationProvider::query()->where('provider', OperatorAlerts::PROVIDER)->first()->fill($change)->save();
    Nas::factory()->create(['nasname' => '10.9.0.8']);
    Radacct::factory()->create(['nasipaddress' => '10.9.0.8', 'acctstarttime' => '2026-12-02 08:00:00', 'acctupdatetime' => '2026-12-02 11:00:00']);

    checkNas();

    Queue::assertNotPushed(SendOperatorAlert::class);
})->with([
    'alerts off' => [['enabled' => false]],
    'NAS down switched off' => [['settings' => ['bot_token' => '123:abc', 'chat_id' => '-100200', 'nas_down' => '0', 'nas_up' => '1']]],
]);

it('lists a NAS that is down on the dashboard and the NAS page until it is back', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $nas = Nas::factory()->create(['shortname' => 'tower9', 'nasname' => '10.9.0.9']);
    Nas::query()->whereKey($nas->id)->update(['down_since' => '2026-11-30 09:00:00']);

    Livewire::test('pages::dashboard')
        ->assertSee('NAS down')
        ->assertSee('tower9 (10.9.0.9)')
        ->assertSee('Down 2 days 3 hours');
    $user->forceFill(['dashboard_layout' => DashboardLayout::Classic->value])->save();
    Livewire::test('pages::dashboard')->assertSee('Down since 30/11/2026 09:00 (2 days 3 hours)');
    Livewire::test('pages::network.routers')->assertSee('Down since 30/11/2026 09:00');
});

it('schedules the check', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('nas:check-down');
});
