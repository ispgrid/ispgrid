{{-- A titled list of rows, each with a bar in proportion to the largest (or to its own percent when given). Rows:
     label, display (the text on the right), value, and optionally percent, href and tone (red or amber). --}}
@php
    $largest = max([0, ...array_column($rows, 'value')]);
@endphp
<x-ui.card>
    <div class="flex items-center justify-between gap-3">
        <x-ui.heading>{{ $title }}</x-ui.heading>
        @if (($link ?? null) !== null)
            <x-ui.link href="{{ $link['href'] }}" wire:navigate class="text-sm">{{ $link['label'] }}</x-ui.link>
        @endif
    </div>
    @if ($rows === [])
        <x-ui.text muted class="mt-3">{{ $empty }}</x-ui.text>
    @else
        <ul class="mt-3 grid gap-3 text-sm">
            @foreach ($rows as $row)
                @php
                    $width = isset($row['percent']) ? min(100, max(0, $row['percent'])) : \App\Support\Dashboard\Chart::percent($row['value'], (float) $largest);
                    $fill = match ($row['tone'] ?? null) {
                        'red' => 'bg-red-500',
                        'amber' => 'bg-amber-500',
                        default => 'bg-green-700 dark:bg-green-600',
                    };
                @endphp
                <li wire:key="bar-{{ \Illuminate\Support\Str::slug($title) }}-{{ $loop->index }}">
                    <div class="flex items-baseline justify-between gap-3">
                        @if ($row['href'] ?? null)
                            <x-ui.link href="{{ $row['href'] }}" wire:navigate class="min-w-0 truncate">{{ $row['label'] }}</x-ui.link>
                        @else
                            <span class="min-w-0 truncate text-zinc-900 dark:text-white">{{ $row['label'] }}</span>
                        @endif
                        <span class="shrink-0 tabular-nums text-zinc-600 dark:text-zinc-400">{{ $row['display'] }}</span>
                    </div>
                    <div class="mt-1.5 h-1.5 rounded-full bg-zinc-100 dark:bg-zinc-800">
                        <div @class(['h-1.5 rounded-full', $fill]) style="width: {{ $width }}%"></div>
                    </div>
                    @if ($row['note'] ?? null)
                        <span class="mt-1 block text-xs text-zinc-600 dark:text-zinc-400">{{ $row['note'] }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</x-ui.card>
