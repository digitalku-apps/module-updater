<?php

declare(strict_types=1);

namespace Digitalku\Modules\Updater\Notifications;

use Digitalku\Core\Notifications\DkNotification;

/** A newer release is published (sent to Super Admins once per version). */
class UpdateAvailable extends DkNotification
{
    public function __construct(
        public readonly string $version,
        public readonly string $current,
    ) {}

    public function type(): string
    {
        return 'updater.available';
    }

    public function title(): string
    {
        return __('updater::updater.notification.title', ['version' => $this->version]);
    }

    public function lines(): array
    {
        return [__('updater::updater.notification.body', ['version' => $this->version, 'current' => $this->current])];
    }

    public function url(): ?string
    {
        return route('dk.updater.admin.index');
    }

    public function actionLabel(): ?string
    {
        return __('updater::updater.notification.action');
    }

    public function icon(): string
    {
        return 'download';
    }

    public function level(): string
    {
        return 'info';
    }
}
