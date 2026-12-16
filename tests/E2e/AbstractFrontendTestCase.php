<?php

declare(strict_types=1);

namespace Oveleon\ContaoCookiebar\Tests\E2e;

use Contao\E2eTesting\Http\HttpRequest;
use Contao\InstallationRecipe\Fixture\FixtureSet;
use Symfony\Contracts\HttpClient\ResponseInterface;

abstract class AbstractFrontendTestCase extends AbstractCookiebarTestCase
{
    public function testRendersTheCookiebarInModernLayouts(): void
    {
        $content = $this->requestPage('/')->getContent();

        $this->assertRenderedOnce($content);
        $this->assertLessThan(strpos($content, '</head>'), $this->scriptPosition($content), 'The script must be in the head.');
        $this->assertGreaterThan(strpos($content, 'id="trigger"'), strpos($content, 'class="contao-cookiebar'), 'The cookiebar must follow the content.');
    }

    public function testRendersTheCookiebarInLegacyLayouts(): void
    {
        $content = $this->requestPage('/', 'legacy.local')->getContent();

        $this->assertRenderedOnce($content);
        $this->assertLessThan(strpos($content, '</head>'), $this->scriptPosition($content), 'The script must be in the head.');
    }

    public function testRendersTheCookiebarAboveTheContent(): void
    {
        self::managedEdition()->resetDatabase(new FixtureSet([
            __DIR__.'/Fixtures/base.yaml',
            __DIR__.'/Fixtures/cookiebar-above-content.yaml',
        ]));

        foreach ([null, 'legacy.local'] as $host)
        {
            $content = $this->requestPage('/', $host)->getContent();

            $this->assertRenderedOnce($content);
            $this->assertGreaterThan(strpos($content, '</head>'), $this->scriptPosition($content), 'The script must be in the body.');
            $this->assertMatchesRegularExpression('#<body[^>]*>\s*(<!--[^>]*-->\s*)?<[a-z]+[^>]+class="contao-cookiebar#', $content, 'The cookiebar must directly follow the body tag.');
        }
    }

    public function testSanitizesTheDescription(): void
    {
        $content = $this->requestPage('/', 'legacy.local')->getContent();

        $this->assertStringContainsString('<p>Allowed description</p>', $content);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $content);
        $this->assertStringNotContainsString('onerror="alert(2)"', $content);
    }

    public function testEscapesTheInsertTagLabel(): void
    {
        $content = $this->requestPage('/')->getContent();

        $this->assertMatchesRegularExpression('#<p id="trigger"><a[^>]+class="ccb-trigger[^>]*>&lt;img src=x onerror=alert\(1\)&gt;</a></p>#', $content);
    }

    public function testRendersTheOpenerAttributesOnTheLink(): void
    {
        self::managedEdition()->resetDatabase(new FixtureSet([
            __DIR__.'/Fixtures/base.yaml',
            __DIR__.'/Fixtures/cookiebar-below-content.yaml',
            __DIR__.'/Fixtures/cookiebar-opener.yaml',
        ]));

        $linkTitle = 'Cookie "settings" & more';
        $titleText = 'Open the "cookie" settings & more';

        if (str_starts_with(static::contaoConstraint(), '5.'))
        {
            $linkTitle = htmlspecialchars($linkTitle);
            $titleText = htmlspecialchars($titleText);
        }

        self::managedEdition()->database()->connection()->update(
            'tl_content',
            ['linkTitle' => $linkTitle, 'titleText' => $titleText],
            ['id' => self::managedEdition()->database()->fixtures()->value('content_opener')],
        );

        $content = $this->requestPage('/')->getContent();

        $this->assertSame(1, preg_match('#<div\b([^>]*class="content-cookiebar-opener[^>]*)>\s*<a\b([^>]*)>([^<]*)</a>\s*</div>#', $content, $matches), 'The opener element must be rendered.');

        [, $wrapper, $link, $text] = $matches;

        $this->assertStringNotContainsString('ccb-trigger', $wrapper, 'The wrapper must not be a trigger.');
        $this->assertStringNotContainsString('href=', $wrapper, 'The wrapper must not carry the link attributes.');
        $this->assertStringNotContainsString('content-cookiebar-opener', $link, 'The link must not carry the wrapper attributes.');
        $this->assertMatchesRegularExpression('#class="ccb-trigger( |")#', $link);
        $this->assertStringContainsString('title="Open the &quot;cookie&quot; settings &amp; more"', $link);
        $this->assertSame('Cookie &quot;settings&quot; &amp; more', $text);
    }

    public function testLinksTheInfoPages(): void
    {
        $content = $this->requestPage('/', 'legacy.local')->getContent();

        $this->assertMatchesRegularExpression('#<a[^>]+href="[^"]*/privacy(\.html)?"#', $content);
    }

    public function testSignsBlockUrls(): void
    {
        $content = $this->requestPage('/')->getContent();

        $this->assertSame(1, preg_match('#<iframe[^>]+src="(/cookiebar/block/en/\d+\?[^"]+)"#', $content, $matches), 'The iframe must point to the block page.');

        $url = html_entity_decode($matches[1], \ENT_QUOTES | \ENT_HTML5);
        $referer = self::managedEdition()->uri('/');

        $signed = $this->requestWithReferer($url, $referer);
        $this->assertSame(200, $signed->getStatusCode(), $signed->getContent(false));
        $this->assertStringContainsString('youtube', $signed->getContent());

        $tampered = $this->requestWithReferer(str_replace('dQw4w9WgXcQ', 'tampered', $url), $referer);
        $this->assertSame(403, $tampered->getStatusCode());

        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        unset($query['_hash']);

        $unsigned = $this->requestWithReferer(parse_url($url, \PHP_URL_PATH).'?'.http_build_query($query), $referer);
        $this->assertSame(403, $unsigned->getStatusCode());
    }

    public function testRejectsInvalidBlockRedirects(): void
    {
        self::managedEdition()->resetDatabase(new FixtureSet([
            __DIR__.'/Fixtures/base.yaml',
            __DIR__.'/Fixtures/cookiebar-below-content.yaml',
            __DIR__.'/Fixtures/content-map-iframe.yaml',
        ]));

        $content = $this->requestPage('/')->getContent();

        $this->assertSame(1, preg_match('#<iframe[^>]+src="(/cookiebar/block/en/\d+\?[^"]*maps\.example[^"]*)"#', $content, $matches), 'The map iframe must point to the block page.');

        $block = $this->requestWithReferer(html_entity_decode($matches[1], \ENT_QUOTES | \ENT_HTML5), self::managedEdition()->uri('/'));

        $this->assertSame(400, $block->getStatusCode(), $block->getContent(false));
    }

    public function testLogsOnlyPublishedCookiesOfTheConfig(): void
    {
        $fixtures = self::managedEdition()->database()->fixtures();

        $query = http_build_query([
            'configId' => $fixtures->value('cookiebar_default'),
            'referrer' => '/',
            'cookies' => [
                (string) $fixtures->value('cookie_script'),
                (string) $fixtures->value('cookie_unpublished'),
                '999999',
            ],
        ]);

        $response = self::managedEdition()->send(HttpRequest::get('/cookiebar/log?'.$query));

        $this->assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $this->assertSame(['type' => 'log', 'status' => 'OK'], $response->toArray());

        $config = self::managedEdition()->database()->connection()->fetchOne('SELECT config FROM tl_cookie_log ORDER BY id DESC LIMIT 1');

        $this->assertSame([(int) $fixtures->value('cookie_script')], array_map('intval', array_column(unserialize($config), 'id')));
    }

    public function testRejectsInvalidConsentLogUrls(): void
    {
        $query = http_build_query([
            'configId' => self::managedEdition()->database()->fixtures()->value('cookiebar_default'),
            'referrer' => '/"><script>alert(1)</script>',
        ]);

        $response = self::managedEdition()->send(HttpRequest::get('/cookiebar/log?'.$query));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(0, (int) self::managedEdition()->database()->connection()->fetchOne('SELECT COUNT(*) FROM tl_cookie_log'));
    }

    public function testDeletesOnlyOptionalPublishedCookies(): void
    {
        $response = self::managedEdition()->send(
            HttpRequest::create('POST', '/cookiebar/delete')
                ->withHeaders(['Sec-Fetch-Site' => 'same-origin', 'Content-Type' => 'application/x-www-form-urlencoded'])
                ->withBody(http_build_query(['tokens' => ['e2e_tracking', 'PHPSESSID', 'e2e_unpublished']])),
        );

        $this->assertSame(200, $response->getStatusCode(), $response->getContent(false));

        $deleted = array_map(
            static fn (string $cookie): string => strstr($cookie, '=', true),
            array_filter($response->getHeaders()['set-cookie'] ?? [], static fn (string $cookie): bool => str_contains($cookie, '=deleted')),
        );

        $this->assertSame(['e2e_tracking'], array_values(array_unique($deleted)));

        $nested = self::managedEdition()->send(
            HttpRequest::create('POST', '/cookiebar/delete')
                ->withHeaders(['Sec-Fetch-Site' => 'same-origin', 'Content-Type' => 'application/x-www-form-urlencoded'])
                ->withBody(http_build_query(['tokens' => [['e2e_tracking']]])),
        );

        $this->assertSame(200, $nested->getStatusCode(), $nested->getContent(false));
    }

    public function testKeepsCookiesOfUnpublishedGroups(): void
    {
        self::managedEdition()->resetDatabase(new FixtureSet([
            __DIR__.'/Fixtures/base.yaml',
            __DIR__.'/Fixtures/cookiebar-below-content.yaml',
            __DIR__.'/Fixtures/cookie-group-unpublished.yaml',
        ]));

        $response = self::managedEdition()->send(
            HttpRequest::create('POST', '/cookiebar/delete')
                ->withHeaders(['Sec-Fetch-Site' => 'same-origin', 'Content-Type' => 'application/x-www-form-urlencoded'])
                ->withBody(http_build_query(['tokens' => ['e2e_tracking', 'e2e_hidden_group']])),
        );

        $this->assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $this->assertStringContainsString('e2e_tracking=deleted', implode("\n", $response->getHeaders()['set-cookie'] ?? []));
        $this->assertStringNotContainsString('e2e_hidden_group', implode("\n", $response->getHeaders()['set-cookie'] ?? []));
    }

    public function testRejectsCrossSiteDeleteRequests(): void
    {
        $request = HttpRequest::create('POST', '/cookiebar/delete')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody(http_build_query(['tokens' => ['e2e_tracking']]))
        ;

        $crossSite = self::managedEdition()->send($request->withHeader('Sec-Fetch-Site', 'cross-site'));
        $this->assertSame(403, $crossSite->getStatusCode());
        $this->assertArrayNotHasKey('set-cookie', $crossSite->getHeaders(false));

        $foreignOrigin = self::managedEdition()->send($request->withHeader('Origin', 'https://evil.example'));
        $this->assertSame(403, $foreignOrigin->getStatusCode());
    }

    protected function requestPage(string $path, string|null $host = null): ResponseInterface
    {
        $request = HttpRequest::get($path);

        if (null !== $host)
        {
            $request = $request->withHeader('Host', $host);
        }

        $response = self::managedEdition()->send($request);

        $this->assertSame(200, $response->getStatusCode(), $response->getContent(false));

        return $response;
    }

    private function requestWithReferer(string $url, string $referer): ResponseInterface
    {
        return self::managedEdition()->send(HttpRequest::get($url)->withHeader('Referer', $referer));
    }

    private function scriptPosition(string $content): int
    {
        $this->assertSame(1, preg_match('#<script[^>]+src="[^"]*/bundles/contaocookiebar/cookiebar\.[^"]+\.js"#', $content, $matches, \PREG_OFFSET_CAPTURE));

        return $matches[0][1];
    }

    private function assertRenderedOnce(string $content): void
    {
        $this->assertSame(1, substr_count($content, 'class="contao-cookiebar'), 'The cookiebar markup must be rendered once.');
        $this->assertSame(1, preg_match_all('#<script[^>]+src="[^"]*/bundles/contaocookiebar/cookiebar\.[^"]+\.js"#', $content), 'The cookiebar script must be included once.');
        $this->assertSame(1, substr_count($content, 'new ContaoCookiebar('), 'The cookiebar must be initialized once.');
    }
}
