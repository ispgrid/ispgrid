{{-- The 5 plans with the most sales this month, for View sales. --}}
@can('view-sales')
    @include('partials.dashboard.parts.bar-list', [
        'title' => __('Top plans this month'),
        'empty' => __('No plan sold this month yet.'),
        'rows' => array_map(fn (array $plan): array => ['label' => $plan['plan'], 'display' => $plan['amount'], 'value' => $plan['value'],
            'note' => trans_choice('{1} 1 recharge|[2,*] :count recharges', $plan['recharges'], ['count' => number_format($plan['recharges'])])], $this->topPlans),
    ])
@endcan
