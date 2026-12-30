<?php

/*
 * Une tablette qui se jumelle, dans son propre processus (PairingControllerTest) : lit un code par
 * ligne, l'envoie à /api/pair et répond par une ligne « statut lettre ».
 */

use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 2).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');
$kernel = new Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
$kernel->boot();
// Connexion ouverte d'avance : les deux tablettes partent vraiment ensemble
$kernel->getContainer()->get('doctrine')->getConnection()->executeQuery('SELECT 1');
echo "pret\n";

while (false !== $code = fgets(\STDIN)) {
    $request = Request::create('/api/pair', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['code' => trim($code)], \JSON_THROW_ON_ERROR));
    $response = $kernel->handle($request);
    $data = json_decode((string) $response->getContent(), true);
    echo $response->getStatusCode().' '.($data['device']['tillLetter'] ?? '-')."\n";
}
