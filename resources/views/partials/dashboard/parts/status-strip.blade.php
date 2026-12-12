{{-- One line on the state of the system: NAS up, and for staff allowed App settings the backup and the queue, then
     messages that could not be sent. --}}
@php
    $routers = collect($this->routers);
    $down = $routers->where('up', false)->count();
    $server = $this->attention['server'];
    $chips = [];
    if ($routers->isNotEmpty()) {
        $chips[] = ['ok' => $down === 0, 'text' => $down === 0 ? __('All :count NAS up', ['count' => $routers->count()]) : __(':down of :count NAS down', ['down' => $down, 'count' => $routers->count()])];
    }
    if ($server !== null) {
        $chips[] = ['ok' => ! $server['backup_late'], 'text' => $server['backup_age_hours'] === null ? __('No backup yet') : __('Backup :hours h ago', ['hours' => $server['backup_age_hours']])];
        $chips[] = ['ok' => $server['jobs_failed'] === 0, 'text' => $server['jobs_failed'] > 0 ? __(':count jobs failed', ['count' => $server['jobs_failed']]) : __('Queue: :count waiting', ['count' => $server['jobs_waiting']])];
    }
    $chips[] = ['ok' => $this->attention['messages'] === 0, 'text' => $this->attention['messages'] === 0 ? __('Messages sending') : __(':count messages not sent', ['count' => $this->attention['messages']])];
@endphp
<ul class="flex flex-wrap gap-2 text-xs">
    @foreach ($chips as $chip)
        <li @class(['flex items-center gap-1.5 rounded-full border px-2.5 py-1',
            'border-zinc-200 text-zinc-700 dark:border-zinc-700 dark:text-zinc-300' => $chip['ok'],
            'border-red-200 bg-red-50 font-medium text-red-700 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300' => ! $chip['ok']])>
            <span @class(['size-1.5 rounded-full', 'bg-signal' => $chip['ok'], 'bg-red-500' => ! $chip['ok']])></span>
            {{ $chip['text'] }}
        </li>
    @endforeach
</ul>
