<?php

declare(strict_types=1);

namespace Tests\Exceptions;

use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Ramsey\Uuid\Exception\InvalidUuidStringException;
use Tests\TestCase;

final class HandlerTest extends TestCase
{
    #[Test]
    public function it_renders_the_error_page_for_a_url_that_matches_no_route(): void
    {
        $this->get('/%C0')
            ->assertNotFound()
            ->assertInertia(
                fn (AssertableInertia $page) => $page
                    ->component('Error', false)
                    ->where('statusCode', 404)
                    ->has('config')
            );
    }

    #[Test]
    public function it_renders_the_error_page_for_a_server_error(): void
    {
        Route::get('test-server-error', fn () => abort(500));

        $this->get('/test-server-error')
            ->assertInternalServerError()
            ->assertInertia(
                fn (AssertableInertia $page) => $page
                    ->component('Error', false)
                    ->where('statusCode', 500)
                    ->has('config')
            );
    }

    #[Test]
    public function it_returns_json_for_an_invalid_uuid_in_an_api_route(): void
    {
        Route::middleware('api')->get('api/test-invalid-uuid', function (): void {
            throw new InvalidUuidStringException('Invalid UUID string: admin');
        });

        $this->get('/api/test-invalid-uuid')
            ->assertNotFound()
            ->assertExactJson(['message' => 'Not Found']);
    }
}
