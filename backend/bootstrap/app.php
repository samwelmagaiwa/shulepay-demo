<?php

use App\Http\Middleware\AuthenticateFromCookie;
use App\Http\Middleware\EnsureDashboardUnlocked;
use App\Http\Middleware\EnsureParentOwnsStudent;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\InitializeTenancy;
use App\Http\Middleware\PlanGate;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetActiveSchool;
use App\Http\Middleware\SetLocale;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Routing\Exceptions\ThrottleRequestsException;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(HandleCors::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->throttleApi();

        // This backend has no `login` route. Laravel builds the redirect target
        // while constructing the AuthenticationException, so route('login') threw
        // RouteNotFoundException first and the guest saw a 500 instead of the JSON
        // 401 configured below. Returning null skips the redirect entirely.
        $middleware->redirectGuestsTo(fn () => null);
        // InitializeTenancy must run first: it switches the DB connection
        // to the tenant database before any auth or query runs.
        // We pin it in the priority list BEFORE AuthenticatesRequests so that
        // Laravel's middleware priority sorter does not move auth:sanctum ahead of it.
        $middleware->priority([
            HandlePrecognitiveRequests::class,
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            AuthenticateFromCookie::class,
            InitializeTenancy::class,
            AuthenticatesRequests::class,
            ThrottleRequests::class,
            ThrottleRequestsWithRedis::class,
            AuthenticatesSessions::class,
            // The active school must be bound BEFORE route-model binding loads {record}, or the
            // school scope is not applied yet and any staff user could open another school's
            // record by id (central mode).
            SetActiveSchool::class,
            SubstituteBindings::class,
            Authorize::class,
        ]);
        // First, so everything below (and every response) renders in the user's language.
        $middleware->prependToGroup('api', SetLocale::class);
        // Cookie → Bearer injection must run before InitializeTenancy (which triggers auth).
        $middleware->prependToGroup('api', AuthenticateFromCookie::class);
        $middleware->appendToGroup('api', InitializeTenancy::class);
        $middleware->appendToGroup('api', SetActiveSchool::class);
        $middleware->appendToGroup('api', EnsureUserIsActive::class);
        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'parent.owns_student' => EnsureParentOwnsStudent::class,
            'dashboard.unlocked' => EnsureDashboardUnlocked::class,
            'plan' => PlanGate::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Always return JSON 401 for API routes — never redirect to "login"
        $exceptions->render(function (AuthenticationException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['message' => __('messages.unauthenticated')], 401);
            }
        });

        // The framework's own English messages, in the language the app is showing.
        $exceptions->render(function (UnauthorizedException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['message' => __('messages.no_permission_for_this_action')], 403);
            }
        });
        $exceptions->render(function (ThrottleRequestsException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['message' => __('messages.too_many_attempts')], 429, $e->getHeaders());
            }
        });
        $exceptions->render(function (AccessDeniedHttpException $e, $request) {
            // Only the framework's default text — a message a controller chose is already translated.
            if (($request->is('api/*') || $request->expectsJson()) && $e->getMessage() === 'This action is unauthorized.') {
                return response()->json(['message' => __('messages.this_action_is_unauthorized')], 403);
            }
        });
    })->create();
