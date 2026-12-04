<?php

return [
    // GitHub repository with the app's releases. Default: digitalku-apps/<app name>.
    'repository' => env('DK_UPDATE_REPOSITORY'),

    // Optional token (higher API rate limit, private repositories).
    'github_token' => env('DK_UPDATE_GITHUB_TOKEN'),

    // Ed25519 public key (base64) that release signatures are checked against.
    // The official key is set by the app in its own config; env overrides it.
    'public_key' => env('DK_UPDATE_PUBLIC_KEY'),

    // Application root that gets replaced. Tests point this at a temporary folder.
    'root' => null,

    // Kept as they are during an update (relative to the root).
    'preserve' => ['.env', 'storage', 'public/storage', 'public/uploads', 'public/.htaccess.local'],

    // Check for a new release once a day (scheduler).
    'check_daily' => true,
];
