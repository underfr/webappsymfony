<?php

namespace App\Controller\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\Dashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\Font;
use EasyCorp\Bundle\EasyAdminBundle\Config\Theme;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractDashboardController;
use Symfony\Component\HttpFoundation\Response;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;

#[AdminDashboard(routePath: '/admin', routeName: 'admin')]
class DashboardController extends AbstractDashboardController
{

    public function __construct(
        private AdminUrlGenerator $adminUrlGenerator
    ) {}

    public function index(): Response
    {
        $url = $this->adminUrlGenerator
        ->setController(CategoryCrudController::class)
        ->generateUrl();
        return $this->redirect($url);
    }

    public function configureDashboard(): Dashboard
    {
        return Dashboard::new()
            ->setTitle('Book Library')
            ->setTheme(Theme::new()
                ->primaryColor('indigo')
                ->radius('lg')
                ->spacing('sm')
                ->grays('stone')
                ->font(base: Font::Rubik)
            );
    }

    public function configureMenuItems(): iterable
    {
        yield MenuItem::linkToDashboard('Dashboard', 'fa fa-home');

        yield MenuItem::section('Bibliothèque');
        yield MenuItem::linkTo(BookCrudController::class, 'Livres', 'fa-solid fa-book');
        yield MenuItem::linkTo(CategoryCrudController::class, 'Catégories', 'fa-solid fa-tag');

        yield MenuItem::section('Utilisateurs');
        yield MenuItem::linkTo(UserCrudController::class, 'Utilisateurs', 'fa-regular fa-user');
        yield MenuItem::linkTo(ProfilIconCrudController::class, 'Icônes de profil', 'fa-regular fa-image');

        yield MenuItem::section();
        yield MenuItem::linkToUrl('Retour au site', 'fa-solid fa-arrow-left', '/');
    }
}
