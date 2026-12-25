<?php

declare(strict_types=1);

namespace App\Cataloging\Tests\Integration;

use App\Cataloging\Entity\Catalog\CatalogCategoryTranslationEntity;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

final class CatalogCategoryTranslationIdentityPersistenceTest extends TestCase
{
    public function testLocaleIdentityIsCanonicalAndUnique(): void
    {
        $categoryId = '01KCN8RKRGF8S9RRDZ6YH0X09M';
        $translation = new CatalogCategoryTranslationEntity(
            ' '.$categoryId.' ',
            ' en_US ',
            ' Fixture name ',
            ' fixture-slug ',
        );

        self::assertSame($categoryId, $translation->categoryId());
        self::assertSame('en_US', $translation->locale());
        self::assertSame($categoryId.'-en_US', $translation->getObjectSlug());
        self::assertSame(' Fixture name ', $translation->nameEntity());
        self::assertSame(' fixture-slug ', $translation->slug());

        $config = ORMSetup::createAttributeMetadataConfiguration(
            [dirname((new \ReflectionClass(CatalogCategoryTranslationEntity::class))->getFileName())],
            true,
        );
        $config->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        self::assertTrue($connection->getParams()['memory']);
        $em = new EntityManager($connection, $config);
        (new SchemaTool($em))->createSchema([
            $em->getClassMetadata(CatalogCategoryTranslationEntity::class),
        ]);

        $em->persist($translation);
        $em->flush();
        $id = $translation->id();
        self::assertNotNull($id);
        $em->clear();

        $reloaded = $em->find(CatalogCategoryTranslationEntity::class, $id);
        self::assertInstanceOf(CatalogCategoryTranslationEntity::class, $reloaded);
        self::assertSame($categoryId, $reloaded->categoryId());
        self::assertSame('en_US', $reloaded->locale());
        self::assertSame($categoryId.'-en_US', $reloaded->getObjectSlug());

        try {
            new CatalogCategoryTranslationEntity($categoryId, ' ', 'Name', 'slug');
            self::fail('blank locale must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Category id and locale must not be empty.', $exception->getMessage());
        }

        try {
            new CatalogCategoryTranslationEntity(' ', 'en_US', 'Name', 'slug');
            self::fail('blank category id must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Category id and locale must not be empty.', $exception->getMessage());
        }

        $duplicate = new CatalogCategoryTranslationEntity(' '.$categoryId.' ', 'en_US', 'Other', 'other');
        $em->persist($duplicate);
        try {
            $em->flush();
            self::fail('duplicate category locale must be rejected');
        } catch (UniqueConstraintViolationException) {
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM category_translation'));
        }

        $em->close();
        $connection->close();
    }
}
