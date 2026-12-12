<?php

namespace App\Providers;

use App\Models\AgriculturalLand;
use App\Models\Dataset;
use App\Models\DisasterIncident;
use App\Models\DisasterZone;
use App\Models\HealthFacility;
use App\Models\MlModel;
use App\Models\MlModelVersion;
use App\Models\MlPredictionJob;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\Population;
use App\Models\School;
use App\Services\PublicHomeSummaryService;
use App\Support\QaEnvironmentGuard;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->extend(RateLimiter::class, static function (RateLimiter $limiter, $app): RateLimiter {
            if ($app['config']->get('cache.limiter') !== null) {
                return $limiter;
            }

            $safeStore = PublicHomeSummaryService::resolveSafeCacheStoreName();
            if ($safeStore === (string) $app['config']->get('cache.default')) {
                return $limiter;
            }

            return new RateLimiter($app->make('cache')->driver($safeStore));
        });
    }

    public function boot(): void
    {
        QaEnvironmentGuard::enforce();

        $invalidate = static fn () => PublicHomeSummaryService::invalidateCache();

        foreach ([
            Population::class,
            HealthFacility::class,
            School::class,
            AgriculturalLand::class,
            DisasterIncident::class,
            DisasterZone::class,
            MlSector::class,
            MlTarget::class,
            MlModel::class,
            MlModelVersion::class,
            MlPredictionJob::class,
        ] as $modelClass) {
            $modelClass::saved($invalidate);
            $modelClass::deleted($invalidate);
        }

        Dataset::saved($invalidate);
        Dataset::deleted($invalidate);
        Dataset::restored($invalidate);
    }
}
