{{-- The WhatsApp (WAHA) bar on top of every panel page: WahaStatus::bannerFor() decides when and what. --}}
@php($banner = \App\Models\WahaStatus::bannerFor(auth()->user(), \Carbon\CarbonImmutable::now()))

@if ($banner !== null)
    <x-ui.alert :variant="$banner['tone']" class="mx-6 mt-4 lg:mx-8">
        <span>
            {{ $banner['text'] }}
            @if ($banner['link'] !== null)
                <a href="{{ route('waha.connection') }}" wire:navigate class="ms-1 font-semibold underline underline-offset-4">{{ $banner['link'] }}</a>
            @endif
        </span>
    </x-ui.alert>
@endif
