<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The SPA catch-all in routes/web.php.
 *
 * Every GET that is not an API call, a Phase 5 SEO route, a webhook or a static
 * asset must return the SPA shell with a 200 so a hard refresh on a client
 * route gets a real document and React can boot over it. The shell is always
 * noindex. The reserved prefixes must keep resolving as themselves.
 */
class SpaCatchAllTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('app.url', 'https://rateguard.test');

        config()->set('rateguard.content.base_url', 'http://cms.test');
        config()->set('rateguard.content.user', 'apiuser');
        config()->set('rateguard.content.app_password', 'super-secret-app-password');
        config()->set('rateguard.content.retries', 1);
        config()->set('rateguard.content.retry_delay_ms', 0);

        // Deterministic "no build yet" -> the dev-fallback shell, which always
        // contains <div id="root"></div>.
        config()->set('rateguard.spa.index_path', base_path('tests/missing-spa-index.html'));

        Http::preventStrayRequests();
        $this->fakeLists();
    }

    /**
     * Both content lists come from the WordPress REST API: posts feed /blog and
     * the sitemap, docs (pages) feed the sitemap.
     *
     * @return array<string, mixed>
     */
    private function wpItem(array $overrides = []): array
    {
        return array_replace([
            'id' => 1234,
            'date_gmt' => '2026-10-01T12:00:00',
            'modified_gmt' => '2026-10-02T08:30:00',
            'slug' => 'hello-rateguard',
            'status' => 'publish',
            'title' => ['rendered' => 'Hello RateGuard'],
            'content' => ['rendered' => '<p>Body</p>'],
            'excerpt' => ['rendered' => '<p>Excerpt</p>'],
        ], $overrides);
    }

    private function fakeLists(): void
    {
        $post = $this->wpItem();
        $page = $this->wpItem(['slug' => 'getting-started', 'title' => ['rendered' => 'Getting started']]);

        Http::fake(function (Request $request) use ($post, $page) {
            $url = urldecode($request->url());
            $items = str_contains($url, '/wp/v2/pages') ? [$page] : [$post];

            return Http::response($items, 200, [
                'X-WP-Total' => '1',
                'X-WP-TotalPages' => '1',
            ]);
        });
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function clientRoutes(): array
    {
        return [
            'home' => ['/'],
            'login' => ['/login'],
            'register' => ['/register'],
            'invoice list' => ['/app/invoices'],
            'invoice detail' => ['/app/invoices/12'],
            'billing' => ['/app/billing'],
            'unknown route' => ['/definitely-not-a-real-page'],
        ];
    }

    #[DataProvider('clientRoutes')]
    public function test_client_routes_return_the_noindex_spa_shell(string $path): void
    {
        $body = (string) $this->get($path)->assertOk()->getContent();

        $this->assertStringContainsString('<meta name="robots" content="noindex,nofollow">', $body);
        $this->assertStringContainsString('<div id="root"></div>', $body);
    }

    public function test_the_api_is_not_swallowed_by_the_catch_all(): void
    {
        $response = $this->get('/api/v1/health');

        $this->assertStringContainsString(
            'application/json',
            (string) $response->headers->get('Content-Type'),
        );

        $this->assertStringContainsString('"status"', (string) $response->getContent());
        $this->assertStringNotContainsString('<div id="root">', (string) $response->getContent());
    }

    public function test_the_blog_route_still_serves_the_indexable_seo_shell(): void
    {
        $body = (string) $this->get('/blog')->assertOk()->getContent();

        $this->assertStringContainsString('<meta name="robots" content="index,follow">', $body);
        $this->assertStringNotContainsString('noindex,nofollow', $body);
        $this->assertStringContainsString('<div id="seo-content">', $body);
    }

    public function test_sitemap_and_robots_are_not_swallowed(): void
    {
        $robots = $this->get('/robots.txt')->assertOk();

        $this->assertStringContainsString(
            'text/plain',
            (string) $robots->headers->get('Content-Type'),
        );

        $this->assertStringContainsString('Disallow: /api/', (string) $robots->getContent());

        $sitemap = $this->get('/sitemap.xml')->assertOk();

        $this->assertStringContainsString(
            'xml',
            (string) $sitemap->headers->get('Content-Type'),
        );

        $this->assertStringContainsString(
            '<loc>https://rateguard.test/blog/hello-rateguard</loc>',
            (string) $sitemap->getContent(),
        );
    }
}
