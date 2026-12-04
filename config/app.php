<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    'name' => env('APP_NAME', 'OneDrop'),

    /*
     * When this release's commit was made (a Unix time), from the image (APP_RELEASED_AT); null for a checkout. The
     * desktop app compares it with its own (DESK-004).
     */
    'released_at' => env('APP_RELEASED_AT') ? (int) env('APP_RELEASED_AT') : null,

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | the application so that it's available within Artisan commands.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    /*
    |--------------------------------------------------------------------------
    | Install Type
    |--------------------------------------------------------------------------
    |
    | How this copy was installed, which decides how Settings → Server changes
    | its address (ADMIN-004): "server" (infra/server/bootstrap.sh, applied by
    | a systemd unit), "container" (the one-line install, set by its image), or
    | empty (a laptop, AWS, anything else: set in its own configuration).
    |
    */

    'install' => env('APP_INSTALL'),

    // Set by Laravel Cloud on its instances. Cloud wakes a sleeping app for every scheduled task, so tasks that only
    // matter on a host of our own (Docker sandboxes, server metrics) aren't scheduled there.
    'laravel_cloud' => (bool) env('LARAVEL_CLOUD', false),

    /*
    |--------------------------------------------------------------------------
    | Multi-Tenant
    |--------------------------------------------------------------------------
    |
    | Whether this install serves many organizations (our hosted OneDrop) or
    | is one company's own (self-hosted, the default). Self-hosted installs
    | have exactly one organization that every account joins (ORG-001).
    |
    */

    'multi_tenant' => (bool) env('APP_MULTI_TENANT', false),

    /*
    |--------------------------------------------------------------------------
    | Expose Source
    |--------------------------------------------------------------------------
    |
    | Whether the app shows that OneDrop's source is available: the GitHub
    | links, and the home and pricing pages' self-hosting pitch (Install
    | section, Self-hosted plan). Off by default (HOME-007).
    |
    */

    'expose_source' => (bool) env('APP_EXPOSE_SOURCE', false),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. The timezone
    | is set to "UTC" by default as it is suitable for most use cases.
    |
    */

    'timezone' => 'UTC',

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', '')),
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache", "array"
    |
    */

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
