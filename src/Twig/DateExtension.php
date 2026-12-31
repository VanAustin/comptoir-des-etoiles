<?php

namespace App\Twig;

use App\Service\FrenchDate;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

class DateExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            // event.date|long_date → « samedi 27 février 2027 »
            new TwigFilter('long_date', FrenchDate::long(...)),
        ];
    }
}
