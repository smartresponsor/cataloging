<?php

declare(strict_types=1);

namespace App\Cataloging\Tests\Unit\Catalog;

use App\Cataloging\Entity\Catalog\CatalogCatalogEntity;
use PHPUnit\Framework\TestCase;

final class CatalogCatalogIdentityTest extends TestCase
{
    public function testCatalogIdentityTrimsRequiredFieldsAndDefaultsBlankTenant(): void
    {
        $catalog = new CatalogCatalogEntity('  seasonal ', '  Seasonal ', '  retail ', '  ');

        self::assertSame('seasonal', $catalog->getCode());
        self::assertSame('Seasonal', $catalog->getName());
        self::assertSame('retail', $catalog->getPurpose());
        self::assertSame('default', $catalog->getTenant());
        self::assertSame('default:seasonal', $catalog->getObjectSlug());
        self::assertNull($catalog->getModifiedAt());

        try {
            new CatalogCatalogEntity('seasonal', '   ', 'retail');
            self::fail('Expected a blank catalog name to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Catalog code, name, and purpose are required.', $exception->getMessage());
        }

        $catalog->setPurpose('  wholesale  ');
        self::assertSame('wholesale', $catalog->getPurpose());

        $catalog->setName('  Winter  ');
        self::assertSame('Winter', $catalog->getName());
        self::assertSame('Winter', $catalog->getFirstTitle());
        $modifiedAt = $catalog->getModifiedAt();
        self::assertInstanceOf(\DateTimeImmutable::class, $modifiedAt);

        try {
            $catalog->setName('   ');
            self::fail('Expected a blank catalog name update to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Catalog name is required.', $exception->getMessage());
        }

        self::assertSame('Winter', $catalog->getName());
        self::assertSame($modifiedAt, $catalog->getModifiedAt());

        try {
            $catalog->setPurpose('   ');
            self::fail('Expected a blank catalog purpose update to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Catalog purpose is required.', $exception->getMessage());
        }

        self::assertSame('wholesale', $catalog->getPurpose());

        $tenanted = new CatalogCatalogEntity(' seasonal ', 'Name', 'Purpose', '  acme  ');
        self::assertSame('acme', $tenanted->getTenant());
        self::assertSame('acme:seasonal', $tenanted->getObjectSlug());
        self::assertSame('seasonal', $tenanted->getCode());
    }
}
