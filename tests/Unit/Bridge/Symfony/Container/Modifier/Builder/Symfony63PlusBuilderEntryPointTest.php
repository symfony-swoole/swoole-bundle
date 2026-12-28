<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\Modifier\Builder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Modifier\Builder\Symfony63PlusBuilder;
use Symfony\Component\Filesystem\Filesystem;
use ZEngine\Reflection\ReflectionClass;

/**
 * The entry point of a cached container is what loads the `_Overridden` copy the wrapper extends, and
 * Symfony 8.2 writes it anew whenever it dumps a container it already has in the directory - the directory
 * is named after a hash of what is in it, so it is reused, wrapper and copy untouched.
 *
 * Each test runs in a process of its own: the container class it loads comes from a file that is deleted
 * with the rest of the cache directory, and a file that was included and is gone is something the rest of
 * the suite - InotifyHMR walking the included files - would trip over.
 */
#[CoversClass(Symfony63PlusBuilder::class)]
#[RunTestsInSeparateProcesses]
final class Symfony63PlusBuilderEntryPointTest extends TestCase
{
    private string $cacheDir;

    private string $namespace;

    private string $class;

    protected function setUp(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $this->cacheDir = sys_get_temp_dir() . '/swoole-bundle-entry-point-' . $suffix;
        $this->namespace = 'Container' . $suffix;
        $this->class = 'FixtureKernelContainer' . $suffix;
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->cacheDir);
    }

    public function testTheEntryPointLoadsTheCopyTheWrapperExtends(): void
    {
        $container = $this->writeContainer();

        new Symfony63PlusBuilder()->overrideGeneratedContainer($container, false);

        self::assertFileExists($this->overriddenFile());
        self::assertStringContainsString('extends ' . $this->class . '_Overridden', $this->containerSource());
        self::assertSame(1, $this->requireCount($this->entryPoint()));
    }

    /**
     * What Symfony 8.2 leaves behind when it dumps a container it has already: the wrapper and the copy stay in
     * their directory, and the entry point is plain again. Overriding such a container has to put the line back,
     * though the wrapper makes it look done.
     */
    public function testAnEntryPointRewrittenPlainByASecondDumpGetsItsLineBack(): void
    {
        $container = $this->writeContainer();
        $builder = new Symfony63PlusBuilder();
        $builder->overrideGeneratedContainer($container, false);
        file_put_contents($this->entryPoint(), $this->plainEntryPoint());
        self::assertSame(0, $this->requireCount($this->entryPoint()));

        $builder->overrideGeneratedContainer($container, false);

        self::assertSame(1, $this->requireCount($this->entryPoint()));
        self::assertStringContainsString('return new', (string) file_get_contents($this->entryPoint()));
    }

    /**
     * Every boot that finds the container overridden looks at the entry point, so a good one is left exactly as
     * it is - neither rewritten nor given the line twice.
     */
    public function testAnEntryPointThatLoadsTheCopyAlreadyIsLeftAlone(): void
    {
        $container = $this->writeContainer();
        $builder = new Symfony63PlusBuilder();
        $builder->overrideGeneratedContainer($container, false);
        $before = (string) file_get_contents($this->entryPoint());

        $builder->overrideGeneratedContainer($container, false);
        $builder->overrideGeneratedContainer($container, false);

        self::assertSame($before, (string) file_get_contents($this->entryPoint()));
        self::assertSame(1, $this->requireCount($this->entryPoint()));
    }

    /**
     * cache:clear warms up in a directory beside the cache, named like it but for a last character of `_`, and
     * the cache pools of that command make it anew once it was renamed into place. It holds no container.
     */
    public function testAWarmupDirectoryLeftBehindIsNotTakenForTheCache(): void
    {
        $leftBehind = substr($this->cacheDir, 0, -1) . '_';
        $container = $this->writeContainer();
        new Filesystem()->mkdir($leftBehind);

        try {
            $builder = new Symfony63PlusBuilder();
            $builder->overrideGeneratedContainer($container, false);
            $builder->overrideGeneratedContainerGetters($container);

            self::assertSame(['.', '..'], scandir($leftBehind));
        } finally {
            new Filesystem()->remove($leftBehind);
        }

        self::assertFileExists($this->overriddenFile());
        self::assertSame(1, $this->requireCount($this->entryPoint()));
    }

    private function writeContainer(): ReflectionClass
    {
        $directory = $this->cacheDir . '/' . $this->namespace;
        new Filesystem()->mkdir($directory);
        $containerFile = $directory . '/' . $this->class . '.php';
        file_put_contents($containerFile, sprintf(
            "<?php\n\nnamespace %s;\n\nclass %s extends \\Symfony\\Component\\DependencyInjection\\Container\n{\n}\n",
            $this->namespace,
            $this->class,
        ));
        file_put_contents($this->entryPoint(), $this->plainEntryPoint());

        require_once $containerFile;

        /** @var class-string $fqcn */
        $fqcn = $this->namespace . '\\' . $this->class;

        return new ReflectionClass($fqcn);
    }

    private function plainEntryPoint(): string
    {
        return sprintf(
            "<?php\n\n// This file has been auto-generated by the Symfony Dependency Injection Component"
            . " for internal use.\n\nreturn new \\%s\\%s();\n",
            $this->namespace,
            $this->class,
        );
    }

    private function entryPoint(): string
    {
        return $this->cacheDir . '/' . $this->class . '.php';
    }

    private function overriddenFile(): string
    {
        return $this->cacheDir . '/' . $this->namespace . '/' . $this->class . '_Overridden.php';
    }

    private function containerSource(): string
    {
        return (string) file_get_contents($this->cacheDir . '/' . $this->namespace . '/' . $this->class . '.php');
    }

    private function requireCount(string $file): int
    {
        return substr_count((string) file_get_contents($file), "require_once __DIR__.'/");
    }
}
