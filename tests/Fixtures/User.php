<?php

namespace Digitalku\Modules\Updater\Tests\Fixtures;

use Digitalku\Core\Access\HasAccess;
use Digitalku\Core\Audit\Auditable;
use Digitalku\Core\Auth\HasTwoFactor;
use Digitalku\Core\Localization\PrefersLocale;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements HasLocalePreference
{
    use Auditable, HasAccess, HasTwoFactor, Notifiable, PrefersLocale;

    protected $table = 'users';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['password' => 'hashed'];
    }
}
