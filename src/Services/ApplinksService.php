<?php

namespace MrSwapan\Applinks\Services;

use InvalidArgumentException;

class ApplinksService
{
    public function configForApp(string $app = 'default'): array
    {
        if ($app === 'default') {
            return (array) config('applinks', []);
        }

        $apps = (array) config('applinks.apps', []);
        if (! isset($apps[$app]) || ! is_array($apps[$app])) {
            throw new InvalidArgumentException("Unknown applinks app: {$app}");
        }

        return $apps[$app];
    }

    public function prefixForApp(string $app = 'default'): string
    {
        $settings = $this->configForApp($app);
        $prefix = trim(rtrim($settings['applinks_url_prefix'] ?? '', '/*'), '/');

        if ($prefix === '') {
            if ($app !== 'default') {
                throw new InvalidArgumentException("An applinks URL prefix is required for {$app}.");
            }

            return 'applinks';
        }

        return $prefix;
    }

    private function os(): string
    {
        $userAgent = strtolower(request()->userAgent() ?? '');

        if (str_contains($userAgent, 'iphone') || str_contains($userAgent, 'ipad')) {
            return "IOS";
        }
        if (str_contains($userAgent, 'android')) {
            return "ANDROID";
        }
        if (str_contains($userAgent, 'macintosh')) {
            return "MACINTOSH";
        }
        if (str_contains($userAgent, 'windows')) {
            return "WINDOWS";
        }

        return "UNKNOWN";
    }

    public function create(array|string $data, string $webUrl = '', string $app = 'default'): string
    {
        $settings = $this->configForApp($app);
        $prefix = $this->prefixForApp($app);

        if (is_array($data)) {
            if ($webUrl !== '') {
                $data['web_url'] = $webUrl;
            }
            $query = http_build_query(array_map('rawurlencode', $data));
        } else {
            $query = $data;
        }

        $associatedDomain = $settings['associated_domain'] ?? config('applinks.associated_domain');
        if (empty($associatedDomain)) {
            $associatedDomain = url('/');
        }

        if (! str_ends_with($associatedDomain, '/')) {
            $associatedDomain .= '/';
        }

        if (in_array($this->os(), ['MACINTOSH', 'IOS'])) {
            $associatedDomain = str_replace(['WWW.', 'www.'], '', $associatedDomain);
        }

        return $associatedDomain . $prefix . ($query !== '' ? '?' . $query : '');
    }
}
