<?php

namespace App\Service;

use App\Entity\Device;
use App\Entity\Event;
use App\Entity\Product;
use App\Enum\DevicePreset;
use App\Enum\DeviceRole;
use App\Menu\Categories;
use App\Repository\DeviceRepository;
use App\Repository\EventRepository;
use App\Repository\ProductRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * « Prêt pour ce soir ? » : coches calculées à partir de la base, jamais enregistrées. Lecture seule.
 * Chaque point à régler dit quoi faire, avec la page où le faire.
 *
 * @phpstan-type Check array{ok: bool, title: string, detail: string, route: string|null, params: array<string, int|string>, action: string|null}
 */
final class Readiness
{
    /** Au-delà, une tablette est éteinte, en veille ou sans réseau. */
    public const SEEN_MINUTES = 5;
    /** Une soirée finit après minuit : jusqu'à cette heure, l'événement de la veille est « du jour ». */
    public const DAY_STARTS_AT = 6;

    public const DEPOSIT_WITHOUT_AMOUNT = 'amount';
    public const DEPOSIT_WITHOUT_PRODUCT = 'product';

    /** @var array<string, int> */
    private array $eventParams = [];

    public function __construct(
        private readonly EventRepository $events,
        private readonly ProductRepository $products,
        private readonly DeviceRepository $devices,
        #[Autowire('%app.timezone%')]
        private readonly string $timezone,
    ) {
    }

    /**
     * next : le point à régler maintenant, seul bouton principal de la page (null si tout est prêt).
     *
     * @return array{event: Event|null, sections: array<string, list<Check>>, problems: int, next: Check|null}
     */
    public function check(\DateTimeImmutable $now, ?Event $chosen = null): array
    {
        $event = $chosen ?? $this->events->findCurrent($this->today($now));
        // Événement en préparation : les liens mènent à lui, pas à l'événement actif
        $this->eventParams = null === $event || $event->isActive() ? [] : ['evenement' => (int) $event->getId()];
        if (null === $event) {
            $sections = ['Événement' => [self::toFix('Événement actif', 'Aucun événement n\'existe encore : créez celui du jour.', 'admin_event_new', 'Préparer un événement')]];
        } else {
            $menu = $this->products->findForEvent($event);
            $devices = array_values(array_filter($this->devices->findForEvent($event), static fn (Device $d): bool => !$d->isRevoked()));
            $tills = self::withRole($devices, DeviceRole::Till);

            $sections = ['Événement' => [
                $this->date($event, $now),
                $this->menu($menu),
                $this->deposit($event, $menu),
                $this->participation($event, $tills),
            ]];
            $sections['Caisses'] = [] === $tills
                ? [self::toFix('Au moins une caisse', 'Aucune caisse pour cet événement. Ajoutez-en une, puis jumelez-la.', 'admin_device_new', 'Installer un poste', $this->eventParams)]
                : array_merge(...array_map(fn (Device $d): array => [$this->device($d, $now), self::payments($d)], $tills));
            // Sans cuisine, ces deux écrans n'existent pas
            if ($event->hasKitchen()) {
                $kitchens = self::withRole($devices, DeviceRole::Kitchen);
                $sections['Passe'] = [] === $kitchens
                    ? [self::toFix('Au moins une passe', 'L\'événement a une cuisine, mais aucune Passe : personne ne verrait les commandes. Ajoutez-en une, puis jumelez-la.', 'admin_device_new', 'Installer la passe', $this->eventParams + ['type' => DevicePreset::Pass->value])]
                    : array_map(fn (Device $d): array => $this->device($d, $now), $kitchens);
                // Facultatif : rien à signaler s'il n'y en a pas
                if ([] !== $displays = self::withRole($devices, DeviceRole::Display)) {
                    $sections['Arrivées'] = array_map(fn (Device $d): array => $this->device($d, $now), $displays);
                }
            }
        }

        $problems = array_values(array_filter(array_merge(...array_values($sections)), static fn (array $c): bool => !$c['ok']));
        // Avant le jour J, on prépare d'abord : l'activation, toujours en tête, attend son tour
        $next = array_values(array_filter($problems, fn (array $c): bool => 'admin_event_activate' !== $c['route'] || null === $event || $event->isActive() || $this->isToday($event, $now)));

        return [
            'event' => $event,
            'sections' => $sections,
            'problems' => \count($problems),
            'next' => $next[0] ?? null,
        ];
    }

    /**
     * Articles qu'une caisse peut vendre (ni « Composants », ni article seulement inclus dans une formule).
     *
     * @param list<Product> $menu
     *
     * @return list<Product>
     */
    public static function soldProducts(array $menu): array
    {
        return array_values(array_filter($menu, static fn (Product $p): bool => $p->isSoldAlone() && !Categories::isComponents($p->getCategory())));
    }

    /**
     * Consigne incohérente : articles sans montant, ou montant sans article ; null si tout va bien.
     *
     * @param list<Product> $menu
     *
     * @return self::DEPOSIT_*|null
     */
    public function depositProblem(Event $event, array $menu): ?string
    {
        $used = [] !== array_filter($menu, static fn (Product $p): bool => $p->hasDeposit());

        return match (true) {
            $used && 0 === $event->getDepositCents() => self::DEPOSIT_WITHOUT_AMOUNT,
            !$used && $event->getDepositCents() > 0 => self::DEPOSIT_WITHOUT_PRODUCT,
            default => null,
        };
    }

    /** @return Check */
    private function date(Event $event, \DateTimeImmutable $now): array
    {
        if (!$event->isActive()) {
            return self::toFix('Événement activé', \sprintf('« %s », le %s, n\'est pas encore activé : ses tablettes attendent et s\'ouvriront toutes seules. Activez-le le jour J, avant d\'ouvrir.', $event->getName(), $event->getDate()->format('d/m/Y')), 'admin_event_activate', 'Activer l\'événement', ['id' => (int) $event->getId()]);
        }
        $date = $event->getDate()->format('d/m/Y');
        if ($this->isToday($event, $now)) {
            return self::ready('Événement actif et daté du jour', \sprintf('« %s », le %s.', $event->getName(), $date));
        }

        // Un autre événement porte la date du jour : c'est lui qu'il faut activer
        $next = $this->events->findNext($this->today($now));
        if (null !== $next && $this->isToday($next, $now)) {
            return self::toFix('Événement actif et daté du jour', \sprintf('« %s », du %s, est actif, mais l\'événement du jour est « %s ». Activez-le.', $event->getName(), $date, $next->getName()), 'admin_event_activate', 'Activer celui du jour', ['id' => (int) $next->getId()]);
        }

        return self::toFix('Événement actif et daté du jour', \sprintf('« %s » est actif, mais daté du %s. Si c\'est bien celui de ce soir, corrigez sa date.', $event->getName(), $date), 'admin_event_edit', 'Corriger la date', ['id' => (int) $event->getId(), '_fragment' => 'date']);
    }

    /** Le jour change à 6 h, heure de l'association. */
    private function today(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->setTimezone(new \DateTimeZone($this->timezone))->modify(\sprintf('-%d hours', self::DAY_STARTS_AT));
    }

    public function isToday(Event $event, \DateTimeImmutable $now): bool
    {
        return $event->getDate()->format('Y-m-d') === $this->today($now)->format('Y-m-d');
    }

    /**
     * @param list<Product> $menu
     *
     * @return Check
     */
    private function menu(array $menu): array
    {
        $sold = \count(self::soldProducts($menu));

        return $sold > 0
            ? self::ready('Menu', \sprintf('%d article%s en vente.', $sold, $sold > 1 ? 's' : ''))
            : self::toFix('Menu', 'Aucun article à vendre. Ajoutez vos articles, ou reprenez le menu d\'un autre événement.', 'admin_menu', 'Ouvrir le Menu', $this->eventParams);
    }

    /**
     * @param list<Product> $menu
     *
     * @return Check
     */
    private function deposit(Event $event, array $menu): array
    {
        $names = array_map(static fn (Product $p): string => '« '.$p->getName().' »', array_values(array_filter($menu, static fn (Product $p): bool => $p->hasDeposit())));
        $amount = Money::formatEuros($event->getDepositCents()).' €';
        $problem = $this->depositProblem($event, $menu);

        return match (true) {
            self::DEPOSIT_WITHOUT_AMOUNT === $problem => self::toFix('Consigne', \sprintf('%s : « avec consigne », mais son montant est à 0 € dans la fiche de l\'événement. Indiquez le montant, ou décochez la consigne dans le Menu.', implode(', ', $names)), 'admin_event_edit', 'Indiquer le montant', ['id' => (int) $event->getId(), '_fragment' => 'deposit']),
            self::DEPOSIT_WITHOUT_PRODUCT === $problem => self::toFix('Consigne', \sprintf('Consigne à %s, mais aucun article « avec consigne » : elle ne serait jamais encaissée. Cochez les boissons concernées dans le Menu, ou videz le montant dans la fiche de l\'événement.', $amount), 'admin_menu', 'Ouvrir le Menu', $this->eventParams),
            [] === $names => self::ready('Consigne', 'Pas de consigne pour cet événement.'),
            default => self::ready('Consigne', \sprintf('%s, sur %d article%s.', $amount, \count($names), \count($names) > 1 ? 's' : '')),
        };
    }

    /**
     * @param list<Device> $tills
     *
     * @return Check
     */
    private function participation(Event $event, array $tills): array
    {
        $names = array_map(static fn (Device $d): string => '« '.$d->getName().' »', array_values(array_filter($tills, static fn (Device $d): bool => $d->takesParticipations())));
        $amount = Money::formatEuros($event->getParticipationCents()).' €';

        return match (true) {
            // Sans montant, rien ne s'encaisse, même sur une caisse réglée pour : sa case n'est plus affichée
            0 === $event->getParticipationCents() => self::ready('Participation APE', 'Pas de participation pour cet événement.'),
            [] === $names => self::toFix('Participation APE', \sprintf('Participation à %s par personne, mais aucune caisse ne l\'encaisse. Cochez « Encaisse aussi les participations » dans les réglages d\'une caisse, ou videz le montant dans la fiche de l\'événement.', $amount), ...match (\count($tills)) {
                0 => ['admin_device_new', 'Installer un poste', $this->eventParams],
                1 => ['admin_device_settings', 'Régler la caisse', ['id' => (int) $tills[0]->getId()]],
                default => ['admin_device_index', 'Choisir la caisse', $this->eventParams],
            }),
            default => self::ready('Participation APE', \sprintf('%s par personne, encaissée par %s.', $amount, implode(', ', $names))),
        };
    }

    /** @return Check */
    private function device(Device $device, \DateTimeImmutable $now): array
    {
        $title = $device->getName().(null === $device->getTillLetter() ? '' : ' · caisse '.$device->getTillLetter());
        $seen = $device->getLastSeenAt();

        if (!$device->isPaired()) {
            return self::toFix($title, 'Pas encore jumelée. Affichez un code, puis scannez-le avec la tablette. Si elle ne sert pas ce soir, retirez-la dans Postes.', 'admin_device_code', 'Jumeler la tablette', ['id' => (int) $device->getId()]);
        }
        if ($device->isExpired($now)) {
            return self::toFix($title, 'Son jumelage a expiré avec l\'événement. Corrigez la date : il est prolongé aussitôt, sans nouveau code.', 'admin_event_edit', 'Corriger la date', ['id' => (int) $device->getEvent()->getId(), '_fragment' => 'date']);
        }
        if (null !== $seen && $seen > $now->modify(\sprintf('-%d minutes', self::SEEN_MINUTES))) {
            return self::ready($title, $device->getEvent()->isActive() ? 'Jumelée et connectée.' : 'Jumelée et connectée : elle attend l\'ouverture.');
        }

        $since = null === $seen ? 'Jumelée, mais jamais vue depuis.' : \sprintf('Pas vue depuis le %s.', $seen->setTimezone(new \DateTimeZone($this->timezone))->format('d/m \à H \h i'));

        return self::toFix($title, $since.' Allumez-la, ouvrez l\'application « Comptoir » et vérifiez sa connexion, puis actualisez cette page. Si elle ne sert pas ce soir, retirez-la dans Postes.', 'admin_device_index', 'Voir le poste', $this->eventParams + ['_fragment' => 'poste-'.$device->getId()]);
    }

    /** @return Check */
    private static function payments(Device $till): array
    {
        $title = $till->getName().' · moyens de paiement';
        $labels = implode(', ', array_map(static fn ($m): string => $m->label(), $till->getPaymentMethods()));

        return $till->hasChosenPaymentMethods()
            ? self::ready($title, $labels.'.')
            : self::toFix($title, \sprintf('Jamais réglés : la caisse accepte %s par défaut. Vérifiez-les dans ses réglages, puis enregistrez.', $labels), 'admin_device_settings', 'Régler la caisse', ['id' => (int) $till->getId()]);
    }

    /**
     * @param list<Device> $devices
     *
     * @return list<Device>
     */
    private static function withRole(array $devices, DeviceRole $role): array
    {
        return array_values(array_filter($devices, static fn (Device $d): bool => $role === $d->getRole()));
    }

    /** @return Check */
    private static function ready(string $title, string $detail): array
    {
        return ['ok' => true, 'title' => $title, 'detail' => $detail, 'route' => null, 'params' => [], 'action' => null];
    }

    /**
     * @param array<string, int|string> $params
     *
     * @return Check
     */
    private static function toFix(string $title, string $detail, string $route, string $action, array $params = []): array
    {
        return ['ok' => false, 'title' => $title, 'detail' => $detail, 'route' => $route, 'params' => $params, 'action' => $action];
    }
}
