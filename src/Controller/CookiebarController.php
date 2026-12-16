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

namespace Oveleon\ContaoCookiebar\Controller;

use Contao\CoreBundle\Exception\PageNotFoundException;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\FrontendTemplate;
use Contao\StringUtil;
use Contao\Validator;
use Oveleon\ContaoCookiebar\Cookiebar;
use Oveleon\ContaoCookiebar\Model\CookieModel;
use Oveleon\ContaoCookiebar\Utils\TwigRenderTrait;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/cookiebar', defaults: ['_scope' => 'frontend'])]
readonly class CookiebarController
{
    use TwigRenderTrait;

    public function __construct(
        private ContaoFramework $framework,
        private TranslatorInterface $translator,
        private bool $consentLog,
        private UriSigner $uriSigner,
    ){}

    /**
     * Block content
     */
    #[Route('/block/{locale}/{id}', name: 'cookiebar_block')]
    public function block(Request $request, string $locale, int $id): Response
    {
        $this->framework->initialize();

        $objCookie = CookieModel::findById($id);

        if (null === $objCookie || null === $request->headers->get('referer'))
        {
            throw new PageNotFoundException();
        }

        if (!$this->uriSigner->check($request->getPathInfo() . '?' . $request->getQueryString()))
        {
            return new Response('The URL signature is invalid.', Response::HTTP_FORBIDDEN);
        }

        if (!Validator::isLocale($locale))
        {
            return new Response('The URL must contain a valid locale.', Response::HTTP_BAD_REQUEST);
        }

        $strUrl = StringUtil::stripInsertTags((string) $request->query->get('redirect'));

        if (!Validator::isUrl($strUrl))
        {
            return new Response('The redirect destination must be a valid URL.', Response::HTTP_BAD_REQUEST);
        }

        return new Response($this->renderTwigTemplate($objCookie->blockTemplate ?: 'ccb/element_blocker', [
            'locale' => $locale,
            'cookie' => $objCookie,
            // Protect against XSS attacks
            'redirect' => StringUtil::specialchars($strUrl),
            'redirectUrl' => $strUrl,
        ]));
    }

    /**
     * Execute various functions
     */
    #[Route('/{module}', name: 'cookiebar_prepare', defaults: ['_token_check' => false], requirements: ['module' => 'delete|log'])]
    public function execute(Request $request, $module): JsonResponse
    {
        $this->framework->initialize();

        switch($module)
        {
            // Delete cookies by their tokens
            case 'delete':
                if (!$this->isSameOrigin($request))
                {
                    return new JsonResponse(['error' => 1, 'message' => 'Cross-origin request'], Response::HTTP_FORBIDDEN);
                }

                // The `delete` route is now called via POST, so the query string must be split.
                $queryString = urldecode($request->getContent());
                parse_str($queryString, $parameters);

                if ($error = $this->errorMissingParameter($parameters, ['tokens']))
                {
                    return $error;
                }

                $response = new JsonResponse(['type' => $module, 'status' => 'OK']);

                Cookiebar::deleteCookieByToken($parameters['tokens'], $request->getHost(), $response);

                return $response;

            // Add new log entry
            case 'log':
                if (!$this->consentLog)
                {
                    throw new PageNotFoundException();
                }

                if ($error = $this->errorMissingParameter($request, ['configId']))
                {
                    return $error;
                }

                Cookiebar::log((int) $request->query->get('configId'), $request->query->get('referrer'), null, $request->query->all('cookies') ?: null);
                break;
        }

        return new JsonResponse(['type' => $module, 'status' => 'OK']);
    }

    private function isSameOrigin(Request $request): bool
    {
        if (null !== ($site = $request->headers->get('Sec-Fetch-Site')))
        {
            return 'same-origin' === $site;
        }

        $origin = $request->headers->get('Origin');

        return null === $origin || $origin === $request->getSchemeAndHttpHost();
    }

    /**
     * Return error
     */
    private function error(string $msg): JsonResponse
    {
        return new JsonResponse(['error' => 1, 'message' => $msg]);
    }

    /**
     * Return error if the given parameters are not set
     */
    private function errorMissingParameter($request, array $arrParameter): JsonResponse|null
    {
        foreach ($arrParameter as $parameter)
        {
            if (is_array($request))
            {
                if (!isset($request[$parameter]))
                {
                    return $this->error('Missing parameter: ' . $parameter);
                }
            }
            elseif (!$request->query->get($parameter))
            {
                return $this->error('Missing parameter: ' . $parameter);
            }
        }

        return null;
    }
}
