<?php

namespace App\Controller\Admin;

use App\Controller\Api\PollResponse;
use App\Entity\Order;
use App\Repository\EventRepository;
use App\Repository\OrderRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * « En direct » : toutes les commandes de l'événement actif, pour le ou la responsable,
 * sur un téléphone. Lecture seule : aucune action possible, ni à l'écran ni sur le serveur
 * (routes en GET seulement). Mise à jour par la même interrogation que la cuisine (ETag, 304).
 */
#[IsGranted('ROLE_ADMIN')]
class LiveController extends AbstractController
{
    #[Route('/admin/direct', name: 'admin_live', methods: ['GET'])]
    public function index(EventRepository $events): Response
    {
        return $this->render('admin/live/index.html.twig', ['event' => $events->findActive()]);
    }

    #[Route('/admin/direct/commandes', name: 'admin_live_orders', methods: ['GET'])]
    public function orders(Request $request, EventRepository $events, OrderRepository $orders, PollResponse $poll): Response
    {
        $event = $events->findActive();
        if (null === $event) {
            return new JsonResponse(['error' => 'Aucun événement actif. Activez l\'événement du jour dans « Événements ».'], Response::HTTP_NOT_FOUND, ['Cache-Control' => 'no-cache, private']);
        }

        return $poll->create($request, $event, false, static fn (): array => [
            // Numéros, étapes, tables et heures : ni montant ni article
            'orders' => array_map(static fn (Order $o): array => [
                'displayNumber' => $o->getDisplayNumber(),
                'status' => $o->getStatus()->value,
                'tableNumber' => $o->getTableNumber(),
                'createdAt' => $o->getCreatedAt()->format(\DATE_ATOM),
                // Dernier changement d'étape : heure de départ d'une commande partie
                'updatedAt' => $o->getUpdatedAt()->format(\DATE_ATOM),
            ], $orders->findAllStepsForEvent($event)),
        ]);
    }
}
