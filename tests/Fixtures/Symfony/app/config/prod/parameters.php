<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    $parameters = $containerConfigurator->parameters();

    // With the leading dot: since Symfony 6.3 the kernel reads only this name, as a build parameter. Without
    // the dot it set nothing, and the factories were in files of their own here as everywhere else.
    $parameters->set('.container.dumper.inline_factories', true);
};
