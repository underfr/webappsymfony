<?php

namespace App\Controller;

use App\Form\ForgotPasswordType;
use App\Form\ResetPasswordType;
use App\Service\PasswordResetService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;

class PasswordResetController extends AbstractController
{
    #[Route('/forgot-password', name: 'app_forgot_password', methods: ['GET', 'POST'])]
    public function request(Request $request, PasswordResetService $passwordResetService, LoggerInterface $logger): Response
    {
        $form = $this->createForm(ForgotPasswordType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $email = $form->getData()['email'];

            try {
                $passwordResetService->requestReset($email);
            } catch (\Throwable $e) {
                $logger->error('Échec de la demande de réinitialisation de mot de passe', ['exception' => $e::class]);
            }

            return $this->redirectToRoute('app_forgot_password_sent');
        }

        return $this->render('security/forgot_password.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route('/forgot-password/sent', name: 'app_forgot_password_sent', methods: ['GET'])]
    public function sent(): Response
    {
        return $this->render('security/forgot_password_sent.html.twig');
    }

    #[Route('/reset-password/link/{token}', name: 'app_reset_password_link', methods: ['GET'])]
    public function link(string $token, Request $request): Response
    {
        $request->getSession()->set('password_reset_token', $token);

        return $this->noStore($this->redirectToRoute('app_reset_password'));
    }

    #[Route('/reset-password', name: 'app_reset_password', methods: ['GET', 'POST'])]
    public function reset(Request $request, PasswordResetService $passwordResetService): Response
    {
        $session = $request->getSession();
        $token = $session->get('password_reset_token');

        try {
            if (!is_string($token) || $token === '') {
                return $this->noStore($this->redirectToRoute('app_forgot_password'));
            }

            $passwordResetService->validateToken($token);

            $form = $this->createForm(ResetPasswordType::class);
            $form->handleRequest($request);

            if ($form->isSubmitted() && $form->isValid()) {
                $plainPassword = $form->getData()['plainPassword'];
                $passwordResetService->resetPassword($token, $plainPassword);
                $session->remove('password_reset_token');
                $this->addFlash('success', 'Votre mot de passe a été modifié, vous pouvez vous connecter.');

                return $this->noStore($this->redirectToRoute('app_login'));
            }

            return $this->noStore($this->render('security/reset_password.html.twig', [
                'form' => $form,
            ]));
        } catch (ResetPasswordExceptionInterface) {
            $session->remove('password_reset_token');
            $this->addFlash('danger', 'Lien invalide ou expiré.');

            return $this->noStore($this->redirectToRoute('app_forgot_password'));
        }
    }

    private function noStore(Response $response): Response
    {
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
