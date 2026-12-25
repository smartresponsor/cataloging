<?php

// Copyright (c) 2025 Oleksandr Tishchenko / Marketing America Corp
declare(strict_types=1);

namespace App\Cataloging\Tests\CategoryEntity;

use App\Cataloging\Entity\Catalog\CatalogCategoryEntity;
use App\Cataloging\Service\CatalogMoveService;
use App\Cataloging\Tests\Support\CategoryDoctrineEntityManagerFactory;
use App\Cataloging\ValueObject\CatalogMoveRequest;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class CatalogMoveServiceTest extends TestCase
{
    private const ELECTRONICS_ID = '2';
    private const PHONES_ID = '3';
    private const FASHION_ID = '4';
    private const ROOT_SLUG = '018f4f0e-5d8c-7a3c-a0d4-1bf3d8c6a501';
    private const ELECTRONICS_SLUG = '018f4f0e-5d8c-7a3c-a0d4-1bf3d8c6a502';
    private const PHONES_SLUG = '018f4f0e-5d8c-7a3c-a0d4-1bf3d8c6a503';
    private const FASHION_SLUG = '018f4f0e-5d8c-7a3c-a0d4-1bf3d8c6a504';

    public function testMoveRebasesSubtreeAndReturnsRedirects(): void
    {
        $connection = $this->createConnection();
        $entityManager = $this->createEntityManager($connection);
        $service = new CatalogMoveService($entityManager);

        /** @var array{0:int,1:list<array{id:string,from:string,to:string}>} $result */
        $result = $service->move(new CatalogMoveRequest(self::ELECTRONICS_ID, self::FASHION_ID, 'main-tree', 'strict'));
        [$changed, $redirects] = $result;

        self::assertSame(2, $changed);
        self::assertCount(2, $redirects);
        self::assertSame(self::ROOT_SLUG.'.'.self::ELECTRONICS_SLUG, $redirects[0]['from']);
        self::assertSame(self::ROOT_SLUG.'.'.self::FASHION_SLUG.'.'.self::ELECTRONICS_SLUG, $redirects[0]['to']);
        self::assertSame(self::ROOT_SLUG.'.'.self::ELECTRONICS_SLUG.'.'.self::PHONES_SLUG, $redirects[1]['from']);
        self::assertSame(self::ROOT_SLUG.'.'.self::FASHION_SLUG.'.'.self::ELECTRONICS_SLUG.'.'.self::PHONES_SLUG, $redirects[1]['to']);

        $rows = $connection->fetchAllAssociative('SELECT id, path, depth FROM category ORDER BY id ASC');
        /** @var array<int, array{id:string,path:string,depth:string}> $indexed */
        $indexed = [];
        foreach ($rows as $row) {
            $fromId = $row['id'] ?? null;
            $fromPath = $row['path'] ?? null;
            $fromDepth = $row['depth'] ?? null;
            if (!is_scalar($fromId) || !is_scalar($fromPath) || !is_scalar($fromDepth)) {
                continue;
            }
            $indexed[(string) $fromId] = ['id' => (string) $fromId, 'path' => (string) $fromPath, 'depth' => (string) $fromDepth];
        }

        self::assertSame(self::ROOT_SLUG.'.'.self::FASHION_SLUG.'.'.self::ELECTRONICS_SLUG, $indexed[(int) self::ELECTRONICS_ID]['path']);
        self::assertSame(2, (int) $indexed[(int) self::ELECTRONICS_ID]['depth']);
        self::assertSame(self::ROOT_SLUG.'.'.self::FASHION_SLUG.'.'.self::ELECTRONICS_SLUG.'.'.self::PHONES_SLUG, $indexed[(int) self::PHONES_ID]['path']);
        self::assertSame(3, (int) $indexed[(int) self::PHONES_ID]['depth']);
    }

    public function testMoveDryRunRollsBackChanges(): void
    {
        $connection = $this->createConnection();
        $entityManager = $this->createEntityManager($connection);
        $service = new CatalogMoveService($entityManager);

        /** @var array{0:int,1:list<array{id:string,from:string,to:string}>} $result */
        $result = $service->move(new CatalogMoveRequest(self::ELECTRONICS_ID, self::FASHION_ID, 'main-tree', 'strict', true, 'en_US'));
        [$changed, $redirects] = $result;

        self::assertSame(2, $changed);
        self::assertCount(2, $redirects);

        $path = $connection->fetchOne('SELECT path FROM category WHERE id = 2');
        self::assertIsScalar($path);
        self::assertSame(self::ROOT_SLUG.'.'.self::ELECTRONICS_SLUG, (string) $path);
    }

    public function testDryRunDoesNotLeakIntoLaterFlushOnTheSameManager(): void
    {
        $connection = $this->createConnection();
        $entityManager = $this->createEntityManager($connection);
        $service = new CatalogMoveService($entityManager);
        $originalElectronics = self::ROOT_SLUG.'.'.self::ELECTRONICS_SLUG;
        $originalPhones = $originalElectronics.'.'.self::PHONES_SLUG;

        /** @var array{0:int,1:list<array{id:string,from:string,to:string}>} $dry */
        $dry = $service->move(new CatalogMoveRequest(self::ELECTRONICS_ID, self::FASHION_ID, 'main-tree', 'strict', true));

        self::assertSame(2, $dry[0]);
        self::assertTrue($entityManager->isOpen());

        $electronics = $entityManager->find(CatalogCategoryEntity::class, (int) self::ELECTRONICS_ID);
        self::assertInstanceOf(CatalogCategoryEntity::class, $electronics);
        self::assertSame($originalElectronics, $electronics->getPath());
        self::assertSame(1, $electronics->getDepth());

        $entityManager->flush();

        self::assertSame($originalElectronics, $connection->fetchOne('SELECT path FROM category WHERE id = 2'));
        self::assertSame($originalPhones, $connection->fetchOne('SELECT path FROM category WHERE id = 3'));
        self::assertSame('1', (string) $connection->fetchOne('SELECT depth FROM category WHERE id = 2'));
    }

    public function testRejectedCycleLeavesTheSameManagerUsable(): void
    {
        $connection = $this->createConnection();
        $entityManager = $this->createEntityManager($connection);
        $service = new CatalogMoveService($entityManager);
        $originalElectronics = self::ROOT_SLUG.'.'.self::ELECTRONICS_SLUG;

        try {
            $service->move(new CatalogMoveRequest(self::ELECTRONICS_ID, self::PHONES_ID, 'main-tree', 'strict'));
            self::fail('Expected a descendant cycle to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Cannot move a node under its own descendant.', $exception->getMessage());
        }

        self::assertTrue($entityManager->isOpen());
        self::assertSame($originalElectronics, $connection->fetchOne('SELECT path FROM category WHERE id = 2'));

        /** @var array{0:int,1:list<array{id:string,from:string,to:string}>} $moved */
        $moved = $service->move(new CatalogMoveRequest(self::PHONES_ID, self::FASHION_ID, 'main-tree', 'strict'));

        self::assertSame(1, $moved[0]);
        self::assertSame($originalElectronics, $connection->fetchOne('SELECT path FROM category WHERE id = 2'));
        self::assertSame(self::ROOT_SLUG.'.'.self::FASHION_SLUG.'.'.self::PHONES_SLUG, $connection->fetchOne('SELECT path FROM category WHERE id = 3'));
        self::assertSame('2', (string) $connection->fetchOne('SELECT depth FROM category WHERE id = 3'));
    }

    public function testMoveRejectsCycles(): void
    {
        $connection = $this->createConnection();
        $entityManager = $this->createEntityManager($connection);
        $service = new CatalogMoveService($entityManager);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot move a node under its own descendant.');

        $service->move(new CatalogMoveRequest(self::ELECTRONICS_ID, self::PHONES_ID, 'main-tree', 'strict'));
    }

    private function createConnection(): Connection
    {
        $connection = CategoryDoctrineEntityManagerFactory::createConnection();
        $connection->executeStatement('CREATE TABLE catalog (id INTEGER PRIMARY KEY, uuid BLOB DEFAULT NULL, slug TEXT DEFAULT NULL, first_title TEXT DEFAULT NULL, middle_title TEXT DEFAULT NULL, last_title TEXT DEFAULT NULL, code TEXT, active INTEGER NOT NULL DEFAULT 1, enabled INTEGER NOT NULL DEFAULT 1, status TEXT DEFAULT NULL, created_at TEXT NOT NULL, modified_at TEXT DEFAULT NULL, created_by TEXT DEFAULT NULL, modified_by TEXT DEFAULT NULL, name TEXT NOT NULL, purpose TEXT NOT NULL, tenant TEXT NOT NULL DEFAULT "default")');
        $connection->executeStatement("INSERT INTO catalog (id, code, created_at, name, purpose, tenant) VALUES (1, 'test', '2026-07-28 00:00:00', 'Test', 'testing', 'default')");
        $connection->executeStatement('CREATE TABLE category (id INTEGER PRIMARY KEY, catalog_id INTEGER NOT NULL DEFAULT 1, uuid BLOB DEFAULT NULL, slug TEXT DEFAULT NULL, first_title TEXT DEFAULT NULL, middle_title TEXT DEFAULT NULL, last_title TEXT DEFAULT NULL, created_at TEXT NOT NULL DEFAULT "2026-07-28 00:00:00", modified_at TEXT DEFAULT NULL, created_by TEXT DEFAULT NULL, modified_by TEXT DEFAULT NULL, active INTEGER NOT NULL DEFAULT 1, enabled INTEGER NOT NULL DEFAULT 1, status TEXT DEFAULT NULL, nameEntity TEXT NOT NULL DEFAULT "", category_slug TEXT NOT NULL, parent_id INTEGER DEFAULT NULL, path TEXT NOT NULL, depth INTEGER NOT NULL, locale TEXT DEFAULT NULL, tenant TEXT NOT NULL DEFAULT "default", workflow_state TEXT NOT NULL DEFAULT "draft", published INTEGER NOT NULL DEFAULT 0, published_at TEXT DEFAULT NULL, icon_url TEXT DEFAULT NULL, metadata TEXT NOT NULL DEFAULT "{}")');
        $connection->executeStatement("INSERT INTO category (id, nameEntity, category_slug, parent_id, path, depth, locale, tenant, workflow_state, published, published_at, icon_url) VALUES
            (1, 'Root', '".self::ROOT_SLUG."', NULL, '".self::ROOT_SLUG."', 0, NULL, 'default', 'draft', 0, NULL, NULL),
            (2, 'Electronics', '".self::ELECTRONICS_SLUG."', 1, '".self::ROOT_SLUG.'.'.self::ELECTRONICS_SLUG."', 1, NULL, 'default', 'draft', 0, NULL, NULL),
            (3, 'Phones', '".self::PHONES_SLUG."', 2, '".self::ROOT_SLUG.'.'.self::ELECTRONICS_SLUG.'.'.self::PHONES_SLUG."', 2, NULL, 'default', 'draft', 0, NULL, NULL),
            (4, 'Fashion', '".self::FASHION_SLUG."', 1, '".self::ROOT_SLUG.'.'.self::FASHION_SLUG."', 1, NULL, 'default', 'draft', 0, NULL, NULL)
        ");

        return $connection;
    }

    private function createEntityManager(Connection $connection): EntityManagerInterface
    {
        return CategoryDoctrineEntityManagerFactory::createEntityManager($connection);
    }
}
