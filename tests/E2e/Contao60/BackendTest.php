<?php

declare(strict_types=1);

namespace Oveleon\ContaoCookiebar\Tests\E2e\Contao60;

use Oveleon\ContaoCookiebar\Tests\E2e\AbstractBackendTestCase;

final class BackendTest extends AbstractBackendTestCase
{
    protected static function contaoConstraint(): string
    {
        return '6.0.*';
    }
}
