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

namespace Oveleon\ContaoCookiebar\EventListener\DataContainer;

use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Symfony\Component\HttpFoundation\RequestStack;

class CookieGroupCallbackListener
{
    use CookiebarTrait;

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly Connection   $connection
    ){}

    /**
     * Handle multiple edit
     *
     *
     * @throws Exception
     */
    #[AsCallback(table: 'tl_cookie_group', target: 'config.onload')]
    public function handleMultipleEdit(): void
    {
        $request = $this->requestStack->getCurrentRequest();
        $session = $this->requestStack->getSession();

        switch ($action = $request->query->get('act'))
        {
            case 'deleteAll':
            case 'copyAll':
            case 'cutAll':

                $sessionFields = $session->all();

                $currentIds = $action == 'deleteAll' ? $sessionFields['CURRENT']['IDS'] : $sessionFields['CLIPBOARD']['tl_cookie_group']['id'];

                // Set allowed cookie IDs (delete multiple)
                if (is_array($currentIds))
                {
                    $arrIds = [];

                    foreach ($currentIds as $id)
                    {
                        $identifier = $this->connection->fetchOne("SELECT identifier FROM tl_cookie_group WHERE id=?", [$id]);

                        if (false === $identifier)
                        {
                            continue;
                        }

                        // Locked groups cannot be deleted or copied
                        if ($identifier !== 'lock')
                        {
                            $arrIds[] = $id;
                        }
                    }

                    if ($action == 'deleteAll')
                    {
                        $sessionFields['CURRENT']['IDS'] = $arrIds;
                    }
                    else
                    {
                        if (empty($arrIds))
                        {
                            $sessionFields['CLIPBOARD']['tl_cookie_group'] = $arrIds;
                        }
                        else
                        {
                            $sessionFields['CLIPBOARD']['tl_cookie_group']['id'] = $arrIds;
                        }
                    }
                }

                // Overwrite session
                $session->replace($sessionFields);
        }
    }

    /**
     * Check if a button needs to be disabled
     */
    #[AsCallback(table: 'tl_cookie_group', target: 'list.operations.copy.button')]
    #[AsCallback(table: 'tl_cookie_group', target: 'list.operations.cut.button')]
    #[AsCallback(table: 'tl_cookie_group', target: 'list.operations.delete.button')]
    public function disableButton(array $row, string|null $href, string $label, string $title, string|null $icon, string $attributes): string
    {
        return $this->disableButtonOnLocked($row, $href, $label, $title, $icon, $attributes);
    }
}
