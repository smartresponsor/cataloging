<?php

declare(strict_types=1);

namespace App\Cataloging\Tests\Integration;

use App\Cataloging\Entity\Catalog\CatalogCategoryProductBindingEntity;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

final class CatalogCategoryProductBindingPersistenceTest extends TestCase
{
    public function testTrimmedBindingPersistsAndBlankOrDuplicateRelationsDoNot(): void
    {
        $config = ORMSetup::createAttributeMetadataConfiguration(
            [dirname((new \ReflectionClass(CatalogCategoryProductBindingEntity::class))->getFileName())],
            true,
        );
        $config->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        self::assertTrue($connection->getParams()['memory']);
        $em = new EntityManager($connection, $config);
        $metadata = $em->getClassMetadata(CatalogCategoryProductBindingEntity::class);
        (new SchemaTool($em))->createSchema([$metadata]);

        $binding = new CatalogCategoryProductBindingEntity(' cat-1 ', ' prod-1 ', 3, true);
        $em->persist($binding);
        $em->flush();
        $id = $binding->id();
        self::assertNotNull($id);
        $em->clear();

        $reloaded = $em->find(CatalogCategoryProductBindingEntity::class, $id);
        self::assertInstanceOf(CatalogCategoryProductBindingEntity::class, $reloaded);
        self::assertSame('cat-1', $reloaded->categoryId());
        self::assertSame('prod-1', $reloaded->productId());
        self::assertSame(3, $reloaded->sortOrder());
        self::assertTrue($reloaded->primaryCategory());
        self::assertSame('cat-1-prod-1', $reloaded->getObjectSlug());
        self::assertSame('active', $reloaded->getObjectStatus());

        try {
            new CatalogCategoryProductBindingEntity(' ', 'prod-1');
            self::fail('blank category id must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Category and product ids must not be empty.', $exception->getMessage());
        }

        try {
            new CatalogCategoryProductBindingEntity('cat-1', ' ');
            self::fail('blank product id must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Category and product ids must not be empty.', $exception->getMessage());
        }

        $duplicate = new CatalogCategoryProductBindingEntity('cat-1', 'prod-1', 9, false);
        $em->persist($duplicate);
        try {
            $em->flush();
            self::fail('duplicate category-product binding must be rejected');
        } catch (UniqueConstraintViolationException) {
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM category_product_binding'));
        }

        $em->close();
        $connection->close();
    }
}
