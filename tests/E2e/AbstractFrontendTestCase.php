<?php

declare(strict_types=1);

namespace Oveleon\ContaoCookiebar\Tests\E2e;

use Contao\E2eTesting\Http\HttpRequest;
use Contao\InstallationRecipe\Fixture\FixtureSet;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function testRendersEveryCookiebarPosition(): void
    {
        $database = self::managedEdition()->database();

        foreach (['bodyBelowContent', 'bodyAboveContent'] as $position)
        {
            foreach (['head', 'body'] as $scriptPosition)
            {
                $database->connection()->update(
                    'tl_cookiebar',
                    ['position' => $position, 'scriptPosition' => $scriptPosition],
                    ['id' => $database->fixtures()->value('cookiebar_default')],
                );

                foreach ([null, 'legacy.local'] as $host)
                {
                    $case = \sprintf(' (%s, script in %s, %s layout)', $position, $scriptPosition, null === $host ? 'modern' : 'legacy');
                    $content = $this->requestPage('/', $host)->getContent();
                    $cookiebar = strpos($content, 'class="contao-cookiebar');
                    $script = $this->scriptPosition($content);
                    $head = strpos($content, '</head>');

                    $this->assertRenderedOnce($content);

                    if ('head' === $scriptPosition)
                    {
                        $this->assertLessThan($head, $script, 'The script must be in the head'.$case);
                    }
                    else
                    {
                        $this->assertGreaterThan($head, $script, 'The script must be in the body'.$case);
                    }

                    if ('bodyAboveContent' === $position)
                    {
                        $this->assertMatchesRegularExpression('#<body[^>]*>\s*(<!--[^>]*-->\s*)?<[a-z]+[^>]+class="contao-cookiebar#', $content, 'The cookiebar must directly follow the body tag'.$case);
                        $this->assertLessThan(strpos($content, '<main'), $cookiebar, 'The cookiebar must precede the content'.$case);
                    }
                    else
                    {
                        $this->assertGreaterThan(strpos($content, '</main>'), $cookiebar, 'The cookiebar must follow the content'.$case);
                    }
                }
            }
        }
    }

    public function testAddsTheCspNonceToTheScripts(): void
    {
        $response = $this->requestPage('/');
        $csp = $response->getHeaders()['content-security-policy'][0] ?? '';

        $this->assertMatchesRegularExpression("/'nonce-([^']+)'/", $csp);
        preg_match("/'nonce-([^']+)'/", $csp, $matches);

        $content = $response->getContent();

        preg_match('#<script\b([^>]*src="[^"]*/bundles/contaocookiebar/cookiebar\.[^"]+\.js"[^>]*)>#', $content, $script);
        preg_match('#<script\b([^>]*)>(?:(?!</script>).)*new ContaoCookiebar#s', $content, $init);

        $this->assertStringContainsString('nonce="'.$matches[1].'"', $script[1] ?? '', 'The script tag must carry the nonce.');
        $this->assertStringContainsString('nonce="'.$matches[1].'"', $init[1] ?? '', 'The initialization must carry the nonce.');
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

    public function testSkipsUnroutableInfoPages(): void
    {
        self::managedEdition()->resetDatabase(new FixtureSet([
            __DIR__.'/Fixtures/base.yaml',
            __DIR__.'/Fixtures/cookiebar-unroutable-info-page.yaml',
        ]));

        $content = $this->requestPage('/', 'legacy.local')->getContent();

        $this->assertMatchesRegularExpression('#<a[^>]+href="[^"]*/privacy(\.html)?"#', $content);
        $this->assertStringNotContainsString('>Unroutable<', $content);
    }

    public function testTranslatesTheAcceptLabelInThePageLanguage(): void
    {
        self::managedEdition()->resetDatabase(new FixtureSet([
            __DIR__.'/Fixtures/base.yaml',
            __DIR__.'/Fixtures/cookiebar-below-content.yaml',
            __DIR__.'/Fixtures/page-german.yaml',
        ]));

        foreach ([[null, 'Accept and show'], ['de.local', 'Akzeptieren und anzeigen']] as [$host, $label])
        {
            $content = $this->requestPage('/', $host)->getContent();

            $this->assertStringContainsString($label, $content, 'The cookiebar configuration must carry the label in the page language.');
            $this->assertSame(1, preg_match('#<iframe[^>]+src="(/cookiebar/block/[a-z]{2}/\d+\?[^"]+)"#', $content, $matches), 'The iframe must point to the block page.');

            $url = html_entity_decode($matches[1], \ENT_QUOTES | \ENT_HTML5);
            $block = $this->requestWithReferer($url, self::managedEdition()->uri('/'));

            $this->assertSame(200, $block->getStatusCode(), $block->getContent(false));
            $this->assertMatchesRegularExpression('#<button[^>]*>'.preg_quote($label, '#').'</button>#', $block->getContent(), 'The block page must show the label in its language.');
        }
    }

    public function testRendersScriptTemplates(): void
    {
        $fixtures = [
            __DIR__.'/Fixtures/base.yaml',
            __DIR__.'/Fixtures/cookiebar-below-content.yaml',
            __DIR__.'/Fixtures/cookie-template.yaml',
        ];

        $legacy = str_starts_with(static::contaoConstraint(), '5.');

        if ($legacy)
        {
            $fixtures[] = __DIR__.'/Fixtures/cookie-template-legacy.yaml';
        }

        self::managedEdition()->resetDatabase(new FixtureSet($fixtures));

        $content = $this->requestPage('/')->getContent();

        $this->assertStringContainsString('window.cookiebarTemplate = ', $content, 'The script of the Twig template must be part of the cookiebar configuration.');

        if ($legacy)
        {
            $this->assertStringContainsString('window.cookiebarLegacyTemplate = ', $content, 'The script of the legacy template must be part of the cookiebar configuration.');
        }
    }

    public function testRendersScriptTemplatesWhenAListenerRequestsTheConfig(): void
    {
        self::managedEdition()->resetDatabase(new FixtureSet([
            __DIR__.'/Fixtures/base.yaml',
            __DIR__.'/Fixtures/cookiebar-below-content.yaml',
            __DIR__.'/Fixtures/cookie-template-reentrant.yaml',
        ]));

        $content = $this->requestPage('/')->getContent();

        $this->assertStringContainsString('window.cookiebarReentrantListener = ', $content, 'The parseFrontendTemplate listener must have run on the script template.');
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

    #[DataProvider('blockedIframes')]
    public function testRejectsInvalidBlockRedirects(string $iframe, string|null $url): void
    {
        self::managedEdition()->resetDatabase(new FixtureSet([
            __DIR__.'/Fixtures/base.yaml',
            __DIR__.'/Fixtures/cookiebar-below-content.yaml',
            __DIR__.'/Fixtures/content-map-iframe.yaml',
        ]));

        $database = self::managedEdition()->database();

        $database->connection()->update('tl_content', ['unfilteredHtml' => $iframe], ['id' => $database->fixtures()->value('content_map')]);

        $content = $this->requestPage('/')->getContent();

        $this->assertSame(1, preg_match('#<iframe[^>]+data-ccb-id="'.$database->fixtures()->value('cookie_map').'"\s+src="(/cookiebar/block/en/\d+\?[^"]*)"#', $content, $matches), $iframe.' must point to the block page.');

        $block = $this->requestWithReferer(html_entity_decode($matches[1], \ENT_QUOTES | \ENT_HTML5), self::managedEdition()->uri('/'));

        $this->assertSame(null === $url ? 400 : 200, $block->getStatusCode(), $iframe);

        if (null !== $url)
        {
            $this->assertSame(1, preg_match("#window\.location\.href = '([^']+)'#", $block->getContent(), $redirect), $iframe);
            $this->assertSame($url, json_decode('"'.preg_replace('/\\\\x([0-9A-F]{2})/', '\\\\u00$1', $redirect[1]).'"'), $iframe);
        }
    }

    public static function blockedIframes(): iterable
    {
        yield 'invalid characters' => ['<iframe src="https://maps.example.com/embed?q=<b>"></iframe>', null];
        yield 'JavaScript' => ['<iframe src="javascript:alert(1)"></iframe>', 'javascript%3Aalert(1)'];
        yield 'JavaScript with a port' => ['<iframe src="JavaScript:80/alert(1)"></iframe>', 'JavaScript%3A80/alert(1)'];
        yield 'entities' => ['<iframe src="https://maps.example.com/embed?a=1&amp;copy=2"></iframe>', 'https://maps.example.com/embed?a=1&copy=2'];
        yield 'uppercase attribute' => ['<iframe SRC="https://maps.example.com/embed"></iframe>', 'https://maps.example.com/embed'];
        yield 'slash before the attribute' => ['<iframe/src="https://maps.example.com/embed"></iframe>', 'https://maps.example.com/embed'];
        yield 'without a protocol' => ['<iframe src="//maps.example.com/embed"></iframe>', '//maps.example.com/embed'];
        yield 'relative URL' => ['<iframe src="/maps/embed"></iframe>', '/maps/embed'];
        yield 'without quotes' => ['<iframe src=https://maps.example.com/embed></iframe>', 'https://maps.example.com/embed'];
        yield 'spaces' => ['<iframe src = "https://maps.example.com/embed"></iframe>', 'https://maps.example.com/embed'];
        yield 'src in the title' => ['<iframe title="src=\'x\'" src="https://maps.example.com/embed"></iframe>', 'https://maps.example.com/embed'];
    }

    #[DataProvider('quotes')]
    public function testKeepsTheQuotesOfBlockedIframes(string $quote): void
    {
        self::managedEdition()->resetDatabase(new FixtureSet([
            __DIR__.'/Fixtures/base.yaml',
            __DIR__.'/Fixtures/cookiebar-below-content.yaml',
            __DIR__.'/Fixtures/content-map-iframe.yaml',
        ]));

        $database = self::managedEdition()->database();

        $iframe = '<iframe width='.$quote.'5'.$quote.' src='.$quote.'https://maps.example.com/embed'.$quote.'></iframe>';
        $database->connection()->update('tl_content', ['unfilteredHtml' => $iframe], ['id' => $database->fixtures()->value('content_map')]);

        $content = $this->requestPage('/')->getContent();

        $this->assertStringContainsString('<iframe data-ccb-id='.$quote.$database->fixtures()->value('cookie_map').$quote.' src='.$quote.'/cookiebar/block/en/', $content);
        $this->assertStringContainsString(' data-src='.$quote.'https://maps.example.com/embed'.$quote.' width='.$quote.'5'.$quote.'></iframe>', $content);
    }

    public static function quotes(): iterable
    {
        yield 'double' => ['"'];
        yield 'single' => ["'"];
        yield 'escaped double' => ['\\"'];
        yield 'escaped single' => ["\\'"];
    }

    #[DataProvider('iframeBoundaries')]
    public function testKeepsTheTagBoundariesOfIframes(string $html): void
    {
        self::managedEdition()->resetDatabase(new FixtureSet([
            __DIR__.'/Fixtures/base.yaml',
            __DIR__.'/Fixtures/cookiebar-below-content.yaml',
            __DIR__.'/Fixtures/content-map-iframe.yaml',
        ]));

        $database = self::managedEdition()->database();

        $database->connection()->update('tl_content', ['unfilteredHtml' => $html], ['id' => $database->fixtures()->value('content_map')]);

        $this->assertStringContainsString($html, $this->requestPage('/')->getContent());
    }

    public static function iframeBoundaries(): iterable
    {
        yield 'nested iframe' => ['<iframe><iframe a"b="></iframe><style>" src=y></iframe><img src=x onerror=alert(1)></style>'];
        yield 'src in the title' => ['<iframe title="a src="></iframe><p title=" onload=alert(1) ">x</p>'];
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

        $response = $this->sendLogRequest($query);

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

        $response = $this->sendLogRequest($query);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(0, (int) self::managedEdition()->database()->connection()->fetchOne('SELECT COUNT(*) FROM tl_cookie_log'));
    }

    public function testLogsTheConsentOnlyViaAjax(): void
    {
        $database = self::managedEdition()->database();
        $query = http_build_query(['configId' => $database->fixtures()->value('cookiebar_default'), 'referrer' => '/']);

        $this->assertSame(405, self::managedEdition()->send(HttpRequest::get('/cookiebar/log?'.$query))->getStatusCode());
        $this->assertSame(400, $this->sendLogRequest($query, [])->getStatusCode(), 'Contao must reject form requests without a token.');
        $this->assertSame(403, $this->sendLogRequest($query, ['Content-Type' => 'application/json'])->getStatusCode());
        $this->assertSame(0, (int) $database->connection()->fetchOne('SELECT COUNT(*) FROM tl_cookie_log'));

        $this->assertSame(200, $this->sendLogRequest($query)->getStatusCode());
        $this->assertSame(1, (int) $database->connection()->fetchOne('SELECT COUNT(*) FROM tl_cookie_log'));
    }

    public function testDeletesOnlyOptionalPublishedCookies(): void
    {
        $response = self::managedEdition()->send(
            HttpRequest::create('POST', '/cookiebar/delete')
                ->withHeaders(['Sec-Fetch-Site' => 'same-origin', 'X-Requested-With' => 'XMLHttpRequest', 'Content-Type' => 'application/x-www-form-urlencoded'])
                ->withBody(http_build_query(['tokens' => ['e2e_tracking', 'PHPSESSID', 'e2e_unpublished']])),
        );

        $this->assertSame(200, $response->getStatusCode(), $response->getContent(false));

        $deleted = array_map(
            static fn (string $cookie): string => strstr($cookie, '=', true),
            array_filter($response->getHeaders()['set-cookie'] ?? [], static fn (string $cookie): bool => str_contains($cookie, '=deleted')),
        );

        $this->assertSame(['e2e_tracking'], array_values(array_unique($deleted)));

        foreach ($response->getHeaders()['set-cookie'] as $cookie)
        {
            if (preg_match('/;\s*domain=([^;]+)/i', $cookie, $domain))
            {
                $this->assertDoesNotMatchRegularExpression('/:\d+$/', $domain[1], 'A cookie domain must not contain a port: '.$cookie);
            }
        }

        $nested = self::managedEdition()->send(
            HttpRequest::create('POST', '/cookiebar/delete')
                ->withHeaders(['Sec-Fetch-Site' => 'same-origin', 'X-Requested-With' => 'XMLHttpRequest', 'Content-Type' => 'application/x-www-form-urlencoded'])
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
                ->withHeaders(['Sec-Fetch-Site' => 'same-origin', 'X-Requested-With' => 'XMLHttpRequest', 'Content-Type' => 'application/x-www-form-urlencoded'])
                ->withBody(http_build_query(['tokens' => ['e2e_tracking', 'e2e_hidden_group']])),
        );

        $this->assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $this->assertStringContainsString('e2e_tracking=deleted', implode("\n", $response->getHeaders()['set-cookie'] ?? []));
        $this->assertStringNotContainsString('e2e_hidden_group', implode("\n", $response->getHeaders()['set-cookie'] ?? []));
    }

    public function testRejectsCrossSiteDeleteRequests(): void
    {
        $request = HttpRequest::create('POST', '/cookiebar/delete')
            ->withHeaders(['Content-Type' => 'application/x-www-form-urlencoded', 'Cookie' => 'e2e_tracking=1'])
            ->withBody(http_build_query(['tokens' => ['e2e_tracking']]))
        ;

        $this->assertDeleteRejected($request->withHeader('Sec-Fetch-Site', 'cross-site'));
        $this->assertDeleteRejected($request->withHeader('Origin', 'https://evil.example'));
    }

    public function testRejectsDeleteRequestsWithoutAnyOrigin(): void
    {
        foreach (['application/x-www-form-urlencoded', 'text/plain', 'application/json'] as $contentType)
        {
            $this->assertDeleteRejected(
                HttpRequest::create('POST', '/cookiebar/delete')
                    ->withHeaders(['Content-Type' => $contentType, 'Cookie' => 'e2e_tracking=1'])
                    ->withBody(http_build_query(['tokens' => ['e2e_tracking']])),
            );
        }
    }

    public function testDeletesCookiesViaPostOnly(): void
    {
        $this->assertDeleteRejected(
            HttpRequest::create('GET', '/cookiebar/delete')
                ->withHeaders(['Sec-Fetch-Site' => 'same-origin', 'X-Requested-With' => 'XMLHttpRequest', 'Content-Type' => 'application/x-www-form-urlencoded', 'Cookie' => 'e2e_tracking=1'])
                ->withBody(http_build_query(['tokens' => ['e2e_tracking']])),
        );
    }

    public function testWithdrawingTheConsentDeletesTheCookies(): void
    {
        $browser = self::managedEdition()->createBrowser();
        $page = $browser->page();

        $browser->visit('/');
        $page->waitForSelector('.contao-cookiebar.cc-active');
        $page->waitForResponse('**/cookiebar/log', ['action' => "document.querySelector('.contao-cookiebar [data-accept-all]').click()"]);
        $page->evaluate("() => { document.cookie = 'e2e_tracking=1; path=/'; document.cookie = 'e2e_other=1; path=/'; }");

        $this->assertStringContainsString('e2e_tracking=1', $page->evaluate('() => document.cookie'));

        $delete = $page->waitForResponse('**/cookiebar/delete', ['action' => <<<'JS'
            cookiebar.show();
            document.querySelectorAll('.contao-cookiebar input[name="cookie[]"]:not(:disabled)').forEach(input => { input.checked = false; });
            document.querySelector('.contao-cookiebar [data-save]').click();
            JS]);

        $this->assertSame(200, $delete->status());

        $cookies = $page->evaluate('() => document.cookie');

        $this->assertStringNotContainsString('e2e_tracking', $cookies, 'The cookie must be deleted.');
        $this->assertStringContainsString('e2e_other=1', $cookies, 'Other cookies must be kept.');
    }

    public function testEscapesTheVendorId(): void
    {
        self::managedEdition()->resetDatabase(new FixtureSet([
            __DIR__.'/Fixtures/base.yaml',
            __DIR__.'/Fixtures/cookiebar-below-content.yaml',
            __DIR__.'/Fixtures/cookie-vendor-id.yaml',
        ]));

        $browser = self::managedEdition()->createBrowser();
        $page = $browser->page();
        $page->addInitScript('window.codeInjected = false; window.injectCode = () => { window.codeInjected = true; };');

        $browser->visit('/');
        $page->waitForSelector('.contao-cookiebar.cc-active');
        $page->waitForResponse('**/cookiebar/log', ['action' => "document.querySelector('.contao-cookiebar [data-accept-all]').click()"]);

        $this->assertSame('1,injectCode`1`', $page->evaluate("() => window._paq.find(([name]) => name === 'setSiteId')[1]"));
        $this->assertFalse($page->evaluate('() => window.codeInjected'), 'The vendor ID must not run as code.');
    }

    public function testInsertsTheScriptsAtTheirPosition(): void
    {
        self::managedEdition()->resetDatabase(new FixtureSet([
            __DIR__.'/Fixtures/base.yaml',
            __DIR__.'/Fixtures/cookiebar-below-content.yaml',
            __DIR__.'/Fixtures/script-positions.yaml',
        ]));

        $browser = self::managedEdition()->createBrowser();
        $page = $browser->page();

        $browser->visit('/');
        $page->waitForSelector('.contao-cookiebar.cc-active');
        $page->waitForResponse('**/cookiebar/log', ['action' => "document.querySelector('.contao-cookiebar [data-accept-all]').click()"]);

        $positions = $page->evaluate(<<<'JS'
            () => Object.fromEntries(['cookie', 'config'].flatMap(source => ['below', 'above', 'head'].map(position => {
                const name = `${source}-${position}`;
                const script = [...document.scripts].find(element => element.textContent.includes(`'${name}'`));
                const content = document.querySelector('main');

                if (!script) {
                    return [name, 'missing'];
                }

                if (script.parentElement === document.head) {
                    return [name, 'head'];
                }

                if (script.parentElement !== document.body) {
                    return [name, 'nested'];
                }

                return [name, script.compareDocumentPosition(content) & Node.DOCUMENT_POSITION_FOLLOWING ? 'above' : 'below'];
            })))
            JS);

        $this->assertSame(
            [
                'cookie-below' => 'below',
                'cookie-above' => 'above',
                'cookie-head' => 'head',
                'config-below' => 'below',
                'config-above' => 'above',
                'config-head' => 'head',
            ],
            $positions,
        );

        $executed = $page->evaluate('() => window.cookiebarPositions ?? []');
        sort($executed);

        $this->assertSame(['config-above', 'config-below', 'config-head', 'cookie-above', 'cookie-below', 'cookie-head'], $executed, 'Every script must run.');
    }

    public function testAcceptingAllRunsTheScriptsAndLogsTheConsent(): void
    {
        $browser = self::managedEdition()->createBrowser();
        $page = $browser->page();
        $page->addInitScript("window.cspViolations = []; document.addEventListener('securitypolicyviolation', e => window.cspViolations.push(e.violatedDirective + ' ' + (e.blockedURI || 'inline')));");

        $browser->visit('/');
        $page->waitForSelector('.contao-cookiebar.cc-active');

        $this->assertNull($page->evaluate('() => window.cookiebarE2e ?? null'));

        $log = $page->waitForResponse('**/cookiebar/log', ['action' => "document.querySelector('.contao-cookiebar [data-accept-all]').click()"]);

        $this->assertSame(200, $log->status());
        $this->assertSame('confirmed', $page->evaluate('() => window.cookiebarE2e ?? null'), 'The confirmed script must run.');
        $this->assertSame([], $page->evaluate('() => window.cspViolations'), 'No script may violate the CSP.');

        $fixtures = self::managedEdition()->database()->fixtures();
        $storage = $page->evaluate('() => cookiebar.getStorage()');

        $this->assertContains((int) $fixtures->value('cookie_script'), $storage['cookies']);
        $this->assertSame(1, (int) self::managedEdition()->database()->connection()->fetchOne('SELECT COUNT(*) FROM tl_cookie_log'));

        $this->assertTrue($page->evaluate("() => document.querySelector('.contao-cookiebar').classList.contains('cc-saved')"), 'The cookiebar must be marked as saved.');
    }

    public function testFocusesTheCookiebarAndTrapsTheFocus(): void
    {
        $browser = self::managedEdition()->createBrowser();
        $page = $browser->page();

        $browser->visit('/');
        $page->waitForSelector('.contao-cookiebar.cc-active');

        $this->assertTrue($page->evaluate('() => document.activeElement === cookiebar.firstFocus'), 'The first element must be focused when the cookiebar opens.');
        $this->assertTrue($page->evaluate("() => cookiebar.firstFocus.classList.contains('cc-hide-focus')"), 'The initial focus must not be visualized.');

        $page->keyboard()->press('Shift+Tab');

        $this->assertTrue($page->evaluate('() => document.activeElement === cookiebar.lastFocus'), 'Shift+Tab on the first element must focus the last one.');
        $this->assertFalse($page->evaluate("() => cookiebar.firstFocus.classList.contains('cc-hide-focus')"), 'The focus must be visualized after the first Tab.');

        $page->keyboard()->press('Tab');

        $this->assertTrue($page->evaluate('() => document.activeElement === cookiebar.firstFocus'), 'Tab on the last element must focus the first one.');

        $page->keyboard()->press('Tab');

        $this->assertTrue($page->evaluate("() => document.querySelector('.contao-cookiebar').contains(document.activeElement) && document.activeElement !== cookiebar.firstFocus"), 'Tab must move on inside the cookiebar.');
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

    /**
     * @param array<string, string> $headers
     */
    private function sendLogRequest(string $body, array $headers = ['X-Requested-With' => 'XMLHttpRequest']): ResponseInterface
    {
        return self::managedEdition()->send(
            HttpRequest::create('POST', '/cookiebar/log')
                ->withHeaders(['Content-Type' => 'application/x-www-form-urlencoded', ...$headers])
                ->withBody($body),
        );
    }

    private function assertDeleteRejected(HttpRequest $request): void
    {
        $response = self::managedEdition()->send($request);

        $this->assertGreaterThanOrEqual(400, $response->getStatusCode());
        $this->assertLessThan(500, $response->getStatusCode());
        $this->assertStringNotContainsString('e2e_tracking=', implode("\n", $response->getHeaders(false)['set-cookie'] ?? []), 'No cookie may be deleted.');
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
