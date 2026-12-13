<?php

use App\Enums\DashboardLayout;
use App\Models\User;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Appearance settings')] class extends Component
{
    /** The staff member's own dashboard layout; empty uses the app default. */
    public string $dashboardLayout = '';

    public function mount(): void
    {
        $this->dashboardLayout = DashboardLayout::tryFrom((string) $this->user()->dashboard_layout)?->value ?? '';
    }

    /**
     * @return array<string, array{icon: string, label: string}>
     */
    #[Computed]
    public function modes(): array
    {
        return [
            'light' => ['icon' => 'sun', 'label' => __('Light')],
            'dark' => ['icon' => 'moon', 'label' => __('Dark')],
            'system' => ['icon' => 'computer-desktop', 'label' => __('System')],
        ];
    }

    /**
     * The choices, the app default first.
     *
     * @return array<string, array{label: string, description: string}>
     */
    #[Computed]
    public function layouts(): array
    {
        $default = DashboardLayout::default();
        $choices = ['' => ['label' => __('Use the default (:layout)', ['layout' => $default->label()]), 'description' => __('Follows App settings, so it changes when the default does.')]];

        foreach (DashboardLayout::cases() as $layout) {
            $choices[$layout->value] = ['label' => $layout->label(), 'description' => $layout->description()];
        }

        return $choices;
    }

    /**
     * Saves the staff member's own layout ('' goes back to the app default).
     */
    public function chooseLayout(string $value): void
    {
        $this->resetErrorBag();
        validator(['dashboardLayout' => $value], ['dashboardLayout' => ['nullable', Rule::in(array_column(DashboardLayout::cases(), 'value'))]])->validate();

        $this->user()->update(['dashboard_layout' => $value === '' ? null : $value]);
        $this->dashboardLayout = $value;
    }

    private function user(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }
};
