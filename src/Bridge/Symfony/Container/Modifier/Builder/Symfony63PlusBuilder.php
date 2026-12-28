<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Modifier\Builder;

use Assert\Assertion;
use ReflectionMethod as CoreReflectionMethod;
use RuntimeException;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\ContainerConstants;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\BlockingContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ContainerSourceCodeExtractor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\LazyObjects;
use Symfony\Component\Config\ConfigCache;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Filesystem\Filesystem;
use ZEngine\Reflection\ReflectionClass;
use ZEngine\Reflection\ReflectionMethod;

/**
 * @phpstan-import-type ContainerMethodInternals from ContainerSourceCodeExtractor
 */
final class Symfony63PlusBuilder implements Builder
{
    /**
     * Enough of a generated file to reach its `class X extends Y` line. Every file this reads - the
     * container itself and the per-service factories - opens with a namespace, a handful of use
     * statements and a docblock; the include_once calls that make these files long live inside the
     * method body, well past the declaration.
     */
    private const int CLASS_DECLARATION_LOOKAHEAD_BYTES = 2048;

    public function overrideGeneratedContainer(ReflectionClass $reflContainer, bool $isDebug): void
    {
        $fs = new Filesystem();

        $containerFqcn = $reflContainer->getName();
        $overriddenFqcn = $containerFqcn . '_Overridden';
        $classParts = explode('\\', $containerFqcn);
        $containerClass = array_pop($classParts);
        $overriddenClass = $containerClass . '_Overridden';
        $containerFile = $reflContainer->getFileName();

        Assertion::string($containerFile, 'Could not get container file name from reflection.');
        $cacheDir = $this->getCacheDir($reflContainer);

        $overriddenFile = $cacheDir . DIRECTORY_SEPARATOR . str_replace(
            '\\',
            DIRECTORY_SEPARATOR,
            $overriddenFqcn
        ) . '.php';

        // Asking whether the live file is already the wrapper, not whether the _Overridden copy exists.
        //
        // The two can disagree, and silently. Symfony re-dumps into the same directory whenever it
        // decides the container is stale - the namespace is derived from the container, so a rebuild
        // lands on the same name - and it writes the plain generated file straight over the wrapper.
        // The _Overridden copy survives, because Symfony knows nothing about it. Keying off that copy
        // therefore reads "already done" for a container that has just lost every mutex this builder
        // put in it, and never repairs it: the application runs on with no lock around first
        // instantiation, for as long as that cache directory lives.
        //
        // Requiring the copy to exist as well, because a wrapper whose parent has been deleted is not
        // a container that works.
        //
        // The entry point is looked at on this path as well. Symfony 8.2 names the container directory after a
        // hash of what is in it and reuses one that exists, filling in only the files it is missing - so a
        // container that is dumped again keeps the wrapper and the _Overridden copy in that directory, while
        // its entry point is written anew, plain, without the require_once that loads the copy. Nothing
        // would load it then, and the wrapper extends a class that does not exist.
        if (file_exists($overriddenFile) && $this->isAlreadyOverridden($containerFile, $overriddenClass)) {
            $this->overrideCachedEntrypoint($fs, $cacheDir, $containerClass, $overriddenFqcn, $isDebug);

            return;
        }

        if (!$fs->exists($containerFile)) {
            throw new RuntimeException(sprintf('Container file "%s" does not exist.', $containerFile));
        }

        $containerSource = file_get_contents($containerFile);

        if ($containerSource === false) {
            throw new RuntimeException(sprintf('Could not read container file "%s".', $containerFile));
        }

        $codeExtractor = new ContainerSourceCodeExtractor($containerSource);
        $overriddenSource = LazyObjectCodeRewriter::rewrite(LazyClosureCodeRewriter::rewrite(
            $this->callGettersThroughWrappers(
                str_replace('class ' . $containerClass, 'class ' . $overriddenClass, $containerSource),
            ),
        ));

        // dump opcache.blacklist_filename
        $blacklistFile = implode(
            DIRECTORY_SEPARATOR,
            [$cacheDir, ContainerConstants::PARAM_CACHE_FOLDER, 'opcache', 'blacklist.txt']
        );
        $blacklistFiles = [$containerFile, $overriddenFile];
        $blacklistFileContent = implode(PHP_EOL, $blacklistFiles) . PHP_EOL;
        $fs->dumpFile($blacklistFile, $blacklistFileContent);

        // methods override
        $ignoredMethods = $this->getIgnoredGetters();
        $methods = $reflContainer->getMethods(CoreReflectionMethod::IS_PROTECTED);
        $methodsCodes = [];

        if (!$reflContainer->hasMethod('createProxy')) {
            $methodsCodes[] = $this->generateOverriddenCreateProxy();
        }

        $methodsCodes[] = $this->generateOverridenLoad($reflContainer);

        foreach ($methods as $method) {
            $methodName = $method->getName();

            if (isset($ignoredMethods[$methodName]) || !str_starts_with($methodName, 'get')) {
                continue;
            }

            $methodsCodes[] = $this->generateOverriddenGetter($method, $codeExtractor);
        }

        $namespace = $reflContainer->getNamespaceName();
        $modifierClassToUse = self::class;
        $methodsCode = implode(PHP_EOL . PHP_EOL, $methodsCodes);
        $newContainerSource = <<<EOF
            <?php

            namespace $namespace;

            use $modifierClassToUse;

            class $containerClass extends $overriddenClass
            {
                protected \$lazyInitializedShared = [];

            $methodsCode
            }
            EOF;

        // No copy before it: dumpFile writes the whole file anyway, and a copy is a second, non-atomic
        // write of content nobody ever reads.
        $fs->dumpFile($overriddenFile, $overriddenSource);
        $fs->dumpFile($containerFile, $newContainerSource);
        $this->overrideCachedEntrypoint($fs, $cacheDir, $containerClass, $overriddenFqcn, $isDebug);
    }

    public function overrideGeneratedContainerGetters(ReflectionClass $reflContainer): void
    {
        $fs = new Filesystem();
        $cacheDir = $this->getCacheDir($reflContainer);
        $containerNamespace = $reflContainer->getNamespaceName();
        $containerDirectory = $cacheDir . DIRECTORY_SEPARATOR . $containerNamespace;
        $files = scandir($containerDirectory);

        if ($files === false) {
            throw new RuntimeException(sprintf('Could not read container directory "%s".', $containerDirectory));
        }

        // Ending in .php as well as starting with get, because a directory being written by another process
        // holds its temporary files too - Filesystem::dumpFile() writes `getFooService.php6ee1r0` and
        // renames it into place - and those are gone by the time this would read them.
        $filteredFiles = array_filter(
            $files,
            static fn(string $fileName): bool => str_starts_with($fileName, 'get') && str_ends_with($fileName, '.php'),
        );

        foreach ($filteredFiles as $fileName) {
            $class = str_replace('.php', '', $fileName);
            $this->generateOverriddenDoInExtension($fs, $containerDirectory, $fileName, $class, $containerNamespace);
        }
    }

    private function generateOverriddenCreateProxy(): string
    {
        return <<<'EOF'
                        protected function createProxy($class, \Closure $factory)
                        {
                            self::$mutex->acquire();

                            try {
                                $return = parent::createProxy($class, $factory);
                            } finally {
                                self::$mutex->release();
                            }

                            return $return;
                        }
            EOF;
    }

    private function generateOverridenLoad(ReflectionClass $reflContainer): string
    {
        $loadRefl = $reflContainer->getMethod('load');

        if ($loadRefl->getDeclaringClass()->getName() === Container::class) {
            return self::generateOverrideOriginalContainerLoad();
        }

        return self::generateOverridenGeneratedLoad();
    }

    /**
     * The `mixed` return type is Symfony 8's, and is allowed over Symfony 7's untyped load() as well.
     */
    private static function generateOverrideOriginalContainerLoad(): string
    {
        return <<<'EOF'
                protected function load(string $file): mixed
                {
                    self::$mutex->acquire();

                    try {
                        $overriddenLoad = str_replace('.php', '__Overridden.php', $file);
                        require_once $overriddenLoad;

                        $return = parent::load($file);
                    } finally {
                        self::$mutex->release();
                    }

                    return $return;
                }
            EOF;
    }

    private static function generateOverridenGeneratedLoad(): string
    {
        return <<<'EOF'
                protected function load($file, $lazyLoad = true): mixed
                {
                    self::$mutex->acquire();

                    try {
                        $fileToLoad = $file;
                        $class = self::$buildContainerNs.'\\'.$file;
                        if ('.' === $file[-4]) {
                            $class = substr($class, 0, -4);
                        } else {
                            $fileToLoad .= '.php';
                        }

                        $overriddenLoad = str_replace('.php', '__Overridden.php', $fileToLoad);
                        require_once $overriddenLoad;

                        $return = parent::load($file, $lazyLoad);
                    } finally {
                        self::$mutex->release();
                    }

                    return $return;
                }
            EOF;
    }

    private function overrideCachedEntrypoint(
        Filesystem $fs,
        string $cacheDir,
        string $containerClass,
        string $overriddenFqcn,
        bool $isDebug,
    ): void {
        $cache = new ConfigCache($cacheDir . '/' . $containerClass . '.php', $isDebug);
        $cachePath = $cache->getPath();

        if (!file_exists($cachePath)) {
            throw new RuntimeException('Generated cached entry point file is missing.');
        }

        $content = file_get_contents($cachePath);

        if ($content === false) {
            throw new RuntimeException('Could not read generated cached file.');
        }

        $overriddenFile = str_replace('\\', DIRECTORY_SEPARATOR, $overriddenFqcn) . '.php';

        // Done already - the entry point is looked at on every boot that finds the container overridden
        if (str_contains($content, sprintf("require_once __DIR__.'/%s';", $overriddenFile))) {
            return;
        }

        $header = <<<'EOF'
            <?php

            EOF;

        $newHeader = <<<EOF
            <?php

            require_once __DIR__.'/$overriddenFile';

            EOF;

        $replacedContent = str_replace($header, $newHeader, $content);
        $fs->dumpFile($cachePath, $replacedContent);
    }

    private function generateOverriddenGetter(ReflectionMethod $method, ContainerSourceCodeExtractor $extractor): string
    {
        $methodName = $method->getName();
        $internals = $extractor->getContainerInternalsForMethod($method);

        if (isset($internals['type']) && $internals['type'] === 'factories') {
            $internals = [];
        }

        // Every getter takes the container; the factory of a lazy service takes $lazyLoad as well.
        return $method->getNumberOfParameters() > 1
            ? $this->generateLazyGetter(
                $methodName,
                $internals,
                $this->isInitializedWhenMade($extractor->getMethodCode($method)),
            )
            : $this->generateCasualGetter($methodName, $internals);
    }

    /**
     * Makes the getters of the `_Overridden` copy call one another through the wrappers this builder puts
     * over them, as the factory files do with `static::do(`.
     *
     * Symfony's getters call each other as `self::getFooService($container)`, and `self::` in the copy is the
     * copy: a service built as a dependency of another one went straight to Symfony's getter, past the
     * wrapper and whatever it adds - the check for an instance already built, and the initialization of a
     * lazy service. `static::` is the wrapper, as long as the call came through it, which every call from
     * the container does.
     */
    private function callGettersThroughWrappers(string $source): string
    {
        $rewritten = preg_replace('/\bself::(get\w+Service)\(/', 'static::$1(', $source);

        if ($rewritten === null) {
            throw new RuntimeException(sprintf('Could not rewrite the container getters: %s', preg_last_error_msg()));
        }

        return $rewritten;
    }

    /**
     * Whether the lazy service a factory makes has to be initialized there and then: a lazy object other than
     * the ones {@see LazyObjectCodeRewriter} puts into the factory, which are safe to initialize on first use
     * and stay lazy.
     *
     * `if (true === $lazyLoad)` is Symfony's own marker for the factory of a lazy service: the branch that
     * hands out the lazy object.
     */
    private function isInitializedWhenMade(string $factoryCode): bool
    {
        return str_contains($factoryCode, 'if (true === $lazyLoad)')
            && !LazyObjectCodeRewriter::makesOnlySafeLazyObjects($factoryCode);
    }

    /**
     * @param ContainerMethodInternals $internals
     */
    private function generateLazyGetter(string $methodName, array $internals, bool $isInitializedWhenMade): string
    {
        $sharedCheck = PHP_EOL;
        $registry = null;

        if (!empty($internals)) {
            Assertion::keyExists($internals, 'key');
            Assertion::keyExists($internals, 'type');

            $arrayKey = "['{$internals['key']}']" . (isset($internals['key2']) ? "['{$internals['key2']}']" : '');
            $registry = "\$container->{$internals['type']}{$arrayKey}";
            // See the note in buildProxifiedServiceFactory(): only the literal `true` asks for the lazy
            // instance. A native lazy ghost's initializer passes the proxy object here and needs the
            // factory to run __construct() on it, and an object is truthy.
            $sharedCheck = <<<EOF
                                        if (isset({$registry})) {
                                            if (\$lazyLoad === true) {
                                                return {$registry};
                                            } elseif (\$lazyLoad === false
                                                && isset(\$container->lazyInitializedShared['$methodName'])
                                            ) {
                                                return \$container->lazyInitializedShared['$methodName'];
                                            }
                                        }

                EOF;
        }

        [$beforeFactory, $afterFactory] = $isInitializedWhenMade
            ? $this->generateLazyServiceInitialization($methodName, $registry)
            : ['', ''];

        return <<<EOF
                    protected static function $methodName(\$container, \$lazyLoad = true) {
                        // this might be a weird SF container bug or idk... but SF container keeps calling
                        // this factory method with service id
                        if (is_string(\$lazyLoad)) {
                            \$lazyLoad = true;
                        }

            {$sharedCheck}
                        try {
                            self::\$mutex->acquire();
            {$sharedCheck}
            {$beforeFactory}
                            \$return = parent::{$methodName}(\$container, \$lazyLoad);
            {$afterFactory}
                            if (\$lazyLoad === false) \$container->lazyInitializedShared['$methodName'] = \$return;
                        } finally {
                            self::\$mutex->release();
                        }

                        return \$return;
                    }
            EOF;
    }

    /**
     * @param ContainerMethodInternals $internals
     */
    private function generateCasualGetter(string $methodName, array $internals): string
    {
        $sharedCheck = PHP_EOL;

        if (!empty($internals)) {
            Assertion::keyExists($internals, 'key');
            Assertion::keyExists($internals, 'type');

            $arrayKey = "['{$internals['key']}']" . (isset($internals['key2']) ? "['{$internals['key2']}']" : '');
            $sharedCheck = <<<EOF

                                        if (isset(\$container->{$internals['type']}{$arrayKey})) {
                                            return \$container->{$internals['type']}{$arrayKey};
                                        }

                EOF;
        }

        return <<<EOF
                    protected static function $methodName(\$container) {
            {$sharedCheck}
                        try {
                            self::\$mutex->acquire();
            {$sharedCheck}
                            \$return = parent::{$methodName}(\$container);
                        } finally {
                            self::\$mutex->release();
                        }

                        return \$return;
                    }
            EOF;
    }

    private function generateOverriddenDoInExtension(
        Filesystem $fs,
        string $containerDir,
        string $fileToLoad,
        string $class,
        string $namespace,
    ): void {
        $fullPath = $containerDir . DIRECTORY_SEPARATOR . $fileToLoad;

        if (str_contains($fullPath, '__Overridden.php') || str_contains($class, '__Overridden')) {
            return;
        }

        $fullOverriddenPath = str_replace('.php', '__Overridden.php', $fullPath);
        $overriddenClass = $class . '__Overridden';

        // Same test as in overrideGeneratedContainer(), for the same reason and the same failure: a
        // re-dump overwrites these factories with the plain generated versions and leaves their
        // __Overridden copies behind.
        if (file_exists($fullOverriddenPath) && $this->isAlreadyOverridden($fullPath, $overriddenClass)) {
            return;
        }
        $overriddenFqcn = $namespace . '\\' . $overriddenClass;
        $origContent = file_get_contents($fullPath);

        if ($origContent === false) {
            throw new RuntimeException('Could not read original generated cached file.');
        }

        $codeExtractor = new ContainerSourceCodeExtractor($origContent);
        $overriddenContent = str_replace($class, $overriddenClass, $origContent);
        $overriddenContent = str_replace('self::do(', 'static::do(', $overriddenContent);
        $overriddenContent = LazyClosureCodeRewriter::rewrite($overriddenContent);
        $overriddenContent = LazyObjectCodeRewriter::rewrite($overriddenContent);
        // Written, not renamed into place. The rename that used to be here moved the generated factory out
        // of the way and was then overwritten by this same dump, so its only lasting effect was a moment in
        // which the path Symfony's container includes did not exist at all - long enough for another process
        // to fail on it. The factory below replaces it in one atomic write instead.
        $fs->dumpFile($fullOverriddenPath, $overriddenContent);
        require_once $fullOverriddenPath;
        $reflClass = new ReflectionClass($overriddenFqcn);
        /** @var ReflectionMethod $reflMethod */
        $reflMethod = $reflClass->getMethod('do');
        $codeExtractor = new ContainerSourceCodeExtractor($overriddenContent);
        $internals = $codeExtractor->getContainerInternalsForMethod($reflMethod);
        $sharedCheck = '';
        $registry = null;

        if (!empty($internals)) {
            Assertion::keyExists($internals, 'key');
            Assertion::keyExists($internals, 'type');

            $arrayKey = "['{$internals['key']}']" . (isset($internals['key2']) ? "['{$internals['key2']}']" : '');
            $registry = "\$container->{$internals['type']}{$arrayKey}";
            // Only the literal `true` means "hand back the lazy instance". Symfony calls the factory a
            // third way as well: a native lazy ghost's initializer passes the *proxy object* as
            // $lazyLoad and expects the factory to run __construct() on it. An object is truthy, so a
            // plain if ($lazyLoad) returned the still-uninitialized ghost and the constructor never ran,
            // leaving the promoted properties unset - "Typed property X must not be accessed before
            // initialization", thrown from inside the service's own methods.
            $sharedCheck = <<<EOF
                if (isset(\$container->{$internals['type']}{$arrayKey})) {
                    if (\$lazyLoad === true) {
                        return \$container->{$internals['type']}{$arrayKey};
                    } elseif (\$lazyLoad === false && isset(\$container->lazyInitializedShared['$overriddenClass'])) {
                        return \$container->lazyInitializedShared['$overriddenClass'];
                    }
                }

                EOF;
        }

        [$beforeFactory, $afterFactory] = $this->isInitializedWhenMade($overriddenContent)
            ? $this->generateLazyServiceInitialization($overriddenClass, $registry)
            : ['', ''];

        $newContent = <<<EOF
            <?php

            namespace $namespace;

            /**
             * @internal This class has been auto-generated by Swoole bundle.
             */
            class $class extends $overriddenClass
            {
                public static function do(\$container, \$lazyLoad = true)
                {
                    // Symfony sometimes calls the factory with the service id instead of a flag; it
                    // means the same as `true`, and normalising here keeps the strict comparisons
                    // below honest about the one case that is genuinely different - a lazy ghost
                    // handing us the proxy object to construct.
                    if (is_string(\$lazyLoad)) {
                        \$lazyLoad = true;
                    }

                    $sharedCheck

                    try {
                        \$container::\$mutex->acquire();

                        $sharedCheck
                        $beforeFactory
                        \$return = parent::do(\$container, \$lazyLoad);
                        $afterFactory
                        if (\$lazyLoad === false && property_exists(\$container, 'lazyInitializedShared')) {
                            \$container->lazyInitializedShared['$overriddenClass'] = \$return;
                        }
                    } finally {
                        \$container::\$mutex->release();
                    }

                    return \$return;
                }
            }
            EOF;
        $fs->dumpFile($fullPath, $newContent);

        require_once $fullOverriddenPath;
        require_once $fullPath;
    }

    /**
     * The code the factory of a lazy service gets around the call making the lazy object, which initializes
     * the object before anything else can reach it. For a lazy object the bundle does not know.
     *
     * The lazy objects Symfony itself generates do not come here: {@see LazyObjectCodeRewriter} replaces each
     * with one of the bundle's, which is safe to initialize on first use, and they stay lazy. What does is a
     * lazy object made in another way - by a proxy dumper of an application's own, or by a Symfony that
     * generates them differently than the ones the rewrite was written for.
     *
     * Such an object cannot be trusted to initialize safely once it has been handed out: PHP marks a native
     * lazy object initialized before running the initializer, on the object and not on the coroutine, so a
     * coroutine touching it while another one is inside the initializer and has yielded reads properties the
     * constructor has not set yet. It is therefore initialized here, while the container mutex is held -
     * which gives up the laziness, the price of the service being whole for every coroutine.
     *
     * Symfony has already stored the object in the container by then, and some code reads it from there without
     * the mutex: a service locator, a lazy closure's initializer, BlockingContainer::get() when no get() is in
     * progress. So it is taken out of the container while it is initialized, and put back once it is whole -
     * as the factory of a service that is not lazy stores it only once it is constructed. A coroutine that
     * comes in meanwhile does not find it, and waits for the mutex. The one coroutine holding the mutex finds
     * it in lazyServicesBeingInitialized instead: the initialization itself may need the service, through a
     * circular reference, which is what making a service lazy is for.
     *
     * Only `$lazyLoad === true` makes the lazy object. Called with the object, the factory is the initializer
     * constructing it; with `false`, it builds the object a lazy proxy forwards to.
     *
     * @return array{string, string} the code to run before the factory call, and after it
     */
    private function generateLazyServiceInitialization(string $initializationKey, ?string $registry): array
    {
        $lazyObjects = '\\' . LazyObjects::class;

        if ($registry === null) {
            // a service that is not shared: nothing else ever reaches the object this call makes
            return ['', <<<EOF
                if (\$lazyLoad === true && {$lazyObjects}::isUninitialized(\$return)) {
                    {$lazyObjects}::initialize(\$return);
                }
                EOF];
        }

        $beforeFactory = <<<EOF
            if (\$lazyLoad === true && isset(\$container->lazyServicesBeingInitialized['$initializationKey'])) {
                return \$container->lazyServicesBeingInitialized['$initializationKey'];
            }
            EOF;
        $afterFactory = <<<EOF
            if (\$lazyLoad === true && {$lazyObjects}::isUninitialized(\$return)) {
                unset({$registry});
                \$container->lazyServicesBeingInitialized['$initializationKey'] = \$return;

                try {
                    {$lazyObjects}::initialize(\$return);
                } finally {
                    unset(\$container->lazyServicesBeingInitialized['$initializationKey']);
                }

                {$registry} = \$return;
            }
            EOF;

        return [$beforeFactory, $afterFactory];
    }

    /**
     * Whether the file at this path is the wrapper this builder writes, rather than the plain file
     * Symfony generated.
     *
     * Told apart by what the class extends: everything this builder writes extends the `_Overridden`
     * copy it made, and nothing Symfony generates does - its factories extend the container, and the
     * container extends {@see BlockingContainer}.
     *
     * Read as a bounded prefix rather than whole: a container directory holds a file per service, and
     * this runs over all of them on every boot.
     */
    private function isAlreadyOverridden(string $filePath, string $overriddenClass): bool
    {
        $head = @file_get_contents($filePath, false, null, 0, self::CLASS_DECLARATION_LOOKAHEAD_BYTES);

        if ($head === false) {
            return false;
        }

        return str_contains($head, 'extends ' . $overriddenClass);
    }

    /**
     * @return array<string>
     */
    private function getIgnoredGetters(): array
    {
        $reflBlockingContainer = new ReflectionClass(BlockingContainer::class);
        $methods = $reflBlockingContainer->getMethods(CoreReflectionMethod::IS_PROTECTED);
        $methodNames = array_map(static fn(ReflectionMethod $method): string => $method->getName(), $methods);
        $methodNames = array_merge($methodNames, get_class_methods(BlockingContainer::class));
        $getters = array_filter(
            $methodNames,
            static fn(string $methodName): bool => str_starts_with($methodName, 'get')
        );
        $getters[] = 'getDefaultParameters';

        return array_flip($getters);
    }

    /**
     * The directory the container was loaded from, which holds its entry point and the directory of its files.
     *
     * Asked of the container and not of the kernel, whose answer is another one during cache:clear: that boots
     * the kernel into a directory beside the cache, named like it but for a last character of `_`, and renames
     * it into place. Whether that directory exists says nothing. The cache pools of the command save what they
     * hold when it ends, after the rename, into the directory they were made for - which makes it anew, with
     * nothing in it but their files, and there it stays.
     */
    private function getCacheDir(ReflectionClass $reflContainer): string
    {
        $containerFile = $reflContainer->getFileName();
        Assertion::string($containerFile, 'Could not get container file name from reflection.');

        return dirname($containerFile, substr_count($reflContainer->getName(), '\\') + 1);
    }
}
