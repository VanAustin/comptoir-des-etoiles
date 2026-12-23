<?php

namespace App\Enum;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case Card = 'card';
    /** Une partie en espèces, le reste passé au terminal de carte. */
    case CashAndCard = 'mixed';
    /**
     * Consommation d'un membre de l'APE qui a payé sa participation : rien d'encaissé, stock
     * décompté, valeur au prix de vente gardée à part. Jamais proposé par défaut.
     */
    case Offered = 'offered';

    /**
     * Moyens d'une caisse jamais réglée.
     *
     * @return list<self>
     */
    public static function defaults(): array
    {
        return [self::Cash, self::Card, self::CashAndCard];
    }

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Espèces',
            self::Card => 'Carte',
            self::CashAndCard => 'Espèces + carte',
            self::Offered => 'Offert · membre APE',
        };
    }
}
