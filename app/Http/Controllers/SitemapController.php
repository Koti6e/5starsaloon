<?php

namespace App\Http\Controllers;

use App\Models\Service;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;

class SitemapController extends Controller
{
    private const MAX_URLS = 50000;

    public function index(): Response
    {
        $services = Service::query()->publiclyVisible()->orderBy('id')->get(['slug', 'updated_at']);
        $staticUrls = $this->staticUrls();

        if ($services->count() + $staticUrls->count() <= self::MAX_URLS) {
            return $this->urlSet($staticUrls->concat($this->serviceUrls($services)));
        }

        $firstShardCapacity = self::MAX_URLS - $staticUrls->count();
        $remainingServices = max(0, $services->count() - $firstShardCapacity);
        $shardCount = 1 + (int) ceil($remainingServices / self::MAX_URLS);
        $baseUrl = $this->baseUrl();

        $xml = view('public.sitemap-index', [
            'sitemaps' => collect(range(1, $shardCount))
                ->map(fn (int $page) => $baseUrl.'/sitemap-services-'.$page.'.xml'),
        ])->render();

        return $this->xmlResponse('<?xml version="1.0" encoding="UTF-8"?>'."\n".$xml);
    }

    public function services(int $page): Response
    {
        abort_if($page < 1, 404);

        $services = Service::query()->publiclyVisible()->orderBy('id')->get(['slug', 'updated_at']);
        $staticUrls = $this->staticUrls();
        abort_if($services->count() + $staticUrls->count() <= self::MAX_URLS, 404);

        $firstShardCapacity = self::MAX_URLS - $staticUrls->count();
        $offset = $page === 1 ? 0 : $firstShardCapacity + (($page - 2) * self::MAX_URLS);
        $limit = $page === 1 ? $firstShardCapacity : self::MAX_URLS;
        abort_if($offset >= $services->count(), 404);

        $urls = $this->serviceUrls($services->slice($offset, $limit));

        if ($page === 1) {
            $urls = $staticUrls->concat($urls);
        }

        return $this->urlSet($urls);
    }

    private function staticUrls(): Collection
    {
        return collect([
            ['loc' => $this->baseUrl().'/', 'lastmod' => null],
            ['loc' => $this->baseUrl().'/services', 'lastmod' => null],
            ['loc' => $this->baseUrl().'/gallery', 'lastmod' => null],
            ['loc' => $this->baseUrl().'/about', 'lastmod' => null],
            ['loc' => $this->baseUrl().'/contact', 'lastmod' => null],
            ['loc' => $this->baseUrl().'/privacy-policy', 'lastmod' => null],
            ['loc' => $this->baseUrl().'/book-appointment', 'lastmod' => null],
        ]);
    }

    private function serviceUrls(Collection $services): Collection
    {
        return $services->map(fn (Service $service) => [
            'slug' => trim((string) $service->slug),
            'lastmod' => $service->updated_at?->toAtomString(),
        ])->filter(fn (array $service) => $service['slug'] !== '')
            ->map(fn (array $service) => [
                'loc' => $this->baseUrl().'/services/'.rawurlencode($service['slug']),
                'lastmod' => $service['lastmod'],
            ]);
    }

    private function urlSet(Collection $urls): Response
    {
        $urls = $urls->map(function (array $url): array {
            $location = trim((string) ($url['loc'] ?? ''));
            $url['loc'] = preg_replace('/\s+/u', '%20', $location) ?? '';

            return $url;
        })->filter(fn (array $url) => $this->isCanonicalLocation($url['loc']))
            ->unique('loc')->values();

        $xml = view('public.sitemap', ['entries' => $urls])->render();

        return $this->xmlResponse('<?xml version="1.0" encoding="UTF-8"?>'."\n".$xml);
    }

    private function isCanonicalLocation(string $location): bool
    {
        if ($location === '') {
            return false;
        }

        $parts = parse_url($location);
        $base = parse_url($this->baseUrl());

        return is_array($parts)
            && is_array($base)
            && ($parts['scheme'] ?? null) === ($base['scheme'] ?? null)
            && ($parts['host'] ?? null) === ($base['host'] ?? null)
            && ! array_key_exists('user', $parts)
            && ! array_key_exists('pass', $parts)
            && ! array_key_exists('query', $parts)
            && ! array_key_exists('fragment', $parts);
    }

    private function xmlResponse(string $xml): Response
    {
        return response($xml, 200)
            ->header('Content-Type', 'application/xml; charset=UTF-8')
            ->header('Cache-Control', 'public, max-age=300, s-maxage=300, must-revalidate');
    }

    private function baseUrl(): string
    {
        return app()->environment('production')
            ? 'https://5star.sushako.in'
            : rtrim(config('app.url'), '/');
    }
}
