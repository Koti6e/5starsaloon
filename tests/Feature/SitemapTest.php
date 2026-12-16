<?php

namespace Tests\Feature;

use App\Models\Service;
use App\Models\ServiceCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class SitemapTest extends TestCase
{
    use RefreshDatabase;

    public function test_sitemap_contains_only_public_unique_canonical_pages_with_one_location_each(): void
    {
        $this->withoutVite();

        $category = ServiceCategory::query()->create([
            'name' => 'Haircuts',
            'slug' => 'haircuts',
            'is_active' => true,
        ]);

        for ($index = 1; $index <= 48; $index++) {
            $this->service($category, 'Public Service '.$index, 'public-service-'.$index, 'active');
        }

        $inactive = $this->service($category, 'Inactive Service', 'inactive-service', 'inactive');
        $hiddenCategory = ServiceCategory::query()->create([
            'name' => 'Hidden',
            'slug' => 'hidden',
            'is_active' => false,
        ]);
        $hidden = $this->service($hiddenCategory, 'Hidden Category Service', 'hidden-category-service', 'active');

        $response = $this->get('/sitemap.xml')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/xml; charset=UTF-8');

        $this->assertStringContainsString('max-age=300', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('s-maxage=300', $response->headers->get('Cache-Control'));

        $this->assertSame([], $response->headers->all('set-cookie'));

        $document = new \DOMDocument;
        $this->assertTrue($document->loadXML($response->getContent()));
        $this->assertSame('urlset', $document->documentElement?->localName);
        $this->assertSame('http://www.sitemaps.org/schemas/sitemap/0.9', $document->documentElement?->getAttribute('xmlns'));

        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('sm', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $urlNodes = $xpath->query('//sm:url');
        $expectedCount = 7 + Service::query()->publiclyVisible()->where('slug', '<>', '')->count();
        $this->assertSame($expectedCount, $urlNodes->length);

        $locations = [];
        foreach ($urlNodes as $urlNode) {
            $locNodes = $xpath->query('./sm:loc', $urlNode);
            $this->assertSame(1, $locNodes->length);
            $location = trim($locNodes->item(0)?->textContent ?? '');
            $this->assertNotSame('', $location);
            $this->assertSame(0, preg_match('/\s/u', $location));
            $locations[] = $location;
        }

        $this->assertSame($expectedCount, count(array_unique($locations)));
        $baseUrl = rtrim(config('app.url'), '/');
        $this->assertContains($baseUrl.'/services/public-service-1', $locations);
        $this->assertNotContains($baseUrl.'/services/', $locations);
        $this->assertNotContains($baseUrl.'/services/'.$inactive->slug, $locations);
        $this->assertNotContains($baseUrl.'/services/'.$hidden->slug, $locations);

        $base = parse_url($baseUrl);
        foreach ($locations as $location) {
            $parts = parse_url($location);
            $this->assertSame($base['scheme'], $parts['scheme'] ?? null);
            $this->assertSame($base['host'], $parts['host'] ?? null);
            $this->assertArrayNotHasKey('query', $parts);
            $this->assertArrayNotHasKey('fragment', $parts);

            $path = $parts['path'] ?? '/';
            $this->get($path)->assertOk();
        }

        foreach ($xpath->query('//sm:url/sm:lastmod') as $lastmod) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $lastmod->textContent);
            $this->assertNotFalse(strtotime($lastmod->textContent));
        }

        $this->service($category, 'Blank Slug Service', '', 'active');
        $afterBlankSlug = $this->get('/sitemap.xml')->assertOk();
        $this->assertStringNotContainsString('<loc>'.$baseUrl.'/services/</loc>', $afterBlankSlug->getContent());

        $afterBlankDocument = new \DOMDocument;
        $this->assertTrue($afterBlankDocument->loadXML($afterBlankSlug->getContent()));
        $afterBlankXPath = new \DOMXPath($afterBlankDocument);
        $afterBlankXPath->registerNamespace('sm', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $this->assertSame(0, $afterBlankXPath->query('//sm:url[not(sm:loc) or normalize-space(sm:loc)=""]')->length);
    }

    public function test_sitemap_response_is_logged_with_safe_request_diagnostics(): void
    {
        $logPath = storage_path('framework/testing/sitemap-diagnostics.log');
        config(['logging.channels.sitemap.path' => $logPath]);
        Log::forgetChannel('sitemap');

        $response = $this->withHeaders([
            'User-Agent' => 'Sitemap diagnostic test agent',
            'CF-Ray' => 'test-ray-id-SIN',
            'CF-Connecting-IP' => '203.0.113.10',
            'Cookie' => 'laravel_session=private-session-value',
            'Authorization' => 'Bearer private-token-value',
        ])->get('/sitemap.xml?private=query-value');

        $response->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $files = glob(storage_path('framework/testing/sitemap-diagnostics-*.log')) ?: [];
        $this->assertCount(1, $files);
        $contents = file_get_contents($files[0]);

        $this->assertStringContainsString('"method":"GET"', $contents);
        $this->assertStringContainsString('"uri_path":"/sitemap.xml"', $contents);
        $this->assertStringContainsString('"response_status":200', $contents);
        $this->assertStringContainsString('"response_duration_ms":', $contents);
        $this->assertStringContainsString('"user_agent":"Sitemap diagnostic test agent"', $contents);
        $this->assertStringContainsString('"cf_ray":"test-ray-id-SIN"', $contents);
        $this->assertStringContainsString('"client_ip":"', $contents);
        $this->assertStringNotContainsString('private=query-value', $contents);
        $this->assertStringNotContainsString('private-session-value', $contents);
        $this->assertStringNotContainsString('private-token-value', $contents);

        foreach ($files as $file) {
            unlink($file);
        }
    }

    private function service(ServiceCategory $category, string $name, string $slug, string $status): Service
    {
        return Service::query()->create([
            'category_id' => $category->id,
            'name' => $name,
            'slug' => $slug,
            'service_code' => 'SVC-'.str($name)->slug('-')->upper().'-TEST',
            'short_description' => $name.' service',
            'price' => '120.00',
            'duration_minutes' => 30,
            'status' => $status,
        ]);
    }
}
