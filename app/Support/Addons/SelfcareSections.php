<?php

namespace App\Support\Addons;

use App\Models\Account;
use Closure;

/**
 * Add-on sections on the Selfcare home (a singleton): Livewire components shown after core's sections, before the
 * links at the bottom. Core passes them nothing: each takes the customer from SelfcareSession::account(), never from
 * an id the browser could change. Lower $order comes first.
 */
final class SelfcareSections
{
    /**
     * @var array<string, array{visible: Closure(Account): bool, order: int}>
     */
    private array $sections = [];

    /**
     * @param  string  $component  the Livewire component name, e.g. "pkg::selfcare-section"
     * @param  Closure(Account): bool  $visible
     */
    public function register(string $component, Closure $visible, int $order = 50): void
    {
        $this->sections[$component] = ['visible' => $visible, 'order' => $order];
    }

    /**
     * The components to show this customer, in order.
     *
     * @return list<string>
     */
    public function for(Account $account): array
    {
        $sections = array_filter($this->sections, fn (array $section): bool => ($section['visible'])($account));
        uasort($sections, fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return array_keys($sections);
    }
}
