<?php

namespace App\Controller;

use App\Repository\EventRepository;
use App\Service\EventSteps;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Accueil de l'administration : l'événement en 5 étapes (états calculés par App\Service\EventSteps). */
#[IsGranted('ROLE_ADMIN')]
class AdminController extends AbstractController
{
    #[Route('/admin', name: 'app_admin', methods: ['GET'])]
    public function index(Request $request, EventRepository $events, EventSteps $steps): Response
    {
        $now = new \DateTimeImmutable();
        $event = $request->query->has('evenement')
            ? $events->findFromQuery($request->query->getString('evenement')) ?? throw $this->createNotFoundException('Événement introuvable.')
            : $steps->currentEvent($now);

        return $this->render('admin/index.html.twig', [
            'event' => $event,
            'status' => $event ? $steps->status($event, $now) : null,
            'steps' => $event ? $steps->steps($event, $now) : [],
        ]);
    }
}
