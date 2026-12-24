<?php

declare(strict_types=1);

namespace Oveleon\ContaoCookiebar\Tests\E2e;

use Contao\E2eTesting\Browser\BrowserSession;
use Contao\InstallationRecipe\Fixture\FixtureSet;
use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Network\RouteInterface;
use Playwright\Page\PageInterface;

abstract class AbstractConsentTestCase extends AbstractCookiebarTestCase
{
    private const YOUTUBE_URL = 'https://www.youtube.com/embed/dQw4w9WgXcQ';

    /**
     * @var list<string>
     */
    private array $externalRequests = [];

    private BrowserSession $browser;

    private PageInterface $page;

    protected function setUp(): void
    {
        parent::setUp();

        self::managedEdition()->resetDatabase(new FixtureSet([
            __DIR__.'/Fixtures/base.yaml',
            __DIR__.'/Fixtures/cookiebar-below-content.yaml',
            __DIR__.'/Fixtures/cookie-types.yaml',
        ]));

        self::managedEdition()->database()->connection()->update('tl_page', ['enableCsp' => 0], ['type' => 'root']);
    }

    #[DataProvider('cookieTypes')]
    public function testLoadsTheCookieTypeOnlyWithConsent(string $name, string|null $url, string|null $variable): void
    {
        $this->publishCookie('cookie_type_'.$name);

        if (\in_array($name, ['vimeo', 'googlemaps', 'openstreetmap'], true))
        {
            self::managedEdition()->database()->connection()->update('tl_content', ['invisible' => 0], ['id' => $this->fixtureId('content_type_'.$name)]);
        }

        $this->openPage();
        $this->assertBlocked($variable, 'before the decision');

        $this->clickButton('data-deny-all');
        $this->assertBlocked($variable, 'after denying');

        $this->visit();
        $this->assertBlocked($variable, 'on the next page after denying');

        $this->clickButton('data-accept-all');
        $this->assertLoaded($url, $variable, 'after accepting');

        $this->visit();
        $this->assertLoaded($url, $variable, 'on the next page after accepting');

        $this->setCookies(['e2e_'.$name, 'e2e_other']);
        $this->withdraw(['cookie_type_'.$name]);
        $this->assertSame(['e2e_other'], $this->cookieNames(), 'Only the cookie of the type must be deleted.');

        $this->withdrawAll();
        $this->visit();
        $this->assertBlocked($variable, 'on the next page after withdrawing');
    }

    public static function cookieTypes(): iterable
    {
        yield 'script' => ['script', 'https://script.invalid/script.js', 'typeScript'];
        yield 'template' => ['template', null, 'cookiebarTemplate'];
        yield 'Google Analytics' => ['google_analytics', 'https://www.googletagmanager.com/gtag/js?id=G-E2E', 'dataLayer'];
        yield 'Google consent mode' => ['google_consent_mode', 'https://www.googletagmanager.com/gtag/js?id=G-E2E', 'dataLayer'];
        yield 'Facebook pixel' => ['facebook_pixel', 'https://connect.facebook.net/en_US/fbevents.js', 'fbq'];
        yield 'Matomo' => ['matomo', 'https://matomo.invalid/matomo.js', '_paq'];
        yield 'Matomo tag manager' => ['matomo_tag_manager', 'https://matomo.invalid/js/container_e2e.js', '_mtm'];
        yield 'Vimeo' => ['vimeo', 'https://player.vimeo.com/video/1234', null];
        yield 'Google Maps' => ['googlemaps', 'https://www.google.com/maps/embed?pb=e2e', null];
        yield 'OpenStreetMap' => ['openstreetmap', 'https://www.openstreetmap.org/export/embed.html', null];
    }

    public function testEnablesTheEtrackerCookiesOnlyWithConsent(): void
    {
        $this->publishCookie('cookie_type_etracker');
        $this->openPage();

        $this->assertSame('true', $this->page->evaluate("() => document.getElementById('_etLoader')?.dataset.blockCookies"), 'The script must block its cookies.');
        $this->assertNull($this->page->evaluate('() => window.etrackerDomain ?? null'));

        $this->clickButton('data-deny-all');
        $this->visit();
        $this->assertNull($this->page->evaluate('() => window.etrackerDomain ?? null'), 'The cookies must stay blocked after denying.');

        $host = parse_url(self::managedEdition()->uri('/'), \PHP_URL_HOST);

        $this->clickButton('data-accept-all');
        $this->assertStringStartsWith($host, (string) $this->page->evaluate('() => window.etrackerDomain ?? null'), 'The cookies must be enabled after accepting.');

        $this->visit();
        $this->assertStringStartsWith($host, (string) $this->page->evaluate('() => window.etrackerDomain ?? null'), 'The cookies must be enabled on the next page.');

        $this->setCookies(['e2e_etracker', 'e2e_other']);
        $this->withdraw(['cookie_type_etracker']);
        $this->assertSame(['e2e_other'], $this->cookieNames());

        $this->visit();
        $this->assertNull($this->page->evaluate('() => window.etrackerDomain ?? null'), 'The cookies must be blocked again after withdrawing.');
    }

    public function testRunsUnconfirmedScriptsOnlyWithoutConsent(): void
    {
        $this->publishCookie('cookie_type_unconfirmed');
        $this->openPage();

        $this->assertTrue($this->page->evaluate('() => window.typeUnconfirmed ?? false'));
        $this->assertSame(['https://unconfirmed.invalid/script.js'], $this->externalRequests);

        $this->clickButton('data-accept-all');
        $this->visit();

        $this->assertFalse($this->page->evaluate('() => window.typeUnconfirmed ?? false'));
        $this->assertNotContains('https://unconfirmed.invalid/script.js', $this->externalRequests);
    }

    public function testLoadsGlobalConfigsInTheirMode(): void
    {
        foreach (['config_confirmed' => 'cookie_script', 'config_unconfirmed' => 'cookie_type_script', 'config_always' => 'cookie_type_unconfirmed'] as $config => $cookie)
        {
            $this->publishCookie($cookie);
            self::managedEdition()->database()->connection()->update('tl_cookie', ['globalConfig' => $this->fixtureId($config)], ['id' => $this->fixtureId($cookie)]);
        }

        $this->openPage();
        $this->assertSame(['configUnconfirmed', 'configAlways'], $this->loadedConfigs());

        $this->clickButton('data-accept-all');
        $this->visit();
        $this->assertSame(['configConfirmed', 'configAlways'], $this->loadedConfigs());

        $this->withdrawAll();
        $this->visit();
        $this->assertSame(['configUnconfirmed', 'configAlways'], $this->loadedConfigs());
    }

    public function testGrantsTheGoogleConsentOnlyWithConsent(): void
    {
        $this->publishCookie('cookie_type_google_consent_mode');
        self::managedEdition()->database()->connection()->update(
            'tl_cookie',
            ['globalConfig' => $this->fixtureId('config_tag_manager'), 'vendorId' => ''],
            ['id' => $this->fixtureId('cookie_type_google_consent_mode')],
        );

        $this->openPage();

        $consent = $this->googleConsent();
        $this->assertSame(['default'], array_column($consent, 0));
        $this->assertSame(['denied'], array_values(array_unique(array_diff_key($consent[0][1], ['wait_for_update' => true]))));

        $this->clickButton('data-deny-all');
        $this->visit();
        $this->assertSame(['default'], array_column($this->googleConsent(), 0), 'Denying must not grant anything.');

        $this->clickButton('data-accept-all');
        $this->assertSame(['update', ['analytics_storage' => 'granted']], $this->googleConsent()[1] ?? null);

        $this->visit();
        $this->assertSame(['update', ['analytics_storage' => 'granted']], $this->googleConsent()[1] ?? null);

        $this->withdrawAll();
        $this->visit();
        $this->assertSame(['default'], array_column($this->googleConsent(), 0), 'Withdrawing must not grant anything.');
    }

    public function testAppliesTheConsentPerCookie(): void
    {
        $this->publishCookie('cookie_type_script');
        $this->publishCookie('cookie_type_matomo');
        $this->openPage();

        $this->save(['cookie_type_matomo']);
        $this->visit();

        $this->assertSame(['https://matomo.invalid/matomo.js'], $this->externalRequests);
        $this->assertFalse($this->page->evaluate("() => 'typeScript' in window"));
        $this->assertSame([$this->fixtureId('cookie_type_matomo')], $this->page->evaluate('() => cookiebar.getStorage().cookies'));
    }

    public function testDeletesOnlyTheWithdrawnCookies(): void
    {
        $this->publishCookie('cookie_multiple_tokens');
        self::managedEdition()->database()->connection()->update('tl_cookie', ['token' => 'e2e_essential'], ['id' => $this->fixtureId('cookie_session')]);

        $this->openPage();
        $this->clickButton('data-accept-all');

        $this->setCookies(['e2e_first', 'e2e_second', 'e2e_tracking', 'e2e_essential']);
        $this->withdraw(['cookie_multiple_tokens']);
        $this->assertSame(['e2e_essential', 'e2e_tracking'], $this->cookieNames());

        $this->withdraw(['cookie_script']);
        $this->assertSame(['e2e_essential'], $this->cookieNames(), 'Essential cookies must be kept.');
    }

    public function testUnblockingAnElementConfirmsOnlyItsCookie(): void
    {
        $this->openPage();
        $this->clickButton('data-deny-all');

        $this->page->frameLocator('iframe[data-ccb-id]')->locator('button')->click();
        $this->waitForExternalRequest(self::YOUTUBE_URL);

        $this->assertSame([$this->fixtureId('cookie_youtube')], $this->page->evaluate('() => cookiebar.getStorage().cookies'));

        $this->visit();
        $this->waitForExternalRequest(self::YOUTUBE_URL);
        $this->assertNull($this->page->evaluate('() => window.cookiebarE2e ?? null'), 'Other cookies must stay blocked.');
    }

    public function testLogsNoConsentFromAnotherSite(): void
    {
        $this->openPage();

        $connection = self::managedEdition()->database()->connection();
        $url = self::managedEdition()->uri('/cookiebar/log').'?configId='.$this->fixtureId('cookiebar_default').'&referrer=/&cookies[]='.$this->fixtureId('cookie_script');

        $this->page->route('http://other-site.invalid/', static function (RouteInterface $route): void
        {
            $route->fulfill([
                'status' => 200,
                'contentType' => 'text/html',
                'body' => '<!DOCTYPE html>',
            ]);
        });

        $this->assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM tl_cookie_log'));

        $this->page->goto('http://other-site.invalid/');
        $this->assertSame('http://other-site.invalid', $this->page->evaluate('() => location.origin'));

        $response = $this->page->waitForResponse('**/cookiebar/log?**', ['action' => 'new Image().src = '.json_encode($url)]);
        $this->assertSame(405, $response->status());
        $this->assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM tl_cookie_log'), 'Another site must not create log entries.');
    }

    #[DataProvider('iframeAttributes')]
    public function testRunsNoScriptFromTheIframeUrl(string $attributes): void
    {
        $this->publishCookie('cookie_type_googlemaps');

        self::managedEdition()->database()->connection()->update('tl_content', [
            'unfilteredHtml' => '<iframe '.$attributes.'></iframe><iframe src="https://www.google.com/maps/embed?pb=e2e"></iframe>',
            'invisible' => 0,
        ], ['id' => $this->fixtureId('content_type_googlemaps')]);

        $this->openPage();
        $this->clickButton('data-accept-all');
        $this->visit();
        $this->waitForExternalRequest('https://www.google.com/maps/embed?pb=e2e');

        $this->assertNull($this->page->evaluate('() => window.injectedOrigin ?? null'), 'The URL must not run as code.');
    }

    public static function iframeAttributes(): iterable
    {
        yield 'src' => ['src="javascript:void(parent.injectedOrigin=parent.location.origin)"'];
        yield 'data-src' => ['data-src="javascript:void(parent.injectedOrigin=parent.location.origin)" src="https://www.google.com/maps/embed?pb=e2e"'];
    }

    #[DataProvider('vendorFields')]
    public function testRunsNoScriptFromTheVendorFields(string $table, string $record, string $type, string $field): void
    {
        $value = "'+(window.vendorInjected=1)+'";

        self::managedEdition()->database()->connection()->update($table, [
            'type' => $type,
            $field => 'vendorUrl' === $field ? "https://matomo.invalid/$value/" : $value,
        ], ['id' => $this->fixtureId($record)]);

        $cookie = 'tl_cookie' === $table ? $record : 'cookie_script';
        $this->publishCookie($cookie);

        if ('tl_cookie_config' === $table)
        {
            self::managedEdition()->database()->connection()->update('tl_cookie', ['globalConfig' => $this->fixtureId($record)], ['id' => $this->fixtureId($cookie)]);
        }

        $this->openPage();
        $this->clickButton('data-accept-all');

        $this->assertTrue($this->page->evaluate("() => [...document.scripts].some(script => script.textContent.includes('vendorInjected'))"), 'The script must be added.');
        $this->assertFalse($this->page->evaluate("() => 'vendorInjected' in window"), 'The value must not run as code.');
    }

    public static function vendorFields(): iterable
    {
        yield 'Google Analytics' => ['tl_cookie', 'cookie_type_google_analytics', 'googleAnalytics', 'vendorId'];
        yield 'Google consent mode' => ['tl_cookie', 'cookie_type_google_consent_mode', 'googleConsentMode', 'vendorId'];
        yield 'Facebook pixel' => ['tl_cookie', 'cookie_type_facebook_pixel', 'facebookPixel', 'vendorId'];
        yield 'Matomo' => ['tl_cookie', 'cookie_type_matomo', 'matomo', 'vendorId'];
        yield 'Matomo URL' => ['tl_cookie', 'cookie_type_matomo', 'matomo', 'vendorUrl'];
        yield 'Matomo tag manager' => ['tl_cookie', 'cookie_type_matomo_tag_manager', 'matomoTagManager', 'vendorId'];
        yield 'Matomo tag manager URL' => ['tl_cookie', 'cookie_type_matomo_tag_manager', 'matomoTagManager', 'vendorUrl'];
        yield 'Google Tag Manager' => ['tl_cookie_config', 'config_tag_manager', 'tagManager', 'vendorId'];
    }

    private function openPage(): void
    {
        $this->browser = self::managedEdition()->createBrowser();
        $this->page = $this->browser->page();

        // Never reach the real services
        $this->page->route('**/*', function (RouteInterface $route): void
        {
            $url = $route->request()->url();

            if (str_starts_with($url, self::managedEdition()->uri('/')))
            {
                $route->continue();

                return;
            }

            $this->externalRequests[] = $url;

            $route->fulfill([
                'status' => 200,
                'contentType' => 'text/javascript',
                'body' => str_contains($url, 'etracker.com') ? 'window._etracker = { enableCookies: domain => { window.etrackerDomain = domain; } };' : '',
            ]);
        });

        $this->visit();
        $this->page->waitForSelector('.contao-cookiebar.cc-active');
    }

    private function visit(): void
    {
        $this->externalRequests = [];
        $this->browser->visit('/');
        $this->page->waitForLoadState('networkidle');
    }

    private function clickButton(string $attribute): void
    {
        $this->page->waitForResponse('**/cookiebar/log', ['action' => "cookiebar.show(); document.querySelector('.contao-cookiebar [$attribute]').click();"]);
        $this->page->waitForLoadState('networkidle');
    }

    /**
     * @param list<string> $cookies
     */
    private function save(array $cookies): void
    {
        $ids = json_encode(array_map($this->fixtureId(...), $cookies));

        $this->page->waitForResponse('**/cookiebar/log', ['action' => $this->saveScript("$ids.includes(Number(input.value))")]);
    }

    /**
     * @param list<string> $cookies
     */
    private function withdraw(array $cookies): void
    {
        $ids = json_encode(array_map($this->fixtureId(...), $cookies));
        $response = $this->page->waitForResponse('**/cookiebar/delete', ['action' => $this->saveScript("input.checked && !$ids.includes(Number(input.value))")]);

        $this->assertSame(200, $response->status());
    }

    private function withdrawAll(): void
    {
        $this->clickButton('data-deny-all');
    }

    private function saveScript(string $checked): string
    {
        return <<<JS
            cookiebar.show();
            document.querySelectorAll('.contao-cookiebar input[name="cookie[]"]:not(:disabled)').forEach(input => { input.checked = $checked; });
            document.querySelector('.contao-cookiebar [data-save]').click();
            JS;
    }

    private function assertBlocked(string|null $variable, string $when): void
    {
        $this->assertSame([], $this->externalRequests, "Nothing may be loaded $when.");

        if (null !== $variable)
        {
            $this->assertFalse($this->page->evaluate("() => '$variable' in window"), "The script must not run $when.");
        }
    }

    private function assertLoaded(string|null $url, string|null $variable, string $when): void
    {
        if (null !== $url)
        {
            $this->waitForExternalRequest($url, $when);
        }

        if (null !== $variable)
        {
            $this->assertTrue($this->page->evaluate("() => '$variable' in window"), "The script must run $when.");
        }
    }

    private function waitForExternalRequest(string $url, string $when = ''): void
    {
        for ($i = 0; $i < 50 && !\in_array($url, $this->externalRequests, true); ++$i)
        {
            $this->page->evaluate('() => new Promise(resolve => setTimeout(resolve, 100))');
        }

        $this->assertContains($url, $this->externalRequests, trim("The resource must be loaded $when").'.');
    }

    /**
     * @return list<string>
     */
    private function loadedConfigs(): array
    {
        $loaded = $this->page->evaluate("() => ['configConfirmed', 'configUnconfirmed', 'configAlways'].filter(name => name in window)");

        foreach (['configConfirmed' => 'confirmed', 'configUnconfirmed' => 'unconfirmed', 'configAlways' => 'always'] as $name => $mode)
        {
            $this->assertSame(\in_array($name, $loaded, true), \in_array("https://config-$mode.invalid/config.js", $this->externalRequests, true), "The resource and the script of the $mode config must behave the same.");
        }

        return $loaded;
    }

    /**
     * @return list<array{string, array<string, mixed>}>
     */
    private function googleConsent(): array
    {
        return $this->page->evaluate("() => window.dataLayer.filter(entry => entry[0] === 'consent').map(entry => [entry[1], entry[2]])");
    }

    /**
     * @param list<string> $names
     */
    private function setCookies(array $names): void
    {
        $this->page->evaluate('names => { names.forEach(name => { document.cookie = `${name}=1; path=/`; }); }', $names);
        $this->assertEqualsCanonicalizing($names, $this->cookieNames());
    }

    /**
     * @return list<string>
     */
    private function cookieNames(): array
    {
        return $this->page->evaluate("() => document.cookie.split('; ').filter(Boolean).map(cookie => cookie.split('=')[0]).filter(name => !name.startsWith('csrf_')).sort()");
    }

    private function publishCookie(string $name): void
    {
        self::managedEdition()->database()->connection()->update('tl_cookie', ['published' => 1], ['id' => $this->fixtureId($name)]);
    }

    private function fixtureId(string $name): int
    {
        return (int) self::managedEdition()->database()->fixtures()->value($name);
    }
}
