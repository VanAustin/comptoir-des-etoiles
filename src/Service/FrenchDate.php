<?php

namespace App\Service;

/** Dates en toutes lettres, sans dépendre de l'extension intl du serveur. */
final class FrenchDate
{
    private const DAYS = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    private const MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    /** « samedi 27 février 2027 » */
    public static function long(\DateTimeInterface $date): string
    {
        return self::DAYS[(int) $date->format('w')].' '.self::short($date).' '.$date->format('Y');
    }

    /** « 27 février », « 1er mars » */
    public static function short(\DateTimeInterface $date): string
    {
        $day = (int) $date->format('j');

        return $day.(1 === $day ? 'er' : '').' '.self::MONTHS[(int) $date->format('n') - 1];
    }
}
