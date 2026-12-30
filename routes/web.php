<?php

use Illuminate\Support\Facades\Route;
use MrSwapan\Applinks\Http\Controllers\ApplinksController;

Route::middleware(['web'])->group(function () {
    Route::get('/assetlinks.json', [ApplinksController::class, 'assetlinks']);
    Route::get('/.well-known/assetlinks.json', [ApplinksController::class, 'assetlinks']);

    Route::get('/apple-app-site-association', [ApplinksController::class, 'apple']);
    Route::get('/.well-known/apple-app-site-association', [ApplinksController::class, 'apple']);

    Route::get('/get_app_link_parameters', [ApplinksController::class, 'fetch'])
        ->defaults('applinks_app', 'default');
    Route::get('/applinks_save_device_info', [ApplinksController::class, 'saveDeviceInfo']);
    Route::get('/js_editor', [ApplinksController::class, 'jsEditor']);

    $service = new \MrSwapan\Applinks\Services\ApplinksService();
    $prefixes = ['default' => $service->prefixForApp()];

    foreach ((array) config('applinks.apps', []) as $app => $settings) {
        if ($app === 'default') {
            throw new \InvalidArgumentException('The default app uses the existing top-level configuration.');
        }

        $prefix = $service->prefixForApp($app);
        foreach ($prefixes as $existingPrefix) {
            if ($prefix === $existingPrefix
                || str_starts_with($prefix, $existingPrefix . '/')
                || str_starts_with($existingPrefix, $prefix . '/')) {
                throw new \InvalidArgumentException('Applinks app URL prefixes must not overlap.');
            }
        }

        $prefixes[$app] = $prefix;
    }

    foreach ($prefixes as $app => $prefix) {
        if ($app !== 'default') {
            Route::get('/' . $prefix . '/get_app_link_parameters', [ApplinksController::class, 'fetch'])
                ->defaults('applinks_app', $app);
            Route::get('/' . $prefix . '/save_device_info', [ApplinksController::class, 'saveDeviceInfo'])
                ->defaults('applinks_app', $app);
        }

        Route::get('/' . $prefix . '/{any?}', [ApplinksController::class, 'redirect'])
            ->defaults('applinks_app', $app)
            ->where('any', '.*');
    }
});
