<?php

declare(strict_types=1);

namespace Oveleon\ContaoCookiebar\Tests\E2e\Contao57;

use Oveleon\ContaoCookiebar\Tests\E2e\AbstractConsentTestCase;

final class ConsentTest extends AbstractConsentTestCase
{
    protected static function contaoConstraint(): string
    {
        return '5.7.*';
    }
}
