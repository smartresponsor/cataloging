<?php

declare(strict_types=1);

namespace App\Cataloging\Tests\Service;

use App\Cataloging\Service\CatalogCategoryReadScopeService;
use App\Cataloging\Service\CatalogCategoryProjectionReadService;
use App\Cataloging\Service\CatalogCategoryProjectionQuerySupportService;
use App\Cataloging\ServiceInterface\Security\SecurityExternalIdentityContextResolverInterface;
use App\Cataloging\ValueObject\CategoryProjectionCriteria;
use App\Cataloging\ValueObject\CategoryReadScopeRequest;
use App\Cataloging\ValueObject\Security\ExternalIdentityContext;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class CategoryPublicReadScopeRegressionTest extends TestCase
{
    private function scope(?ExternalIdentityContext $context, bool $admin = false): CatalogCategoryReadScopeService
    {
        $resolver = $this->createMock(SecurityExternalIdentityContextResolverInterface::class);
        $resolver->method('resolveFromRequest')->willReturn($context);

        return new CatalogCategoryReadScopeService($resolver, $this->createConfiguredMock(Security::class, ['isGranted'=>$admin]));
    }

    private function criteria(CatalogCategoryReadScopeService $scope, array $input): CategoryProjectionCriteria
    {
        return $scope->applyTenantScope(new CategoryReadScopeRequest(new Request(), CategoryProjectionCriteria::fromArray($input)));
    }

    public function testUnscopedReadAlwaysRequiresPublished(): void
    {
        foreach ([null,new ExternalIdentityContext('fixture-user',null,['ROLE_USER'],[])] as $context) {
            foreach ([[],['published'=>true],['published'=>false],['published'=>'0'],['published'=>'unknown']] as $input) {
                $criteria=$this->criteria($this->scope($context),$input+['tenant'=>'fixture-a','locale'=>'en']);
                self::assertTrue($criteria->published(),'Public scope must require published records');
                self::assertSame('fixture-a',$criteria->tenant());
                self::assertSame('en',$criteria->toArray()['locale']);
            }
        }
    }

    public function testScopedAndAdminBehaviorIsPreserved(): void
    {
        $owner=new ExternalIdentityContext('fixture-owner','fixture-a',['ROLE_USER'],[]);
        $criteria=$this->criteria($this->scope($owner),['published'=>false]);
        self::assertSame('fixture-a',$criteria->tenant());
        self::assertFalse($criteria->published());
        self::assertFalse($this->criteria($this->scope(null,true),['published'=>false])->published());
        $this->expectException(AccessDeniedHttpException::class);
        $this->criteria($this->scope($owner),['tenant'=>'fixture-b']);
    }

    public function testProjectionReadReturnsOnlyPublishedFixtureRows(): void
    {
        $conn=DriverManager::getConnection(['driver'=>'pdo_sqlite','memory'=>true]);
        self::assertTrue($conn->getParams()['memory']);
        try {
            $conn->executeStatement('CREATE TABLE category_projection (id VARCHAR(32), slug VARCHAR(32), name_entity VARCHAR(64), parent_id VARCHAR(32), path VARCHAR(64), locale VARCHAR(8), tenant VARCHAR(32), workflow_state VARCHAR(16), published BOOLEAN, published_at VARCHAR(32), updated_at VARCHAR(32))');
            foreach ([['fixture-public','fixture-a','published',true],['fixture-draft','fixture-a','draft',false],['fixture-other','fixture-b','published',true]] as [$id,$tenant,$state,$published]) {
                $conn->executeStatement('INSERT INTO category_projection (id,slug,name_entity,path,locale,tenant,workflow_state,published,updated_at) VALUES (?,?,?,?,?,?,?,?,?)',[$id,$id,$id,$id,'en',$tenant,$state,$published,'2026-12-04'],[ParameterType::STRING,ParameterType::STRING,ParameterType::STRING,ParameterType::STRING,ParameterType::STRING,ParameterType::STRING,ParameterType::STRING,ParameterType::BOOLEAN,ParameterType::STRING]);
            }
            $em=$this->createMock(EntityManagerInterface::class);
            $em->method('getConnection')->willReturn($conn);
            $registry=$this->createMock(ManagerRegistry::class);
            $registry->method('getManager')->willReturn($em);
            $reader=new CatalogCategoryProjectionReadService($registry,new CatalogCategoryProjectionQuerySupportService());
            $criteria=$this->criteria($this->scope(null),['published'=>false,'tenant'=>'fixture-a']);
            self::assertSame(['fixture-public'],array_column($reader->list($criteria),'id'),'Public projection must exclude drafts');
            self::assertSame(['fixture-public'],array_column($reader->tree($criteria),'id'));
            $owner=new ExternalIdentityContext('fixture-owner','fixture-a',['ROLE_USER'],[]);
            self::assertSame(['fixture-draft'],array_column($reader->list($this->criteria($this->scope($owner),['published'=>false])),'id'));
        } finally {
            $conn->close();
        }
    }
}
