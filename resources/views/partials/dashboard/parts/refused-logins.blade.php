{{-- The last 10 refused or dropped logins. --}}
<x-ui.card>
    <div class="flex flex-wrap items-start justify-between gap-4">
        <x-ui.heading>{{ __('Latest refused logins') }}</x-ui.heading>
        @can('view-login-log')
            <x-ui.link href="{{ route('login-log.index', ['result' => 'rejected']) }}" wire:navigate class="text-sm">{{ __('Open the login log') }}</x-ui.link>
        @endcan
    </div>
    @if ($this->failedLogins === [])
        <x-ui.text muted class="mt-4">{{ __('No refused login yet.') }}</x-ui.text>
    @else
        <x-ui.table class="mt-4">
            <x-slot:head>
                <x-ui.th>{{ __('When') }}</x-ui.th>
                <x-ui.th>{{ __('Username') }}</x-ui.th>
                <x-ui.th>{{ __('Result') }}</x-ui.th>
                <x-ui.th>{{ __('Reason') }}</x-ui.th>
                <x-ui.th>{{ __('NAS') }}</x-ui.th>
            </x-slot:head>
            @foreach ($this->failedLogins as $login)
                <tr wire:key="refused-{{ $login['id'] }}">
                    <x-ui.td class="tabular-nums whitespace-nowrap">{{ $login['when'] }}</x-ui.td>
                    <x-ui.td class="font-medium">{{ $login['username'] }}</x-ui.td>
                    <x-ui.td><x-ui.badge :color="$login['color']">{{ $login['result'] }}</x-ui.badge></x-ui.td>
                    <x-ui.td class="break-words">{{ $login['reason'] }}</x-ui.td>
                    <x-ui.td>{{ $login['router'] }}</x-ui.td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif
</x-ui.card>
