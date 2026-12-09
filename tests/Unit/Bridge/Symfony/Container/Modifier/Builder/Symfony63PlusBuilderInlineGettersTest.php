<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\Modifier\Builder;

use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Modifier\Builder\Symfony63PlusBuilder;
use SwooleBundle\SwooleBundle\Reflection\ClassModifier;
use Symfony\Component\Filesystem\Filesystem;
use ZEngine\Reflection\ReflectionClass;

/**
 * The getters a container has in its own class - all of them with inline factories - written the way Symfony
 * writes them: static methods taking the container, calling one another through `self::`.
 *
 * Each test runs in a process of its own, for the reason given in Symfony63PlusBuilderEntryPointTest: the
 * container class is loaded from a file that is deleted with the cache directory.
 */
#[CoversClass(Symfony63PlusBuilder::class)]
#[RunTestsInSeparateProcesses]
final class Symfony63PlusBuilderInlineGettersTest extends TestCase
{
    private string $cacheDir;

    private string $namespace;

    private string $class;

    #[Override]
    protected function setUp(): void
    {
        ClassModifier::initialize();

        $suffix = bin2hex(random_bytes(4));
        $this->cacheDir = sys_get_temp_dir() . '/swoole-bundle-inline-getters-' . $suffix;
        $this->namespace = 'Container' . $suffix;
        $this->class = 'FixtureKernelContainer' . $suffix;
    }

    #[Override]
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->cacheDir);
    }

    /**
     * A service built as the dependency of another one has to go through the wrapper as well, or it is built
     * past everything the wrapper adds.
     */
    public function testTheGettersOfTheCopyCallOneAnotherThroughTheWrappers(): void
    {
        (new Symfony63PlusBuilder())->overrideGeneratedContainer($this->writeContainer(), $this->cacheDir, false);

        $copy = $this->read($this->class . '_Overridden.php');

        self::assertStringContainsString('static::getDependencyService($container)', $copy);
        self::assertStringContainsString('static::getLazyDependencyService($container, $proxy)', $copy);
        self::assertStringNotContainsString('self::get', $copy);
    }

    /**
     * The getters are static, so the wrappers have no `$this`: in a static method isset($this->...) is
     * always false, and so the check for an instance already built never found one.
     */
    public function testTheWrappersFindWhatIsBuiltOnTheContainerTheyAreGiven(): void
    {
        (new Symfony63PlusBuilder())->overrideGeneratedContainer($this->writeContainer(), $this->cacheDir, false);

        $wrapper = $this->read($this->class . '.php');

        self::assertStringNotContainsString('$this->', $wrapper);
        self::assertStringContainsString("isset(\$container->services['dependent'])", $wrapper);
        self::assertStringContainsString("isset(\$container->privates['dependency'])", $wrapper);
        self::assertStringContainsString("isset(\$container->privates['lazy_dependency'])", $wrapper);
    }

    /**
     * Only a getter taking $lazyLoad besides the container is the factory of a lazy service, and only that
     * one initializes what it makes.
     */
    public function testOnlyTheGetterOfALazyServiceInitializesIt(): void
    {
        (new Symfony63PlusBuilder())->overrideGeneratedContainer($this->writeContainer(), $this->cacheDir, false);

        $wrapper = $this->read($this->class . '.php');

        self::assertSame(1, substr_count($wrapper, 'LazyObjects::initialize('));
        self::assertMatchesRegularExpression(
            '/function getLazyDependencyService\(\$container, \$lazyLoad = true\)(?:(?!function ).)*'
            . 'LazyObjects::initialize\(/s',
            $wrapper,
        );
        self::assertStringContainsString('protected static function getDependencyService($container) {', $wrapper);
    }

    private function writeContainer(): ReflectionClass
    {
        $directory = $this->cacheDir . '/' . $this->namespace;
        (new Filesystem())->mkdir($directory);
        $containerFile = $directory . '/' . $this->class . '.php';
        file_put_contents($containerFile, sprintf(
            <<<'PHP'
                <?php

                namespace %s;

                class %s extends \Symfony\Component\DependencyInjection\Container
                {
                    protected static function getDependentService($container)
                    {
                        return $container->services['dependent'] = new \ArrayObject([
                            ($container->privates['dependency'] ?? self::getDependencyService($container)),
                            ($container->privates['lazy_dependency'] ?? self::getLazyDependencyService($container)),
                        ]);
                    }

                    protected static function getDependencyService($container)
                    {
                        return $container->privates['dependency'] = new \ArrayObject();
                    }

                    protected static function getLazyDependencyService($container, $lazyLoad = true)
                    {
                        if (true === $lazyLoad) {
                            return $container->privates['lazy_dependency'] = (new \ReflectionClass('ArrayObject'))
                                ->newLazyGhost(static function ($proxy) use ($container) {
                                    self::getLazyDependencyService($container, $proxy);
                                });
                        }

                        return $lazyLoad;
                    }
                }

                PHP,
            $this->namespace,
            $this->class,
        ));
        file_put_contents(
            $this->cacheDir . '/' . $this->class . '.php',
            sprintf("<?php\n\nreturn new \\%s\\%s();\n", $this->namespace, $this->class),
        );

        require_once $containerFile;

        /** @var class-string $fqcn */
        $fqcn = $this->namespace . '\\' . $this->class;

        return new ReflectionClass($fqcn);
    }

    private function read(string $file): string
    {
        return (string) file_get_contents($this->cacheDir . '/' . $this->namespace . '/' . $file);
    }
}
