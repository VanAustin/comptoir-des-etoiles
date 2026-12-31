<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class HomeController extends AbstractController
{
    /** Formats acceptés pour le logo déposé dans var/uploads/ (pas de SVG : il peut contenir du script). */
    private const LOGO_TYPES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'];

    /** Accueil : même page que /demarrer, la tablette va droit à l'écran de son rôle ou au jumelage. */
    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('start.html.twig');
    }

    /** Page ouverte sur la tablette pour saisir le code de jumelage. */
    #[Route('/appairer', name: 'app_pair', methods: ['GET'])]
    public function pair(): Response
    {
        return $this->render('pair.html.twig');
    }

    /** Écran Caisse : la page ne contient aucune donnée, le menu est lu par l'API avec le jeton. */
    #[Route('/caisse', name: 'app_till', methods: ['GET'])]
    public function till(): Response
    {
        return $this->render('till.html.twig');
    }

    /** Écran Cuisine : les commandes sont lues par l'API avec le jeton de la tablette. */
    #[Route('/cuisine', name: 'app_kitchen', methods: ['GET'])]
    public function kitchen(): Response
    {
        return $this->render('kitchen.html.twig');
    }

    /** Écran Arrivées (tablette affichage) : les numéros sont lus par l'API avec le jeton. */
    #[Route('/arrivees', name: 'app_arrivals', methods: ['GET'])]
    public function arrivals(): Response
    {
        return $this->render('arrivals.html.twig');
    }

    /** Écran d'attente d'une tablette jumelée à un événement pas encore activé. */
    #[Route('/attente', name: 'app_waiting', methods: ['GET'])]
    public function waiting(): Response
    {
        return $this->render('waiting.html.twig');
    }

    /**
     * Logo de l'association : déposé par chaque installation dans var/uploads/,
     * jamais commité. À défaut, le logo générique du dépôt.
     */
    #[Route('/logo', name: 'app_logo', methods: ['GET'])]
    public function logo(#[Autowire('%kernel.project_dir%')] string $projectDir): Response
    {
        $path = $projectDir.'/public/img/logo-generique.svg';
        $type = 'image/svg+xml';
        foreach (self::LOGO_TYPES as $extension => $mimeType) {
            if (is_file($candidate = $projectDir.'/var/uploads/logo.'.$extension)) {
                $path = $candidate;
                $type = $mimeType;
                break;
            }
        }

        // Type déclaré explicitement : pas besoin du composant symfony/mime
        $response = new BinaryFileResponse($path, headers: ['Content-Type' => $type]);
        $response->setPublic();
        $response->setMaxAge(3600);

        return $response;
    }
}
