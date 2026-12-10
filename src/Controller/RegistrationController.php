<?php

namespace App\Controller;

use App\Entity\User;
use App\Form\RegistrationFormType;
use App\Service\EmailService;
use App\Service\UserService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

class RegistrationController extends AbstractController
{
    public function __construct(
        private readonly UserService $userService,
        private readonly EmailService $emailService,
    ) {}

    #[Route('/register', name: 'app_register')]
    public function register(Request $request): Response
    {
        $user = new User();
        $form = $this->createForm(RegistrationFormType::class, $user);
        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            //Récupération du fichier
            $file = $form->get('icon')->getData();

            //Appel du service
            $flash = $this->userService->create($user, $file);

            $this->addFlash($flash["type"], $flash["message"]);

            if ($flash["type"] === "success") {
                try {
                    $this->emailService->sendEmail($user);
                } catch (TransportExceptionInterface $t) {
                    $this->addFlash("warning", "Le mail de confirmation n'a pas pu être envoyé");
                }
            }

            return $this->redirectToRoute('app_register');
        }

        return $this->render('registration/register.html.twig', [
            'registrationForm' => $form,
        ]);
    }
}
