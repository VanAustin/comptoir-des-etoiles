<?php

namespace App\Controller\Api;

use App\Entity\Device;
use App\Entity\Order;
use App\Entity\OrderLine;
use App\Entity\Product;
use App\Entity\ProductComponent;
use App\Enum\PaymentMethod;
use App\Menu\Categories;
use App\Menu\IconCatalog;
use App\Repository\OrderRepository;
use App\Repository\ProductRepository;
use App\Service\OrderPlacement;
use App\Service\Money;
use App\Service\OrderRejectedException;
use App\Service\StockCalculator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** API des tablettes « caisse » : lire le menu et les stocks, créer des commandes. */
#[IsGranted('ROLE_TILL')]
class TillController extends AbstractController
{
    #[Route('/api/menu', name: 'api_menu', methods: ['GET'])]
    public function menu(#[CurrentUser] Device $device, Request $request, PollResponse $poll, ProductRepository $products, StockCalculator $stock, OrderRepository $orders): Response
    {
        $event = $device->getEvent();

        // Stocks restants et dernier numéro : dépend aussi des commandes
        return $poll->create($request, $event, true, static fn (): array => self::menuContent($device, $products, $stock, $orders));
    }

    /** @return array<string, mixed> */
    private static function menuContent(Device $device, ProductRepository $products, StockCalculator $stock, OrderRepository $orders): array
    {
        $event = $device->getEvent();
        // Rangés par catégorie, dans l'ordre réglé dans le Menu
        $list = Categories::sort($event, $products->findForEvent($event));
        $remaining = $stock->remaining($event, $list);

        return [
            'event' => [
                'name' => $event->getName(),
                'date' => $event->getDate()->format('Y-m-d'),
                'depositCents' => $event->getDepositCents(),
                'participationCents' => $event->getParticipationCents(),
                // Sans cuisine : pas de remarque ni de suivi des commandes à la caisse
                'withKitchen' => $event->hasKitchen(),
                // Bouton « Table » dans le panier (Loto)
                'tableService' => $event->hasTableService(),
            ],
            'tillLetter' => $device->getTillLetter(),
            // Poste de vente : pas de grand numéro à la fin (cartons, jetons…)
            'directSale' => $device->isDirectSale(),
            // Bouton « Participation APE » du panier, avec event.participationCents
            'takesParticipations' => $device->takesParticipations(),
            // Moyens de paiement acceptés par cette caisse, seuls proposés au paiement
            'paymentMethods' => array_map(static fn (PaymentMethod $m): string => $m->value, $device->getPaymentMethods()),
            // « Espèces seulement », rappelé en haut de la caisse ; null : moyens par défaut
            'paymentMethodsLabel' => $device->getPaymentMethodsLabel(),
            // La caisse reprend sa numérotation après ce numéro (tablette réinstallée…)
            'lastNumber' => $orders->lastNumber($event, (string) $device->getTillLetter()),
            // Ordre et couleur de fond des catégories ; « Composants » n'est jamais montrée en caisse
            'categories' => array_values(array_filter(Categories::of($event, $list), static fn (array $c): bool => !Categories::isComponents($c['name']))),
            'products' => array_map(static fn (Product $p): array => [
                'id' => $p->getId(),
                'name' => $p->getName(),
                // Clé d'icône du catalogue, ou null : la caisse affiche alors l'icône par défaut
                'icon' => IconCatalog::has($p->getIcon()) ? $p->getIcon() : null,
                'category' => $p->getCategory(),
                'priceCents' => $p->getPriceCents(),
                'goesToKitchen' => $event->hasKitchen() && $p->goesToKitchen(),
                'hasDeposit' => $p->hasDeposit(),
                // Faux : vendu seulement dans les formules, absent de la grille de la caisse
                'soldAlone' => $p->isSoldAlone(),
                // Faux : catégorie que cette caisse ne vend pas (gardé pour décrire les formules)
                'soldHere' => $device->sells($p),
                'components' => array_values(array_map(static fn (ProductComponent $c): array => [
                    'productId' => $c->getComponent()->getId(),
                    'quantity' => $c->getQuantity(),
                ], $p->getComponents()->toArray())),
                // Marqué « Épuisé », ou formule dont un article l'est : grisé, ne s'ajoute plus au panier
                'soldOut' => $p->isSoldOut(),
                // Information seulement : un stock épuisé ne bloque pas la vente
                'remainingStock' => $remaining[$p->getId()] ?? null,
            ], $list),
        ];
    }

    /**
     * Enregistre une commande. Corps attendu :
     * {"uuid", "number", "paymentMethod" (cash, card, mixed, offered), "amountReceivedCents", "cardCents" (mixed), "lines": [{"productId", "quantity", "glassesBrought"}], "depositReturns", "createdAt"}.
     * Prix et totaux éventuellement envoyés sont ignorés.
     */
    #[Route('/api/orders', name: 'api_orders_create', methods: ['POST'])]
    public function create(#[CurrentUser] Device $device, Request $request, OrderPlacement $placement): JsonResponse
    {
        try {
            $payload = $request->toArray();
        } catch (\Throwable) {
            return new JsonResponse(['error' => 'La commande envoyée est illisible.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            [$order, $created] = $placement->place($device, $payload);
        } catch (OrderRejectedException $e) {
            return new JsonResponse(['error' => $e->getMessage()] + $e->details, $e->statusCode);
        }

        return new JsonResponse(self::describe($order), $created ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    /** @return array<string, mixed> */
    public static function describe(Order $order): array
    {
        return [
            'uuid' => $order->getUuid(),
            'displayNumber' => $order->getDisplayNumber(),
            'tillLetter' => $order->getTillLetter(),
            'number' => $order->getNumber(),
            'status' => $order->getStatus()->value,
            'paymentMethod' => $order->getPaymentMethod()->value,
            'totalCents' => $order->getTotalCents(),
            'amountReceivedCents' => $order->getAmountReceivedCents(),
            'cardCents' => $order->getCardCents(),
            'offeredCents' => $order->getOfferedCents(),
            'changeCents' => $order->getChangeCents(),
            // Billets et pièces à rendre, calculés par le serveur (référence pour la caisse)
            'changeBreakdown' => $order->getChangeCents() > 0 ? Money::changeBreakdown((int) $order->getChangeCents()) : null,
            'createdAt' => $order->getCreatedAt()->format(\DATE_ATOM),
            'note' => $order->getNote(),
            'tableNumber' => $order->getTableNumber(),
            'glassesBrought' => $order->getGlassesBrought(),
            'lines' => array_map(static fn (OrderLine $l): array => [
                'kind' => $l->getKind()->value,
                'productId' => $l->getProduct()?->getId(),
                'label' => $l->getLabel(),
                'unitPriceCents' => $l->getUnitPriceCents(),
                'quantity' => $l->getQuantity(),
                'totalCents' => $l->getTotalCents(),
                'goesToKitchen' => $l->goesToKitchen(),
            ], array_values($order->getLines()->toArray())),
        ];
    }
}
