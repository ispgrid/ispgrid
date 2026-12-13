<?php

namespace Tests\Fixtures;

use Livewire\Component;

/**
 * An add-on panel on the dashboard, for the dashboard seam tests. It takes the staff member from the session, as
 * every add-on panel must.
 */
class FixtureDashboardPanel extends Component
{
    public function render(): string
    {
        return '<div>Fixture panel for '.e(auth()->user()?->name ?? 'nobody').'</div>';
    }
}
