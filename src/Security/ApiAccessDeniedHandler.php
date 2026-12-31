<?php

namespace App\Security;

use App\Entity\Device;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;

/**
 * Tablette authentifiée, mais son rôle n'autorise pas cette action
 * (par exemple une tablette d'affichage qui tente de créer une commande), ou son événement n'est
 * pas actif : code « event_not_active », la tablette affiche alors son écran d'attente.
 */
class ApiAccessDeniedHandler implements AccessDeniedHandlerInterface
{
    public const EVENT_NOT_ACTIVE = 'event_not_active';

    public function __construct(
        private readonly Security $security,
    ) {
    }

    public function handle(Request $request, AccessDeniedException $accessDeniedException): Response
    {
        $device = $this->security->getUser();
        if ($device instanceof Device && !$device->getEvent()->isActive()) {
            return new JsonResponse([
                'error' => \sprintf('« %s » n\'est pas l\'événement actif : cette tablette attend son ouverture.', $device->getEvent()->getName()),
                'code' => self::EVENT_NOT_ACTIVE,
            ], Response::HTTP_FORBIDDEN);
        }
        if ($device instanceof Device && !$device->isRoleAvailable()) {
            return new JsonResponse(['error' => 'Cet événement est sans cuisine : cette tablette n\'a rien à afficher. Seules les caisses fonctionnent.'], Response::HTTP_FORBIDDEN);
        }

        return new JsonResponse(['error' => 'Cette tablette n\'a pas le droit de faire cette action.'], Response::HTTP_FORBIDDEN);
    }
}
