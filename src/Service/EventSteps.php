<?php

namespace App\Service;

use App\Entity\Device;
use App\Entity\Event;
use App\Entity\Product;
use App\Enum\DeviceRole;
use App\Repository\DeviceRepository;
use App\Repository\EventRepository;
use App\Repository\OrderRepository;
use App\Repository\ProductRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Accueil de l'administration : l'événement en 5 étapes. États calculés à partir de la base,
 * jamais enregistrés. Une seule étape au plus est « À faire maintenant », avec le seul bouton principal :
 * avant l'événement, la première pas encore faite ; le jour même, le jour J ; ensuite, le bilan,
 * tant qu'aucun autre événement n'est en préparation.
 *
 * Une étape de plus (« Comptage de fin »…) s'ajoute à la liste de steps().
 *
 * @phpstan-type Action array{label: string, route: string, params: array<string, int>, primary: bool}
 * @phpstan-type Step array{title: string, state: string, summary: string, actions: list<Action>}
 */
final class EventSteps
{
    public const DONE = 'Fait';
    public const NOW = 'À faire maintenant';
    public const TO_COMPLETE = 'À compléter';
    public const NEXT = 'Ensuite';
    public const AFTERWARDS = 'Après l\'événement';
    public const TO_READ = 'À consulter';

    public function __construct(
        private readonly EventRepository $events,
        private readonly ProductRepository $products,
        private readonly DeviceRepository $devices,
        private readonly OrderRepository $orders,
        private readonly Readiness $readiness,
        #[Autowire('%app.timezone%')]
        private readonly string $timezone,
    ) {
    }

    /** Événement montré à l'accueil : l'actif s'il n'est pas terminé, sinon le prochain, sinon le dernier. */
    public function currentEvent(\DateTimeImmutable $now): ?Event
    {
        $today = $this->today($now);
        $active = $this->events->findActive();

        return null !== $active && $this->daysUntil($active, $today) >= 0
            ? $active
            : $this->events->findNext($today) ?? $this->events->findAllByDateDesc()[0] ?? null;
    }

    /** « En préparation · dans 58 jours », « Actif aujourd'hui »… */
    public function status(Event $event, \DateTimeImmutable $now): string
    {
        $days = $this->daysUntil($event, $this->today($now));

        return match (true) {
            $days < 0 => 'Événement terminé',
            0 === $days => $event->isActive() ? 'Actif aujourd\'hui' : 'Aujourd\'hui · pas encore activé',
            default => ($event->isActive() ? 'Événement déjà activé' : 'Événement en préparation').' · '.(1 === $days ? 'demain' : \sprintf('dans %d jours', $days)),
        };
    }

    public function isOver(Event $event, \DateTimeImmutable $now): bool
    {
        return $this->daysUntil($event, $this->today($now)) < 0;
    }

    /** @return list<Step> */
    public function steps(Event $event, \DateTimeImmutable $now): array
    {
        $today = $this->today($now);
        $days = $this->daysUntil($event, $today);
        [$menuDone, $menuSummary, $menuActions] = $this->menu($event);
        [$devicesDone, $devicesSummary, $devicesActions] = $this->devices($event, $now, $days < 0);

        // Numéro de l'étape à faire maintenant ; null : rien à faire avant le jour J
        $current = match (true) {
            $days < 0 => null === $this->events->findNext($today) ? 5 : null,
            0 === $days => 4,
            !$menuDone => 2,
            !$devicesDone => 3,
            default => null,
        };
        $preparation = static fn (int $number, bool $done): string => match (true) {
            $done || $days < 0 => self::DONE,
            $number === $current => self::NOW,
            0 === $days => self::TO_COMPLETE,
            default => self::NEXT,
        };

        $steps = [
            1 => ['title' => 'L\'événement', 'state' => self::DONE, 'summary' => self::eventSummary($event), 'actions' => self::eventActions($event)],
            2 => ['title' => 'Le menu', 'state' => $preparation(2, $menuDone), 'summary' => $menuSummary, 'actions' => $menuActions],
            3 => ['title' => 'Les postes', 'state' => $preparation(3, $devicesDone), 'summary' => $devicesSummary, 'actions' => $devicesActions],
            4 => [
                'title' => 'Le jour J',
                'state' => match (true) {
                    $days < 0 => self::DONE,
                    0 === $days => self::NOW,
                    default => FrenchDate::short($event->getDate()),
                },
                'summary' => match (true) {
                    $days < 0 => 'L\'événement est terminé.',
                    $event->isActive() => 'L\'événement est activé : vérifiez les postes, puis suivez les commandes.',
                    default => 'Activez l\'événement avant d\'ouvrir : les postes s\'ouvrent tout seuls.',
                },
                'actions' => $days < 0 ? [] : $this->dayActions($event),
            ],
            5 => [
                'title' => 'Le bilan',
                'state' => match (true) {
                    $days >= 0 => self::AFTERWARDS,
                    5 === $current => self::NOW,
                    default => self::TO_READ,
                },
                'summary' => 'Chiffres, ventes, stocks restants et espèces par caisse.',
                'actions' => [self::action('Ouvrir le Carnet de bord', 'admin_logbook', $event)],
            ],
        ];

        if (null !== $current) {
            $steps[$current]['actions'][0]['primary'] = true;
        }

        return array_values($steps);
    }

    private static function eventSummary(Event $event): string
    {
        $parts = [ucfirst(FrenchDate::long($event->getDate())), $event->hasKitchen() ? 'avec cuisine' : 'sans cuisine'];
        $parts[] = $event->getDepositCents() > 0 ? 'écocups à '.self::euros($event->getDepositCents()) : 'sans écocups';
        $parts[] = $event->getParticipationCents() > 0 ? 'participation APE de '.self::euros($event->getParticipationCents()) : 'sans participation APE';
        if ($event->hasTableService()) {
            $parts[] = 'service à table';
        }

        return implode(', ', $parts).'.';
    }

    /** @return list<Action> */
    private static function eventActions(Event $event): array
    {
        $actions = [self::action('Modifier', 'admin_event_edit', params: ['id' => (int) $event->getId()])];
        if ($event->hasTableService()) {
            $actions[] = self::action('Chevalets de table', 'admin_table_tents');
        }

        return $actions;
    }

    /** @return array{bool, string, list<Action>} fait ou non, résumé, actions (la première est la principale) */
    private function menu(Event $event): array
    {
        $menu = $this->products->findForEvent($event);
        $open = self::action('Ouvrir le menu', 'admin_menu', $event);
        $sold = Readiness::soldProducts($menu);
        if ([] === $sold) {
            return [false, 'Aucun article à vendre pour l\'instant.', [$open, self::action('Reprendre un ancien menu', 'admin_menu_copy', $event)]];
        }

        $categories = \count(array_unique(array_map(static fn (Product $p): string => $p->getCategory(), $sold)));
        $summary = \sprintf('%d article%s en %d catégorie%s.', \count($sold), \count($sold) > 1 ? 's' : '', $categories, $categories > 1 ? 's' : '');

        return match ($this->readiness->depositProblem($event, $menu)) {
            null => [true, $summary, [$open]],
            Readiness::DEPOSIT_WITHOUT_AMOUNT => [false, $summary.' Il manque le montant des écocups.', [self::action('Indiquer le montant', 'admin_event_edit', params: ['id' => (int) $event->getId()]), $open]],
            default => [false, $summary.' Aucun n\'est « avec consigne » : cochez les boissons servies en écocup.', [$open]],
        };
    }

    /** @return array{bool, string, list<Action>} */
    private function devices(Event $event, \DateTimeImmutable $now, bool $over): array
    {
        $all = $this->devices->findForEvent($event);
        $list = self::action($over ? 'Voir' : 'Ouvrir les postes', 'admin_device_index', $event);
        if ($over) {
            return [true, \sprintf('%d poste%s installé%2$s.', \count($all), \count($all) > 1 ? 's' : ''), [$list]];
        }

        // Sans cuisine, la Passe et l'Écran Arrivées ne servent pas
        $devices = array_values(array_filter($all, static fn (Device $d): bool => !$d->isRevoked() && $d->isRoleAvailable()));
        $install = self::action('Installer un poste', 'admin_device_new', $event);
        if ([] === $devices) {
            return [false, 'Aucun poste installé pour l\'instant.', [$install]];
        }

        $ready = array_values(array_filter($devices, static fn (Device $d): bool => Device::STATE_PAIRED === $d->getState($now)));
        $total = \count($devices);
        $summary = match (true) {
            [] === $ready => 1 === $total ? 'Le poste n\'est pas encore jumelé' : \sprintf('Aucun des %d postes n\'est encore jumelé', $total),
            1 === $total => '1 poste prêt',
            default => \sprintf('%d poste%s sur %d prêt%2$s', \count($ready), \count($ready) > 1 ? 's' : '', $total),
        }
            .([] === $ready ? '' : ' : '.implode(', ', array_map(static fn (Device $d): string => $d->getName(), $ready))).'.';

        $has = static fn (DeviceRole $role): bool => [] !== array_filter($devices, static fn (Device $d): bool => $role === $d->getRole());
        $missing = match (true) {
            !$has(DeviceRole::Till) => ' Il manque une caisse.',
            $event->hasKitchen() && !$has(DeviceRole::Kitchen) => ' Il manque la passe.',
            default => null,
        };

        return null !== $missing
            ? [false, $summary.$missing, [$install, $list]]
            : [\count($ready) === $total, $summary, [$list]];
    }

    /** @return list<Action> dans l'ordre : activer, vérifier, suivre */
    private function dayActions(Event $event): array
    {
        $check = self::action('Prêt pour ce soir ?', 'admin_readiness', $event);
        if (!$event->isActive()) {
            return [self::action('Activer l\'événement', 'admin_event_activate', params: ['id' => (int) $event->getId()]), $check];
        }
        $live = self::action('En direct', 'admin_live');

        // Première commande passée : la vérification est finie, on suit le service
        return $this->orders->hasOrders($event) ? [$live, $check] : [$check, $live];
    }

    /**
     * @param array<string, int> $params
     *
     * @return Action
     */
    private static function action(string $label, string $route, ?Event $event = null, array $params = []): array
    {
        return ['label' => $label, 'route' => $route, 'params' => null === $event ? $params : ['evenement' => (int) $event->getId()], 'primary' => false];
    }

    private static function euros(int $cents): string
    {
        return 0 === $cents % 100 ? intdiv($cents, 100)."\u{00A0}€" : Money::formatEuros($cents)."\u{00A0}€";
    }

    /** Une soirée finit après minuit : le jour change à 6 h, heure de l'association. */
    private function today(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->setTimezone(new \DateTimeZone($this->timezone))->modify(\sprintf('-%d hours', Readiness::DAY_STARTS_AT));
    }

    /** Négatif : événement terminé. */
    private function daysUntil(Event $event, \DateTimeImmutable $today): int
    {
        $utc = new \DateTimeZone('UTC');

        return (int) (new \DateTimeImmutable($today->format('Y-m-d'), $utc))->diff(new \DateTimeImmutable($event->getDate()->format('Y-m-d'), $utc))->format('%r%a');
    }
}
