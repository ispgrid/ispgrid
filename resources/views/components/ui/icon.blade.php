@props(['name'])

<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true" {{ $attributes->class(['shrink-0', 'rtl:-scale-x-100' => \App\Support\Heroicons::pointsDirection($name)]) }}>
    @foreach (\App\Support\Heroicons::paths($name) as $path)
        <path stroke-linecap="round" stroke-linejoin="round" d="{{ $path }}" />
    @endforeach
</svg>
