<?php

namespace App\Controller\Admin;

use App\Repository\EventRepository;
use App\Service\Readiness;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** « Prêt pour ce soir ? » : lecture seule, aucune action possible ici (route en GET seulement). */
#[IsGranted('ROLE_ADMIN')]
class ReadinessController extends AbstractController
{
    #[Route('/admin/pret', name: 'admin_readiness', methods: ['GET'])]
    public function index(Request $request, Readiness $readiness, EventRepository $events): Response
    {
        // ?evenement=12 : un événement en préparation, à vérifier avant de l'activer
        $chosen = $request->query->has('evenement')
            ? $events->findFromQuery($request->query->getString('evenement')) ?? throw $this->createNotFoundException('Événement introuvable.')
            : null;
        $now = new \DateTimeImmutable();

        return $this->render('admin/readiness/index.html.twig', ['now' => $now, 'events' => $events->findAllByDateDesc(), ...$readiness->check($now, $chosen)]);
    }
}
