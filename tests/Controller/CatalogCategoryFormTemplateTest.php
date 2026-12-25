<?php

declare(strict_types=1);

namespace App\Cataloging\Tests\Controller;

use App\Cataloging\Controller\Catalog\CatalogCategoryAdminController;
use App\Cataloging\ServiceInterface\CatalogCategoryProjectionReadServiceInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\FormExtension;
use Symfony\Bridge\Twig\Extension\RoutingExtension;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Bridge\Twig\Form\TwigRendererEngine;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Form\Extension\Csrf\CsrfExtension;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\FormRenderer;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\Exception\TokenNotFoundException;
use Symfony\Component\Security\Csrf\TokenGenerator\UriSafeTokenGenerator;
use Symfony\Component\Security\Csrf\TokenStorage\TokenStorageInterface;
use Symfony\Component\Translation\IdentityTranslator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\RuntimeLoader\FactoryRuntimeLoader;

final class CatalogCategoryFormTemplateTest extends TestCase
{
    public function testCreateAndEditScreensRenderTheNameFieldAndCancelRoute(): void
    {
        $twig = self::twig();
        $forms = Forms::createFormFactoryBuilder()
            ->addExtension(new HttpFoundationExtension())
            ->addExtension(new CsrfExtension(self::csrf()))
            ->getFormFactory();
        $container = new Container();
        $container->set('form.factory', $forms);
        $container->set('twig', $twig);

        $createProjection = $this->createMock(CatalogCategoryProjectionReadServiceInterface::class);
        $createProjection->expects(self::never())->method('findOne');
        $create = new CatalogCategoryAdminController($createProjection);
        $create->setContainer($container);
        $created = $create->new(Request::create('/admin/category/new', 'GET'));

        self::assertInstanceOf(Response::class, $created);
        self::assertSame(Response::HTTP_OK, $created->getStatusCode());
        $createHtml = (string) $created->getContent();
        self::assertStringContainsString('Create category', $createHtml);
        self::assertStringContainsString('name="category_admin_category[nameEntity]"', $createHtml);
        self::assertStringContainsString('name="category_admin_category[slug]"', $createHtml);
        self::assertStringContainsString('href="/admin/category"', $createHtml);
        self::assertStringNotContainsString('name="category_admin_category[name]"', $createHtml);

        $editProjection = $this->createMock(CatalogCategoryProjectionReadServiceInterface::class);
        $editProjection->expects(self::once())->method('findOne')->with('7')->willReturn([
            'nameEntity' => 'Electronics',
            'slug' => 'electronics',
        ]);
        $edit = new CatalogCategoryAdminController($editProjection);
        $edit->setContainer($container);
        $edited = $edit->edit(7, Request::create('/admin/category/7/edit', 'GET'));

        self::assertInstanceOf(Response::class, $edited);
        self::assertSame(Response::HTTP_OK, $edited->getStatusCode());
        $editHtml = (string) $edited->getContent();
        self::assertStringContainsString('Edit category', $editHtml);
        self::assertStringContainsString('value="Electronics"', $editHtml);
        self::assertStringContainsString('value="electronics"', $editHtml);
        self::assertStringContainsString('name="category_admin_category[nameEntity]"', $editHtml);
        self::assertStringContainsString('href="/admin/category"', $editHtml);
    }

    private static function twig(): Environment
    {
        $root = dirname(__DIR__, 2);
        $stub = sys_get_temp_dir().'/cataloging-form-base-'.bin2hex(random_bytes(4));
        mkdir($stub);
        file_put_contents($stub.'/base.html.twig', "{% block body %}{% endblock %}\n");

        $formTheme = dirname((string) (new \ReflectionClass(TwigRendererEngine::class))->getFileName(), 2).'/Resources/views/Form';
        $loader = new FilesystemLoader();
        $loader->addPath($root.'/templates');
        $loader->addPath($formTheme);
        $loader->addPath($stub, 'Interfacing');

        $twig = new Environment($loader, ['strict_variables' => true]);
        $csrf = self::csrf();
        $renderer = new FormRenderer(new TwigRendererEngine(['form_div_layout.html.twig'], $twig), $csrf);
        $twig->addRuntimeLoader(new FactoryRuntimeLoader([
            FormRenderer::class => static fn (): FormRenderer => $renderer,
        ]));
        $twig->addExtension(new FormExtension());
        $twig->addExtension(new TranslationExtension(new IdentityTranslator()));
        $twig->addExtension(new RoutingExtension(new CatalogCategoryFormUrlGenerator()));

        return $twig;
    }

    private static function csrf(): CsrfTokenManagerInterface
    {
        return new CsrfTokenManager(new UriSafeTokenGenerator(), new class implements TokenStorageInterface {
            /** @var array<string, string> */
            private array $tokens = [];

            public function getToken(string $tokenId): string
            {
                return $this->tokens[$tokenId] ?? throw new TokenNotFoundException();
            }

            public function setToken(string $tokenId, #[\SensitiveParameter] string $token): void
            {
                $this->tokens[$tokenId] = $token;
            }

            public function removeToken(string $tokenId): ?string
            {
                $token = $this->tokens[$tokenId] ?? null;
                unset($this->tokens[$tokenId]);

                return $token;
            }

            public function hasToken(string $tokenId): bool
            {
                return isset($this->tokens[$tokenId]);
            }
        });
    }
}

final class CatalogCategoryFormUrlGenerator implements UrlGeneratorInterface
{
    private RequestContext $context;

    public function __construct()
    {
        $this->context = new RequestContext();
    }

    /** @param array<string, mixed> $parameters */
    public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
    {
        if ('admin_category_index' !== $name || [] !== $parameters) {
            throw new RouteNotFoundException($name);
        }

        return '/admin/category';
    }

    public function setContext(RequestContext $context): void
    {
        $this->context = $context;
    }

    public function getContext(): RequestContext
    {
        return $this->context;
    }
}
