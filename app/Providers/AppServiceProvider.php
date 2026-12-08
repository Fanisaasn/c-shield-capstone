<?php

namespace App\Providers;

use App\Models\DashboardSetting;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // PB003: rate limiter chatbot per sesi anonim + per IP.
        // Endpoint init dibatasi lebih ketat karena belum punya session_token.
        RateLimiter::for('chatbot', function (Request $request) {
            // Token bisa datang dari body (POST messages) atau query (GET init).
            $sessionToken = $request->input('session_token') ?: $request->query('session_token');

            // Batas per IP dipisah per jenis endpoint agar spam init tidak
            // menghabiskan kuota pengiriman pesan (dan sebaliknya).
            $bucket = $request->routeIs('api.chatbot.init') ? 'init' : 'messages';
            $ipLimit = $bucket === 'init' ? 20 : 60;
            $limits = [
                Limit::perMinute($ipLimit)->by("chatbot:ip:{$bucket}:".$request->ip()),
            ];

            // Batas per sesi hanya berlaku bila client mengirim token.
            if (is_string($sessionToken) && $sessionToken !== '') {
                $limits[] = Limit::perMinute(30)
                    ->by('chatbot:session:'.hash('sha256', $sessionToken));
            }

            return $limits;
        });

        // Paksa HTTPS hanya di server (Railway); di lokal `php artisan serve` hanya melayani HTTP.
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        Vite::createAssetPathsUsing(function (string $path, ?bool $secure) {
            return '/'.ltrim($path, '/');
        });

        // Ubah deskripsi HTML (dari editor Trix) menjadi teks biasa untuk ringkasan/meta.
        Str::macro('plainText', function (?string $html): string {
            $text = strip_tags(str_replace(['<br>', '<br/>', '<br />', '</div>', '</p>', '</li>'], ' ', (string) $html));

            return Str::squish(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        });

        // Bagikan URL logo dinamis ke seluruh view Blade
        View::composer('*', function ($view) {
            $logoUrl = null;
            try {
                if (Schema::hasTable('dashboard_settings')) {
                    $logoUrl = DashboardSetting::getLogoUrl();
                }
            } catch (\Throwable $e) {
                // Silently fallback jika database belum terhubung
            }

            $view->with('appLogoUrl', $logoUrl);
        });
    }
}
