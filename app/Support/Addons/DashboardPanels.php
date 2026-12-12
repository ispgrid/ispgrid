<?php

namespace App\Support\Addons;

use App\Models\User;
use Closure;

/**
 * Add-on panels on the dashboard (a singleton): Livewire components shown below the layout's own panels, in every
 * layout. Core passes them nothing: each takes the staff member from auth()->user() and checks its own permission
 * again. A wide panel takes the full width, the others half of it on large screens. A $visible closure that throws
 * leaves its panel out and is reported. Lower $order comes first.
 */
final class DashboardPanels
{
    /**
     * @var array<string, array{visible: Closure(User): bool, order: int, wide: bool}>
     */
    private array $panels = [];

    /**
     * @param  string  $component  the Livewire component name, e.g. "fiber::dashboard-panel"
     * @param  Closure(User): bool  $visible
     */
    public function register(string $component, Closure $visible, int $order = 50, bool $wide = false): void
    {
        $this->panels[$component] = ['visible' => $visible, 'order' => $order, 'wide' => $wide];
    }

    /**
     * The components to show this staff member, in order.
     *
     * @return list<array{component: string, wide: bool}>
     */
    public function for(User $user): array
    {
        $panels = array_filter($this->panels, fn (array $panel): bool => rescue(fn (): bool => ($panel['visible'])($user) === true, false, report: true));
        uasort($panels, fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return array_map(fn (string $component, array $panel): array => ['component' => $component, 'wide' => $panel['wide']], array_keys($panels), array_values($panels));
    }
}
