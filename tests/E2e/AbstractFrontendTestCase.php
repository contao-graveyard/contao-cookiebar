<?php

declare(strict_types=1);

namespace Oveleon\ContaoCookiebar\Tests\E2e;

use Contao\E2eTesting\Http\HttpRequest;
use Contao\InstallationRecipe\Fixture\FixtureSet;
use Symfony\Contracts\HttpClient\ResponseInterface;

abstract class AbstractFrontendTestCase extends AbstractCookiebarTestCase
{
    public function testRendersTheCookiebarInLegacyLayouts(): void
    {
        $content = $this->requestPage('/', 'legacy.local')->getContent();

        $this->assertRenderedOnce($content);
        $this->assertLessThan(strpos($content, '</head>'), $this->scriptPosition($content), 'The script must be in the head.');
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
