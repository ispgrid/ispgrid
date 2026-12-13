<?php

namespace App\Support\Addons;

use App\Models\User;
use App\Support\Heroicons;
use Closure;
use InvalidArgumentException;

/**
 * Add-on items in the dashboard's "needs attention" list (a singleton). Each closure gets the staff member and returns
 * a list of items, empty when nothing needs attention or the staff member may not see it. An item with no title or a
 * value of 0 is left out. It runs on every dashboard load, so it reads the add-on's own database and never a remote
 * server; one that throws is left out and reported, so the dashboard always opens. Lower $order comes first.
 */
final class DashboardAttention
{
    public const TONES = ['amber', 'red'];

    /**
     * @var array<string, array{items: Closure(User): mixed, order: int}> what an add-on returns is checked, not trusted
     */
    private array $sources = [];

    /**
     * @param  string  $key  lowercase letters, digits and "-", unique across add-ons (e.g. "fiber")
     * @param  Closure(User): list<array{title: string, value: int|string, detail?: ?string, href?: ?string, tone?: string, icon?: ?string}>  $items
     */
    public function register(string $key, Closure $items, int $order = 50): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $key) !== 1) {
            throw new InvalidArgumentException("A dashboard attention key is lowercase letters, digits and -: [{$key}].");
        }

        $this->sources[$key] = ['items' => $items, 'order' => $order];
    }

    /**
     * The items this staff member sees, in order, shaped like core's attention items. The first item of a source is
     * keyed "addon-<key>", the next ones "addon-<key>-2" and on.
     *
     * @return list<array{key: string, value: string, title: string, detail: ?string, href: ?string, tone: string, icon: string, area: string}>
     */
    public function for(User $user): array
    {
        $sources = $this->sources;
        uasort($sources, fn (array $a, array $b): int => $a['order'] <=> $b['order']);
        $shaped = [];

        foreach ($sources as $key => $source) {
            $items = rescue(fn (): mixed => ($source['items'])($user), [], report: true);

            foreach (is_array($items) ? array_values($items) : [] as $index => $item) {
                if (is_array($item) && isset($item['title'], $item['value']) && $item['value'] !== 0 && $item['value'] !== '') {
                    $shaped[] = $this->shape('addon-'.$key.($index === 0 ? '' : '-'.($index + 1)), $item);
                }
            }
        }

        return $shaped;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{key: string, value: string, title: string, detail: ?string, href: ?string, tone: string, icon: string, area: string}
     */
    private function shape(string $key, array $item): array
    {
        $value = $item['value'];
        $icon = $item['icon'] ?? null;
        $tone = $item['tone'] ?? 'amber';

        return [
            'key' => $key,
            'value' => is_int($value) ? number_format($value) : (string) $value,
            'title' => (string) $item['title'],
            'detail' => isset($item['detail']) ? (string) $item['detail'] : null,
            'href' => isset($item['href']) ? (string) $item['href'] : null,
            'tone' => in_array($tone, self::TONES, true) ? $tone : 'amber',
            'icon' => is_string($icon) && Heroicons::has($icon) ? $icon : 'exclamation-triangle',
            'area' => 'addon',
        ];
    }
}
