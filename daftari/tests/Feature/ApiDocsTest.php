<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Support\ApiDocs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ApiDocsTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_api_route_is_documented_and_nothing_stale_is_listed(): void
    {
        $actual = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->getName())
            ->filter(fn ($n) => $n && str_starts_with($n, 'api.v1.'))->values()->all();
        $documented = array_keys(ApiDocs::endpoints());

        $this->assertEqualsCanonicalizing($actual, $documented, 'The in-app API docs (App\\Support\\ApiDocs) are out of step with routes/api.php.');
    }

    public function test_documented_paths_match_the_real_routes(): void
    {
        foreach (ApiDocs::endpoints() as $name => $doc) {
            $route = Route::getRoutes()->getByName($name);
            $uri = preg_replace('/\{[a-zA-Z]+\}/', '{id}', $route->uri());
            $this->assertSame('api/v1'.$doc['path'], $uri, $name);
            $this->assertContains($doc['method'], $route->methods(), $name);
        }
    }

    public function test_page_renders_for_owners(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner)->get(route('app.settings.api-docs'))->assertOk()->assertSee('/api/v1/invoices', false)->assertSee('X-Daftari-Signature');
    }
}
