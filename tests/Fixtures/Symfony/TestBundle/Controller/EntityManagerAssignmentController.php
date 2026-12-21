<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectManagerDecorator;
use ReflectionProperty;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\ContextualProxy;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouterInterface;

final readonly class EntityManagerAssignmentController
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    /**
    /**
     * Uses no entity manager, and tells whether the request holds one from the pool all the same. Its service
     * argument goes through Symfony's EntityValueResolver, which asks the Doctrine registry whether RouterInterface
     * is an entity.
     */
    #[Route(path: '/entity-manager-assigned', methods: ['GET'])]
    public function assigned(RouterInterface $router): JsonResponse
    {
        $entityManager = $this->entityManager;

        // the resetter bundle wraps the pool proxy in a decorator of its own
        while ($entityManager instanceof ObjectManagerDecorator) {
            $entityManager = new ReflectionProperty(ObjectManagerDecorator::class, 'wrapped')->getValue($entityManager);
        }

        if (!$entityManager instanceof ContextualProxy) {
            return new JsonResponse(['pooled' => false, 'assigned' => false]);
        }

        return new JsonResponse([
            'pooled' => true,
            'assigned' => $entityManager->getServicePool()->getAssigned() !== null,
        ]);
    }
}
