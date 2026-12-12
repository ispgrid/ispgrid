<?php

namespace App\Support\Addons;

use App\Models\User;
use App\Support\Heroicons;
use Closure;
use InvalidArgumentException;

/**
 * Add-on figure cards on the dashboard (a singleton), shown after core's cards in their group. Each closure gets the
 * staff member and returns the card, or null to leave it out (no permission, nothing to show). It runs on every
 * dashboard load, so it reads the add-on's own database and never a remote server; one that throws is left out and
 * reported, so the dashboard always opens. Lower $order comes first.
 */
final class DashboardCards
{
    public const GROUPS = ['attention', 'customers', 'renewals', 'money'];

    public const TONES = ['neutral', 'green', 'amber', 'red'];

    /**
     * @var array<string, array{group: string, card: Closure(User): ?array<string, mixed>, order: int}>
     */
    private array $cards = [];

    /**
     * @param  string  $key  lowercase letters, digits and "-", unique across add-ons (e.g. "documents-missing")
     * @param  string  $group  one of self::GROUPS
     * @param  Closure(User): ?array{label: string, value: int|string, href?: ?string, tone?: string, icon?: ?string, hint?: ?string}  $card
     */
    public function register(string $key, string $group, Closure $card, int $order = 50): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $key) !== 1) {
            throw new InvalidArgumentException("A dashboard card key is lowercase letters, digits and -: [{$key}].");
        }

        if (! in_array($group, self::GROUPS, true)) {
            throw new InvalidArgumentException("The dashboard has no group [{$group}].");
        }

        $this->cards[$key] = ['group' => $group, 'card' => $card, 'order' => $order];
    }

    /**
     * The cards this staff member sees, per group, in order, shaped like core's dashboard cards.
     *
     * @return array<string, list<array{key: string, label: string, value: string, href: ?string, hint: ?string, group: string, tone: string, icon: ?string, trend: null, caption: null, compact: bool}>>
     */
    public function for(User $user): array
    {
        $registered = $this->cards;
        uasort($registered, fn (array $a, array $b): int => $a['order'] <=> $b['order']);
        $groups = array_fill_keys(self::GROUPS, []);

        foreach ($registered as $key => $entry) {
            $card = rescue(fn (): ?array => ($entry['card'])($user), null, report: true);

            if (is_array($card) && isset($card['label'], $card['value'])) {
                $groups[$entry['group']][] = $this->shape($key, $card, $entry['group']);
            }
        }

        return $groups;
    }

    /**
     * @param  array<string, mixed>  $card
     * @return array{key: string, label: string, value: string, href: ?string, hint: ?string, group: string, tone: string, icon: ?string, trend: null, caption: null, compact: bool}
     */
    private function shape(string $key, array $card, string $group): array
    {
        $value = $card['value'];
        $icon = $card['icon'] ?? null;
        $tone = $card['tone'] ?? 'neutral';

        return [
            'key' => 'addon-'.$key,
            'label' => (string) $card['label'],
            'value' => is_int($value) ? number_format($value) : (string) $value,
            'href' => isset($card['href']) ? (string) $card['href'] : null,
            'hint' => isset($card['hint']) ? (string) $card['hint'] : null,
            'group' => $group,
            'tone' => in_array($tone, self::TONES, true) ? $tone : 'neutral',
            'icon' => is_string($icon) && Heroicons::has($icon) ? $icon : null,
            'trend' => null,
            'caption' => null,
            'compact' => $group === 'money',
        ];
    }
}
