<?php

declare(strict_types=1);

/*
 * This file is part of Oveleon Contao Cookiebar.
 *
 * @package     contao-cookiebar
 * @license     AGPL-3.0
 * @author      Daniele Sciannimanica <https://github.com/doishub>
 * @author      Sebastian Zoglowek    <https://github.com/zoglo>
 * @copyright   Oveleon               <https://www.oveleon.de/>
 */

namespace Oveleon\ContaoCookiebar;


use Contao\Config;
use Contao\CoreBundle\Exception\BadRequestException;
use Contao\DataContainer;
use Contao\Environment;
use Contao\FrontendTemplate;
use Contao\PageModel;
use Contao\StringUtil;
use Contao\System;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use FOS\HttpCache\ResponseTagger;
use Oveleon\ContaoCookiebar\Exception\NoCookiebarSpecifiedException;
use Oveleon\ContaoCookiebar\Model\CookiebarModel;
use Oveleon\ContaoCookiebar\Model\CookieGroupModel;
use Oveleon\ContaoCookiebar\Model\CookieLogModel;
use Oveleon\ContaoCookiebar\Model\CookieModel;
use Oveleon\ContaoCookiebar\Model\GlobalConfigModel;
use Oveleon\ContaoCookiebar\Utils\TwigRenderTrait;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * ToDo: Rewrite this as a service in the future...
 *
 * @internal
 */
class Cookiebar
{
    use TwigRenderTrait;

    // ASCII characters that can appear in the browser's location.pathname.
    private const string LOG_PATH_PATTERN = '#\A/[A-Za-z0-9._~!$&\'()*+,;=:@%/\[\]|-]*\z#';

    /**
     * Config key
     */
    const string GLOBAL_CONFIG_KEY = 'ccb_global_config';

    /**
     * Config cache
     */
    static private array $configCache = [];

    /**
     * Create and return config object
     */
    public static function getConfig(int $configId, int $pageId, PageModel|null $objMeta = null): CookiebarModel|null
    {
        $cacheKey = $configId . ':' . $pageId;

        if (isset(static::$configCache[$cacheKey]))
        {
            return static::$configCache[$cacheKey];
        }

        if (null === $objCookiebar = CookiebarModel::findById($configId))
        {
            throw new NoCookiebarSpecifiedException('No cookiebar specified');
        }

        if (null === $objCookieGroups = CookieGroupModel::findPublishedByPid($objCookiebar->id))
        {
            return null;
        }

        $objConfig = $objCookiebar->current();
        $arrGroups = [];

        static::$configCache[$cacheKey] = $objConfig;

        // Overwrite metadata
        if (null !== $objMeta)
        {
            $objConfig->description       = $objMeta->cookiebarDescription;
            $objConfig->infoDescription   = $objMeta->cookiebarInfoDescription;
            $objConfig->infoUrls          = $objMeta->cookiebarInfoUrls;
            $objConfig->excludePages      = $objMeta->cookiebarExcludePages;
            $objConfig->buttonColorScheme = $objMeta->cookiebarButtonColorScheme;
            $objConfig->template          = $objMeta->cookiebarTemplate;
            $objConfig->alignment         = $objMeta->cookiebarAlignment;
            $objConfig->blocking          = $objMeta->cookiebarBlocking;
            $objConfig->hideOnInit        = $objMeta->cookiebarHideOnInit;
        }

        DataContainer::loadDataContainer('tl_cookie');

        while ($objCookieGroups->next())
        {
            $objGroup = $objCookieGroups->current();
            $arrCookies = [];

            $objCookies = CookieModel::findPublishedByPid($objCookieGroups->id);

            if (null !== $objCookies)
            {
                while ($objCookies->next())
                {
                    if (
                        ($objCookies->token === 'csrf_contao_csrf_token' && Environment::get('ssl')) ||
                        ($objCookies->token === 'csrf_https-contao_csrf_token' && !Environment::get('ssl'))
                    )
                    {
                        continue;
                    }

                    // Adding the global configuration with checking whether this may be used
                    $strTypePalette = $GLOBALS['TL_DCA']['tl_cookie']['palettes'][$objCookies->type] ?? false;

                    if ($objCookies->globalConfig && $strTypePalette && str_contains((string) $strTypePalette, 'globalConfig'))
                    {
                        $intConfigKey = $objCookies->globalConfig;
                        $arrConfigs   = Config::has(self::GLOBAL_CONFIG_KEY) ? Config::get(self::GLOBAL_CONFIG_KEY) : null;

                        if (null === $arrConfigs || !array_key_exists($intConfigKey, $arrConfigs))
                        {
                            /** @var GlobalConfigModel $objConfigModel */
                            $objConfigModel = GlobalConfigModel::findById($intConfigKey);

                            if (null !== $objConfigModel)
                            {
                                $objGlobalConfig = new GlobalConfig($objConfigModel);
                                $objGlobalConfig->addCookie( $objCookies->current() );

                                $arrConfigs[ $intConfigKey ] = $objGlobalConfig;

                                Config::set(self::GLOBAL_CONFIG_KEY, $arrConfigs);
                            }
                        }
                        else
                        {
                            /** @var GlobalConfig $objGlobalConfig */
                            $objGlobalConfig = $arrConfigs[ $intConfigKey ];
                            $objGlobalConfig->addCookie( $objCookies->current() );

                            $arrConfigs[ $intConfigKey ] = $objGlobalConfig;

                            Config::set(self::GLOBAL_CONFIG_KEY, $arrConfigs);
                        }
                    }

                    $arrCookies[] = new Cookie($objCookies->current());
                }
            }

            $objGroup->hasCookies = count($arrCookies);
            $objGroup->isLocked = $objGroup->identifier === 'lock';
            $objGroup->cookies = $arrCookies;

            $arrGroups[] = $objGroup;
        }

        $objConfig->groups = $arrGroups;
        $objConfig->pageId = $pageId;
        $objConfig->configs = null;

        // Add global configuration
        if (Config::has(self::GLOBAL_CONFIG_KEY))
        {
            $objConfig->configs = Config::get(self::GLOBAL_CONFIG_KEY);
        }

        return $objConfig;
    }

    public static function resetConfigCache(): void
    {
        static::$configCache = [];
    }

    /**
     * Return config by page
     */
    public static function getConfigByPage(int|PageModel $varPage): CookiebarModel|null
    {
        $objPage = !($varPage instanceof PageModel) ? PageModel::findById($varPage) : $varPage;

        if (!$objPage->activateCookiebar)
        {
            return null;
        }

        return static::getConfig((int) $objPage->cookiebarConfig, $objPage->id, !!$objPage->overwriteCookiebarMeta ? $objPage : null);
    }

    /**
     * Returns all configurations ([id => title])
     */
    public static function getConfigurationList(): array
    {
        $objCookiebars = CookiebarModel::findAll();
        $arrCookiebars = [];

        if (null !== $objCookiebars)
        {
            foreach ($objCookiebars as $objCookiebar)
            {
                $arrCookiebars[$objCookiebar->id] = $objCookiebar->title;
            }
        }

        return $arrCookiebars;
    }

    /**
     * Return all iFrame-Types
     */
    public static function getIframeTypes(): array|null
    {
        return System::getContainer()->getParameter('contao_cookiebar.iframe_types');
    }

    /**
     * Parse Cookiebar template
     */
    public static function parseCookiebarTemplate(CookiebarModel $objConfig, string|null $strLanguage = null): string
    {
        System::loadLanguageFile('tl_cookiebar', $strLanguage);

        $objTemplate = new FrontendTemplate($objConfig->template);

        $cssID = StringUtil::deserialize($objConfig->cssID, true) + [null, null];
        $objTemplate->cssID = $cssID[0];
        $objTemplate->class = $cssID[1] ? $objConfig->alignment . ' ' . trim((string) $cssID[1]) : $objConfig->alignment;

        if ($objConfig->blocking)
        {
            $objTemplate->class .= ' cc-blocked';
        }

        $objTemplate->description = $objConfig->description;
        $objTemplate->buttonColorScheme = $objConfig->buttonColorScheme;
        $objTemplate->infoDescription = $objConfig->infoDescription;
        $objTemplate->groups = $objConfig->groups;

        // Collect info links
        $objTemplate->infoUrls = self::getInfoUrls($objConfig);

        /**
         * @deprecated Deprecated since Cookiebar 2.3, to be removed in Cookiebar 3.0
         *             use the event instead.
         */
        // HOOK: parseCookiebarTemplate
        if (isset($GLOBALS['TL_HOOKS']['parseCookiebarTemplate']) && \is_array($GLOBALS['TL_HOOKS']['parseCookiebarTemplate']))
        {
            foreach ($GLOBALS['TL_HOOKS']['parseCookiebarTemplate'] as $callback)
            {
                trigger_deprecation('oveleon/contao-cookiebar', '2.3', 'Using the parseCookiebarTemplate Hook is deprecated, use the event instead.');
                System::importStatic($callback[0])->{$callback[1]}($objTemplate, $objConfig);
            }
        }

        // Transform the data - BC layer due to the parseCookiebarTemplate-Hook
        $data = $objTemplate->getData();

        $container = System::getContainer();

        // Tag the response
        if ($container->has('fos_http_cache.http.symfony_response_tagger'))
        {
            /** @var ResponseTagger $responseTagger */
            $responseTagger = $container->get('fos_http_cache.http.symfony_response_tagger');
            $responseTagger->addTags(['oveleon.cookiebar.' . $objConfig->id]);
        }

        return self::renderTwigTemplate($objConfig->template ?: 'cookiebar/default', $data);
    }

    /**
     * Collect cookie scripts
     */
    public static function validateCookies(CookiebarModel $objConfig): array
    {
        $arrResponse = [];

        foreach ($objConfig->groups as $group)
        {
            foreach ($group->cookies as $cookie)
            {
                if ($cookie->isLocked)
                {
                    continue;
                }

                $arrCookie = [
                    'id'        => $cookie->id,
                    'type'      => $cookie->type,
                    'checked'   => !!$cookie->checked,
                    'token'     => static::parseToken($cookie->token),
                    'resources' => $cookie->resources,
                    'priority'  => $cookie->priority ?? 0,
                    'scripts'   => $cookie->scripts
                ];

                if ($cookie->type === 'iframe')
                {
                    $arrCookie['iframeType'] = $cookie->iframeType;
                }

                $arrResponse[ $cookie->id ] = $arrCookie;
            }
        }

        return $arrResponse;
    }

    /**
     * Collect global config scripts
     */
    public static function validateGlobalConfigs(CookiebarModel $objConfig): array
    {
        $arrResponse = [];

        if (null === $objConfig->configs)
        {
            return $arrResponse;
        }

        foreach ($objConfig->configs as $config)
        {
            $resources = $config->resources;

            self::parseGlobalResources($resources);

            $arrConfig = [
                'id'        => $config->id,
                'type'      => $config->type,
                'cookies'   => array_combine(array_keys($config->arrCookies), array_keys($config->arrCookies)),
                'resources' => $resources,
                'scripts'   => $config->scripts
            ];

            $arrResponse[ $config->id ] = $arrConfig;
        }

        return $arrResponse;
    }

    /**
     * Parse token string and return their as array
     */
    public static function parseToken(array|string $varToken): array|null
    {
        if (is_array($varToken))
        {
            return $varToken;
        }

        if ($varToken === '')
        {
            return null;
        }

        return str_contains($varToken, ',') ? explode(",", $varToken) : [$varToken];
    }

    /**
     * Delete cookie by their tokens
     */
    public static function deleteCookieByToken(array|string $varToken, string|null $host = null, Response|null $response = null): void
    {
        $varToken = static::parseToken($varToken);

        if (null === $varToken)
        {
            return;
        }

        $varToken = array_intersect(array_map('trim', array_filter($varToken, 'is_string')), static::getDeletableTokens());

        if (null === $response)
        {
            trigger_deprecation('oveleon/contao-cookiebar', '2.4', 'Calling %s() without a response is deprecated, pass the host and the response.', __METHOD__);
        }

        $arrDomains = static::getDomainCollection($host ?? (string) parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));

        foreach ($varToken as $token)
        {
            static::clearCookie((string) $token, null, $response);

            foreach ($arrDomains as $domain)
            {
                static::clearCookie((string) $token, $domain, $response);
            }
        }
    }

    private static function clearCookie(string $token, string|null $domain, Response|null $response): void
    {
        if (null !== $response)
        {
            $response->headers->clearCookie($token, '/', $domain);

            return;
        }

        setcookie($token, '', ['expires' => time() - 3600, 'path' => '/', 'domain' => $domain ?? '']);
    }

    /**
     * @return list<string>
     */
    private static function getDeletableTokens(): array
    {
        /** @var Connection $db */
        $db = System::getContainer()->get('database_connection');

        $tokens = [];

        foreach ($db->fetchFirstColumn("SELECT c.token FROM tl_cookie c INNER JOIN tl_cookie_group g ON g.id = c.pid WHERE c.published = 1 AND g.published = 1 AND c.token != '' AND COALESCE(g.identifier, '') != 'lock'") as $token)
        {
            foreach (explode(',', (string) $token) as $name)
            {
                $tokens[] = trim($name);
            }
        }

        return array_values(array_unique($tokens));
    }

    /**
     * Create and save new log entry
     *
     * @throws \Exception
     */
    public static function log(int $configId, mixed $url = null, string|null $ip = null, array|null $data = null): void
    {
        $path = $url ?? explode('?', Environment::get('requestUri'), 2)[0];

        if (!\is_string($path) || \strlen($path) > 255 || 1 !== preg_match(self::LOG_PATH_PATTERN, $path))
        {
            throw new BadRequestException("The URL passed is not valid");
        }

        $strIp = $ip ?? Environment::get('ip');

        if (System::getContainer()->getParameter('contao_cookiebar.anonymize_ip'))
        {
            $strIp = IpUtils::anonymize($strIp);
        }

        // Check if the cookie bar exists (#128)
        if (!$cookieBar = CookiebarModel::findById($configId))
        {
            throw new \InvalidArgumentException("Cookie bar configuration could not be found, the log entry was skipped");
        }

        $objLog = new CookieLogModel();
        $objLog->cid = $configId;
        $objLog->version = $cookieBar->version;
        $objLog->domain = Environment::get('url');
        $objLog->url = $path;
        $objLog->ip = $strIp;
        $objLog->tstamp = time();

        if (null !== $data)
        {
            $data = array_map('intval', array_filter($data, static fn ($cookieId): bool => \is_int($cookieId) || (\is_string($cookieId) && ctype_digit($cookieId))));

            /** @var Connection $db */
            $db = System::getContainer()->get('database_connection');
            $result = $db->fetchAllAssociative("SELECT c.id, c.title, c.token FROM tl_cookie c INNER JOIN tl_cookie_group g ON g.id = c.pid WHERE g.pid = ? AND g.published = 1 AND c.published = 1 AND c.id IN (?)", [$configId, $data], [ParameterType::INTEGER, ArrayParameterType::INTEGER]);
            $objLog->config = serialize($result);
        }

        $objLog->save();
    }

    /**
     * @return array<string, string>
     */
    private static function getInfoUrls(CookiebarModel $objConfig): array
    {
        $arrLinks = [];
        $urlGenerator = System::getContainer()->get('contao.routing.content_url_generator');

        foreach (StringUtil::deserialize($objConfig->infoUrls, true) as $id)
        {
            $objPage = PageModel::findById($id);

            if (null === $objPage)
            {
                continue;
            }

            try
            {
                $arrLinks[$objPage->title] = $urlGenerator->generate($objPage, [], UrlGeneratorInterface::ABSOLUTE_URL);
            }
            catch (ExceptionInterface)
            {
            }
        }

        return $arrLinks;
    }

    private static function parseGlobalResources(array|null &$resources): void
    {
        if (null === $resources)
        {
            return;
        }

        $insertTagParser = System::getContainer()->get('contao.insert_tag.parser');

        foreach ($resources as &$resource)
        {
            if (isset($resource['src']))
            {
                $resource['src'] = $insertTagParser->replaceInline($resource['src']);
            }
        }
    }

    /**
     * Return a collection of possible domains
     */
    private static function getDomainCollection(string $domain): array
    {
        $arrCollection = [$domain, '.' . $domain];

        if (preg_match("/[^\.\/]+\.[^\.\/]+$/", $domain, $matches))
        {
            // Add domain without subdomains
            $arrCollection[] = $matches[0];

            // Add domain without subdomains and starting dot
            $arrCollection[] = '.' . $matches[0];
        }

        return array_unique($arrCollection);
    }
}
