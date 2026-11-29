<?php

namespace App\Enum;

enum OrderStatus: string
{
    case New = 'new';
    /** Ancienne étape « En préparation » : plus proposée, gardée pour les commandes existantes, affichée « En cuisine ». */
    case Prep = 'prep';
    case Ready = 'ready';
    case Served = 'served';
    case Cancelled = 'cancelled';

    /** Délai pendant lequel la passe peut remettre en « Prête » une commande partie (plateau revenu). */
    public const RETURN_MINUTES = 15;

    /**
     * Transitions autorisées à la cuisine (la passe) : « En cuisine » → « Prête » → « Partie » ou « Remise ».
     * Une ancienne commande « prep » passe aussi en « Prête ». Le retour à la passe (served → ready)
     * est à part, limité dans le temps : voir KitchenController::returnToPass().
     * L'annulation n'en fait pas partie, elle est réservée à l'administration.
     */
    public function canAdvanceTo(self $next): bool
    {
        return match ($this) {
            self::New, self::Prep => self::Ready === $next,
            self::Ready => self::Served === $next,
            self::Served, self::Cancelled => false,
        };
    }

    public function canBeCancelled(): bool
    {
        return self::Cancelled !== $this;
    }

    /** Étape affichée : « prep » se montre comme « new » (En cuisine). */
    public function stage(): self
    {
        return self::Prep === $this ? self::New : $this;
    }

    /**
     * Libellé commun à tous les écrans (même texte que public/js/order-status.js).
     * Une commande à table servie s'affiche « Partie · table 304 · 20 h 14 » : voir templates/_order_status.html.twig.
     */
    public function label(): string
    {
        return match ($this->stage()) {
            self::Ready => 'Prête',
            self::Served => 'Remise',
            self::Cancelled => 'Annulée',
            default => 'En cuisine',
        };
    }

    /** Classe CSS de la couleur de l'étape (public/css/base.css), toujours avec le libellé écrit. */
    public function cssClass(): string
    {
        return 'st-'.$this->stage()->value;
    }
}
