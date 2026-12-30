<?php

namespace MrSwapan\Applinks\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

class ApplinksController extends Controller
{
    private function os(?string $agent): string
    {
        $agent = strtolower($agent ?? '');

        if (str_contains($agent, 'iphone') || str_contains($agent, 'ipad')) {
            return 'IOS';
        }
        if (str_contains($agent, 'android')) {
            return 'ANDROID';
        }
        if (str_contains($agent, 'macintosh')) {
            return 'MACINTOSH';
        }
        if (str_contains($agent, 'windows')) {
            return 'WINDOWS';
        }

        return 'UNKNOWN';
    }

    private function getClientIp(Request $request): string
    {
        return $request->ip() ?? 'UNKNOWN';
    }

    public function assetlinks()
    {
        $apps = ['default' => (array) config('applinks', [])]
            + (array) config('applinks.apps', []);
        $statements = [];

        foreach ($apps as $app => $settings) {
            if (! is_array($settings) || ! ($settings['enable_android'] ?? true)) {
                continue;
            }

            $packageName = $settings['android_package_name'] ?? null;
            $fingerprints = (array) ($settings['android_sha256_cert_fingerprints'] ?? []);

            // Incomplete additional apps must not affect the existing app's file.
            if ($app !== 'default') {
                $fingerprints = array_filter($fingerprints, static fn ($value) => is_string($value) && trim($value) !== '');
                if (empty($packageName) || empty($fingerprints)) {
                    continue;
                }
            }

            $statements[] = [
                'relation' => ['delegate_permission/common.handle_all_urls'],
                'target' => [
                    'namespace' => 'android_app',
                    'package_name' => $packageName,
                    'sha256_cert_fingerprints' => array_values($fingerprints),
                ],
            ];
        }

        abort_if($statements === [], 404);

        return response()->json($statements);
    }

    public function apple()
    {
        $apps = ['default' => (array) config('applinks', [])]
            + (array) config('applinks.apps', []);
        $details = [];
        $appIds = [];

        foreach ($apps as $app => $settings) {
            if (! is_array($settings) || ! ($settings['enable_ios'] ?? true)) {
                continue;
            }

            $teamId = $settings['ios_team_id'] ?? null;
            $packageName = $settings['ios_package_name'] ?? null;

            if ($app !== 'default' && (empty($teamId) || empty($packageName))) {
                continue;
            }

            $appId = "{$teamId}.{$packageName}";
            if ($app === 'default') {
                // Preserve the existing single-app association output.
                $prefix = $settings['applinks_url_prefix'] ?? 'applinks/*';
                if (! str_starts_with($prefix, '/')) {
                    $prefix = '/' . $prefix;
                }

                $components = [
                    [
                        '/' => $prefix,
                        'comment' => "Accept all links starting with {$prefix}",
                    ],
                ];
            } else {
                $prefix = '/' . app('applinks')->prefixForApp($app);
                $components = [
                    ['/' => $prefix],
                    ['/' => $prefix . '/*'],
                ];
            }

            $details[] = [
                'appIDs' => [$appId],
                'components' => $components,
            ];
            $appIds[] = $appId;
        }

        abort_if($details === [], 404);

        return response()->json([
            'applinks' => ['details' => $details],
            'webcredentials' => ['apps' => array_values(array_unique($appIds))],
        ]);
    }

    private function deviceSessionKey(string $app): string
    {
        return $app === 'default' ? 'APPLINKS_DEVICE_DATA' : 'APPLINKS_DEVICE_DATA_' . $app;
    }

    public function saveDeviceInfo(Request $request)
    {
        $app = (string) $request->route('applinks_app', 'default');
        session([$this->deviceSessionKey($app) => $request->query()]);

        return response()->noContent();
    }

    public function jsEditor()
    {
        return response()->make(<<<'HTML'
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>JS Editor</title>
</head>
<body>
<textarea id="code" style="width:100%" rows="10" autocomplete="off"></textarea>
<button id="execute" style="padding: 10px;">Execute</button>
<div id="log"></div>

<script>
(function() {
    var oldLog = console.log;
    console.log = function(message) {
        oldLog.apply(console, arguments);
        var logDiv = document.getElementById('log');
        logDiv.innerHTML += message + '<br>';
    };
})();

document.getElementById('execute').addEventListener('click', function() {
    try {
        let code = document.getElementById('code');
        eval(eval(`console.log(${code.value})`));
        code.value = "";
    } catch (error) {
        console.log('error: ', error.message);
    }
});
</script>
</body>
</html>
HTML
        );
    }

    private function saveData(string $type, Request $request, array $device, string $app): int
    {
        $ip = $this->getClientIp($request);
        $width = $device['width'] ?? 0;
        $height = $device['height'] ?? 0;
        $resolution = "{$width} x {$height}";

        if ($type === 'ios') {
            DB::table('applinks_data')->where([
                'app_key' => $app,
                'device_type' => 'ios',
                'resolution' => $resolution,
                'ip_address' => $ip,
            ])->delete();
        }

        return (int) DB::table('applinks_data')->insertGetId([
            'app_key' => $app,
            'device_type' => $type,
            'resolution' => $resolution,
            'ip_address' => $ip,
            'query_string' => json_encode($request->query()),
            'created_at' => now(),
        ]);
    }

    private function redirectToPlaystore(int $uuid, array $settings)
    {
        $url = $settings['android_playstore_url'] ?? '';
        $packageName = $settings['android_package_name'] ?? '';

        abort_if(empty($url) && empty($packageName), 503, 'Android app links are not configured.');

        if (empty($url)) {
            $url = 'https://play.google.com/store/apps/details?id=' . $packageName;
        }

        $separator = str_contains($url, '?') ? '&' : '?';

        return redirect($url . $separator . 'referrer=' . $uuid);
    }

    private function redirectToAppstore(Request $request, array $settings, string $app)
    {
        $url = $settings['ios_app_store_url'] ?? 'https://apps.apple.com/us/app';
        $iosAppCustomLink = $settings['ios_app_custom_link'] ?? '';
        $packageName = $settings['ios_package_name'] ?? '';

        abort_if(empty($iosAppCustomLink) && empty($packageName), 503, 'iOS app links are not configured.');
        abort_if(empty($url), 503, 'The iOS App Store URL is not configured.');

        if (empty($iosAppCustomLink)) {
            $iosAppCustomLink = $packageName . '://applinks';
        }

        $queryString = http_build_query($request->query());
        $schemeUrl = $iosAppCustomLink . ($queryString !== '' ? '?' . $queryString : '');
        $appName = htmlspecialchars($settings['app_name'] ?? ($app === 'default' ? 'your app' : str_replace('_', ' ', $app)), ENT_QUOTES, 'UTF-8');
        $schemeJson = json_encode($schemeUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $storeJson = json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return response()->make(<<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Applinks</title>
</head>
<body style="padding-top: 40vh">
    <div style="display: flex; justify-content: center; align-items: center;"> <em>Please wait until redirect you to {$appName} ...</em> </div>
    <script>
        window.onload = function() {
            var now = Date.now();
            window.location = {$schemeJson};
            let timeout = 30000;
            setTimeout(function() {
                if (Date.now() - now < (timeout + 30)) {
                    window.location = {$storeJson};
                }
            }, timeout);
        };
    </script>
</body>
</html>
HTML
        );
    }

    private function redirectToWeb(Request $request, array $settings)
    {
        $url = $request->query('web_url');
        if (empty($url)) {
            $url = ($settings['web_redirect_url'] ?? '') ?: url('/');
        }

        return redirect(rawurldecode($url));
    }

    public function redirect(Request $request)
    {
        $app = (string) $request->route('applinks_app', 'default');
        $settings = app('applinks')->configForApp($app);

        $agent = $request->userAgent();
        $os = $this->os($agent);

        $deviceSessionKey = $this->deviceSessionKey($app);
        $device = session($deviceSessionKey);
        if ($device !== null) {
            session()->forget($deviceSessionKey);
        }

        if ($device === null && $os !== 'ANDROID') {
            $saveUrl = $app === 'default'
                ? url('applinks_save_device_info')
                : url(app('applinks')->prefixForApp($app) . '/save_device_info');

            return response()->make(<<<HTML
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Applinks</title>
</head>

<body>
    <script async="true">
        function iPad() {
            return [
                    'iPad Simulator',
                    'iPhone Simulator',
                    'iPod Simulator',
                    'iPad',
                    'iPhone',
                    'iPo'
                ].includes(navigator.platform)
                // iPad on iOS 13 detection
                ||
                (navigator.userAgent.includes('Mac') && 'ontouchend' in document)
        }

        function tablet(){
            return navigator.userAgent.toLocaleLowerCase().includes('android');
        }

        function screen_height() {
            return screen.height;
        }

        function screen_width() {
            return screen.width;
        }
        async function set_device_data() {
            await fetch('{$saveUrl}?is_ipad=' + (iPad() ? 1 : 0) + '&height=' + screen_height() + '&width=' + screen_width() + '&is_tab=' + (tablet() ? 1 : 0))
            window.location.reload();
        }
        set_device_data();
    </script>
</body>

</html>
HTML
            );
        }

        $deviceData = is_array($device) ? $device : [];
        $isTab = ! empty($deviceData['is_tab']) && ((int) $deviceData['is_tab'] === 1 || $deviceData['is_tab'] === '1');
        $isIpad = ! empty($deviceData['is_ipad']) && ((int) $deviceData['is_ipad'] === 1 || $deviceData['is_ipad'] === '1');

        if ($os === 'ANDROID' || $isTab) {
            abort_unless($app === 'default' || ($settings['enable_android'] ?? true), 404);
            abort_if(empty($settings['android_playstore_url']) && empty($settings['android_package_name']), 503, 'Android app links are not configured.');

            $id = $this->saveData('android', $request, $deviceData, $app);

            return $this->redirectToPlaystore($id, $settings);
        }

        if ($os === 'IOS' || ($os === 'MACINTOSH' && $isIpad)) {
            abort_unless($app === 'default' || ($settings['enable_ios'] ?? true), 404);
            abort_if(empty($settings['ios_app_store_url']) || (empty($settings['ios_app_custom_link']) && empty($settings['ios_package_name'])), 503, 'iOS app links are not configured.');

            $this->saveData('ios', $request, $deviceData, $app);

            return $this->redirectToAppstore($request, $settings, $app);
        }

        abort_unless($app === 'default' || ($settings['enable_web'] ?? true), 404);

        return $this->redirectToWeb($request, $settings);
    }

    public function fetch(Request $request)
    {
        $app = (string) $request->route('applinks_app', 'default');
        $type = strtolower($request->query('type', 'android'));
        $ip = $this->getClientIp($request);
        $uuid = $request->query('uuid');

        $query = DB::table('applinks_data')->where('app_key', $app);

        if ($type === 'android' && $uuid) {
            $query->where('id', $uuid)->where('device_type', 'android');
        } else {
            $width = $request->query('width', 0);
            $height = $request->query('height', 0);
            $query->where([
                'device_type' => $type,
                'resolution' => "{$width} x {$height}",
                'ip_address' => $ip,
            ]);
        }

        $findDeviceData = $query->orderBy('id', 'desc')->first();

        if ($findDeviceData && DB::table('applinks_data')
            ->where('app_key', $app)
            ->where('id', $findDeviceData->id)
            ->delete() === 1) {

            return response()->json([
                'success' => 1,
                'parameters' => json_decode($findDeviceData->query_string),
            ])->header('Access-Control-Allow-Origin', '*')
              ->header('Access-Control-Allow-Methods', 'GET');
        }

        return response()->json([
            'success' => 0,
            'data' => null,
            'parameters' => null,
        ])->header('Access-Control-Allow-Origin', '*')
          ->header('Access-Control-Allow-Methods', 'GET');
    }
}
