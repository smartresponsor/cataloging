<?php

declare(strict_types=1);

namespace App\Cataloging\Service;

use App\Cataloging\Entity\Catalog\CatalogRedirectRuleEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class CatalogRedirectWriterService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** @param list<array<string,mixed>> $rows */
    public function write(array $rows): int
    {
        $writtenCount = 0;

        $repository = $this->entityManager->getRepository(CatalogRedirectRuleEntity::class);
        $pending = [];
        foreach ($rows as $row) {
            $from = $this->stringValue($row, 'from');
            $to = $this->stringValue($row, 'to');
            $locale = $this->nullableStringValue($row, 'locale');
            if ('' === $from || '' === $to) {
                continue;
            }

            $entity = $pending[$from] ?? $repository->findOneBy(['fromPath' => $from]);
            if ($entity instanceof CatalogRedirectRuleEntity) {
                if ($entity->locale() !== $locale) {
                    throw new \InvalidArgumentException('Redirect from_path is already bound to another locale.');
                }
                $entity->changeToPath($to);
            } else {
                $entity = new CatalogRedirectRuleEntity($from, $to, $locale, 'category-move');
                $this->entityManager->persist($entity);
            }
            $pending[$from] = $entity;
            ++$writtenCount;
        }

        $this->entityManager->flush();

        return $writtenCount;
    }

    /** @param array<string,mixed> $row */
    private function stringValue(array $row, string $key): string
    {
        $value = $row[$key] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** @param array<string,mixed> $row */
    private function nullableStringValue(array $row, string $key): ?string
    {
        $value = $this->stringValue($row, $key);

        return '' === $value ? null : $value;
    }
}
