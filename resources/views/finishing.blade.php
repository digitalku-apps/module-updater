<x-dk::layouts.admin :title="__('updater::updater.menu')" :breadcrumbs="[__('dk::menu.tools') => null, __('updater::updater.menu') => null]">
    <x-dk::card>
        <form method="POST" action="{{ route('dk.updater.admin.finish') }}" x-data x-init="$nextTick(() => $el.submit())" class="flex flex-col items-center gap-4 py-8 text-center">
            @csrf
            <x-dk::icon name="loader-circle" class="size-8 animate-spin text-primary-600" />
            <p class="text-sm text-gray-700 dark:text-gray-300">{{ __('updater::updater.finishing', ['version' => $to]) }}</p>
            <noscript><x-dk::button type="submit">{{ __('updater::updater.finish_now') }}</x-dk::button></noscript>
        </form>
    </x-dk::card>
</x-dk::layouts.admin>
