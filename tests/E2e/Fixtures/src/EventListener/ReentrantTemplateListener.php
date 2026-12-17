<?php

declare(strict_types=1);

namespace App\EventListener;

use Contao\CoreBundle\DependencyInjection\Attribute\AsHook;
use Contao\PageModel;
use Oveleon\ContaoCookiebar\Cookiebar;
use Symfony\Component\HttpFoundation\RequestStack;

#[AsHook('parseFrontendTemplate')]
class ReentrantTemplateListener
{
    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    public function __invoke(string $buffer, string $template): string
    {
        if ('analytics_e2e_reentrant' !== $template)
        {
            return $buffer;
        }

        $page = $this->requestStack->getCurrentRequest()?->attributes->get('pageModel');

        if (!$page instanceof PageModel)
        {
            return $buffer;
        }

        Cookiebar::getConfigByPage((int) $page->rootId);

        return str_replace('ReentrantTemplate', 'ReentrantListener', $buffer);
    }
}
