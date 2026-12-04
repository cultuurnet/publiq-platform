<?php

declare(strict_types=1);

namespace Tests\Http\Middleware;

use App\Http\Middleware\SetLocale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class SetLocaleTest extends TestCase
{
    #[Test]
    public function it_uses_a_supported_locale_from_the_cookie(): void
    {
        $this->handle('/nl', 'en');

        $this->assertSame('en', App::getLocale());
    }

    #[Test]
    #[DataProvider('invalidCookies')]
    public function it_ignores_an_unsupported_locale_in_the_cookie(string $cookie): void
    {
        $this->handle('/en', $cookie);

        $this->assertSame('en', App::getLocale());
    }

    public static function invalidCookies(): array
    {
        return [
            'unsupported language' => ['fr'],
            'injection attempt' => ['nl+and+extractvalue(1,concat(0x7e,((select+(elt(1=1,1)))),0x7e))'],
            'quotes' => ["nl,.'\")(abcd"],
        ];
    }

    #[Test]
    public function it_falls_back_to_the_default_locale_when_the_url_has_none(): void
    {
        $this->handle('/', 'nl+and+1=1');

        $this->assertSame('nl', App::getLocale());
    }

    private function handle(string $path, string $cookie): void
    {
        $request = Request::create($path, 'GET', [], ['locale' => $cookie]);
        $this->app->instance('request', $request);

        (new SetLocale())->handle($request, fn () => null);
    }
}
