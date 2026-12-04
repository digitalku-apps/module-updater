<?php

declare(strict_types=1);

namespace Digitalku\Modules\Updater\Http\Controllers;

use Digitalku\Core\Auth\PasswordConfirmation;
use Digitalku\Modules\Updater\Contracts\BackupDriver;
use Digitalku\Modules\Updater\UpdateFailed;
use Digitalku\Modules\Updater\Updater;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Tools → Update. Plain controllers (no Livewire): the update request replaces
 * the code it runs on, so it loads as little as possible after the swap.
 */
class UpdateController
{
    public function __construct(private readonly Updater $updater) {}

    public function index(): View|RedirectResponse
    {
        if ($this->updater->pending() !== null) {
            return redirect()->route('dk.updater.admin.finishing');
        }

        $release = $this->updater->available();
        $stored = $this->updater->stored();

        return view('updater::index', [
            'current' => $this->updater->currentVersion(),
            'latest' => $stored['release'],
            'release' => $release,
            'checkedAt' => $stored['checked_at'],
            'checkError' => $stored['error'],
            'manifest' => $this->updater->manifest(),
            'precheck' => $release !== null ? $this->updater->precheck($release) : null,
            'notWritable' => $release !== null ? $this->updater->notWritable() : [],
            'hasBackup' => app()->bound(BackupDriver::class),
            'canRun' => (bool) auth()->user()?->can('updater.update.run'),
        ]);
    }

    public function check(): RedirectResponse
    {
        try {
            $release = $this->updater->check();
        } catch (UpdateFailed $e) {
            return $this->back($e->getMessage(), 'danger');
        }

        return $release !== null && $release->newerThan($this->updater->currentVersion())
            ? $this->back(__('updater::updater.available', ['version' => $release->version]), 'info')
            : $this->back(__('updater::updater.up_to_date'));
    }

    public function run(Request $request): RedirectResponse
    {
        if (! PasswordConfirmation::isRecent()) {
            return redirect(PasswordConfirmation::redirectUrl(route('dk.updater.admin.index')));
        }
        $release = $this->updater->available() ?? abort(404);
        if ($request->input('version') !== $release->version) {
            return $this->back(__('updater::updater.errors.changed'), 'danger');
        }

        try {
            $this->updater->prepare($release, $request->boolean('without_db_backup'));
        } catch (UpdateFailed $e) {
            return $this->back($e->getMessage(), 'danger');
        }

        // The next request runs on the new code.
        return redirect()->route('dk.updater.admin.finishing');
    }

    /** Small page that posts to finish() straight away (new request = new code). */
    public function finishing(): View|RedirectResponse
    {
        $state = $this->updater->pending();
        if ($state === null) {
            return redirect()->route('dk.updater.admin.index');
        }

        return view('updater::finishing', ['to' => (string) ($state['to'] ?? '')]);
    }

    public function finish(): RedirectResponse
    {
        try {
            $version = $this->updater->finish();
        } catch (UpdateFailed $e) {
            return $this->back($e->getMessage(), 'danger');
        }

        return $this->back(__('updater::updater.done', ['version' => $version]));
    }

    private function back(string $message, string $type = 'success'): RedirectResponse
    {
        $redirect = redirect()->route('dk.updater.admin.index')->with('dk.toast', ['message' => $message, 'type' => $type]);

        // Errors stay on the page too (toasts disappear).
        return $type === 'danger' ? $redirect->with('dk-updater.error', $message) : $redirect;
    }
}
