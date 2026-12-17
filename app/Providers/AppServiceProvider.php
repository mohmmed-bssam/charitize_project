<?php

namespace App\Providers;

use App\Models\Image;
use App\Models\Setting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use PayPalCheckoutSdk\Core\PayPalHttpClient;
use PayPalCheckoutSdk\Core\ProductionEnvironment;
use PayPalCheckoutSdk\Core\SandboxEnvironment;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PayPalHttpClient::class, function () {
            $config = config('services.paypal');
            $environment = $config['mode'] === 'live'
                ? new ProductionEnvironment($config['client_id'], $config['client_secret'])
                : new SandboxEnvironment($config['client_id'], $config['client_secret']);

            return new PayPalHttpClient($environment);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Schema::defaultStringLength(191);

        // On a fresh install there is no database yet, and artisan must still run.
        try {
            $settings = Setting::all()->pluck('value', 'key')->toArray();
            $galleries = Image::where('type', 'gallery')->pluck('path')->toArray();
        } catch (QueryException $e) {
            if (! $this->app->runningInConsole()) {
                throw $e;
            }
            $settings = $galleries = [];
        }

        View::share('settings', $settings);
        View::share('galleries', $galleries);

    }
}