<?php

namespace App\Service;

use App\Entity\Event;
use App\Entity\Order;
use App\Entity\OrderLine;
use App\Enum\LineKind;
use App\Enum\OrderStatus;
use App\Enum\PaymentMethod;
use App\Repository\OrderRepository;
use App\Repository\ProductRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Chiffres du Carnet de bord, recalculés à partir des commandes (jamais stockés).
 * Les commandes annulées sont exclues partout. La consigne n'est pas du chiffre
 * d'affaires : elle est comptée à part.
 */
final class Logbook
{
    /** Ventes d'un article qui n'existe plus en base. */
    public const OTHER_CATEGORY = 'Autre';
    public const PARTICIPATION_CATEGORY = 'Participation APE';
    /** Au-delà de ce temps sans commande (en secondes), une nouvelle période commence : essai du matin, puis soirée. */
    private const NEW_PERIOD_AFTER = 7200;
    private const QUARTER = 900;

    public function __construct(
        private readonly OrderRepository $orders,
        private readonly ProductRepository $products,
        private readonly StockCalculator $stock,
        #[Autowire('%app.timezone%')]
        private readonly string $timezone,
    ) {
    }

    /**
     * @return array{
     *     orders: list<Order>,
     *     totals: array{orders: int, cancelled: int, revenue: int, basket: int|null, cashCount: int, cashAmount: int, cardCount: int, cardAmount: int, mixedCount: int, depositsIn: int, depositsOut: int, depositBalance: int, cupsNotReturned: int|null, glassesBrought: int, tableOrders: int, tableRevenue: int, participationPersons: int, participationAmount: int, offeredOrders: int, offeredArticles: int, offeredValue: int},
     *     tills: array<string, array{name: string|null, orders: int, cashExpected: int, card: int, shortfall: int}>,
     *     shortfalls: list<array{order: Order, missing: int}>,
     *     articles: list<array{name: string, category: string, archived: bool, formula: bool, sold: int, revenue: int, initial: int|null, remaining: int|null, unit: string|null, portionsPerUnit: int|null}>,
     *     categories: list<array{name: string, sold: int, revenue: int}>,
     *     periods: list<list<array{start: \DateTimeImmutable, orders: int, revenue: int}>>
     * }
     */
    public function summarize(Event $event): array
    {
        $orders = $this->orders->findForEvent($event);
        $totals = ['orders' => 0, 'cancelled' => 0, 'revenue' => 0, 'basket' => null, 'cashCount' => 0, 'cashAmount' => 0, 'cardCount' => 0, 'cardAmount' => 0, 'mixedCount' => 0, 'depositsIn' => 0, 'depositsOut' => 0, 'depositBalance' => 0, 'cupsNotReturned' => null, 'glassesBrought' => 0, 'tableOrders' => 0, 'tableRevenue' => 0, 'participationPersons' => 0, 'participationAmount' => 0, 'offeredOrders' => 0, 'offeredArticles' => 0, 'offeredValue' => 0];
        $tills = [];
        $shortfalls = [];
        $sold = [];
        $withArticles = 0;
        $cups = 0;
        $quarters = [];

        foreach ($orders as $order) {
            if (OrderStatus::Cancelled === $order->getStatus()) {
                ++$totals['cancelled'];
                continue;
            }
            ++$totals['orders'];
            $letter = $order->getTillLetter();
            // Nom de la tablette (« Caisse Cartons ») : une lettre n'est jamais réattribuée pendant un événement
            $tills[$letter] ??= ['name' => $order->getDevice()?->getName(), 'orders' => 0, 'cashExpected' => 0, 'card' => 0, 'shortfall' => 0];
            ++$tills[$letter]['orders'];

            $totals['glassesBrought'] += $order->getGlassesBrought();
            // Offert · membre APE : hors chiffre d'affaires (lignes à 0 €), valeur au prix de vente à part
            $offered = PaymentMethod::Offered === $order->getPaymentMethod();
            $totals['offeredOrders'] += $offered ? 1 : 0;
            $totals['offeredValue'] += $order->getOfferedCents();
            $hasArticle = false;
            $articlesRevenue = 0;
            foreach ($order->getLines() as $line) {
                match ($line->getKind()) {
                    LineKind::Article, LineKind::Participation => $totals['revenue'] += $line->getTotalCents(),
                    LineKind::Deposit => $totals['depositsIn'] += $line->getTotalCents(),
                    LineKind::DepositReturn => $totals['depositsOut'] -= $line->getTotalCents(),
                };
                // Écocups encore dehors : en nombre, juste même si le montant de la consigne a changé
                $cups += match ($line->getKind()) {
                    LineKind::Deposit => $line->getQuantity(),
                    LineKind::DepositReturn => -$line->getQuantity(),
                    default => 0,
                };
                // Participation APE : personnes et montant, comptés aussi dans le chiffre d'affaires
                if (LineKind::Participation === $line->getKind()) {
                    $hasArticle = true;
                    $totals['participationPersons'] += $line->getQuantity();
                    $totals['participationAmount'] += $line->getTotalCents();
                    $articlesRevenue += $line->getTotalCents();
                }
                if (LineKind::Article === $line->getKind()) {
                    $hasArticle = true;
                    $totals['offeredArticles'] += $offered ? $line->getQuantity() : 0;
                    $key = self::articleKey($line);
                    $sold[$key] ??= ['quantity' => 0, 'revenue' => 0, 'label' => $line->getLabel(), 'category' => $line->getProduct()?->getCategory() ?? self::OTHER_CATEGORY];
                    $sold[$key]['quantity'] += $line->getQuantity();
                    $sold[$key]['revenue'] += $line->getTotalCents();
                    $articlesRevenue += $line->getTotalCents();
                }
            }
            // Heure d'encaissement, donnée par la caisse : juste même pour une commande envoyée après une coupure
            $quarter = intdiv($order->getCreatedAt()->getTimestamp(), self::QUARTER) * self::QUARTER;
            $quarters[$quarter] ??= ['orders' => 0, 'revenue' => 0];
            ++$quarters[$quarter]['orders'];
            $quarters[$quarter]['revenue'] += $articlesRevenue;

            // Panier moyen : ce que paient les clients, sans les commandes offertes
            $withArticles += $hasArticle && !$offered ? 1 : 0;
            // Service à table : chiffre d'affaires hors consignes, boissons de la commande comprises
            if (null !== $order->getTableNumber()) {
                ++$totals['tableOrders'];
                $totals['tableRevenue'] += $articlesRevenue;
            }

            // Espèces + carte : chaque part dans sa colonne, la commande comptée des deux côtés
            $method = $order->getPaymentMethod();
            $card = $order->getCardCents();
            $cashDue = $order->getCashDueCents();
            $totals['cardCount'] += \in_array($method, [PaymentMethod::Card, PaymentMethod::CashAndCard], true) ? 1 : 0;
            $totals['cashCount'] += \in_array($method, [PaymentMethod::Cash, PaymentMethod::CashAndCard], true) ? 1 : 0;
            $totals['mixedCount'] += PaymentMethod::CashAndCard === $method ? 1 : 0;
            $totals['cardAmount'] += $card;
            $tills[$letter]['card'] += $card;
            if (PaymentMethod::Card === $method) {
                continue;
            }
            $total = $cashDue;
            $totals['cashAmount'] += $total;
            // Ce qui reste dans la caisse : la part espèces, ou moins si le client a payé moins (commande hors ligne)
            $received = $order->getAmountReceivedCents() ?? $total;
            $tills[$letter]['cashExpected'] += min($received, $total);
            if ($received < $total) {
                $tills[$letter]['shortfall'] += $total - $received;
                $shortfalls[] = ['order' => $order, 'missing' => $total - $received];
            }
        }

        $totals['basket'] = $withArticles > 0 ? intdiv($totals['revenue'], $withArticles) : null;
        $totals['depositBalance'] = $totals['depositsIn'] - $totals['depositsOut'];
        $totals['cupsNotReturned'] = $event->getDepositCents() > 0 || 0 !== $cups ? $cups : null;
        ksort($tills);
        $articles = $this->articles($event, $sold);

        $categories = self::categories($articles);
        // Les catégories se somment au chiffre d'affaires : la participation y a sa propre ligne
        if ($totals['participationPersons'] > 0) {
            $categories[] = ['name' => self::PARTICIPATION_CATEGORY, 'sold' => $totals['participationPersons'], 'revenue' => $totals['participationAmount']];
        }

        return [
            'orders' => $orders,
            'totals' => $totals,
            'tills' => $tills,
            'shortfalls' => $shortfalls,
            'articles' => $articles,
            'categories' => $categories,
            'periods' => $this->periods($quarters),
        ];
    }

    /**
     * Ventes par quart d'heure, à l'heure de l'événement. Les quarts d'heure vides sont gardés, pour voir
     * les creux ; plus de deux heures sans commande ouvrent une nouvelle période. La somme des commandes
     * et du chiffre d'affaires est celle des totaux.
     *
     * @param array<int, array{orders: int, revenue: int}> $quarters par début de quart d'heure
     *
     * @return list<list<array{start: \DateTimeImmutable, orders: int, revenue: int}>>
     */
    private function periods(array $quarters): array
    {
        ksort($quarters);
        $timezone = new \DateTimeZone($this->timezone);
        $periods = [];
        $previous = null;
        foreach ($quarters as $time => $sales) {
            if (null === $previous || $time - $previous - self::QUARTER > self::NEW_PERIOD_AFTER) {
                $periods[] = [];
            } else {
                for ($empty = $previous + self::QUARTER; $empty < $time; $empty += self::QUARTER) {
                    $periods[array_key_last($periods)][] = ['start' => (new \DateTimeImmutable('@'.$empty))->setTimezone($timezone), 'orders' => 0, 'revenue' => 0];
                }
            }
            $periods[array_key_last($periods)][] = ['start' => (new \DateTimeImmutable('@'.$time))->setTimezone($timezone), ...$sales];
            $previous = $time;
        }

        return $periods;
    }

    /**
     * Chiffre d'affaires par catégorie (cartons, restauration…), pour séparer les activités dans les
     * comptes. Catégorie actuelle de l'article (une formule compte dans sa propre catégorie), dans
     * l'ordre du menu ; la somme des catégories est le chiffre d'affaires hors consignes.
     *
     * @param list<array{name: string, category: string, archived: bool, formula: bool, sold: int, revenue: int, initial: int|null, remaining: int|null, unit: string|null, portionsPerUnit: int|null}> $articles
     *
     * @return list<array{name: string, sold: int, revenue: int}>
     */
    private static function categories(array $articles): array
    {
        $categories = [];
        foreach ($articles as $article) {
            $categories[$article['category']] ??= ['name' => $article['category'], 'sold' => 0, 'revenue' => 0];
            $categories[$article['category']]['sold'] += $article['sold'];
            $categories[$article['category']]['revenue'] += $article['revenue'];
        }

        return array_values($categories);
    }

    /**
     * Tous les articles de l'événement, retirés compris, dans l'ordre du menu ; puis les
     * ventes d'articles qui n'existent plus en base (supprimés avant l'archivage).
     *
     * @param array<string, array{quantity: int, revenue: int, label: string, category: string}> $sold
     *
     * @return list<array{name: string, category: string, archived: bool, formula: bool, sold: int, revenue: int, initial: int|null, remaining: int|null, unit: string|null, portionsPerUnit: int|null}>
     */
    private function articles(Event $event, array $sold): array
    {
        $products = $this->products->findAllForEvent($event);
        $remaining = $this->stock->remaining($event, $products);

        $articles = [];
        foreach ($products as $product) {
            $key = 'p'.$product->getId();
            $articles[] = [
                'name' => $product->getName(),
                'category' => $product->getCategory(),
                'archived' => $product->isArchived(),
                'formula' => $product->isFormula(),
                'sold' => $sold[$key]['quantity'] ?? 0,
                'revenue' => $sold[$key]['revenue'] ?? 0,
                'initial' => $product->isFormula() ? null : $product->getInitialStock(),
                'remaining' => $remaining[$product->getId()] ?? null,
                // Pour les courses : « ≈ 3,9 pots de Nutella »
                'unit' => $product->isFormula() ? null : $product->getPurchaseUnit(),
                'portionsPerUnit' => $product->isFormula() ? null : $product->getPortionsPerUnit(),
            ];
            unset($sold[$key]);
        }
        foreach ($sold as $orphan) {
            $articles[] = ['name' => $orphan['label'], 'category' => $orphan['category'], 'archived' => true, 'formula' => false, 'sold' => $orphan['quantity'], 'revenue' => $orphan['revenue'], 'initial' => null, 'remaining' => null, 'unit' => null, 'portionsPerUnit' => null];
        }

        return $articles;
    }

    private static function articleKey(OrderLine $line): string
    {
        $product = $line->getProduct();

        return null !== $product ? 'p'.$product->getId() : 'l'.$line->getLabel();
    }
}
