<?php

namespace Tests\Fixtures;

use App\Http\Middleware\SelfcareSession;
use Livewire\Component;

/**
 * An add-on section on the Selfcare home, for the Selfcare tests. It takes the customer from the session, as every
 * add-on section must.
 */
class FixtureSelfcareSection extends Component
{
    public string $title = 'Fixture section';

    public function render(): string
    {
        $username = SelfcareSession::account()?->username ?? 'nobody';

        return '<div>'.e($this->title).' for '.e($username).'</div>';
    }
}
