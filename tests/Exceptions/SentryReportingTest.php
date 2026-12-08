<?php

declare(strict_types=1);

namespace Tests\Exceptions;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Sentry\State\HubInterface;
use Sentry\State\Scope;
use Tests\TestCase;

final class SentryReportingTest extends TestCase
{
    #[Test]
    public function it_sends_a_reported_exception_to_sentry_once(): void
    {
        config([
            'app.sentry.enabled' => true,
            'logging.default' => 'stack',
        ]);

        $hub = $this->createMock(HubInterface::class);
        $hub->method('withScope')->willReturnCallback(fn (callable $callback) => $callback(new Scope()));
        $hub->expects($this->once())->method('captureException');
        $this->app->instance(HubInterface::class, $hub);
        $this->app->instance('sentry', $hub);
        Log::forgetChannel('stack');
        Log::forgetChannel('sentry');

        $this->app->make(ExceptionHandler::class)->report(new RuntimeException('Something went wrong'));
    }
}
