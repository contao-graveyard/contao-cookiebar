<?php

declare(strict_types=1);

namespace Oveleon\ContaoCookiebar\Tests\E2e\Contao57;

use Oveleon\ContaoCookiebar\Tests\E2e\AbstractBackendTestCase;

final class BackendTest extends AbstractBackendTestCase
{
    protected static function contaoConstraint(): string
    {
        return '5.7.*';
    }
}
