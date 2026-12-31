<?php

namespace App\Enum;

use App\Entity\Event;
use App\Menu\Categories;

/**
 * Les cinq postes proposés à l'installation (« Quel poste voulez-vous installer ? »).
 * Un préréglage seulement : la tablette enregistrée est une caisse, une passe ou un écran Arrivées
 * comme les autres, et ses réglages restent modifiables.
 */
enum DevicePreset: string
{
    case Bar = 'buvette';
    case Ticketing = 'billetterie';
    case CashOnly = 'caisse-especes';
    case Pass = 'passe';
    case Arrivals = 'arrivees';

    /** @return list<self> sans cuisine : les caisses seulement */
    public static function availableFor(Event $event): array
    {
        return array_values(array_filter(self::cases(), static fn (self $p): bool => $event->hasKitchen() || !$p->role()->needsKitchen()));
    }

    public function role(): DeviceRole
    {
        return match ($this) {
            self::Pass => DeviceRole::Kitchen,
            self::Arrivals => DeviceRole::Display,
            default => DeviceRole::Till,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Bar => 'Buvette',
            self::Ticketing => 'Billetterie',
            self::CashOnly => 'Caisse espèces',
            self::Pass => 'Passe',
            self::Arrivals => 'Écran Arrivées',
        };
    }

    public function description(Event $event): string
    {
        return match ($this) {
            self::Bar => $event->hasKitchen() ? 'Boissons et repas. Les plats partent à la passe.' : 'Boissons et repas, remis au comptoir.',
            self::Ticketing => 'Cartons du loto, billets ou jetons, remis tout de suite.',
            self::CashOnly => 'Pour une caisse sans terminal de carte.',
            self::Pass => 'La cuisine : annonce et fait partir les commandes.',
            self::Arrivals => 'Facultatif. Numéros en préparation, pour le public.',
        };
    }

    /** Classe CSS de l'icône (icons.css, ou base.css pour les icônes de l'interface). */
    public function icon(): string
    {
        return match ($this) {
            self::Bar => 'icon-cup-soda',
            self::Ticketing => 'icon-ticket',
            self::CashOnly => 'ui-icon-banknote',
            self::Pass => 'icon-chef-hat',
            self::Arrivals => 'ui-icon-monitor',
        };
    }

    /** Tout est remis à l'encaissement, sans numéro à annoncer. */
    public function isDirectSale(): bool
    {
        return self::Ticketing === $this;
    }

    /**
     * Moyens de paiement cochés au départ. « Offert » suppose une participation APE (le tampon) ;
     * jamais pour la billetterie.
     *
     * @return list<PaymentMethod>
     */
    public function paymentMethods(Event $event): array
    {
        $methods = self::CashOnly === $this ? [PaymentMethod::Cash] : PaymentMethod::defaults();

        return $this->canOffer($event) ? [...$methods, PaymentMethod::Offered] : $methods;
    }

    public function canOffer(Event $event): bool
    {
        return $event->getParticipationCents() > 0 && \in_array($this, [self::Bar, self::CashOnly], true);
    }

    /**
     * Catégories cochées au départ : la billetterie ne vend que les siennes, la buvette toutes les autres.
     *
     * @param list<string> $categories celles du menu
     *
     * @return list<string>
     */
    public function categories(array $categories): array
    {
        return array_values(array_filter($categories, fn (string $c): bool => match ($this) {
            self::Bar => !Categories::isTicketing($c),
            self::Ticketing => Categories::isTicketing($c),
            default => true,
        }));
    }
}
