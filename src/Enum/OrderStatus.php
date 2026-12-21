<?php

namespace App\Enum;

enum OrderStatus: string
{
    case New = 'new';
    /** Ancienne étape « En préparation » : plus proposée, gardée pour les commandes existantes, affichée « À annoncer ». */
    case Prep = 'prep';
    /** Lue aux cuisiniers par la passe. */
    case Announced = 'announced';
    /** Ancienne étape « Prête » : plus proposée, gardée pour les commandes existantes, affichée « Annoncée ». */
    case Ready = 'ready';
    case Served = 'served';
    case Cancelled = 'cancelled';

    /** Délai pendant lequel la passe peut remettre en « Annoncée » une commande partie (plateau revenu). */
    public const RETURN_MINUTES = 15;

    /**
     * Transitions autorisées à la cuisine (la passe) : « À annoncer » → « Annoncée » → « Partie » ou « Remise ».
     * Les anciennes étapes suivent le même chemin : prep comme new, ready comme announced.
     * Le retour à la passe (served → announced)
     * est à part, limité dans le temps : voir KitchenController::returnToPass().
     * L'annulation n'en fait pas partie, elle est réservée à l'administration.
     */
    public function canAdvanceTo(self $next): bool
    {
        return match ($this) {
            self::New, self::Prep => self::Announced === $next,
            self::Announced, self::Ready => self::Served === $next,
            self::Served, self::Cancelled => false,
        };
    }

    public function canBeCancelled(): bool
    {
        return self::Cancelled !== $this;
    }

    /** Étape affichée : les anciennes étapes se montrent comme les nouvelles (prep : À annoncer, ready : Annoncée). */
    public function stage(): self
    {
        return match ($this) {
            self::Prep => self::New,
            self::Ready => self::Announced,
            default => $this,
        };
    }

    /**
     * Étapes d'une commande qui attend encore, anciennes comprises.
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::New, self::Prep, self::Announced, self::Ready];
    }

    /**
     * Libellé commun à tous les écrans (même texte que public/js/order-status.js).
     * Une commande à table servie s'affiche « Partie · table 304 · 20 h 14 » : voir templates/_order_status.html.twig.
     */
    public function label(): string
    {
        return match ($this->stage()) {
            self::Announced => 'Annoncée',
            self::Served => 'Remise',
            self::Cancelled => 'Annulée',
            default => 'À annoncer',
        };
    }

    /** Classe CSS de la couleur de l'étape (public/css/base.css), toujours avec le libellé écrit. */
    public function cssClass(): string
    {
        return 'st-'.$this->stage()->value;
    }
}
