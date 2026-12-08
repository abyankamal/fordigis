<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PaginationMacroTest extends TestCase
{
    use RefreshDatabase;

    public function test_eloquent_builder_paginate_from_request_uses_default_per_page_and_returns_models(): void
    {
        User::factory()->count(20)->create();

        $paginator = User::query()->paginateFromRequest();

        $this->assertSame(15, $paginator->perPage());
        $this->assertSame(20, $paginator->total());
        $this->assertCount(15, $paginator->items());
        $this->assertInstanceOf(User::class, $paginator->items()[0]);
    }

    public function test_query_builder_paginate_from_request_works_on_db_table(): void
    {
        User::factory()->count(12)->create();

        $this->app->instance('request', Request::create('/test', 'GET', ['per_page' => '10']));

        $paginator = DB::table('users')->paginateFromRequest();

        $this->assertSame(10, $paginator->perPage());
        $this->assertSame(12, $paginator->total());
        $this->assertCount(10, $paginator->items());
    }

    public function test_paginate_from_request_clamps_out_of_bounds_per_page(): void
    {
        User::factory()->count(5)->create();

        $this->app->instance('request', Request::create('/test', 'GET', ['per_page' => '9999']));
        $paginatorMax = User::query()->paginateFromRequest();
        $this->assertSame(100, $paginatorMax->perPage());

        $this->app->instance('request', Request::create('/test', 'GET', ['per_page' => '-5']));
        $paginatorMin = User::query()->paginateFromRequest();
        $this->assertSame(1, $paginatorMin->perPage());
    }

    public function test_paginate_from_request_preserves_query_string(): void
    {
        User::factory()->count(25)->create();

        $this->app->instance('request', Request::create('/test', 'GET', [
            'search' => 'budi',
            'per_page' => '10',
        ]));

        $paginator = User::query()->paginateFromRequest();
        $nextPageUrl = $paginator->nextPageUrl();

        $this->assertNotNull($nextPageUrl);
        $this->assertStringContainsString('search=budi', $nextPageUrl);
        $this->assertStringContainsString('per_page=10', $nextPageUrl);
    }
}
