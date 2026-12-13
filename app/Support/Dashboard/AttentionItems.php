<?php

namespace App\Support\Dashboard;

use App\Models\Nas;
use App\Models\User;
use App\Support\Addons\DashboardAttention;

/**
 * Everything that needs attention as one list, for the layouts that show a single list or a task inbox: down NAS, the
 * warning cards (expired, expiring, disabled, dues and add-on cards in the attention group), then what NeedsAttention finds
 * (failed disconnects, skipped renewals, looping logins, data limits, full IP ranges, failed messages, the
 * backup and the queue), then add-on items from DashboardAttention. Red first (a down NAS leads), then amber; nothing that is fine is listed.
 */
final class AttentionItems
{
    /** Names shown in an item's detail before ":count more". */
    private const NAMES = 3;

    private const AREAS = ['expired' => 'renewals', 'expiring' => 'renewals', 'disabled' => 'customers', 'dues' => 'money'];

    /**
     * @param  array<string, array{key: string, label: string, value: int|string, href: ?string, group: string, tone: string, icon: ?string}>  $figures  the dashboard's cards by key
     * @param  array{looping: list<array{username: string, count: int, href: ?string}>, down: list<array{router: string, since: string, for: string}>, messages: int, disconnects: list<array{username: string, reason: string, href: ?string}>, skipped: list<array{username: string, reason: string, href: ?string}>, overLimit: list<array{username: string, used: string, limit: string, href: ?string}>, ranges: list<array{range: string, used: int, total: int}>, server: ?array{backup_age_hours: ?int, backup_late: bool, jobs_waiting: int, jobs_failed: int}}  $attention  NeedsAttention's lists
     * @return list<array{key: string, value: string, title: string, detail: ?string, href: ?string, tone: string, icon: string, area: string}>
     */
    public static function build(User $user, array $figures, array $attention): array
    {
        $items = [];

        if ($attention['down'] !== []) {
            $items[] = self::item('nas-down', (string) count($attention['down']), __('NAS down'),
                self::names(array_map(fn (array $router): string => __(':name for :for', ['name' => $router['router'], 'for' => $router['for']]), $attention['down'])),
                $user->can('viewAny', Nas::class) ? route('routers.index') : null, 'red', 'server-stack', 'network');
        }

        foreach ($figures as $key => $figure) {
            if ($figure['group'] !== 'attention' || ! in_array($figure['tone'], ['red', 'amber'], true)) {
                continue;
            }

            $withoutRenewal = (int) ($figures['without-renewal']['value'] ?? 0);
            $items[] = self::item($key, (string) $figure['value'], $figure['label'],
                $key === 'expiring' ? self::withoutRenewal($withoutRenewal) : null,
                $figure['href'], $figure['tone'], $figure['icon'] ?? 'exclamation-triangle', self::AREAS[$key] ?? (str_starts_with($key, 'addon-') ? 'addon' : 'customers'));
        }

        $rows = [
            ['disconnect-failed', $attention['disconnects'], __('Could not disconnect, still online'), 'red', 'x-circle', 'network'],
            ['renewal-skipped', $attention['skipped'], __('Auto renewals that did not happen'), 'amber', 'arrow-path', 'renewals'],
            ['over-limit', $attention['overLimit'], __('Over the monthly data limit'), 'amber', 'signal', 'customers'],
        ];

        foreach ($rows as [$key, $list, $title, $tone, $icon, $area]) {
            if ($list !== []) {
                $items[] = self::item($key, (string) count($list), $title, self::names(array_column($list, 'username')),
                    count($list) === 1 ? $list[0]['href'] : null, $tone, $icon, $area);
            }
        }

        if ($attention['looping'] !== []) {
            $items[] = self::item('looping-logins', (string) count($attention['looping']), __('Logins stuck in a loop'),
                self::names(array_column($attention['looping'], 'username')),
                $user->can('view-login-log') ? route('login-log.index', ['result' => 'rejected']) : null, 'amber', 'key', 'network');
        }

        if ($attention['ranges'] !== []) {
            $items[] = self::item('ranges-full', (string) count($attention['ranges']), __('IP ranges almost full'),
                self::names(array_column($attention['ranges'], 'range')),
                $user->can('manage-ip-ranges') ? route('ip-ranges.index') : null, 'amber', 'circle-stack', 'network');
        }

        if ($attention['messages'] > 0) {
            $items[] = self::item('messages-failed', (string) $attention['messages'], __('Messages that failed today'), null,
                $user->can('view-notification-log') ? route('notification-log.index', ['status' => 'failed']) : null, 'amber', 'paper-airplane', 'server');
        }

        $server = $attention['server'];

        if ($server !== null && $server['backup_late']) {
            $items[] = self::item('backup', $server['backup_age_hours'] === null ? '' : __(':hours h', ['hours' => $server['backup_age_hours']]),
                __('The backup is late'), $server['backup_age_hours'] === null ? __('No backup has finished yet.') : __('The last backup finished :hours hours ago.', ['hours' => $server['backup_age_hours']]),
                null, 'red', 'clock', 'server');
        }

        if ($server !== null && $server['jobs_failed'] > 0) {
            $items[] = self::item('jobs-failed', (string) $server['jobs_failed'], __('Queue jobs failed'), null, null, 'red', 'queue-list', 'server');
        }

        array_push($items, ...app(DashboardAttention::class)->for($user));

        usort($items, fn (array $a, array $b): int => ($a['tone'] === 'red' ? 0 : 1) <=> ($b['tone'] === 'red' ? 0 : 1));

        return $items;
    }

    /**
     * @return array{key: string, value: string, title: string, detail: ?string, href: ?string, tone: string, icon: string, area: string}
     */
    private static function item(string $key, string $value, string $title, ?string $detail, ?string $href, string $tone, string $icon, string $area): array
    {
        return ['key' => $key, 'value' => $value, 'title' => $title, 'detail' => $detail, 'href' => $href, 'tone' => $tone, 'icon' => $icon, 'area' => $area];
    }

    /**
     * The expiring card's detail: how many of them have no renewal waiting, or nothing when all have one.
     */
    private static function withoutRenewal(int $count): ?string
    {
        if ($count === 0) {
            return null;
        }

        return __(':count without a renewal', ['count' => $count]);
    }

    /**
     * "alice, bob, carol and 2 more".
     *
     * @param  list<string>  $names
     */
    private static function names(array $names): string
    {
        $shown = implode(', ', array_slice($names, 0, self::NAMES));

        return count($names) > self::NAMES ? __(':names and :count more', ['names' => $shown, 'count' => count($names) - self::NAMES]) : $shown;
    }
}
