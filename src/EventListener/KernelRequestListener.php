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

namespace Oveleon\ContaoCookiebar\EventListener;

use Contao\ContentModel;
use Contao\ContentProxy;
use Contao\CoreBundle\Routing\ScopeMatcher;
use Contao\CoreBundle\Security\Authentication\Token\TokenChecker;
use Contao\CoreBundle\String\HtmlAttributes;
use Contao\Model;
use Contao\ModuleModel;
use Contao\ModuleProxy;
use Contao\PageModel;
use Contao\StringUtil;
use Oveleon\ContaoCookiebar\Cookiebar;
use Oveleon\ContaoCookiebar\Model\CookiebarModel;
use Symfony\Component\Asset\Packages;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

class KernelRequestListener
{
    private PageModel|null $objRootPage = null;
    private PageModel|null $objPage = null;
    private CookiebarModel|null $cookiebarModel = null;
    private array|null $types = null;
    private array $cookies = [];
    private bool $cookiebarAdded = false;
    private string|null $bodyAboveContent = null;

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly TokenChecker        $tokenChecker,
        private readonly ScopeMatcher        $scopeMatcher,
        private readonly Packages            $packages,
        private readonly int                 $lifetime,
        private readonly bool                $consentLog,
        private readonly string              $storageKey,
        private readonly bool                $considerDnt,
        private readonly bool                $disableFocusTrap,
        private readonly UriSigner           $uriSigner,
        private readonly Environment         $twig,
    ){}

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if ($event->isMainRequest())
        {
            $this->resetState();
        }

        // Also handles CookieBar not being activated within rootPage
        if (
            $this->objRootPage instanceof PageModel ||
            !$this->scopeMatcher->isFrontendRequest($request) ||
            !$request->attributes->has('pageModel')
        ) {
            return;
        }

        $pageModel = $request->attributes->get('pageModel');

        if ($pageModel instanceof PageModel)
        {
            $rootPageObject = PageModel::findByPk($pageModel->rootId);

            if ($rootPageObject instanceof PageModel)
            {
                $this->objRootPage = $rootPageObject;
                $this->objPage = $pageModel;

                $this->prepareCookieBar();
            }
        }
    }

    private function resetState(): void
    {
        $this->objRootPage = null;
        $this->objPage = null;
        $this->cookiebarModel = null;
        $this->types = null;
        $this->cookies = [];
        $this->cookiebarAdded = false;
        $this->bodyAboveContent = null;

        Cookiebar::resetConfigCache();
    }

    private function prepareCookieBar(): void
    {
        if (!$this->objRootPage instanceof PageModel || !$this->objPage instanceof PageModel)
        {
            return;
        }

        $this->cookiebarModel = Cookiebar::getConfigByPage($this->objRootPage);

        if (!$this->cookiebarModel instanceof CookiebarModel)
        {
            $this->cookiebarModel = null;
            return;
        }

        $this->types = Cookiebar::getIframeTypes();
        $this->cookies = Cookiebar::validateCookies($this->cookiebarModel);
    }

    public function onGeneratePage(): void
    {
        $this->addCookiebar();
    }

    public function onLayoutEvent(): void
    {
        $this->addCookiebar();
    }

    private function addCookiebar(): void
    {
        if (
            $this->cookiebarAdded ||
            !$this->cookiebarModel instanceof CookiebarModel ||
            !$this->objRootPage instanceof PageModel ||
            !$this->objPage instanceof PageModel
        ) {
            return;
        }

        $this->cookiebarAdded = true;

        $html = Cookiebar::parseCookiebarTemplate($this->cookiebarModel, $this->objRootPage->language);

        $html .= $this->twig->render('@Contao/ccb/scripts.html.twig', [
            'script_url' => $this->packages->getUrl('cookiebar.js', 'contao_cookiebar'),
            'script_in_head' => 'body' !== $this->cookiebarModel->scriptPosition,
            'config' => $this->getScriptConfig(),
        ]);

        if ('bodyAboveContent' === $this->cookiebarModel->position)
        {
            $this->bodyAboveContent = $html;

            return;
        }

        $GLOBALS['TL_BODY'][] = $html;
    }

    private function getScriptConfig(): array
    {
        return [
            'configId' => (int) $this->cookiebarModel->id,
            'pageId' => (int) $this->cookiebarModel->pageId,
            'hideOnInit' => $this->cookiebarModel->hideOnInit ? 1 : 0,
            'blocking' => $this->cookiebarModel->blocking ? 1 : 0,
            'focusTrap' => $this->disableFocusTrap ? 0 : 1,
            'version' => (int) $this->cookiebarModel->version,
            'lifetime' => $this->lifetime,
            'consentLog' => $this->consentLog ? 1 : 0,
            'token' => $this->storageKey,
            'doNotTrack' => $this->considerDnt ? 1 : 0,
            'currentPageId' => (int) $this->objPage->id,
            'excludedPageIds' => StringUtil::deserialize($this->cookiebarModel->excludePages),
            'cookies' => $this->cookies,
            'configs' => Cookiebar::validateGlobalConfigs($this->cookiebarModel),
            'disableTracking' => $this->tokenChecker->hasBackendUser() && $this->cookiebarModel->disableTrackingWhileLoggedIn ? 1 : 0,
            'texts' => [
                'acceptAndDisplay' => $this->translator->trans('tl_cookiebar.acceptAndDisplayLabel', [], 'contao_tl_cookiebar'),
            ],
        ];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();

        // Ajax-Request also could render HTML-Output. So it could be that it is detected as PageTemplate.
        // So normally Ajax-Request does not have pageModel as attribute. Therefore, check the parameter
        if (
            !$this->cookiebarModel instanceof CookiebarModel ||
            !$this->objPage instanceof PageModel ||
            !$this->scopeMatcher->isFrontendRequest($request) ||
            !$request->attributes->has('pageModel')
        )
        {
            return;
        }

        $response = $event->getResponse();
        $content = $response->getContent();

        if (null !== $this->bodyAboveContent && true === $this->isPageTemplate($event))
        {
            $content = preg_replace('/<body[^>]*>/', "$0\n" . addcslashes($this->bodyAboveContent, '\\$') . "\n", $content, 1);
            $response->setContent($content);
        }

        if ($request->attributes->has('contentModel'))
        {
            $contentModel = $request->attributes->get('contentModel');

            if (!$contentModel instanceof ContentModel)
            {
                $contentModel = ContentModel::findByPk($contentModel);
            }

            // renew $content because using insertTags in modules it could be that contentModel and moduleModel is set
            $content = $this->parseTemplates($contentModel, $content);
            $response->setContent($content);
        }

        if ($request->attributes->has('moduleModel'))
        {
            $moduleModel = $request->attributes->get('moduleModel');

            if (!$moduleModel instanceof ModuleModel)
            {
                $moduleModel = ModuleModel::findByPk($moduleModel);
            }

            // renew $content because using insertTags in modules it could be that contentModel and moduleModel is set
            $content = $this->parseTemplates($moduleModel, $content);
            $response->setContent($content);
        }
    }

    /**
     * Same approach as Contao\CoreBundle\EventListener\PreviewToolbarListener
     */
    private function isPageTemplate(ResponseEvent $event): bool
    {
        $request = $event->getRequest();
        $response = $event->getResponse();

        if (
            !$this->scopeMatcher->isFrontendMainRequest($event) ||
            $request->isXmlHttpRequest() ||
            (!$response->isSuccessful() && !$response->isClientError()) ||
            (!$response->isSuccessful() && $request->attributes->get('pageModel')?->type === 'regular') // symfony 404 page and missing auto_item redirect
        ) {
            return false;
        }

        if (
            'html' !== $request->getRequestFormat() ||
            ($response->headers->has('Content-Type') && !str_contains((string) $response->headers->get('Content-Type'), 'text/html')) ||
            false !== stripos((string) $response->headers->get('Content-Disposition'), 'attachment;')
        ) {
            return false;
        }

        if (false === strripos($response->getContent(), '</body>'))
        {
            return false;
        }

        return true;
    }

    private function parseTemplates(Model $model, string $buffer): string
    {
        if (
            !$this->cookiebarModel instanceof CookiebarModel ||
            !$this->objPage instanceof PageModel ||
            !is_array($this->types)
        ) {
            return $buffer;
        }

        $template = $model->typePrefix . $model->type;

        if ($model->customTpl && ('' !== $model->customTpl))
        {
            $template = $model->customTpl;
        }

        foreach ($this->types as $strType => $arrTemplates)
        {
            if (!in_array($template, $arrTemplates))
            {
                continue;
            }

            foreach ($this->cookies as $cookie)
            {
                if (!isset($cookie['iframeType']) || $cookie['iframeType'] !== $strType)
                {
                    continue;
                }

                $strBlockUrl = '/cookiebar/block/' . $this->objPage->language . '/' . $cookie['id'] . '?';

                // Check if the element is delivered with a preview image
                if (str_contains($buffer, 'id="splashImage'))
                {
                    // Regex: Modify href attribute for splash images
                    $atagRegex = "/id=\"splashImage_([^>]*)href=\"([^>]*)\"/is";

                    // Get current href attribute
                    preg_match($atagRegex, $buffer, $matches);

                    // Overwrite href attribute
                    $buffer = preg_replace($atagRegex, 'id="splashImage_$1href="' . htmlspecialchars($this->signBlockUrl($strBlockUrl, html_entity_decode($matches[2], ENT_QUOTES | ENT_HTML5))) . '"', $buffer);
                    $buffer = str_replace('iframe.src', 'iframe.setAttribute("data-ccb-id", "' . $cookie['id'] . '"); iframe.src', $buffer);
                }
                else
                {
                    $buffer = $this->blockIframes($buffer, $strBlockUrl, (int) $cookie['id']);
                }
            }

            break;
        }

        return $buffer;
    }

    private function blockIframes(string $buffer, string $blockUrl, int $cookieId): string
    {
        // Regex: Modify src attribute for iframes
        return preg_replace_callback(
            '/<iframe(?=[\s\/])((?:=\s*+(?:\\\\?"[^"]*"|\\\\?\'[^\']*\')|[^>])*+)>/i',
            function (array $matches) use ($blockUrl, $cookieId): string
            {
                $quote = preg_match('/=\s*(\\\\?["\'])/', $matches[1], $quotes) ? $quotes[1] : '"';

                // Get current src attribute
                $attributes = new HtmlAttributes('\\' === $quote[0] ? stripslashes($matches[1]) : $matches[1]);

                // check if nested content ist still parsed
                // e.g. when using youtubeElement as insertTag in htmlElement and htmlElement is also defined as iframeType
                // 16 = youtubeElement
                // <div id="youtubeInsert">{{insert_content::16}}</div>
                if (!isset($attributes['src']) || isset($attributes['data-ccb-id']) || str_contains($matches[1], '</'))
                {
                    return $matches[0];
                }

                $blocked = (new HtmlAttributes())
                    ->set('data-ccb-id', $cookieId)
                    ->set('src', $this->signBlockUrl($blockUrl, $attributes['src']))
                    ->set('data-src', $attributes['src'])
                    ->mergeWith($attributes->unset('src')->unset('data-src'))
                ;

                return '<iframe' . str_replace('"', $quote, (string) $blocked) . '>';
            },
            $buffer,
        ) ?? $buffer;
    }

    private function signBlockUrl(string $blockUrl, string $src): string
    {
        return $this->uriSigner->sign($blockUrl . 'redirect=' . urlencode($src));
    }

    /**
     * Parses legacy templates
     *
     * @deprecated Deprecated since Contao 5.3, to be removed in Contao 6;
     * *           use Twig templates instead
     */
    public function onParseLegacyTemplates(Model $model, string $buffer, mixed $context): string
    {
        // if !$module instanceof ModuleProxy || ContentProxy then it´s currently not a Fragment
        if (
            $context instanceof ModuleProxy ||
            $context instanceof ContentProxy ||
            !$this->cookiebarModel instanceof CookiebarModel ||
            !$this->objPage instanceof PageModel
        ) {
            return $buffer;
        }

        return $this->parseTemplates($model, $buffer);
    }
}
