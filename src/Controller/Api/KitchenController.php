<?php

namespace App\Controller\Api;

use App\Entity\Device;
use App\Entity\Order;
use App\Entity\OrderLine;
use App\Entity\Product;
use App\Enum\LineKind;
use App\Enum\OrderStatus;
use App\Repository\OrderRepository;
use App\Repository\ProductRepository;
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
 * API des tablettes « cuisine » (la passe) : lire les commandes en cours, faire avancer leur état.
 * C'est le seul poste qui change l'état d'une commande : la caisse encaisse, elle ne touche plus à la commande.
 */
#[IsGranted('ROLE_KITCHEN')]
class KitchenController extends AbstractController
{
    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /**
     * Liste complète des commandes en cours, à chaque fois : une tablette qui a
     * manqué une réponse se recale toute seule à la suivante.
     */
    #[Route('/api/orders', name: 'api_orders_open', methods: ['GET'])]
    public function open(#[CurrentUser] Device $device, Request $request, PollResponse $poll, OrderRepository $orders, ProductRepository $products): Response
    {
        $event = $device->getEvent();

        // Noms des articles dans les formules : dépend aussi du menu
        return $poll->create($request, $event, true, static function () use ($event, $orders, $products): array {
            $list = $products->findAllForEvent($event);
            $names = self::productNames($list);

            // Parties récemment : la tablette masque elle-même celles qui dépassent le délai (une 304 ne renvoie rien)
            $since = new \DateTimeImmutable(\sprintf('-%d minutes', OrderStatus::RETURN_MINUTES));

            return [
                // Bouton « Épuisés (2) » ; la liste vient de /api/products
                'soldOutCount' => \count(array_filter($list, static fn (Product $p): bool => !$p->isArchived() && !$p->isFormula() && $p->isSoldOut())),
                'orders' => array_map(static fn (Order $o): array => self::describe($o, $names), $orders->findOpen($event)),
                'recent' => array_map(static fn (Order $o): array => self::describe($o, $names), $orders->findRecentlyServedFromKitchen($event, $since)),
            ];
        });
    }

    /**
     * Fait avancer une commande : new → announced → served. Corps : {"status": "announced"}.
     * « prep » et « ready » ne sont plus demandés : anciennes étapes, qui suivent le même chemin.
     * Demander l'état où elle est déjà ne change rien (deux tablettes cuisine).
     */
    #[Route('/api/orders/{uuid}/status', name: 'api_orders_status', requirements: ['uuid' => self::UUID], methods: ['POST'])]
    public function status(#[CurrentUser] Device $device, string $uuid, Request $request, OrderRepository $orders, ProductRepository $products, Revisions $revisions): JsonResponse
    {
        try {
            $next = OrderStatus::tryFrom($request->toArray()['status'] ?? '');
        } catch (\Throwable) {
            $next = null;
        }
        if (OrderStatus::Announced !== $next && OrderStatus::Served !== $next) {
            return new JsonResponse(['error' => 'État demandé inconnu. Valeurs possibles : announced, served.'], Response::HTTP_BAD_REQUEST);
        }

        $event = $device->getEvent();
        $order = $orders->findOneInEvent($event, $uuid);
        if (null === $order) {
            return new JsonResponse(['error' => 'Commande introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $current = $order->getStatus();
        // Une ancienne commande « ready » est déjà « Annoncée »
        if ($current->stage() !== $next) {
            if (!$current->canAdvanceTo($next)) {
                $names = self::productNames($products->findAllForEvent($event));

                return new JsonResponse([
                    'error' => self::refusal($order),
                    'order' => self::describe($order, $names),
                ], Response::HTTP_CONFLICT);
            }
            $order->setStatus($next);
            $revisions->flushOrders($event);
        }

        return new JsonResponse(self::describe($order, self::productNames($products->findAllForEvent($event))));
    }

    /**
     * « Revenu à la passe » : le livreur n'a pas trouvé la table, la commande partie redevient « Annoncée ».
     * Seulement depuis une tablette cuisine, pour une commande passée en cuisine, partie depuis moins
     * de 15 minutes (heure du serveur). Tracé dans le journal (order.returned). Déjà « Annoncée » : rien ne change.
     */
    #[Route('/api/orders/{uuid}/return', name: 'api_orders_return', requirements: ['uuid' => self::UUID], methods: ['POST'])]
    public function returnToPass(#[CurrentUser] Device $device, string $uuid, OrderRepository $orders, ProductRepository $products, Revisions $revisions, AuditLogger $auditLogger): JsonResponse
    {
        $event = $device->getEvent();
        $order = $orders->findOneInEvent($event, $uuid);
        if (null === $order) {
            return new JsonResponse(['error' => 'Commande introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $status = $order->getStatus();
        if (OrderStatus::Announced !== $status->stage()) {
            $refusal = match (true) {
                OrderStatus::Served !== $status => self::refusal($order),
                !$order->hasKitchenItem() => \sprintf('La commande %s n\'est pas passée en cuisine.', $order->getDisplayNumber()),
                $order->getUpdatedAt() < new \DateTimeImmutable(\sprintf('-%d minutes', OrderStatus::RETURN_MINUTES)) => \sprintf('La commande %s est partie il y a plus de %d minutes : prévenez le ou la responsable.', $order->getDisplayNumber(), OrderStatus::RETURN_MINUTES),
                default => null,
            };
            if (null !== $refusal) {
                return new JsonResponse([
                    'error' => $refusal,
                    'order' => self::describe($order, self::productNames($products->findAllForEvent($event))),
                ], Response::HTTP_CONFLICT);
            }

            $servedAt = $order->getUpdatedAt();
            $order->setStatus(OrderStatus::Announced);
            $auditLogger->log('order.returned', 'order:'.$order->getId().' '.$order->getDisplayNumber(), before: ['status' => OrderStatus::Served->value, 'servedAt' => $servedAt->format(\DATE_ATOM)], after: ['status' => OrderStatus::Announced->value], actor: $device);
            $revisions->flushOrders($event);
        }

        return new JsonResponse(self::describe($order, self::productNames($products->findAllForEvent($event))));
    }

    /**
     * « Annuler » : la passe s'est trompée de commande. Corps : l'étape à annuler, {"status": "announced"}
     * ou {"status": "served"}. Accepté dans la minute qui suit l'appui (heure du serveur) ; ensuite, un
     * plateau parti passe par « Revenu à la passe ». Appui jamais arrivé ou déjà annulé : rien ne change.
     */
    #[Route('/api/orders/{uuid}/undo', name: 'api_orders_undo', requirements: ['uuid' => self::UUID], methods: ['POST'])]
    public function undo(#[CurrentUser] Device $device, string $uuid, Request $request, OrderRepository $orders, ProductRepository $products, Revisions $revisions, AuditLogger $auditLogger): JsonResponse
    {
        try {
            $undone = OrderStatus::tryFrom($request->toArray()['status'] ?? '');
        } catch (\Throwable) {
            $undone = null;
        }
        $previous = $undone?->previous();
        if (null === $previous) {
            return new JsonResponse(['error' => 'Étape à annuler inconnue. Valeurs possibles : announced, served.'], Response::HTTP_BAD_REQUEST);
        }

        $event = $device->getEvent();
        $order = $orders->findOneInEvent($event, $uuid);
        if (null === $order) {
            return new JsonResponse(['error' => 'Commande introuvable.'], Response::HTTP_NOT_FOUND);
        }

        if ($order->getStatus()->stage() !== $previous) {
            $pressedAt = OrderStatus::Served === $undone ? $order->getServedAt() : $order->getAnnouncedAt();
            $refusal = match (true) {
                $order->getStatus() !== $undone => self::refusal($order),
                !$order->hasKitchenItem() => \sprintf('La commande %s n\'est pas passée en cuisine.', $order->getDisplayNumber()),
                null === $pressedAt || $pressedAt < new \DateTimeImmutable(\sprintf('-%d seconds', OrderStatus::UNDO_SECONDS)) => \sprintf('Trop tard pour annuler : la commande %s reste à cette étape.', $order->getDisplayNumber()),
                default => null,
            };
            if (null !== $refusal) {
                return new JsonResponse([
                    'error' => $refusal,
                    'order' => self::describe($order, self::productNames($products->findAllForEvent($event))),
                ], Response::HTTP_CONFLICT);
            }

            $order->setStatus($previous);
            $auditLogger->log('order.undo', 'order:'.$order->getId().' '.$order->getDisplayNumber(), before: ['status' => $undone->value], after: ['status' => $previous->value], actor: $device);
            $revisions->flushOrders($event);
        }

        return new JsonResponse(self::describe($order, self::productNames($products->findAllForEvent($event))));
    }

    /**
     * Ce qu'il faut à la cuisine : articles à préparer (avec la composition des
     * formules) et, à part, ce qui se sert au comptoir. Ni prix ni paiement.
     *
     * @param array<int, string> $names nom des articles par identifiant
     *
     * @return array<string, mixed>
     */
    public static function describe(Order $order, array $names): array
    {
        $kitchen = [];
        $counter = [];
        foreach ($order->getLines() as $line) {
            if (LineKind::Article !== $line->getKind()) {
                continue;
            }
            if ($line->goesToKitchen()) {
                $kitchen[] = [
                    'label' => $line->getLabel(),
                    'quantity' => $line->getQuantity(),
                    'components' => self::components($line, $names),
                ];
            } else {
                $counter[] = ['label' => $line->getLabel(), 'quantity' => $line->getQuantity()];
            }
        }

        return [
            'uuid' => $order->getUuid(),
            'displayNumber' => $order->getDisplayNumber(),
            'status' => $order->getStatus()->value,
            'createdAt' => $order->getCreatedAt()->format(\DATE_ATOM),
            'updatedAt' => $order->getUpdatedAt()->format(\DATE_ATOM),
            // Texte brut : l'écran l'insère avec textContent, jamais comme du HTML
            'note' => $order->getNote(),
            'tableNumber' => $order->getTableNumber(),
            // Zone du livreur (rangées par zone, réglage de l'événement), null sans table ou sans rangée
            'zone' => null === $order->getTableNumber() ? null : $order->getEvent()->deliveryZone($order->getTableNumber()),
            'kitchenLines' => $kitchen,
            'counterLines' => $counter,
        ];
    }

    /**
     * Composition d'une formule, quantités totales de la ligne :
     * 2 × « Formule Duo » (2 crêpes chacune) donne 4 × Crêpe.
     *
     * @param array<int, string> $names
     *
     * @return list<array{label: string, quantity: int}>
     */
    private static function components(OrderLine $line, array $names): array
    {
        // Composants figés pour une formule : à multiplier par le nombre de formules
        $counts = array_count_values($line->getComponentIds() ?? []);

        $components = [];
        foreach ($counts as $id => $perFormula) {
            $components[] = ['label' => $names[$id] ?? 'Article retiré du menu', 'quantity' => $perFormula * $line->getQuantity()];
        }

        return $components;
    }

    /**
     * @param list<\App\Entity\Product> $products
     *
     * @return array<int, string>
     */
    private static function productNames(array $products): array
    {
        $names = [];
        foreach ($products as $product) {
            $names[(int) $product->getId()] = $product->getName();
        }

        return $names;
    }

    private static function refusal(Order $order): string
    {
        return match ($order->getStatus()) {
            OrderStatus::Cancelled => \sprintf('La commande %s a été annulée.', $order->getDisplayNumber()),
            OrderStatus::Served => \sprintf(null === $order->getTableNumber() ? 'La commande %s a déjà été remise au client.' : 'La commande %s est déjà partie.', $order->getDisplayNumber()),
            default => \sprintf('La commande %s n\'est plus à cette étape : l\'écran est mis à jour.', $order->getDisplayNumber()),
        };
    }
}
