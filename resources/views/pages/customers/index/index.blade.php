<section class="grid grid-cols-1 gap-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <x-ui.heading level="1" size="xl">{{ __('Customers') }}</x-ui.heading>
            <x-ui.text muted class="mt-1">{{ __('Everyone who logs in through your NAS. FreeRADIUS knows each customer by their username.') }}</x-ui.text>
        </div>

        @can('create', \App\Models\Account::class)
            <x-ui.button icon="plus" :href="route('customers.create')" wire:navigate>{{ __('Add customer') }}</x-ui.button>
        @endcan
    </div>

    <div x-data="{ more: false }" class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <x-ui.input wire:model.live.debounce.300ms="search" type="search" :label="__('Search')" :placeholder="__('Username, account ID, name, mobile, email or IP')" autocomplete="off" />
        {{-- On a phone the other filters fold away behind one button, so the list starts on the first screen. --}}
        <x-ui.button variant="secondary" size="sm" icon="adjustments-horizontal" class="justify-self-start sm:hidden" x-on:click="more = ! more" x-bind:aria-expanded="more">{{ __('Filters') }}</x-ui.button>
        <div class="grid grid-cols-1 gap-3 max-sm:hidden sm:contents" x-bind:class="{ 'max-sm:hidden': ! more }">
        <x-ui.select wire:model.live="status" :label="__('Status')" :options="$this->statuses" />
        <x-ui.select wire:model.live="plan" :label="__('Plan')" :options="$this->plans" :placeholder="__('All plans')" />
        <x-ui.select wire:model.live="type" :label="__('Type')" :options="$this->types" :placeholder="__('All types')" />
        <x-ui.select wire:model.live="router" :label="__('NAS')" :options="$this->routers" :placeholder="__('All NAS')" />
        <x-ui.select wire:model.live="connection" :label="__('Connection type')" :options="$this->connectionTypes" :placeholder="__('All connection types')" />
        <x-ui.select wire:model.live="expiring" :label="__('Expiring')" :options="$this->expiringChoices" />
        <x-ui.select wire:model.live="expired" :label="__('Expired')" :options="$this->expiredChoices" />
        @if ($this->sources !== [])
            <x-ui.select wire:model.live="source" :label="__('Source')" :options="$this->sources" />
        @endif
        </div>
    </div>

    @if ($this->extraFilters !== [])
        <div class="flex flex-wrap items-center gap-2">
            <x-ui.text muted>{{ __('Also showing only:') }}</x-ui.text>
            @foreach ($this->extraFilters as $label)
                <x-ui.badge color="blue">{{ $label }}</x-ui.badge>
            @endforeach
            <x-ui.button variant="ghost" size="sm" icon="x-mark" wire:click="clearExtraFilters">{{ __('Clear') }}</x-ui.button>
        </div>
    @endif

    <x-ui.table>
        <x-slot:head>
            <x-ui.th>{{ __('Customer') }}</x-ui.th>
            @if ($this->showsAccountNumbers)
                <x-ui.th>{{ __('Account ID') }}</x-ui.th>
            @endif
            <x-ui.th>{{ __('Type') }}</x-ui.th>
            <x-ui.th>{{ __('Plan') }}</x-ui.th>
            <x-ui.th>{{ __('Status') }}</x-ui.th>
            <x-ui.th>{{ __('Expiry') }}</x-ui.th>
            <x-ui.th>{{ __('NAS') }}</x-ui.th>
            @foreach ($this->addonColumns as $column)
                <x-ui.th wire:key="column-{{ $column['key'] }}">{{ $column['label'] }}</x-ui.th>
            @endforeach
        </x-slot:head>

        @forelse ($this->rows as $row)
            <tr wire:key="account-{{ $row['id'] }}">
                <x-ui.td>
                    @if ($row['online'])
                        <span class="me-1 inline-block size-2 rounded-full bg-green-500 align-middle" title="{{ __('Online') }}"><span class="sr-only">{{ __('Online') }}</span></span>
                    @endif
                    <x-ui.link href="{{ route('customers.show', $row['id']) }}" wire:navigate class="font-medium">{{ $row['name'] }}</x-ui.link>
                    @if ($row['trashed'])
                        <x-ui.badge class="ms-2">{{ __('Deleted') }}</x-ui.badge>
                    @endif
                    @if ($row['login'] !== null)
                        <span class="block text-xs text-zinc-600 dark:text-zinc-400">{{ $row['login'] }}</span>
                    @endif
                </x-ui.td>
                @if ($this->showsAccountNumbers)
                    <x-ui.td class="whitespace-nowrap">{{ $row['account_number'] }}</x-ui.td>
                @endif
                <x-ui.td>{{ $row['type'] }}</x-ui.td>
                <x-ui.td>{{ $row['plan'] ?? __('None') }}</x-ui.td>
                <x-ui.td><x-ui.badge :color="$row['color']">{{ $row['status'] }}</x-ui.badge></x-ui.td>
                <x-ui.td class="tabular-nums whitespace-nowrap">
                    @if ($row['pending'])
                        {{ __('Not started') }}
                    @elseif ($row['expiry'] === null)
                        {{ __('Never') }}
                    @else
                        {{ $row['expiry'] }}
                        @if ($row['expired'])
                            <x-ui.badge color="red" class="ms-1">{{ __('Expired') }}</x-ui.badge>
                        @endif
                    @endif
                </x-ui.td>
                <x-ui.td>{{ $row['router'] ?? __('Any NAS') }}</x-ui.td>
                @foreach ($this->addonColumns as $column)
                    @php($cell = $column['cells'][$row['id']] ?? null)
                    <x-ui.td wire:key="cell-{{ $row['id'] }}-{{ $column['key'] }}">
                        @if ($cell !== null && $cell['color'] !== null)
                            <x-ui.badge :color="$cell['color']">{{ $cell['text'] }}</x-ui.badge>
                        @elseif ($cell !== null)
                            {{ $cell['text'] }}
                        @endif
                    </x-ui.td>
                @endforeach
            </tr>
        @empty
            <tr>
                <x-ui.td :colspan="$this->columnCount" class="text-center text-zinc-600 dark:text-zinc-400">{{ __('No customers match.') }}</x-ui.td>
            </tr>
        @endforelse
    </x-ui.table>

    {{ $this->accounts->links() }}
</section>
