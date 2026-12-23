<?php

namespace App\Enum;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case Card = 'card';
    /** Une partie en espèces, le reste passé au terminal de carte. */
    case CashAndCard = 'mixed';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Espèces',
            self::Card => 'Carte',
            self::CashAndCard => 'Espèces + carte',
        };
    }
}
