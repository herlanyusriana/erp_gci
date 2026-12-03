<?php

namespace App\Http\Middleware;

use App\Models\ConfigMaster;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'locale' => app()->getLocale(),
            'auth' => [
                'user' => $user,
                'roles' => $user?->roles()->pluck('name')->all() ?? [],
                'permissions' => $user?->permissions() ?? [],
            ],
            'appSettings' => $this->appSettings(),
            'reverb' => $this->reverbConfig($request),
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
            ],
        ];
    }

    /**
     * Public client connection config for Laravel Reverb (never exposes app secret).
     *
     * @return array{enabled: bool, key: string|null, host: string, port: int, scheme: string}
     */
    private function reverbConfig(Request $request): array
    {
        $enabled = config('broadcasting.default') === 'reverb';
        $app = config('reverb.apps.apps.0', []);
        $key = is_string($app['key'] ?? null) && $app['key'] !== '' ? $app['key'] : null;
        $options = is_array($app['options'] ?? null) ? $app['options'] : [];

        $configuredHost = trim((string) ($options['host'] ?? ''));
        $requestHost = $request->getHost();
        $requestIsLocal = in_array($requestHost, ['localhost', '127.0.0.1', '::1'], true);
        $hostIsLoopback = in_array(strtolower($configuredHost), ['', 'localhost', '127.0.0.1', '0.0.0.0'], true);

        if (! $requestIsLocal && $hostIsLoopback) {
            $host = $requestHost;
            $scheme = $request->getScheme();
            $port = (int) ($request->getPort() ?: ($scheme === 'https' ? 443 : 80));
        } else {
            $host = $configuredHost !== '' ? $configuredHost : $requestHost;
            $scheme = trim((string) ($options['scheme'] ?? $request->getScheme())) ?: 'https';
            $port = (int) (($options['port'] ?? null) ?: ($scheme === 'https' ? 443 : 80));
        }

        return [
            'enabled' => $enabled && $key !== null && $host !== '',
            'key' => $enabled ? $key : null,
            'host' => $host,
            'port' => $port,
            'scheme' => $scheme,
        ];
    }

    /**
     * Config-master backed application settings shared to the frontend.
     *
     * @return array<string, mixed>
     */
    private function appSettings(): array
    {
        if (class_exists(ConfigMaster::class)) {
            return [
                'companyName' => ConfigMaster::getValue('SYSTEM', 'company_name', 'PT Geum Cheon Indo'),
                'applicationName' => ConfigMaster::getValue('SYSTEM', 'application_name', 'Geum Cheon ERP'),
                'timezone' => ConfigMaster::getValue('SYSTEM', 'timezone', 'Asia/Jakarta'),
                'dateFormat' => ConfigMaster::getValue('SYSTEM', 'date_format', 'DD/MM/YYYY'),
                'currency' => ConfigMaster::getValue('SYSTEM', 'currency', 'IDR'),
            ];
        }

        return [];
    }
}
