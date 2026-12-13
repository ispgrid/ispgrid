{{-- F, Daily briefing: one narrow page that reads top to bottom, what happened since midnight, what to do, and the
     figures against yesterday and last month. --}}
@php
    $since = array_values(array_filter([
        isset($this->figures['new-today']) ? trans_choice('{0} no new customer|{1} 1 new customer|[2,*] :count new customers', (int) $this->figures['new-today']['value'], ['count' => $this->figures['new-today']['value']]) : null,
        isset($this->figures['renewed-today']) ? trans_choice('{0} no renewal|{1} 1 renewal|[2,*] :count renewals', (int) $this->figures['renewed-today']['value'], ['count' => $this->figures['renewed-today']['value']]) : null,
        isset($this->figures['collected-today']) ? __(':amount collected', ['amount' => $this->figures['collected-today']['value']]) : (isset($this->figures['sales-today']) ? __(':amount in sales', ['amount' => $this->figures['sales-today']['value']]) : null),
    ]));
    $server = $this->attention['server'];
    $down = collect($this->routers)->where('up', false)->count();
@endphp
<section class="mx-auto grid w-full max-w-5xl grid-cols-1 gap-6">
    @include('partials.dashboard.parts.header', ['subtitle' => now()->translatedFormat('l, j F Y')])

    <x-ui.card>
        <x-ui.heading>{{ __('Since midnight') }}</x-ui.heading>
        @if ($since === [])
            <p class="mt-2 text-zinc-700 dark:text-zinc-300">{{ __('Nothing to report yet.') }}</p>
        @else
            <ul class="mt-2 flex flex-wrap gap-x-6 gap-y-1 text-zinc-700 dark:text-zinc-300">
                @foreach ($since as $line)
                    <li>{{ \Illuminate\Support\Str::ucfirst($line) }}</li>
                @endforeach
            </ul>
        @endif

        <h3 class="mt-6 text-sm font-medium text-zinc-900 dark:text-white">{{ __('To do') }}</h3>
        @if ($this->attentionItems === [])
            <p class="mt-2 flex items-center gap-2 text-sm text-zinc-600 dark:text-zinc-400">
                <x-ui.icon name="check-circle" class="size-5 text-deep-green dark:text-signal" /> {{ __('Nothing needs attention right now.') }}
            </p>
        @else
            <ul class="mt-2 grid gap-x-8 gap-y-2 text-sm sm:grid-cols-2">
                @foreach ($this->attentionItems as $item)
                    <li class="flex items-start gap-2" wire:key="todo-{{ $item['key'] }}">
                        <span @class(['mt-1.5 size-2 shrink-0 rounded-full', 'bg-red-500' => $item['tone'] === 'red', 'bg-amber-500' => $item['tone'] !== 'red'])></span>
                        <span>
                            @if ($item['href'])
                                <x-ui.link href="{{ $item['href'] }}" wire:navigate><span class="tabular-nums">{{ $item['value'] }}</span> {{ $item['title'] }}</x-ui.link>
                            @else
                                <span class="font-medium text-zinc-900 dark:text-white"><span class="tabular-nums">{{ $item['value'] }}</span> {{ $item['title'] }}</span>
                            @endif
                            @if ($item['detail'])
                                <span class="block text-xs text-zinc-600 dark:text-zinc-400">{{ $item['detail'] }}</span>
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-ui.card>

    @include('partials.dashboard.parts.addon-cards')

    @if ($this->comparison !== [])
        <x-ui.card>
            <x-ui.heading>{{ __('Figures') }}</x-ui.heading>
            <x-ui.table class="mt-4">
                <x-slot:head>
                    <x-ui.th></x-ui.th>
                    <x-ui.th class="text-end">{{ __('Today') }}</x-ui.th>
                    <x-ui.th class="text-end">{{ __('Yesterday') }}</x-ui.th>
                    <x-ui.th class="text-end">{{ __('Change') }}</x-ui.th>
                    <x-ui.th class="text-end">{{ __('This month') }}</x-ui.th>
                    <x-ui.th class="text-end">{{ __('Last month') }}</x-ui.th>
                    <x-ui.th class="text-end">{{ __('So far') }}</x-ui.th>
                </x-slot:head>
                @foreach ($this->comparison as $row)
                    <tr wire:key="compare-{{ $row['key'] }}">
                        <x-ui.td class="font-medium">{{ $row['label'] }}</x-ui.td>
                        <x-ui.td class="text-end tabular-nums">{{ $row['today'] }}</x-ui.td>
                        <x-ui.td class="text-end tabular-nums">{{ $row['yesterday'] }}</x-ui.td>
                        <x-ui.td @class(['text-end tabular-nums', 'text-deep-green dark:text-signal' => ($row['change'] ?? 0) > 0, 'text-red-700 dark:text-red-400' => ($row['change'] ?? 0) < 0])>
                            {{ $row['change'] === null ? '' : ($row['change'] > 0 ? '+' : '').$row['change'].'%' }}
                        </x-ui.td>
                        <x-ui.td class="text-end tabular-nums">{{ $row['month'] }}</x-ui.td>
                        <x-ui.td class="text-end tabular-nums">{{ $row['last_month'] }}</x-ui.td>
                        <x-ui.td class="text-end tabular-nums">{{ $row['so_far'] === null ? '' : $row['so_far'].'%' }}</x-ui.td>
                    </tr>
                @endforeach
            </x-ui.table>
            <x-ui.text muted class="mt-3 text-xs">{{ __('So far: this month as a share of all of last month.') }}</x-ui.text>
        </x-ui.card>
    @endif

    <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
        @include('partials.dashboard.parts.top-plans')
        <x-ui.card>
            <x-ui.heading>{{ __('System') }}</x-ui.heading>
            <dl class="mt-3 grid gap-2 text-sm">
                <div class="flex justify-between gap-3">
                    <dt class="text-zinc-600 dark:text-zinc-400">{{ __('NAS') }}</dt>
                    <dd @class(['font-medium', 'text-red-700 dark:text-red-400' => $down > 0, 'text-zinc-900 dark:text-white' => $down === 0])>
                        {{ $this->routers === [] ? __('No NAS yet.') : ($down > 0 ? __(':count down', ['count' => $down]) : __('All up')) }}
                    </dd>
                </div>
                @isset($this->figures['online'])
                    <div class="flex justify-between gap-3">
                        <dt class="text-zinc-600 dark:text-zinc-400">{{ $this->figures['online']['label'] }}</dt>
                        <dd class="tabular-nums text-zinc-900 dark:text-white">{{ $this->figures['online']['value'] }}</dd>
                    </div>
                @endisset
                @if ($server !== null)
                    <div class="flex justify-between gap-3">
                        <dt class="text-zinc-600 dark:text-zinc-400">{{ __('Backup') }}</dt>
                        <dd @class(['text-red-700 dark:text-red-400' => $server['backup_late'], 'text-zinc-900 dark:text-white' => ! $server['backup_late']])>
                            {{ $server['backup_age_hours'] === null ? __('No backup yet') : __('Backup :hours h ago', ['hours' => $server['backup_age_hours']]) }}
                        </dd>
                    </div>
                    <div class="flex justify-between gap-3">
                        <dt class="text-zinc-600 dark:text-zinc-400">{{ __('Queue') }}</dt>
                        <dd @class(['tabular-nums', 'text-red-700 dark:text-red-400' => $server['jobs_failed'] > 0, 'text-zinc-900 dark:text-white' => $server['jobs_failed'] === 0])>
                            {{ $server['jobs_failed'] > 0 ? __(':count jobs failed', ['count' => $server['jobs_failed']]) : __('Queue: :count waiting', ['count' => $server['jobs_waiting']]) }}
                        </dd>
                    </div>
                @endif
            </dl>
        </x-ui.card>
    </div>
</section>
