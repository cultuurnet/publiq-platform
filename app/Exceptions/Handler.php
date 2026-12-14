<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Http\Middleware\HandleInertiaRequests;
use Exception;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Ramsey\Uuid\Exception\InvalidUuidStringException;
use Sentry\State\Scope;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

use function Sentry\configureScope;

final class Handler extends ExceptionHandler
{
    /**
     * A list of exception types with their corresponding custom log levels.
     *
     * @var array<class-string<\Throwable>, \Psr\Log\LogLevel::*>
     */
    protected $levels = [

    ];

    /**
     * A list of the exception types that are not reported.
     *
     * @var array<int, class-string<\Throwable>>
     */
    protected $dontReport = [

    ];

    /**
     * A list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    public function register(): void
    {
        $this->reportable(function (Throwable $e) {
            if (config('app.sentry.enabled') && app()->bound('sentry')) {
                configureScope(function (Scope $scope): void {
                    if (!app()->runningInConsole()) {
                        $user = Auth::user();
                        $scope->setUser(['id' => $user->id ?? 'guest']);
                    }
                });

                app('sentry')->captureException($e);
            }
        });

        $this->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );

        $this->renderable(function (Exception $exception, Request $request) {
            if ($this->shouldReturnJson($request, $exception)) {
                return $exception instanceof InvalidUuidStringException
                    ? new JsonResponse(['message' => 'Not Found'], 404)
                    : null;
            }
            if ($exception instanceof InvalidUuidStringException) {
                return $this->renderErrorPage($request, 404);
            }
            if ($exception instanceof HttpException && $exception->getStatusCode() === 404) {
                return $this->renderErrorPage($request, 404);
            }
            if ($exception instanceof HttpException && $exception->getStatusCode() >= 500) {
                return $this->renderErrorPage($request, 500);
            }
        });
    }

    // Exceptions thrown outside the web middleware group (e.g. a URL that matches no route) skip HandleInertiaRequests
    private function renderErrorPage(Request $request, int $statusCode): Response
    {
        $inertiaRequests = app(HandleInertiaRequests::class);
        Inertia::setRootView($inertiaRequests->rootView($request));
        Inertia::share($inertiaRequests->share($request));

        return Inertia::render('Error', ['statusCode' => $statusCode])
            ->toResponse($request)
            ->setStatusCode($statusCode);
    }
}
