@php
    $t = fn (string $key, array $replace = []) => __('updater::updater.'.$key, $replace);
@endphp
<x-dk::layouts.admin :title="$t('menu')" :description="$t('intro')"
                     :breadcrumbs="[__('dk::menu.tools') => null, $t('menu') => null]">
    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            @if (session('dk-updater.error'))
                <x-dk::alert variant="danger" :title="$t('failed')">{{ session('dk-updater.error') }}</x-dk::alert>
            @endif

            <x-dk::card>
                <div class="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <p class="text-sm text-gray-500">{{ $t('current') }}</p>
                        <p class="text-2xl font-semibold text-gray-900 dark:text-gray-100" dir="ltr">{{ $current }}</p>
                    </div>
                    <div>
                        <p class="text-sm text-gray-500">{{ $t('latest') }}</p>
                        <p class="text-2xl font-semibold text-gray-900 dark:text-gray-100" dir="ltr">{{ $latest?->version ?? '—' }}</p>
                    </div>
                    <form method="POST" action="{{ route('dk.updater.admin.check') }}">
                        @csrf
                        <x-dk::button type="submit" variant="outline" icon="refresh-cw">{{ $t('check_now') }}</x-dk::button>
                    </form>
                </div>
                <p class="mt-4 text-xs text-gray-500">
                    {{ $checkedAt ? $t('checked_at', ['time' => \Illuminate\Support\Carbon::parse($checkedAt)->diffForHumans()]) : $t('never_checked') }}
                </p>
                @if ($checkError)
                    <p class="mt-1 text-xs text-danger-600">{{ $t('check_error', ['error' => $checkError]) }}</p>
                @endif
            </x-dk::card>

            @if ($release)
                <x-dk::card :title="$t('available', ['version' => $release->version])" :description="$release->publishedAt ? \Illuminate\Support\Carbon::parse($release->publishedAt)->isoFormat('LL') : null">
                    <div class="space-y-2 text-sm text-gray-700 dark:text-gray-300 [&_h1]:text-base [&_h1]:font-semibold [&_h2]:font-semibold [&_h3]:font-medium [&_ul]:list-disc [&_ul]:ps-5 [&_ol]:list-decimal [&_ol]:ps-5 [&_a]:text-primary-600 [&_a]:underline [&_code]:font-mono [&_code]:text-xs">
                        {!! $release->changelog !== '' ? \Illuminate\Support\Str::markdown($release->changelog, ['html_input' => 'escape', 'allow_unsafe_links' => false]) : '<p>'.e($t('no_changelog')).'</p>' !!}
                    </div>
                    @if ($release->url)
                        <a href="{{ $release->url }}" target="_blank" rel="noopener" class="mt-3 inline-block text-sm font-medium text-primary-600 hover:underline">{{ $t('release_page') }}</a>
                    @endif
                </x-dk::card>

                <x-dk::card :title="$t('precheck.title')">
                    <div class="space-y-3">
                        @foreach ($precheck['errors'] as $error)
                            <x-dk::alert variant="danger">{{ $error }}</x-dk::alert>
                        @endforeach
                        @foreach ($precheck['warnings'] as $warning)
                            <x-dk::alert variant="warning">{{ $warning }}</x-dk::alert>
                        @endforeach
                        @if ($precheck['errors'] === [] && $precheck['warnings'] === [])
                            <x-dk::alert variant="success">{{ $t('precheck.ok') }}</x-dk::alert>
                        @endif
                    </div>

                    @if ($canRun && $precheck['errors'] === [])
                        <form method="POST" action="{{ route('dk.updater.admin.run') }}" class="mt-5 space-y-4"
                              x-data="{ busy: false }" @submit="busy = true">
                            @csrf
                            <input type="hidden" name="version" value="{{ $release->version }}">
                            <ol class="list-decimal space-y-1 ps-5 text-sm text-gray-600 dark:text-gray-400">
                                @foreach (['maintenance', 'backup', 'download', 'verify', 'replace', 'migrate'] as $step)
                                    @continue($step === 'backup' && ! $hasBackup)
                                    <li>{{ $t('steps.'.$step) }}</li>
                                @endforeach
                            </ol>
                            @unless ($hasBackup)
                                <x-dk::checkbox name="without_db_backup" value="1" required :label="$t('without_backup')" />
                            @endunless
                            <x-dk::button type="submit" icon="download" x-bind:disabled="busy">
                                <span x-show="!busy">{{ $t('update_to', ['version' => $release->version]) }}</span>
                                <span x-cloak x-show="busy">{{ $t('updating') }}</span>
                            </x-dk::button>
                        </form>
                    @endif
                </x-dk::card>
            @elseif ($latest)
                <x-dk::alert variant="success">{{ $t('up_to_date') }}</x-dk::alert>
            @endif
        </div>

        <div class="space-y-6">
            <x-dk::card :title="$t('manual.title')">
                <div class="space-y-2 text-sm text-gray-600 dark:text-gray-400">
                    @if ($notWritable !== [])
                        <x-dk::alert variant="warning">{{ $t('manual.not_writable') }}</x-dk::alert>
                    @endif
                    <ol class="list-decimal space-y-1 ps-5">
                        @foreach (trans('updater::updater.manual.steps') as $line)
                            <li>{{ $line }}</li>
                        @endforeach
                    </ol>
                </div>
            </x-dk::card>
            <x-dk::card :title="$t('cli.title')">
                <pre class="overflow-x-auto rounded-md bg-gray-100 p-3 text-xs dark:bg-gray-900" dir="ltr">php artisan dk:update:check
php artisan dk:update</pre>
            </x-dk::card>
        </div>
    </div>
</x-dk::layouts.admin>
