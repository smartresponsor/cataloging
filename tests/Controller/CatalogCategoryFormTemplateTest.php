<?php

declare(strict_types=1);

namespace App\Cataloging\Tests\Controller;

use App\Cataloging\CatalogingBundle;
use App\Cataloging\Controller\Catalog\CatalogCategoryAdminController;
use App\Cataloging\DependencyInjection\CatalogingExtension;
use App\Cataloging\ServiceInterface\CatalogCategoryProjectionReadServiceInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\FormExtension;
use Symfony\Bridge\Twig\Extension\RoutingExtension;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Bridge\Twig\Form\TwigRendererEngine;
use Symfony\Bundle\TwigBundle\DependencyInjection\TwigExtension;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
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
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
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
        $loader = self::loaderFromTwigPrepend();
        $formTheme = dirname((string) (new \ReflectionClass(TwigRendererEngine::class))->getFileName(), 2).'/Resources/views/Form';
        $loader->addPath($formTheme);

        $twig = new Environment(new ChainLoader([
            $loader,
            new ArrayLoader([
                '@Interfacing/base.html.twig' => "{% block body %}{% endblock %}\n",
            ]),
        ]), ['strict_variables' => true]);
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

    /**
     * Builds the filesystem loader from CatalogingExtension::prepend and TwigExtension.
     * The test does not add the Cataloging templates directory itself.
     */
    private static function loaderFromTwigPrepend(): FilesystemLoader
    {
        $bundle = new CatalogingBundle();
        $bundlePath = $bundle->getPath();
        $classDirectory = \dirname((string) (new \ReflectionClass($bundle))->getFileName());
        $templates = \dirname($bundlePath).'/templates';
        self::assertSame($classDirectory, $bundlePath);
        self::assertDirectoryDoesNotExist($bundlePath.'/public');
        self::assertDirectoryDoesNotExist($bundlePath.'/Resources/public');
        self::assertDirectoryExists(\dirname($bundlePath).'/public');
        self::assertFileExists($templates.'/category/form.html.twig');

        $hostDir = sys_get_temp_dir().'/cataloging-twig-host-'.bin2hex(random_bytes(8));
        self::assertDirectoryDoesNotExist($hostDir);

        $container = new ContainerBuilder();
        $container->registerExtension(new TwigExtension());
        $container->setParameter('kernel.project_dir', $hostDir);
        $container->setParameter('kernel.charset', 'UTF-8');
        $container->setParameter('kernel.debug', true);
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.cache_dir', $hostDir.'/cache');
        $container->setParameter('kernel.build_dir', $hostDir.'/cache');
        $container->setParameter('kernel.bundles_metadata', [
            $bundle->getName() => [
                'path' => $bundlePath,
                'namespace' => $bundle->getNamespace(),
            ],
        ]);

        (new CatalogingExtension())->prepend($container);
        $configs = $container->getExtensionConfig('twig');
        $configs[] = [
            'cache' => false,
            'strict_variables' => true,
        ];
        (new TwigExtension())->load($configs, $container);

        $loader = new FilesystemLoader();
        $registeredTemplates = false;
        foreach ($container->getDefinition('twig.loader.native_filesystem')->getMethodCalls() as $call) {
            if (!\is_array($call) || !isset($call[0], $call[1]) || !\is_string($call[0]) || !\is_array($call[1])) {
                continue;
            }

            $method = $call[0];
            $arguments = $call[1];
            if ('addPath' !== $method || !isset($arguments[0]) || !\is_string($arguments[0])) {
                continue;
            }

            $path = str_replace('%%', '%', $arguments[0]);
            $namespace = $arguments[1] ?? null;
            if (null !== $namespace && !\is_string($namespace)) {
                continue;
            }

            self::assertNotSame(\dirname($bundlePath).'/public', $path);
            if ('Cataloging' === $namespace) {
                self::assertSame($templates, $path);
                $registeredTemplates = true;
            } else {
                self::assertNotSame($templates, $path);
            }

            if (null === $namespace) {
                $loader->addPath($path);
            } else {
                $loader->addPath($path, $namespace);
            }
        }

        self::assertTrue($registeredTemplates);
        self::assertTrue($loader->exists('@Cataloging/category/form.html.twig'));
        self::assertFalse($loader->exists('category/form.html.twig'));

        return $loader;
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
