<?php

namespace App\Controller\Admin;

use App\Service\Readiness;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** « Prêt pour ce soir ? » : lecture seule, aucune action possible ici (route en GET seulement). */
#[IsGranted('ROLE_ADMIN')]
class ReadinessController extends AbstractController
{
    #[Route('/admin/pret', name: 'admin_readiness', methods: ['GET'])]
    public function index(Readiness $readiness): Response
    {
        $now = new \DateTimeImmutable();

        return $this->render('admin/readiness/index.html.twig', ['now' => $now, ...$readiness->check($now)]);
    }
}
