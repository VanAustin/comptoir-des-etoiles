<?php

namespace App\Controller\Api;

use App\Entity\Device;
use App\Entity\Order;
use App\Enum\OrderStatus;
use App\Repository\OrderRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** API des tablettes « affichage » (écran Arrivées) : les numéros en préparation, rien d'autre. */
#[IsGranted('ROLE_DISPLAY')]
class BoardController extends AbstractController
{
    #[Route('/api/board', name: 'api_board', methods: ['GET'])]
    public function board(#[CurrentUser] Device $device, Request $request, PollResponse $poll, OrderRepository $orders): Response
    {
        $event = $device->getEvent();

        return $poll->create($request, $event, false, static fn (): array => self::numbers($orders->findOpen($event)));
    }

    /**
     * Commandes au comptoir lues aux cuisiniers, de la plus ancienne à la plus récente. Aucune étape
     * ne dit qu'un plat est prêt : la passe appelle le client à voix haute.
     *
     * @param list<Order> $open
     *
     * @return array{preparing: list<string>}
     */
    private static function numbers(array $open): array
    {
        // À table, le client n'attend pas son numéro à l'écran
        $shown = array_filter($open, static fn (Order $o): bool => OrderStatus::Announced === $o->getStatus()->stage() && null === $o->getTableNumber());

        return ['preparing' => array_values(array_map(static fn (Order $o): string => $o->getDisplayNumber(), $shown))];
    }
}
