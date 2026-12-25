<?php

declare(strict_types=1);

namespace App\Cataloging\Tests\Integration;

use App\Cataloging\Entity\Catalog\CatalogRedirectRuleEntity;
use App\Cataloging\Service\CatalogRedirectWriterService;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

final class CatalogRedirectRulePersistenceTest extends TestCase
{
    public function testFromPathRoundTripUpdatesTheSameRule(): void
    {
        [$manager, $connection] = $this->manager();
        $writer = new CatalogRedirectWriterService($manager);

        self::assertSame(1, $writer->write([['from' => ' /old ', 'to' => ' /new ', 'locale' => ' en ']]));
        $manager->clear();

        $reloaded = $manager->find(CatalogRedirectRuleEntity::class, '/old');
        self::assertInstanceOf(CatalogRedirectRuleEntity::class, $reloaded);
        self::assertSame('/old', $reloaded->fromPath());
        self::assertSame('/new', $reloaded->toPath());
        self::assertSame('en', $reloaded->locale());
        self::assertSame('category-move', $reloaded->source());

        self::assertSame(1, $writer->write([
            ['from' => '/old', 'to' => '/newer', 'locale' => 'en'],
            ['from' => '', 'to' => '/ignored', 'locale' => 'en'],
        ]));
        $manager->clear();

        $updated = $manager->find(CatalogRedirectRuleEntity::class, '/old');
        self::assertInstanceOf(CatalogRedirectRuleEntity::class, $updated);
        self::assertSame('/newer', $updated->toPath());
        self::assertSame('en', $updated->locale());
        self::assertSame('category-move', $updated->source());
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM redirect_rule'));

        $manager->close();
        $connection->close();
    }

    public function testSecondLocaleDoesNotInsertAnotherFromPath(): void
    {
        [$manager, $connection] = $this->manager();
        $writer = new CatalogRedirectWriterService($manager);
        $writer->write([['from' => '/old', 'to' => '/new', 'locale' => 'en']]);
        $manager->clear();

        try {
            $writer->write([['from' => '/old', 'to' => '/other', 'locale' => 'fr']]);
            self::fail('A second locale must not insert another row for the same from_path.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Redirect from_path is already bound to another locale.', $exception->getMessage());
        }

        self::assertTrue($manager->isOpen());
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM redirect_rule'));
        self::assertSame('/new', $connection->fetchOne('SELECT to_path FROM redirect_rule WHERE from_path = ?', ['/old']));
        self::assertSame('en', $connection->fetchOne('SELECT locale FROM redirect_rule WHERE from_path = ?', ['/old']));

        $manager->close();
        $connection->close();
    }

    public function testSameBatchRejectsASecondLocaleBeforeFlush(): void
    {
        [$manager, $connection] = $this->manager();
        $writer = new CatalogRedirectWriterService($manager);

        try {
            $writer->write([
                ['from' => '/old', 'to' => '/new', 'locale' => 'en'],
                ['from' => '/old', 'to' => '/other', 'locale' => 'fr'],
            ]);
            self::fail('A second locale in the same batch must be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Redirect from_path is already bound to another locale.', $exception->getMessage());
        }

        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM redirect_rule'));
        $manager->close();
        $connection->close();
    }

    public function testRejectedFreshInsertDoesNotLeakIntoLaterWrite(): void
    {
        [$manager, $connection] = $this->manager();
        $writer = new CatalogRedirectWriterService($manager);

        try {
            $writer->write([
                ['from' => '/old', 'to' => '/rejected', 'locale' => 'en'],
                ['from' => '/old', 'to' => '/other', 'locale' => 'fr'],
            ]);
            self::fail('A rejected fresh insert must fail before flush.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Redirect from_path is already bound to another locale.', $exception->getMessage());
        }

        self::assertTrue($manager->isOpen());
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM redirect_rule'));
        self::assertSame(1, $writer->write([['from' => '/safe', 'to' => '/kept', 'locale' => 'en']]));
        self::assertSame('/kept', $connection->fetchOne('SELECT to_path FROM redirect_rule WHERE from_path = ?', ['/safe']));
        self::assertFalse($connection->fetchOne('SELECT to_path FROM redirect_rule WHERE from_path = ?', ['/old']));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM redirect_rule'));

        $manager->close();
        $connection->close();
    }

    public function testRejectedExistingUpdateDoesNotLeakIntoLaterWrite(): void
    {
        [$manager, $connection] = $this->manager();
        $writer = new CatalogRedirectWriterService($manager);
        self::assertSame(1, $writer->write([['from' => '/old', 'to' => '/original', 'locale' => 'en']]));

        try {
            $writer->write([
                ['from' => '/old', 'to' => '/rejected', 'locale' => 'en'],
                ['from' => '/old', 'to' => '/other', 'locale' => 'fr'],
            ]);
            self::fail('A rejected update must fail before changing the managed rule.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Redirect from_path is already bound to another locale.', $exception->getMessage());
        }

        self::assertTrue($manager->isOpen());
        self::assertSame('/original', $connection->fetchOne('SELECT to_path FROM redirect_rule WHERE from_path = ?', ['/old']));
        self::assertSame(1, $writer->write([['from' => '/safe', 'to' => '/kept', 'locale' => 'en']]));
        self::assertSame('/original', $connection->fetchOne('SELECT to_path FROM redirect_rule WHERE from_path = ?', ['/old']));
        self::assertSame('/kept', $connection->fetchOne('SELECT to_path FROM redirect_rule WHERE from_path = ?', ['/safe']));
        self::assertSame('en', $connection->fetchOne('SELECT locale FROM redirect_rule WHERE from_path = ?', ['/old']));
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM redirect_rule'));

        $manager->close();
        $connection->close();
    }

    public function testSameLocaleRepeatsAndNullLocaleCollisions(): void
    {
        [$manager, $connection] = $this->manager();
        $writer = new CatalogRedirectWriterService($manager);

        self::assertSame(2, $writer->write([
            ['from' => ' /old ', 'to' => '/first', 'locale' => ' en '],
            ['from' => '/old', 'to' => '/last', 'locale' => 'en'],
        ]));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM redirect_rule'));
        self::assertSame('/last', $connection->fetchOne('SELECT to_path FROM redirect_rule WHERE from_path = ?', ['/old']));
        self::assertSame('category-move', $connection->fetchOne('SELECT source FROM redirect_rule WHERE from_path = ?', ['/old']));

        self::assertSame(2, $writer->write([
            ['from' => '/bare', 'to' => '/one', 'locale' => ''],
            ['from' => '/bare', 'to' => '/two', 'locale' => null],
        ]));
        self::assertSame('/two', $connection->fetchOne('SELECT to_path FROM redirect_rule WHERE from_path = ?', ['/bare']));
        self::assertNull($connection->fetchOne('SELECT locale FROM redirect_rule WHERE from_path = ?', ['/bare']));

        try {
            $writer->write([
                ['from' => '/bare', 'to' => '/changed', 'locale' => ''],
                ['from' => '/bare', 'to' => '/rejected', 'locale' => 'en'],
            ]);
            self::fail('A null locale and another locale must collide.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Redirect from_path is already bound to another locale.', $exception->getMessage());
        }

        self::assertSame(1, $writer->write([['from' => '/safe', 'to' => '/kept', 'locale' => 'en']]));
        self::assertSame('/two', $connection->fetchOne('SELECT to_path FROM redirect_rule WHERE from_path = ?', ['/bare']));
        self::assertNull($connection->fetchOne('SELECT locale FROM redirect_rule WHERE from_path = ?', ['/bare']));
        self::assertSame('/kept', $connection->fetchOne('SELECT to_path FROM redirect_rule WHERE from_path = ?', ['/safe']));
        self::assertSame(3, (int) $connection->fetchOne('SELECT COUNT(*) FROM redirect_rule'));

        $manager->close();
        $connection->close();
    }

    /** @return array{EntityManager, \Doctrine\DBAL\Connection} */
    private function manager(): array
    {
        $config = ORMSetup::createAttributeMetadataConfiguration(
            [dirname((new \ReflectionClass(CatalogRedirectRuleEntity::class))->getFileName())],
            true,
        );
        $config->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        self::assertSame('pdo_sqlite', $connection->getParams()['driver']);
        self::assertTrue($connection->getParams()['memory']);
        $manager = new EntityManager($connection, $config);
        (new SchemaTool($manager))->createSchema([
            $manager->getClassMetadata(CatalogRedirectRuleEntity::class),
        ]);

        return [$manager, $connection];
    }
}
