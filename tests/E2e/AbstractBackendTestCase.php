<?php

declare(strict_types=1);

namespace Oveleon\ContaoCookiebar\Tests\E2e;

use Contao\E2eTesting\Browser\BackendBrowser;
use Contao\E2eTesting\Http\HttpRequest;
use Contao\InstallationRecipe\Fixture\FixtureSet;

abstract class AbstractBackendTestCase extends AbstractCookiebarTestCase
{
    public function testListsTheCookiesInTheBackend(): void
    {
        $backend = self::managedEdition()->createBackendBrowser();
        $backend->loginOrReuseSessionAs('k.jones', 'backend');

        $backend->visit('/contao?do=cookiebar&table=tl_cookie&id='.self::managedEdition()->database()->fixtures()->value('group_analytics'));

        $list = $backend->page()->locator('#main');

        $this->assertMatchesRegularExpression('~E2E script <span style="color:#999;padding-left:3px">\[[^\]]+\]</span>~', $list->innerHTML());
        $this->assertStringContainsString('Unpublished <img src=x onerror=alert(3)>', $list->innerText());
        $this->assertSame(0, $list->locator('img[src="x"]')->count(), 'The title must not be rendered as HTML.');
    }

    public function testNeutralizesFormulasInTheConsentLogExport(): void
    {
        self::managedEdition()->resetDatabase(new FixtureSet([
            __DIR__.'/Fixtures/base.yaml',
            __DIR__.'/Fixtures/cookiebar-below-content.yaml',
            __DIR__.'/Fixtures/consent-log.yaml',
        ]));

        $backend = self::managedEdition()->createBackendBrowser();
        $backend->loginOrReuseSessionAs('k.jones', 'backend');

        $backend->visit('/contao?do=cookiebar&table=tl_cookie_log');

        $page = $backend->page();

        $this->assertStringContainsString('=HYPERLINK("https://example.com")', $page->locator('#main')->innerText());

        $export = $page->request()->get(self::managedEdition()->uri($page->locator('a[href*="key=export"]')->first()->getAttribute('href')));

        $this->assertSame(200, $export->status());

        $csv = $export->text();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertDoesNotMatchRegularExpression('/(^|;)"?=HYPERLINK/m', $csv);
        $this->assertStringContainsString("/a\\\"\";'=2+2;b", $csv);
        $this->assertStringContainsString("/a,\"\"'=3+3,b", $csv);
    }

    public function testNeutralizesFormulasAfterACommaInTheLoggedUrl(): void
    {
        $edition = self::managedEdition();
        $configId = $edition->database()->fixtures()->value('cookiebar_default');

        $response = $edition->send(
            HttpRequest::create('POST', '/cookiebar/log')
                ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Content-Type' => 'application/x-www-form-urlencoded'])
                ->withBody(http_build_query(['configId' => $configId, 'referrer' => '/a,=1+1,b'])),
        );

        $this->assertSame(200, $response->getStatusCode(), $response->getContent(false));

        $backend = $edition->createBackendBrowser();
        $backend->loginOrReuseSessionAs('k.jones', 'backend');
        $backend->visit('/contao?do=cookiebar&table=tl_cookie_log');

        $page = $backend->page();
        $csv = $page->request()->get($edition->uri($page->locator('a[href*="key=export"]')->first()->getAttribute('href')))->text();

        $this->assertStringContainsString('/a,', $csv, 'The logged URL must be exported.');
        $this->assertNotContains('=1+1', str_getcsv($csv, ',', '"', ''), 'The formula must not end up in its own cell.');
    }

    public function testExportsTheConsentLogWithQuotesInTheDateFormat(): void
    {
        self::managedEdition()->resetDatabase(new FixtureSet([
            __DIR__.'/Fixtures/base.yaml',
            __DIR__.'/Fixtures/cookiebar-below-content.yaml',
            __DIR__.'/Fixtures/consent-log.yaml',
        ]));

        $backend = self::managedEdition()->createBackendBrowser();
        $backend->loginOrReuseSessionAs('k.jones', 'backend');

        $page = $backend->page();

        $backend->visit('/contao?do=settings');
        $dateFormat = $page->locator('[name="dateFormat"]')->inputValue();

        try
        {
            $backend->submitForm('Save', ['adminEmail' => 'k.jones@example.com', 'dateFormat' => "Y'"]);
            $backend->visit('/contao?do=settings');

            $this->assertSame("Y'", $page->locator('[name="dateFormat"]')->inputValue(), 'The date format must be saved.');

            $backend->visit('/contao?do=cookiebar&table=tl_cookie_log');
            $export = $page->request()->get(self::managedEdition()->uri($page->locator('a[href*="key=export"]')->first()->getAttribute('href')));

            $this->assertSame(200, $export->status());
            $this->assertStringContainsString("2025'", $export->text());
        }
        finally
        {
            $backend->visit('/contao?do=settings');
            $backend->submitForm('Save', ['dateFormat' => $dateFormat]);
        }
    }

    public function testMigratesTemplatesBeforeTheSchemaUpdate(): void
    {
        $database = self::managedEdition()->database();
        $connection = $database->connection();
        $configId = $database->fixtures()->value('cookiebar_default');

        $connection->executeStatement('ALTER TABLE tl_page DROP COLUMN overwriteCookiebarMeta, DROP COLUMN cookiebarTemplate');
        $connection->update('tl_cookiebar', ['template' => 'cookiebar_simple'], ['id' => $configId]);

        try
        {
            self::managedEdition()->runConsole(['contao:migrate', '--no-backup']);
        }
        finally
        {
            self::managedEdition()->runConsole(['contao:migrate', '--schema-only', '--no-backup']);
        }

        $this->assertSame('cookiebar/default/simple', $connection->fetchOne('SELECT template FROM tl_cookiebar WHERE id = ?', [$configId]));
    }

    public function testManagesTheCookiebarInTheBackend(): void
    {
        $backend = self::managedEdition()->createBackendBrowser();
        $backend->loginOrReuseSessionAs('k.jones', 'backend');

        $page = $backend->page();
        $connection = self::managedEdition()->database()->connection();

        $backend->clickLink('Cookiebar');

        $this->assertStringContainsString('Default', $page->locator('#main')->innerText());

        $backend->submitNew();
        $backend->submitForm('Save and close', ['title' => 'Second']);

        $configId = (int) $connection->fetchOne("SELECT id FROM tl_cookiebar WHERE title = 'Second'");
        $essentialGroupId = (int) $connection->fetchOne("SELECT id FROM tl_cookie_group WHERE pid = ? AND identifier = 'lock'", [$configId]);

        $this->assertGreaterThan(0, $configId, 'The configuration must be saved.');
        $this->assertGreaterThan(0, $essentialGroupId, 'The essential group must be created with the configuration.');
        $this->assertSame(3, (int) $connection->fetchOne("SELECT COUNT(*) FROM tl_cookie WHERE pid = ? AND identifier = 'lock'", [$essentialGroupId]), 'The essential cookies must be created with the configuration.');

        $backend->waitForNavigation(static fn () => $page->locator('a.children[href*="id='.$configId.'"]:visible')->first()->click());

        $this->assertSame(0, $page->locator('a[href*="act=delete"]')->count(), 'The essential group must not be deletable.');

        $backend->submitNew();
        $backend->waitForNavigation(static fn () => $page->locator('button:has(img[src*="pasteafter"]):visible')->first()->click());
        $backend->submitForm('Save and close', ['title' => 'Marketing']);

        $groupId = (int) $connection->fetchOne("SELECT id FROM tl_cookie_group WHERE pid = ? AND title = 'Marketing'", [$configId]);

        $this->assertGreaterThan(0, $groupId, 'The group must be saved.');

        $backend->waitForNavigation(static fn () => $page->locator('a.children[href*="id='.$groupId.'"]:visible')->first()->click());
        $backend->submitNew();
        $backend->waitForNavigation(static fn () => $page->locator('button:has(img[src*="pasteafter"]):visible')->first()->click());


        $this->assertRendersEveryType($backend);

        $this->selectType($backend, 'matomo');
        $backend->submitForm('Save and close', [
            'title' => 'Matomo',
            'token' => '_pk_id, _pk_ses',
            'vendorId' => '7',
            'vendorUrl' => 'https://matomo.example.com/',
        ]);

        $cookie = $connection->fetchAssociative("SELECT * FROM tl_cookie WHERE pid = ? AND title = 'Matomo'", [$groupId]);

        $this->assertIsArray($cookie, 'The cookie must be saved.');
        $this->assertSame('matomo', $cookie['type']);
        $this->assertSame('_pk_id,_pk_ses', $cookie['token'], 'The token must be saved without spaces.');
        $this->assertSame('7', $cookie['vendorId']);
        $this->assertStringContainsString('Matomo', $page->locator('#main')->innerText());

        $backend->visit('/contao?do=cookiebar&table=tl_cookie_config');
        $backend->submitNew();
        $page->locator('[name="title"]')->fill('Global');

        $this->assertRendersEveryType($backend);
        $this->selectType($backend, 'googleConsentMode');

        $backend->submitForm('Save and close');

        $this->assertSame(1, (int) $connection->fetchOne("SELECT COUNT(*) FROM tl_cookie_config WHERE title = 'Global' AND type = 'googleConsentMode'"), 'The global configuration must be saved.');
        $this->assertStringContainsString('Global', $page->locator('#main')->innerText());
    }

    public function testKeepsLockedRecordsWhenDeletingMultiple(): void
    {
        $database = self::managedEdition()->database();
        $connection = $database->connection();
        $essentialGroupId = (int) $database->fixtures()->value('group_essential');

        $connection->insert('tl_cookie', [
            'pid' => $essentialGroupId,
            'sorting' => 256,
            'tstamp' => 1765000000,
            'title' => 'Removable',
            'type' => 'default',
            'token' => 'e2e_removable',
            'published' => 1,
        ]);

        $backend = self::managedEdition()->createBackendBrowser();
        $backend->loginOrReuseSessionAs('k.jones', 'backend');

        $this->deleteAllRecords($backend, '/contao?do=cookiebar&table=tl_cookie&id='.$essentialGroupId);

        $this->assertSame(['Session'], $connection->fetchFirstColumn('SELECT title FROM tl_cookie WHERE pid = ?', [$essentialGroupId]), 'Only the locked cookie must be kept.');

        $this->deleteAllRecords($backend, '/contao?do=cookiebar&table=tl_cookie_group&id='.$database->fixtures()->value('cookiebar_default'));

        $this->assertSame(['Essential'], $connection->fetchFirstColumn('SELECT title FROM tl_cookie_group'), 'Only the locked group must be kept.');
    }

    private function deleteAllRecords(BackendBrowser $backend, string $path): void
    {
        $page = $backend->page();

        $backend->visit($path.'&act=select');

        foreach ($page->locator('input[name="IDS[]"]')->all() as $checkbox) {
            $checkbox->check();
        }

        $page->evaluate('() => { window.confirm = () => true; }');
        $backend->waitForNavigation(static fn () => $page->locator('button[name="delete"]')->click());
    }

    private function assertRendersEveryType(BackendBrowser $backend): void
    {
        $page = $backend->page();
        $types = $page->locator('select[name="type"] option')->evaluateAll('(options) => options.map((option) => option.value)');

        $this->assertGreaterThan(1, \count($types));

        foreach ($types as $type) {
            $this->selectType($backend, $type);

            $this->assertSame(0, $page->locator('.tl_error:visible')->count(), \sprintf('The "%s" palette must render without errors.', $type));
        }
    }

    private function selectType(BackendBrowser $backend, string $type): void
    {
        $page = $backend->page();
        $select = $page->locator('select[name="type"]');

        if ($type === $select->inputValue()) {
            return;
        }

        $select->evaluate('(select) => select.dataset.stale = 1');
        $select->selectOption($type);
        $page->waitForFunction('(type) => document.querySelector(\'select[name="type"]:not([data-stale])\')?.value === type', $type);
    }
}
