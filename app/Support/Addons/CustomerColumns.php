<?php

namespace App\Support\Addons;

use App\Models\Account;
use App\Models\User;
use Closure;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Add-on columns on the customers list (a singleton), after NAS. The values closure gets the page's customers at once
 * (at most 50) and returns a cell per account id, so the list makes one call per column, not one per row. A cell is
 * plain text, or ['text' => ..., 'color' => ...] for a badge; a missing id is an empty cell. A closure that throws
 * gives empty cells and is reported, so the list always opens. Lower $order comes first.
 */
final class CustomerColumns
{
    public const COLORS = ['zinc', 'green', 'red', 'amber', 'blue'];

    /**
     * @var array<string, array{label: Closure(): string, visible: Closure(User): bool, values: Closure(Collection<int, Account>): array<int, string|array{text: string, color?: string}>, order: int}>
     */
    private array $columns = [];

    /**
     * @param  string  $key  lowercase letters, digits and "-", unique across add-ons
     * @param  Closure(): string  $label
     * @param  Closure(User): bool  $visible
     * @param  Closure(Collection<int, Account>): array<int, string|array{text: string, color?: string}>  $values
     */
    public function register(string $key, Closure $label, Closure $visible, Closure $values, int $order = 50): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $key) !== 1) {
            throw new InvalidArgumentException("A customer column key is lowercase letters, digits and -: [{$key}].");
        }

        $this->columns[$key] = ['label' => $label, 'visible' => $visible, 'values' => $values, 'order' => $order];
    }

    /**
     * The columns this staff member sees, in order, with a cell for each of these accounts that has one.
     *
     * @param  Collection<int, Account>  $accounts
     * @return list<array{key: string, label: string, cells: array<int, array{text: string, color: ?string}>}>
     */
    public function table(User $user, Collection $accounts): array
    {
        $columns = array_filter($this->columns, fn (array $column): bool => ($column['visible'])($user));
        uasort($columns, fn (array $a, array $b): int => $a['order'] <=> $b['order']);
        $table = [];

        foreach ($columns as $key => $column) {
            $values = $accounts->isEmpty() ? [] : rescue(fn (): array => ($column['values'])($accounts), [], report: true);
            $table[] = ['key' => $key, 'label' => ($column['label'])(), 'cells' => $this->cells($values)];
        }

        return $table;
    }

    /**
     * @param  array<mixed>  $values
     * @return array<int, array{text: string, color: ?string}>
     */
    private function cells(array $values): array
    {
        $cells = [];

        foreach ($values as $id => $value) {
            if (is_string($value)) {
                $cells[(int) $id] = ['text' => $value, 'color' => null];
            } elseif (is_array($value) && isset($value['text'])) {
                $color = $value['color'] ?? null;
                $cells[(int) $id] = [
                    'text' => (string) $value['text'],
                    'color' => $color === null ? null : (in_array($color, self::COLORS, true) ? $color : 'zinc'),
                ];
            }
        }

        return $cells;
    }
}
