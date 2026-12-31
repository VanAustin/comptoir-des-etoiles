<?php

namespace App\Controller\Admin;

use App\Entity\Event;
use App\Entity\Order;
use App\Enum\OrderStatus;
use App\Enum\PaymentMethod;
use App\Repository\EventRepository;
use App\Service\AuditLogger;
use App\Service\Logbook;
use App\Service\LogbookExport;
use App\Service\Money;
use App\Service\Revisions;
use App\Service\SalesChart;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Carnet de bord : chiffres de l'événement, ventes par article, historique et annulation. */
#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/carnet')]
class LogbookController extends AbstractController
{
    public const PER_PAGE = 100;
    /** Filtre par étape : les anciennes étapes prep et ready comprises (OrderStatus::stage). */
    public const STATUS_FILTERS = [
        'new' => 'À annoncer',
        'announced' => 'Annoncée',
        'served' => 'Partie ou remise',
        'cancelled' => 'Annulée',
    ];

    public function __construct(
        private readonly EventRepository $events,
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditLogger $auditLogger,
        private readonly Revisions $revisions,
    ) {
    }

    #[Route('', name: 'admin_logbook', methods: ['GET'])]
    public function index(Request $request, Logbook $logbook, SalesChart $chart): Response
    {
        $allEvents = $this->events->findAllByDateDesc();
        $event = $this->selectedEvent($request, $allEvents);
        if (null === $event) {
            return $this->render('admin/logbook/no_event.html.twig');
        }

        $summary = $logbook->summarize($event);

        // Historique : filtres par état, caisse et numéro, puis pages de 100
        $filters = [
            'etat' => $request->query->getString('etat'),
            'caisse' => strtoupper($request->query->getString('caisse')),
            'numero' => strtoupper(preg_replace('/\s+/', '', $request->query->getString('numero')) ?? ''),
        ];
        $history = array_values(array_filter($summary['orders'], static fn (Order $o): bool => ('' === $filters['etat'] || $o->getStatus()->stage()->value === $filters['etat'])
            && ('' === $filters['caisse'] || $o->getTillLetter() === $filters['caisse'])
            && ('' === $filters['numero'] || str_contains($o->getDisplayNumber(), $filters['numero']))));
        $pages = max(1, (int) ceil(\count($history) / self::PER_PAGE));
        $page = min($pages, max(1, $request->query->getInt('page', 1)));

        return $this->render('admin/logbook/index.html.twig', [
            'event' => $event,
            'events' => $allEvents,
            'totals' => $summary['totals'],
            'tills' => $summary['tills'],
            'shortfalls' => $summary['shortfalls'],
            'articles' => $summary['articles'],
            'categories' => $summary['categories'],
            'periods' => $chart->draw($summary['periods']),
            'history' => \array_slice($history, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            'history_count' => \count($history),
            'page' => $page,
            'pages' => $pages,
            'filters' => $filters,
            'letters' => array_keys($summary['tills']),
            'status_filters' => self::STATUS_FILTERS,
        ]);
    }

    /** Exports pour Excel : journal des commandes, détail des lignes, bilans par article et par catégorie, ventes par quart d'heure. */
    #[Route('/export/{kind<commandes|lignes|articles|categories|quarts-heure>}', name: 'admin_logbook_export', methods: ['GET'])]
    public function export(string $kind, Request $request, LogbookExport $export): Response
    {
        $event = $this->selectedEvent($request, $this->events->findAllByDateDesc());
        if (null === $event) {
            throw $this->createNotFoundException('Aucun événement.');
        }

        $response = new Response(match ($kind) {
            'commandes' => $export->orders($event),
            'lignes' => $export->lines($event),
            'categories' => $export->categories($event),
            'quarts-heure' => $export->quarters($event),
            default => $export->articles($event),
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, LogbookExport::filename($event, $kind)));
        // Données de l'association : jamais gardées par un cache intermédiaire
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /** Annulation, confirmée dans la page : la commande sort de la cuisine, des Arrivées et des chiffres. */
    #[Route('/commande/{id<\d+>}/annuler', name: 'admin_logbook_cancel', methods: ['GET', 'POST'])]
    public function cancel(Order $order, Request $request): Response
    {
        $back = $this->generateUrl('admin_logbook', ['evenement' => $order->getEvent()->getId()]);
        if (!$order->getStatus()->canBeCancelled()) {
            $this->addFlash('info', \sprintf('La commande %s est déjà annulée.', $order->getDisplayNumber()));

            return $this->redirect($back);
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('order-cancel-'.$order->getId(), $request->getPayload()->getString('_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }
            $before = ['status' => $order->getStatus()->value, 'totalCents' => $order->getTotalCents(), 'paymentMethod' => $order->getPaymentMethod()->value, 'cardCents' => $order->getCardCents()];
            $order->setStatus(OrderStatus::Cancelled);
            $this->auditLogger->log('order.cancel', 'order:'.$order->getId().' '.$order->getDisplayNumber(), before: $before, after: ['status' => OrderStatus::Cancelled->value]);
            // La commande disparaît de la cuisine et des Arrivées, son stock revient au menu
            $this->revisions->flushOrders($order->getEvent());
            $this->addFlash('info', \sprintf('La commande %s est annulée. %s', $order->getDisplayNumber(), self::refundHint($order)));

            return $this->redirect($back);
        }

        return $this->render('admin/logbook/cancel.html.twig', [
            'order' => $order,
            'refund_hint' => self::refundHint($order),
            'back' => $back,
        ]);
    }

    /** @param list<Event> $events */
    private function selectedEvent(Request $request, array $events): ?Event
    {
        $id = $request->query->getInt('evenement');
        foreach ($events as $event) {
            if ($event->getId() === $id) {
                return $event;
            }
        }

        return $this->events->findActive() ?? $events[0] ?? null;
    }

    private static function refundHint(Order $order): string
    {
        $total = $order->getTotalCents();
        if (PaymentMethod::Offered === $order->getPaymentMethod() && 0 === $total) {
            return 'Elle était offerte à un membre de l\'APE : rien à rendre.';
        }
        if ($total <= 0) {
            return 'Elle ne comptait que des gobelets rendus : reprenez l\'argent rendu si besoin.';
        }

        $card = $order->getCardCents();
        if ($card > 0 && $card < $total) {
            return \sprintf('Rendez %s € en espèces et %s € par le terminal de carte au client si besoin.', Money::formatEuros($total - $card), Money::formatEuros($card));
        }

        return \sprintf('Rendez %s € au client %s si besoin.', Money::formatEuros($total), $card > 0 ? 'par le terminal de carte' : 'en espèces');
    }
}
