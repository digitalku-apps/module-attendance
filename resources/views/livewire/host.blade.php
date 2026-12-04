<div data-attendance-host="{{ ! $allowed ? 'hidden' : ($session ? 'open' : 'idle') }}" @if ($allowed && $session) wire:poll.{{ $session->rotates() ? 3 : 5 }}s @endif>
@if ($allowed)
    @php $t = fn (string $k, array $r = []) => __('attendance::attendance.'.$k, $r); @endphp
    <x-dk::card :title="$t('host.title')" :description="$label">
        @if ($session)
            <div x-data="{ full: false }" x-ref="panel" class="bg-white dark:bg-gray-900"
                 @fullscreenchange.document="full = document.fullscreenElement === $refs.panel"
                 :class="full && 'flex flex-col items-center justify-center p-8'">
                <div class="grid items-center gap-6 md:grid-cols-2">
                    <div class="text-center">
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ $t('host.code_label') }}</p>
                        <p class="mt-2 select-all font-mono text-5xl font-bold tracking-[0.3em] text-gray-900 sm:text-6xl dark:text-gray-50" dir="ltr" data-attendance-code>{{ $code }}</p>
                        <p class="mt-3 break-all text-xs text-gray-500 dark:text-gray-400" dir="ltr">{{ $url }}</p>
                        @if ($session->rotates())
                            <p class="mt-2 inline-flex items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400">
                                <x-dk::icon name="refresh-cw" class="size-3.5" />{{ $t('host.rotates_in', ['s' => $rotateIn]) }}
                            </p>
                        @endif
                        <div class="mt-4 flex flex-wrap items-center justify-center gap-4 text-sm">
                            <span class="inline-flex items-center gap-1.5" wire:key="countdown-{{ $session->ulid }}-{{ $secondsLeft }}"
                                  x-data="{ remaining: {{ $secondsLeft }} }" x-init="const t = setInterval(() => { remaining > 0 ? remaining-- : clearInterval(t) }, 1000)">
                                <x-dk::icon name="timer" class="size-4" />
                                <span class="font-mono tabular-nums" dir="ltr" x-text="String(Math.floor(remaining / 60)).padStart(2, '0') + ':' + String(remaining % 60).padStart(2, '0')">{{ sprintf('%02d:%02d', intdiv($secondsLeft, 60), $secondsLeft % 60) }}</span>
                            </span>
                            <span class="inline-flex items-center gap-1.5" data-attendance-count>
                                <x-dk::icon name="users" class="size-4" />
                                <span class="font-semibold tabular-nums">{{ $expected !== null ? $t('host.count_of', ['n' => $count, 'total' => $expected]) : $t('host.count', ['n' => $count]) }}</span>
                            </span>
                            @if ($session->requiresLocation())
                                <span class="inline-flex items-center gap-1.5 text-gray-500 dark:text-gray-400"><x-dk::icon name="map-pin" class="size-4" />{{ $t('host.radius', ['m' => $session->radius_m]) }}</span>
                            @endif
                        </div>
                    </div>
                    <div class="flex justify-center">
                        <div class="rounded-lg bg-white p-3 [&>svg]:size-56 sm:[&>svg]:size-64" data-attendance-qr>{!! $qr !!}</div>
                    </div>
                </div>
                <div class="mt-6 flex flex-wrap items-center justify-center gap-2" x-show="! full">
                    <x-dk::button variant="outline" icon="plus" wire:click="extend" data-attendance-extend>{{ $t('host.extend', ['m' => $extendMinutes]) }}</x-dk::button>
                    <x-dk::button variant="outline" icon="maximize" x-on:click="$refs.panel.requestFullscreen?.()">{{ $t('host.fullscreen') }}</x-dk::button>
                    <x-dk::button variant="danger" icon="square-x" wire:click="close" wire:confirm="{{ $t('host.close_confirm') }}" data-attendance-close>{{ $t('host.close') }}</x-dk::button>
                </div>
            </div>
        @else
            @if ($last)
                <x-dk::alert variant="info" class="mb-4">{{ $t('host.last_closed', ['time' => ($last->closed_at ?? $last->closes_at)->translatedFormat('j M Y H:i'), 'n' => $count]) }}</x-dk::alert>
            @endif
            <form wire:submit="open" class="grid gap-4 sm:grid-cols-2" x-data="{ locating: false, failed: false,
                    locate() { if (! navigator.geolocation) { this.failed = true; return; } this.locating = true; this.failed = false;
                        navigator.geolocation.getCurrentPosition(p => { $wire.set('latitude', p.coords.latitude, false); $wire.set('longitude', p.coords.longitude, false); this.locating = false; },
                            () => { this.locating = false; this.failed = true; }, { enableHighAccuracy: true, timeout: 15000 }); } }">
                <x-dk::input name="minutes" type="number" min="1" max="600" wire:model="minutes" :label="$t('host.minutes')" />
                <div class="flex flex-col justify-end gap-3">
                    <x-dk::toggle name="rotate" wire:model="rotate" :label="$t('host.rotate')" />
                    <x-dk::toggle name="geofence" wire:model.live="geofence" :label="$t('host.geofence')" x-on:change="$event.target.checked && locate()" />
                </div>
                @if ($geofence)
                    <x-dk::input name="radius" type="number" min="10" max="5000" wire:model="radius" :label="$t('host.radius_label')" />
                    <x-dk::field :label="$t('host.location')" :error="$errors->first('latitude')">
                        <div class="flex flex-wrap items-center gap-2">
                            <x-dk::button variant="outline" icon="map-pin" x-on:click="locate()" x-bind:disabled="locating">{{ $t('host.use_location') }}</x-dk::button>
                            <span class="text-xs text-gray-500 dark:text-gray-400" dir="ltr">
                                @if ($latitude !== null && $longitude !== null){{ number_format($latitude, 5) }}, {{ number_format($longitude, 5) }}@endif
                            </span>
                            <span class="text-xs text-danger-600" x-show="failed" x-cloak>{{ $t('host.location_failed') }}</span>
                        </div>
                    </x-dk::field>
                @endif
                <div class="sm:col-span-2">
                    <x-dk::button type="submit" icon="qr-code" data-attendance-open>{{ $t('host.open') }}</x-dk::button>
                </div>
            </form>
        @endif

        @if ($last && $participants !== [])
            <div class="mt-6 border-t border-gray-200 pt-4 dark:border-gray-800">
                <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $t('host.checked_in') }}</h3>
                <ul class="mt-2 divide-y divide-gray-100 text-sm dark:divide-gray-800" data-attendance-participants>
                    @foreach ($participants as $p)
                        <li class="flex items-center justify-between gap-3 py-1.5" wire:key="p-{{ $p['user_id'] }}">
                            <span class="min-w-0 truncate">{{ $p['name'] }}</span>
                            <span class="shrink-0 font-mono text-xs tabular-nums text-gray-500" dir="ltr">{{ $p['at']->format('H:i:s') }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    </x-dk::card>
@endif
</div>
