<?php

namespace App\Providers;

use App\Services\Google\GoogleSheetsClient;
use Carbon\CarbonImmutable;
use Google\Client;
use Google\Service\Sheets;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(GoogleSheetsClient::class, function () {
            $client = new Client;

            $client->setApplicationName(config('app.name'));
            $client->setAuthConfig(base_path(config('services.google.service_account_json')));
            $client->setScopes([Sheets::SPREADSHEETS_READONLY]);

            return new GoogleSheetsClient(new Sheets($client));
        });


    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Model::shouldBeStrict(
            !app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
