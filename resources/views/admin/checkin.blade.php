@php
    $t = fn (string $k, array $r = []) => __('attendance::attendance.'.$k, $r);
    $qrError ??= null;
@endphp
<x-dk::layouts.admin :title="$t('title')" :description="$t('description')" :breadcrumbs="[$t('title') => null]">
    <div class="mx-auto w-full max-w-md space-y-4">
        @if ($result)
            <x-dk::alert variant="success" :title="$result['already'] ? $t('already_title') : $t('success_title')" data-attendance-result="{{ $result['already'] ? 'already' : 'ok' }}">
                <p class="font-medium">{{ $result['label'] }}</p>
                <p class="mt-1 text-xs opacity-80">{{ $t('recorded_at', ['time' => \Illuminate\Support\Carbon::parse($result['at'])->timezone(config('app.timezone'))->translatedFormat('j M Y H:i')]) }}</p>
            </x-dk::alert>
        @endif

        @if ($qrError)
            <x-dk::alert variant="danger" data-attendance-error>{{ $qrError }}</x-dk::alert>
        @endif

        <x-dk::card>
            <form method="POST" action="{{ route('dk.attendance.admin.store') }}" class="space-y-4" data-attendance-form
                  x-data="{ needs: @js((bool) $needsLocation), busy: false, failed: false, lat: '', lng: '',
                      submit(e) {
                          if (! this.needs || this.lat !== '') return;
                          e.preventDefault();
                          if (! navigator.geolocation) { this.failed = true; return; }
                          this.busy = true; this.failed = false;
                          navigator.geolocation.getCurrentPosition(p => { this.lat = p.coords.latitude; this.lng = p.coords.longitude; this.$nextTick(() => this.$root.submit()); },
                              () => { this.busy = false; this.failed = true; }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });
                      } }"
                  x-on:submit="submit($event)">
                @csrf
                @if ($label)
                    <div class="rounded-lg bg-gray-50 p-3 text-center dark:bg-gray-800/60">
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $t('checking_into') }}</p>
                        <p class="mt-0.5 font-semibold text-gray-900 dark:text-gray-100" data-attendance-label>{{ $label }}</p>
                    </div>
                @endif
                <x-dk::input name="code" :label="$t('code')" :help="$t('code_help')" :value="$code" required maxlength="20"
                             autocomplete="off" autocapitalize="characters" spellcheck="false" inputmode="text" dir="ltr"
                             class="h-14 text-center font-mono text-2xl uppercase tracking-[0.3em]" :autofocus="$code === ''" />
                <input type="hidden" name="latitude" x-bind:value="lat">
                <input type="hidden" name="longitude" x-bind:value="lng">
                <p class="flex items-start gap-2 text-xs text-gray-500 dark:text-gray-400" x-show="needs" x-cloak>
                    <x-dk::icon name="map-pin" class="mt-0.5 size-4 shrink-0" />{{ $t('location_note') }}
                </p>
                <p class="text-xs text-danger-600 dark:text-danger-400" x-show="failed" x-cloak>{{ $t('location_failed') }}</p>
                <x-dk::button type="submit" size="lg" icon="circle-check" class="w-full" x-bind:disabled="busy" data-attendance-submit>
                    <span x-show="! busy">{{ $t('submit') }}</span><span x-show="busy" x-cloak>{{ $t('locating') }}</span>
                </x-dk::button>
            </form>
        </x-dk::card>
        <p class="text-center text-xs text-gray-500 dark:text-gray-400">{{ $t('scan_hint') }}</p>
    </div>
</x-dk::layouts.admin>
