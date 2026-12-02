<?php

namespace App\Providers;

use App\Contracts\CertificateManagerInterface;
use App\Contracts\DigitalSignerInterface;
use App\Contracts\PrescriptionRendererInterface;
use App\Services\CertificateService;
use App\Services\Prescription\PrescriptionPdfRenderer;
use App\Services\Signature\PdfDigitalSignatureService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(CertificateManagerInterface::class, CertificateService::class);
        $this->app->singleton(DigitalSignerInterface::class, PdfDigitalSignatureService::class);
        $this->app->singleton(PrescriptionRendererInterface::class, PrescriptionPdfRenderer::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(120)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('prescription-issue', function (Request $request) {
            return Limit::perMinute(20)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('prescription-resend', function (Request $request) {
            return Limit::perMinute(5)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('media-upload', function (Request $request) {
            return Limit::perMinute(30)->by($request->user()?->id ?: $request->ip());
        });
    }
}
