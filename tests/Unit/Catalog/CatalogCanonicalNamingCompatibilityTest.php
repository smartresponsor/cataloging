<?php

declare(strict_types=1);

namespace App\Cataloging\Tests\Unit\Catalog;

use PHPUnit\Framework\TestCase;

final class CatalogCanonicalNamingCompatibilityTest extends TestCase
{
    private const PAIRS = [
        'EventInterface/CategoryWorkflowTransitionedInterface' => 'EventInterface/CatalogCategoryWorkflowEntityTransitionedInterface',
        'EventInterface/SyndicationDeliveryRecordedInterface' => 'EventInterface/CatalogSyndicationDeliveryRecordedInterface',
        'EventInterface/SyndicationDestinationGovernanceSummaryBuiltInterface' => 'EventInterface/CatalogSyndicationDestinationGovernanceSummaryBuiltInterface',
        'EventInterface/SyndicationDestinationHistoryBuiltInterface' => 'EventInterface/CatalogSyndicationDestinationHistoryBuiltInterface',
        'EventInterface/SyndicationDestinationRegisteredInterface' => 'EventInterface/CatalogSyndicationDestinationRegisteredInterface',
        'Event/CategoryWorkflowTransitioned' => 'Event/CatalogCategoryWorkflowEntityTransitioned',
        'Event/SyndicationDeliveryRecorded' => 'Event/CatalogSyndicationDeliveryRecorded',
        'Event/SyndicationDestinationGovernanceSummaryBuilt' => 'Event/CatalogSyndicationDestinationGovernanceSummaryBuilt',
        'Event/SyndicationDestinationHistoryBuilt' => 'Event/CatalogSyndicationDestinationHistoryBuilt',
        'Event/SyndicationDestinationRegistered' => 'Event/CatalogSyndicationDestinationRegistered',
        'Exception/CategoryLinkConflict' => 'Exception/CatalogCategoryLinkEntityConflict',
        'Exception/TaxonomyConflict' => 'Exception/CatalogTaxonomyConflict',
        'ValueObject/CategoryAccessAssignmentRequest' => 'ValueObject/CatalogCategoryAccessAssignmentEntityRequest',
        'ValueObject/CategoryAccessAssignmentSelection' => 'ValueObject/CatalogCategoryAccessAssignmentEntitySelection',
        'ValueObject/CategoryLinkRequest' => 'ValueObject/CatalogCategoryLinkEntityRequest',
    ];

    public function testCanonicalAndLegacyAutoloadContractsInFreshProcesses(): void
    {
        $root = dirname(__DIR__, 3);
        $script = <<<'PHP'
set_error_handler(static function(int $severity, string $message): never {
    throw new ErrorException($message, 0, $severity);
});
[$root, $mode, $json] = array_slice($argv, 1);
$pairs = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
$prefix = 'App\\Cataloging\\';
spl_autoload_register(static function(string $class) use ($root, $prefix): void {
    if (str_starts_with($class, $prefix)) {
        $file = $root.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});
if ($mode === 'legacy-files') {
    foreach (array_keys($pairs) as $path) {
        require $root.'/src/'.$path.'.php';
    }
} elseif ($mode === 'composer.json' || $mode === 'composer.prod.json') {
    $manifest = json_decode(file_get_contents($root.'/'.$mode), true, 512, JSON_THROW_ON_ERROR);
    $expected = array_map(static fn(string $p): string => 'src/'.$p.'.php', array_values($pairs));
    if ($manifest['autoload']['files'] !== $expected) {
        throw new RuntimeException('Canonical eager list mismatch');
    }
    foreach ($manifest['autoload']['files'] as $file) {
        require $root.'/'.$file;
    }
}
foreach ($pairs as $legacy => $canonical) {
    $old = $prefix.str_replace('/', '\\', $legacy);
    $new = $prefix.str_replace('/', '\\', $canonical);
    $first = $mode === 'lazy-legacy' ? $old : $new;
    $second = $first === $old ? $new : $old;
    foreach ([$first, $second] as $name) {
        if (!class_exists($name) && !interface_exists($name)) {
            throw new RuntimeException('Missing name '.$name);
        }
        $r = new ReflectionClass($name);
        if ($r->getName() !== $new || $r->getFileName() !== $root.'/src/'.$canonical.'.php') {
            throw new RuntimeException('Canonical identity mismatch '.$name);
        }
    }
    if (!is_a($old, $new, true) || !is_a($new, $old, true)) {
        throw new RuntimeException('Alias mismatch '.$old);
    }
}
echo 'CANONICAL_NAMING_PASS '.count($pairs).PHP_EOL;
PHP;
        foreach (['composer.json', 'composer.prod.json', 'legacy-files', 'lazy-legacy', 'lazy-canonical'] as $mode) {
            $command = implode(' ', array_map('escapeshellarg', [
                PHP_BINARY, '-n', '-r', $script, '--', $root, $mode,
                json_encode(self::PAIRS, JSON_THROW_ON_ERROR),
            ]));
            $output = [];
            exec($command.' 2>&1', $output, $exitCode);
            self::assertSame(0, $exitCode, $mode.': '.implode("\n", $output));
            self::assertSame(['CANONICAL_NAMING_PASS 15'], $output, $mode);
        }
    }
}
