<?php

namespace App\Providers;

use App\Providers\Socialite\VirtigiaPageProvider;
use App\Support\AssetUrlGenerator;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Socialite\Facades\Socialite;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton('asset-url', fn (): AssetUrlGenerator => new AssetUrlGenerator);
        $this->app->scoped(\App\Services\QuestSafety\WorldAuditInvalidator::class);
        $this->app->singleton(\App\Services\QuestSafety\SnapshotRepository::class);
        $this->app->bind(\Laravel\Mcp\Server\Methods\CallTool::class, \App\Services\Mcp\TrackedCallTool::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {

        JsonResource::withoutWrapping();
        foreach (['eloquent.saved: *', 'eloquent.deleted: *', 'eloquent.restored: *'] as $modelEvent) {
            Event::listen($modelEvent, function (string $name, array $payload): void {
                $model = $payload[0] ?? null;
                if ($model instanceof \App\Models\DynamicModel && in_array($model->getTable(), \App\Services\QuestSafety\WorldLoader::TABLES, true)) {
                    app(\App\Services\QuestSafety\WorldAuditInvalidator::class)->invalidate($model->getConnection());
                }
            });
        }

        if (config('app.force_https')) {
            URL::forceScheme('https');
        }

        Socialite::extend('virtigia_page', function ($app) {
            $config = $app['config']['services.virtigia_page'];

            return Socialite::buildProvider(VirtigiaPageProvider::class, $config);
        });

        Event::listen(function (\SocialiteProviders\Manager\SocialiteWasCalled $event) {
            $event->extendSocialite('laravelpassport', \SocialiteProviders\LaravelPassport\Provider::class);
        });
    }
}
