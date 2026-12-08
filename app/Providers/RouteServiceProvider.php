<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * The controller namespace for the application.
     *
     * When present, controller route declarations will automatically be prefixed with this namespace.
     *
     * @var string|null
     */
    // protected $namespace = 'App\\Http\\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api')
                ->middleware('api')
                ->namespace($this->namespace)
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(180)->by(optional($request->user())->user_id ?: $request->ip());
        });

        // Вход и восстановление пароля: строгий лимит на связку email + IP
        // (подбор пароля к одному аккаунту) и щедрый — на IP: целый класс
        // выходит в интернет с одного адреса и входит одновременно
        $byEmail = fn (Request $request, string $name) => $name . ':' . mb_strtolower(trim((string) $request->input('email'))) . '|' . $request->ip();

        RateLimiter::for('auth-login', fn (Request $request) => [
            Limit::perMinute(10)->by($byEmail($request, 'login')),
            Limit::perMinute(120)->by('login-ip:' . $request->ip()),
        ]);

        RateLimiter::for('auth-recovery', fn (Request $request) => [
            Limit::perMinute(3)->by($byEmail($request, 'recovery')),
            Limit::perMinute(30)->by('recovery-ip:' . $request->ip()),
        ]);

        // Одноразовые коды, выбор школы, регистрация, ссылки сброса: коды
        // длинные и случайные, лимит — только от потока запросов с одного IP
        RateLimiter::for('auth-ip', fn (Request $request) => Limit::perMinute(60)->by('auth-ip:' . $request->ip()));
    }
}
