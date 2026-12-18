<?php

declare(strict_types=1);

namespace Oveleon\ContaoCookiebar\Tests\E2e;

use Contao\E2eTesting\ManagedEdition\AbstractManagedEditionTestCase;
use Contao\E2eTesting\ManagedEdition\ManagedEditionConfig;
use Contao\InstallationRecipe\Composer\ComposerConfig;
use Contao\InstallationRecipe\File\FileMapping;
use Contao\InstallationRecipe\Recipe\InstallationRecipe;

abstract class AbstractCookiebarTestCase extends AbstractManagedEditionTestCase
{
    private const PACKAGE_NAME = 'contao-graveyard/contao-cookiebar';

    private const PACKAGE_VERSION = '2.x-dev';

    abstract protected static function contaoConstraint(): string;

    protected static function createApplicationConfig(): ManagedEditionConfig
    {
        $bundleRoot = \dirname(__DIR__, 2);

        $composer = ComposerConfig::managedEdition(static::contaoConstraint())
            ->withOverrides([
                'require' => [self::PACKAGE_NAME => self::PACKAGE_VERSION],
                'autoload' => ['psr-4' => ['App\\' => 'src/']],
                'repositories' => [[
                    'type' => 'path',
                    'url' => $bundleRoot,
                    'options' => ['symlink' => true, 'versions' => [self::PACKAGE_NAME => self::PACKAGE_VERSION]],
                ]],
            ])
        ;

        $recipe = InstallationRecipe::create($composer)
            ->withConfigFile(__DIR__.'/Fixtures/config.yaml')
            ->withFixtureFile(__DIR__.'/Fixtures/base.yaml')
            ->withFixtureFile(__DIR__.'/Fixtures/cookiebar-below-content.yaml')
            ->withFileMapping(new FileMapping(__DIR__.'/Fixtures/templates/analytics_e2e.html.twig', 'templates/analytics_e2e.html.twig'))
            ->withFileMapping(new FileMapping(__DIR__.'/Fixtures/templates/analytics_e2e_legacy.html5', 'templates/analytics_e2e_legacy.html5'))
            ->withFileMapping(new FileMapping(__DIR__.'/Fixtures/templates/analytics_e2e_reentrant.html.twig', 'templates/analytics_e2e_reentrant.html.twig'))
            ->withFileMapping(new FileMapping(__DIR__.'/Fixtures/src/EventListener/ReentrantTemplateListener.php', 'src/EventListener/ReentrantTemplateListener.php'))
        ;

        return ManagedEditionConfig::create($recipe, $bundleRoot);
    }
}
