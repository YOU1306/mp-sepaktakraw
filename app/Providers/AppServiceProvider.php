<?php

namespace App\Providers;

use App\Contracts\AadhaarAuthProvider;
use App\Services\Aadhaar\FakeAadhaarAuthProvider;
use App\Services\Aadhaar\UnavailableAadhaarAuthProvider;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(AadhaarAuthProvider::class, function () {
            $driver = config('services.aadhaar.auth_driver');

            if ($driver === 'fake' && app()->environment(['local', 'testing'])) {
                return new FakeAadhaarAuthProvider;
            }

            return new UnavailableAadhaarAuthProvider;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
