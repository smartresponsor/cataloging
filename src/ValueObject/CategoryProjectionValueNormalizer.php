<?php

declare(strict_types=1);

namespace App\Cataloging\ValueObject;

/** @deprecated Use the canonical Normalizer namespace. */
final class CategoryProjectionValueNormalizer
{
    public static function boolValue(mixed $value): ?bool
    {
        return \App\Cataloging\Normalizer\CategoryProjectionValueNormalizer::boolValue($value);
    }
}
