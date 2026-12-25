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
        $repository = $this->entityManager->getRepository(CatalogRedirectRuleEntity::class);
        $planned = [];
        foreach ($rows as $row) {
            $from = $this->stringValue($row, 'from');
            $to = $this->stringValue($row, 'to');
            $locale = $this->nullableStringValue($row, 'locale');
            if ('' === $from || '' === $to) {
                continue;
            }
            $planned[] = ['from' => $from, 'to' => $to, 'locale' => $locale];
        }

        $stored = [];
        $batchLocale = [];
        foreach ($planned as $item) {
            $from = $item['from'];
            if (!array_key_exists($from, $stored)) {
                $found = $repository->findOneBy(['fromPath' => $from]);
                $stored[$from] = $found instanceof CatalogRedirectRuleEntity ? $found : null;
            }
            $hasIdentity = array_key_exists($from, $batchLocale) || $stored[$from] instanceof CatalogRedirectRuleEntity;
            $known = array_key_exists($from, $batchLocale)
                ? $batchLocale[$from]
                : ($stored[$from] instanceof CatalogRedirectRuleEntity ? $stored[$from]->locale() : null);
            if ($hasIdentity && $known !== $item['locale']) {
                throw new \InvalidArgumentException('Redirect from_path is already bound to another locale.');
            }
            $batchLocale[$from] = $item['locale'];
        }

        $writtenCount = 0;
        $pending = [];
        foreach ($planned as $item) {
            $from = $item['from'];
            $entity = $pending[$from] ?? $stored[$from];
            if ($entity instanceof CatalogRedirectRuleEntity) {
                $entity->changeToPath($item['to']);
            } else {
                $entity = new CatalogRedirectRuleEntity($from, $item['to'], $item['locale'], 'category-move');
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
