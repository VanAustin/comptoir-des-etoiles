<?php

namespace App\Controller\Api;

use App\Entity\Device;
use App\Entity\Order;
use App\Entity\OrderLine;
use App\Enum\OrderStatus;
use App\Repository\OrderRepository;
use App\Service\AuditLogger;
use App\Service\Revisions;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Suivi des commandes à la caisse : où en est la commande d'un client, et ce que cette caisse
 * doit encore remettre au comptoir. La caisse ne change jamais l'état d'une commande, seule la passe
 * (tablette cuisine) le fait : « Donné » est un champ à part. Jamais de montant ; des articles,
 * seulement ceux à remettre par cette caisse.
 */
#[IsGranted('ROLE_TILL')]
class TillTrackingController extends AbstractController
{
    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
    /** Colonne « À remettre au comptoir » : les dernières commandes seulement. */
    private const TO_HAND_OVER = 20;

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
            // Colonne « À remettre au comptoir » ; sans cuisine, tout est remis à l'encaissement
            'toHandOver' => null === $device->getTillLetter() || !$event->hasKitchen() ? [] : array_map(static fn (Order $o): array => [
                'uuid' => $o->getUuid(),
                'displayNumber' => $o->getDisplayNumber(),
                'tableNumber' => $o->getTableNumber(),
                'createdAt' => $o->getCreatedAt()->format(\DATE_ATOM),
                'lines' => array_map(static fn (OrderLine $l): array => ['label' => $l->getLabel(), 'quantity' => $l->getQuantity()], $o->getCounterLines()),
            ], $orders->findToHandOver($event, $device->getTillLetter(), self::TO_HAND_OVER)),
        ]);
    }

    /**
     * « Donné » : les articles du comptoir sont remis au client. Seulement par la caisse qui a encaissé.
     * L'état de la commande ne change pas. Déjà donné (réponse perdue, renvoi) : rien ne change.
     */
    #[Route('/api/till/orders/{uuid}/given', name: 'api_till_orders_given', requirements: ['uuid' => self::UUID], methods: ['POST'])]
    public function given(#[CurrentUser] Device $device, string $uuid, OrderRepository $orders, Revisions $revisions, AuditLogger $auditLogger): JsonResponse
    {
        $order = $orders->findOneInEvent($device->getEvent(), $uuid);
        if (null === $order) {
            return new JsonResponse(['error' => 'Commande introuvable.'], Response::HTTP_NOT_FOUND);
        }
        if ($order->getTillLetter() !== $device->getTillLetter()) {
            return new JsonResponse(['error' => \sprintf('La commande %s a été encaissée par une autre caisse.', $order->getDisplayNumber())], Response::HTTP_FORBIDDEN);
        }

        if (null === $order->getCounterGivenAt()) {
            if (OrderStatus::Cancelled === $order->getStatus() || [] === $order->getCounterLines()) {
                return new JsonResponse(['error' => \sprintf(OrderStatus::Cancelled === $order->getStatus() ? 'La commande %s a été annulée.' : 'La commande %s n\'a rien à remettre au comptoir.', $order->getDisplayNumber())], Response::HTTP_CONFLICT);
            }
            $order->markCounterGiven();
            $auditLogger->log('order.counter_given', 'order:'.$order->getId().' '.$order->getDisplayNumber(), after: ['givenAt' => $order->getCounterGivenAt()?->format(\DATE_ATOM)], actor: $device);
            $revisions->flushOrders($device->getEvent());
        }

        return new JsonResponse([
            'uuid' => $order->getUuid(),
            'displayNumber' => $order->getDisplayNumber(),
            'status' => $order->getStatus()->value,
            'givenAt' => $order->getCounterGivenAt()?->format(\DATE_ATOM),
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
            // Dernier changement d'état
            'updatedAt' => $order->getUpdatedAt()->format(\DATE_ATOM),
            'mine' => $order->getTillLetter() === $device->getTillLetter(),
            // Service à table : un bénévole apporte le plat, pas de remise au comptoir
            'tableNumber' => $order->getTableNumber(),
        ];
    }
}
