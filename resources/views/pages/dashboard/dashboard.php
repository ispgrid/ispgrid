<?php

use App\Enums\DashboardLayout;
use App\Models\Account;
use App\Models\AppSetting;
use App\Models\Nas;
use App\Models\Radpostauth;
use App\Models\User;
use App\Support\Addons\DashboardAttention;
use App\Support\Addons\DashboardCards;
use App\Support\Addons\DashboardPanels;
use App\Support\Dashboard\AttentionItems;
use App\Support\Dashboard\Comparison;
use App\Support\Dashboard\MoneyFigures;
use App\Support\Dashboard\NeedsAttention;
use App\Support\Dashboard\NetworkFigures;
use App\Support\Dashboard\RenewalFigures;
use App\Support\Dashboard\TodayFigures;
use App\Support\Units;
use App\Support\Usage;
use Carbon\CarbonInterface;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Dashboard')] class extends Component
{
    /**
     * The layout this staff member sees (their own choice on Appearance, else the app default).
     */
    #[Computed]
    public function layout(): DashboardLayout
    {
        /** @var User $user */
        $user = auth()->user();

        return DashboardLayout::for($user);
    }

    /**
     * The numbers of the day, each opening the list it counts when the role can open that list.
     *
     * @return list<array{key: string, label: string, value: int, href: ?string, group: string, tone: string, icon: string, trend: ?list<float>, caption: ?string}>
     */
    #[Computed]
    public function todayFigures(): array
    {
        /** @var User $user */
        $user = auth()->user();

        return TodayFigures::cards($user);
    }

    /**
     * The money cards (View sales only; empty otherwise).
     *
     * @return list<array{key: string, label: string, value: string, href: ?string, hint: ?string, group: string, tone: string, icon: string, trend: ?list<float>, caption: ?string}>
     */
    #[Computed]
    public function moneyFigures(): array
    {
        /** @var User $user */
        $user = auth()->user();

        return MoneyFigures::cards($user);
    }

    /**
     * The day's figures and the money cards together, values formatted, split into the dashboard's groups in the order
     * the figures come (Needs attention: expired, expiring, disabled, then dues). Money values are long, so their cards
     * are compact.
     *
     * @return array{attention: list<array{key: string, label: string, value: string, href: ?string, hint: ?string, group: string, tone: string, icon: string, trend: ?list<float>, caption: ?string, compact: bool}>, customers: list<array{key: string, label: string, value: string, href: ?string, hint: ?string, group: string, tone: string, icon: string, trend: ?list<float>, caption: ?string, compact: bool}>, renewals: list<array{key: string, label: string, value: string, href: ?string, hint: ?string, group: string, tone: string, icon: string, trend: ?list<float>, caption: ?string, compact: bool}>, money: list<array{key: string, label: string, value: string, href: ?string, hint: ?string, group: string, tone: string, icon: string, trend: ?list<float>, caption: ?string, compact: bool}>}
     */
    #[Computed]
    public function cardGroups(): array
    {
        $groups = ['attention' => [], 'customers' => [], 'renewals' => [], 'money' => []];

        foreach ($this->todayFigures as $card) {
            $groups[$card['group']][] = [...$card, 'value' => number_format($card['value']), 'hint' => null, 'compact' => false];
        }

        foreach ($this->moneyFigures as $card) {
            $groups[$card['group']][] = [...$card, 'compact' => true];
        }

        /** @var User $user */
        $user = auth()->user();

        foreach (app(DashboardCards::class)->for($user) as $group => $cards) {
            array_push($groups[$group], ...$cards);
        }

        return $groups;
    }

    /**
     * Every figure by its key (core's, then add-ons' as "addon-<key>"), for the layouts that place figures one by one.
     *
     * @return array<string, array{key: string, label: string, value: string, href: ?string, hint: ?string, group: string, tone: string, icon: ?string, trend: ?list<float>, caption: ?string, compact: bool}>
     */
    #[Computed]
    public function figures(): array
    {
        return collect($this->cardGroups)->flatten(1)->keyBy('key')->all();
    }

    /**
     * Add-on cards for the layouts other than Classic: every one except the attention cards that warn, which those
     * layouts list with the other things that need attention.
     *
     * @return list<array{key: string, label: string, value: string, href: ?string, hint: ?string, group: string, tone: string, icon: ?string, trend: ?list<float>, caption: ?string, compact: bool}>
     */
    #[Computed]
    public function addonFigures(): array
    {
        return array_values(array_filter($this->figures, fn (array $card): bool => str_starts_with($card['key'], 'addon-')
            && ! ($card['group'] === 'attention' && $card['tone'] !== 'neutral')));
    }

    /**
     * Whether any Needs attention tile has something to warn about; the heading is red only then.
     */
    #[Computed]
    public function attentionUrgent(): bool
    {
        return collect($this->cardGroups['attention'])->contains(fn (array $card): bool => $card['tone'] !== 'neutral');
    }

    /**
     * Everything that needs attention as one list, red first (the layouts that show a single list).
     *
     * @return list<array{key: string, value: string, title: string, detail: ?string, href: ?string, tone: string, icon: string, area: string}>
     */
    #[Computed]
    public function attentionItems(): array
    {
        /** @var User $user */
        $user = auth()->user();

        return AttentionItems::build($user, $this->figures, $this->attention);
    }

    /**
     * Add-on items in the attention list, for the classic layout (the others show them in attentionItems).
     *
     * @return list<array{key: string, value: string, title: string, detail: ?string, href: ?string, tone: string, icon: string, area: string}>
     */
    #[Computed]
    public function addonAttention(): array
    {
        /** @var User $user */
        $user = auth()->user();

        return app(DashboardAttention::class)->for($user);
    }

    /**
     * Add-on panels for this staff member, below the layout's own panels.
     *
     * @return list<array{component: string, wide: bool}>
     */
    #[Computed]
    public function addonPanels(): array
    {
        /** @var User $user */
        $user = auth()->user();

        return app(DashboardPanels::class)->for($user);
    }

    /**
     * The top 5 plans by sales this month (View sales only; empty otherwise).
     *
     * @return list<array{plan: string, recharges: int, amount: string, value: float}>
     */
    #[Computed]
    public function topPlans(): array
    {
        /** @var User $user */
        $user = auth()->user();

        return MoneyFigures::topPlans($user);
    }

    /**
     * Usage cards (staff who see customers): the network per day for the last 5 days, and the top 5 customers today
     * and this month. Null for staff who do not see customers.
     *
     * @return ?array{days: list<array{day: string, download: string, upload: string, total: string}>, today: list<array{username: string, data: string, href: ?string}>, month: list<array{username: string, data: string, href: ?string}>}
     */
    #[Computed]
    public function usage(): ?array
    {
        /** @var User $user */
        $user = auth()->user();

        if (! $user->can('viewAny', Account::class)) {
            return null;
        }

        $format = (string) AppSetting::valueOf('date_format', 'd/m/Y');
        $top = function (CarbonInterface $from): array {
            $rows = Usage::top($from, 5);
            $ids = Account::query()->whereIn('username', array_column($rows, 'username'))->pluck('id', 'username');

            return array_map(fn (array $row): array => [
                'username' => $row['username'],
                'data' => Units::bytes($row['bytes']),
                'href' => isset($ids[$row['username']]) ? route('customers.show', $ids[$row['username']]) : null,
            ], $rows);
        };

        return [
            'days' => array_map(fn (array $day): array => [
                'day' => $day['day']->format($format),
                'download' => Units::bytes($day['download']),
                'upload' => Units::bytes($day['upload']),
                'total' => Units::bytes($day['download'] + $day['upload']),
            ], Usage::network(5)),
            'today' => $top(now()->startOfDay()),
            'month' => $top(now()->startOfMonth()),
        ];
    }

    /**
     * What needs attention, each list empty when nothing does (the view hides empty ones).
     *
     * @return array{looping: list<array{username: string, count: int, href: ?string}>, down: list<array{router: string, since: string, for: string}>, messages: int, disconnects: list<array{username: string, reason: string, href: ?string}>, skipped: list<array{username: string, reason: string, href: ?string}>, overLimit: list<array{username: string, used: string, limit: string, href: ?string}>, ranges: list<array{range: string, used: int, total: int}>, server: ?array{backup_age_hours: ?int, backup_late: bool, jobs_waiting: int, jobs_failed: int}}
     */
    #[Computed]
    public function attention(): array
    {
        /** @var User $user */
        $user = auth()->user();
        $attention = new NeedsAttention($user);

        return [
            'looping' => $attention->loopingLogins(),
            'down' => $attention->downRouters(),
            'messages' => $attention->failedMessages(),
            'disconnects' => $attention->failedDisconnects(),
            'skipped' => $attention->skippedRenewals(),
            'overLimit' => $attention->overDataLimit(),
            'ranges' => $attention->fullRanges(),
            'server' => $attention->server(),
        ];
    }

    /**
     * The last 10 refused or dropped login attempts.
     *
     * @return list<array{id: int, username: string, when: string, result: string, color: string, reason: string, router: string, mac: string}>
     */
    #[Computed]
    public function failedLogins(): array
    {
        $format = AppSetting::valueOf('date_format', 'd/m/Y').' H:i';
        $routers = Nas::names();

        return Radpostauth::query()->where('reply', '!=', 'Access-Accept')->orderByDesc('id')->limit(10)->get()
            ->map(fn (Radpostauth $login): array => $login->forTable($routers, $format))
            ->all();
    }

    /**
     * Live routers whose RouterOS is too old to send Message-Authenticator (spec section 5).
     *
     * @return list<array{id: int, router: string, warning: string}>
     */
    #[Computed]
    public function outdatedRouters(): array
    {
        return Nas::query()
            ->orderBy('shortname')
            ->get()
            ->filter(fn (Nas $router): bool => $router->versionWarning() !== null)
            ->map(fn (Nas $router): array => [
                'id' => $router->id,
                'router' => ($router->shortname ?? $router->nasname).' ('.$router->nasname.')',
                'warning' => $router->versionWarning(),
            ])
            ->values()
            ->all();
    }

    /**
     * Invoiced and collected (or sales) for the last 6 months, View sales only.
     *
     * @return list<array{month: string, label: string, invoiced?: float, collected?: float, sales?: float}>
     */
    #[Computed]
    public function moneyMonths(): array
    {
        /** @var User $user */
        $user = auth()->user();

        return MoneyFigures::months($user);
    }

    /**
     * Collected (or sales) per day this month, View sales only.
     *
     * @return list<float>
     */
    #[Computed]
    public function moneyPerDay(): array
    {
        /** @var User $user */
        $user = auth()->user();

        return MoneyFigures::perDay($user);
    }

    /**
     * Collected this month per payment method, View sales with invoicing on.
     *
     * @return list<array{method: string, amount: string, value: float}>
     */
    #[Computed]
    public function moneyMethods(): array
    {
        /** @var User $user */
        $user = auth()->user();

        return MoneyFigures::methods($user);
    }

    /**
     * This month's collected as a share of this month's invoiced, or null without invoicing or invoices.
     */
    #[Computed]
    public function collectedShare(): ?int
    {
        $months = $this->moneyMonths;
        $month = end($months) ?: [];

        return ($month['invoiced'] ?? 0) > 0 ? (int) round(($month['collected'] ?? 0) * 100 / $month['invoiced']) : null;
    }

    /**
     * Today against yesterday and this month against last month, for the briefing.
     *
     * @return list<array{key: string, label: string, today: string, yesterday: string, change: ?int, month: string, last_month: string, so_far: ?int}>
     */
    #[Computed]
    public function comparison(): array
    {
        /** @var User $user */
        $user = auth()->user();

        return Comparison::rows($user);
    }

    /**
     * Every NAS with who is online on it, the down ones first.
     *
     * @return list<array{id: int, name: string, up: bool, online: int, heard: ?string, down_for: ?string, href: ?string}>
     */
    #[Computed]
    public function routers(): array
    {
        /** @var User $user */
        $user = auth()->user();

        return NetworkFigures::routers($user);
    }

    /**
     * Sessions and refused logins today, and data today and yesterday.
     *
     * @return array{sessions: int, refused: int, data_today: string, data_yesterday: string, bytes_today: int, bytes_yesterday: int}
     */
    #[Computed]
    public function networkToday(): array
    {
        return NetworkFigures::today();
    }

    /**
     * Every IP range with how full it is, fullest first.
     *
     * @return list<array{range: string, used: int, total: int, percent: int}>
     */
    #[Computed]
    public function ranges(): array
    {
        return NetworkFigures::ranges();
    }

    /**
     * The highest online count per hour for the last 24 hours, in total and per NAS.
     *
     * @return array{labels: list<string>, total: list<?float>, nas: array<int, list<?float>>}
     */
    #[Computed]
    public function onlineByHour(): array
    {
        return NetworkFigures::onlineByHour();
    }

    /**
     * Who expires on each of the next 14 days, with and without a renewal set.
     *
     * @return list<array{day: string, label: string, short: string, total: int, none: int}>
     */
    #[Computed]
    public function forecast(): array
    {
        return RenewalFigures::forecast();
    }

    /**
     * The share of renewals made on time, per month for 6 months.
     *
     * @return list<array{month: string, label: string, renewals: int, percent: ?int}>
     */
    #[Computed]
    public function onTime(): array
    {
        return RenewalFigures::onTime();
    }

    /**
     * Who expires before midnight, for staff who see customers.
     *
     * @return list<array{username: string, name: ?string, plan: ?string, expires: string, renewal: bool, href: string}>
     */
    #[Computed]
    public function expiringToday(): array
    {
        /** @var User $user */
        $user = auth()->user();

        return RenewalFigures::expiringToday($user);
    }
};
