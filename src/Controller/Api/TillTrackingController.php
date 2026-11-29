<?php

namespace App\Controller\Api;

use App\Entity\Device;
use App\Entity\Order;
use App\Repository\OrderRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Suivi des commandes à la caisse, en lecture seule : où en est la commande d'un client.
 * La caisse ne change jamais l'état d'une commande, seule la passe (tablette cuisine) le fait.
 * Numéros et états seulement, ni montant ni article : le détail des commandes reste à la cuisine.
 */
#[IsGranted('ROLE_TILL')]
class TillTrackingController extends AbstractController
{
    #[Route('/api/till/orders', name: 'api_till_orders', methods: ['GET'])]
    public function orders(#[CurrentUser] Device $device, Request $request, PollResponse $poll, OrderRepository $orders): Response
    {
        $event = $device->getEvent();

        return $poll->create($request, $event, false, static fn (): array => [
            // Toutes les caisses, commandes en cours : résumé de l'en-tête et commandes avant la nouvelle
            'orders' => array_map(static fn (Order $o): array => self::describe($o, $device), $orders->findOpen($event)),
            // Cette caisse seulement, toutes étapes : « où en est ma B12 ? »
            'mine' => array_map(static fn (Order $o): array => [
                'displayNumber' => $o->getDisplayNumber(),
                'status' => $o->getStatus()->value,
                'tableNumber' => $o->getTableNumber(),
                'createdAt' => $o->getCreatedAt()->format(\DATE_ATOM),
                'updatedAt' => $o->getUpdatedAt()->format(\DATE_ATOM),
            ], null === $device->getTillLetter() ? [] : $orders->findAllStepsForEvent($event, $device->getTillLetter())),
        ]);
    }

    /** @return array<string, mixed> */
    private static function describe(Order $order, Device $device): array
    {
        return [
            'uuid' => $order->getUuid(),
            'displayNumber' => $order->getDisplayNumber(),
            'status' => $order->getStatus()->value,
            'createdAt' => $order->getCreatedAt()->format(\DATE_ATOM),
            // Dernier changement d'état : pour une commande prête, l'heure où elle l'est devenue
            'updatedAt' => $order->getUpdatedAt()->format(\DATE_ATOM),
            'mine' => $order->getTillLetter() === $device->getTillLetter(),
            // Service à table : un bénévole apporte le plat, pas de remise au comptoir
            'tableNumber' => $order->getTableNumber(),
        ];
    }
}
