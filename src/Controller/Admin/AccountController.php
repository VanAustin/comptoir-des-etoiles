<?php

namespace App\Controller\Admin;

use App\Command\NewPasswordPrompt;
use App\Entity\AdminUser;
use App\EventListener\SessionIdleListener;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;

/** « Mon compte » : la personne connectée, sans rapport avec l'événement. Pour l'instant, son mot de passe. */
#[IsGranted('ROLE_ADMIN')]
class AccountController extends AbstractController
{
    #[Route('/admin/compte', name: 'admin_account', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        #[CurrentUser] AdminUser $admin,
        UserPasswordHasherInterface $hasher,
        RateLimiterFactoryInterface $passwordChangeLimiter,
        EntityManagerInterface $entityManager,
        AuditLogger $auditLogger,
        Security $security,
    ): Response {
        $errors = [];

        if ($request->isMethod('POST')) {
            $input = $request->getPayload();
            if (!$this->isCsrfTokenValid('admin-password', $input->getString('_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $password = $input->getString('new_password');
            $limiter = $passwordChangeLimiter->create($admin->getUserIdentifier());
            // Une session laissée ouverte ne permet pas d'essayer des mots de passe sans fin
            if (!$limiter->consume()->isAccepted()) {
                $errors['current'] = 'Trop d\'essais. Patientez 15 minutes, puis réessayez.';
            } elseif (!$hasher->isPasswordValid($admin, $input->getString('current_password'))) {
                $errors['current'] = 'Ce n\'est pas votre mot de passe actuel.';
            }
            if (mb_strlen($password) < NewPasswordPrompt::MIN_LENGTH) {
                $errors['new'] = \sprintf('Le mot de passe doit faire au moins %d caractères.', NewPasswordPrompt::MIN_LENGTH);
            } elseif (mb_strlen($password) > NewPasswordPrompt::MAX_LENGTH) {
                $errors['new'] = 'Le mot de passe est trop long.';
            } elseif (!hash_equals($password, $input->getString('confirmation'))) {
                $errors['confirmation'] = 'Les deux saisies sont différentes.';
            }

            if (!$errors) {
                $admin->setPassword($hasher->hashPassword($admin, $password));
                $auditLogger->log('admin.password', 'admin:'.$admin->getUserIdentifier());
                $entityManager->flush();
                $limiter->reset();

                // L'ancienne empreinte ne vaut plus rien : tous les appareils sont déconnectés, sauf celui-ci
                $remember = $request->cookies->has(SessionIdleListener::REMEMBER_ME_COOKIE);
                $security->login($admin, 'form_login', 'main', $remember ? [(new RememberMeBadge())->enable()] : []);
                $this->addFlash('info', 'Votre mot de passe est changé. Vos autres appareils sont déconnectés.');

                return $this->redirectToRoute('admin_account');
            }
        }

        // Aucun mot de passe saisi n'est renvoyé dans la page
        return $this->render('admin/account.html.twig', [
            'errors' => $errors,
            'min_length' => NewPasswordPrompt::MIN_LENGTH,
        ], new Response(status: $errors ? 422 : 200));
    }
}
