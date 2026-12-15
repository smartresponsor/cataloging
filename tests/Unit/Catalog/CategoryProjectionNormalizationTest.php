<?php

declare(strict_types=1);

namespace App\Cataloging\Tests\Unit\Catalog;

use App\Cataloging\Normalizer\CategoryProjectionValueNormalizer;
use App\Cataloging\Service\CatalogCategoryProjectionQuerySupportService;
use App\Cataloging\ValueObject\CategoryProjectionCriteria;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;

final class CategoryProjectionNormalizationTest extends TestCase
{
    public function testNormalizationContract(): void
    {
        $support = new CatalogCategoryProjectionQuerySupportService();
        foreach ([[true,true],[false,false],[' YES ',true],['0',false],['false',false],['1',true],['no',false],[0,false],[1,true],[null,null],[[],null],['unknown',null],['',null],[2,null]] as [$input,$expected]) {
            self::assertSame($expected, CategoryProjectionValueNormalizer::boolValue($input));
            self::assertSame($expected, \App\Cataloging\ValueObject\CategoryProjectionValueNormalizer::boolValue($input));
            self::assertSame($expected, CategoryProjectionCriteria::fromArray(['published'=>$input])->published());
            self::assertSame($expected, $support->normalizeProjectionCriteriaMap(['published'=>$input])['published']);
        }
        $criteria=CategoryProjectionCriteria::fromArray(['q'=>' fixture ','tenant'=>' tenant-a ','locale'=>' en ','limit'=>'5','offset'=>'2','published'=>'yes']);
        self::assertSame(['q'=>'fixture','tenant'=>'tenant-a','locale'=>'en','workflow_state'=>null,'published'=>true,'limit'=>5,'offset'=>2,'order'=>null,'direction'=>null],$criteria->toArray());
        self::assertSame('tenant-b',$criteria->withTenant('tenant-b')->tenant());
        self::assertFalse($criteria->withPublished(false)->published());
        self::assertSame('tenant-a',$criteria->tenant());
        self::assertTrue($criteria->published());
    }

    public function testBoundProjectionFiltersAndRowMapping(): void
    {
        $conn=DriverManager::getConnection(['driver'=>'pdo_sqlite','memory'=>true]);
        self::assertTrue($conn->getParams()['memory']);
        try {
            $conn->executeStatement('CREATE TABLE fixture_projection (id VARCHAR(32), tenant VARCHAR(32), locale VARCHAR(8), workflow_state VARCHAR(16), published BOOLEAN, name VARCHAR(64))');
            foreach ([['visible','tenant-a','en','published',true,'Visible'],['draft','tenant-a','en','draft',false,'Draft'],['other-tenant','tenant-b','en','published',true,'Other'],['other-locale','tenant-a','fr','published',true,'Other locale']] as $row) {
                $conn->executeStatement('INSERT INTO fixture_projection VALUES (?,?,?,?,?,?)',$row,[ParameterType::STRING,ParameterType::STRING,ParameterType::STRING,ParameterType::STRING,ParameterType::BOOLEAN,ParameterType::STRING]);
            }
            $support=new CatalogCategoryProjectionQuerySupportService();
            $criteria=$support->normalizeProjectionCriteriaMap(['tenant'=>' tenant-a ','locale'=>'en','workflow_state'=>'published','published'=>'yes']);
            [$where,$params,$types]=$support->compileProjectionFilters($criteria);
            self::assertSame(['tenant'=>'tenant-a','locale'=>'en','workflowState'=>'published','published'=>true],$params);
            self::assertSame(ParameterType::BOOLEAN,$types['published']);
            self::assertSame(['visible'],array_column($conn->fetchAllAssociative('SELECT id FROM fixture_projection'.$where,$params,$types),'id'));
            [$where,$params,$types]=$support->compileProjectionFilters($support->normalizeProjectionCriteriaMap(['tenant'=>'tenant-a','published'=>'false']));
            self::assertSame(['draft'],array_column($conn->fetchAllAssociative('SELECT id FROM fixture_projection'.$where,$params,$types),'id'));
            $rows=$support->normalizeProjectionRows([['id'=>'visible','nameEntity'=>'Fixture','published'=>'yes'],['id'=>'draft','published'=>'0'],['id'=>'']]);
            self::assertCount(2,$rows);
            self::assertSame('Fixture',$rows[0]['name']);
            self::assertTrue($rows[0]['published']);
            self::assertFalse($rows[1]['published']);
            self::assertSame(['',[],[]],$support->compileProjectionFilters($support->normalizeProjectionCriteriaMap([])));
        } finally {
            $conn->close();
        }
    }
}
