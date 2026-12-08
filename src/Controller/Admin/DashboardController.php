<?php

namespace App\Controller\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\Dashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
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
            ->setTitle('Book Library');
    }

    public function configureMenuItems(): iterable
    {
        yield MenuItem::linkToDashboard('Dashboard', 'fa fa-home');
        yield MenuItem::linkTo(BookCrudController::class, 'Book', 'fa-solid fa-book');
        yield MenuItem::linkTo(CategoryCrudController::class, 'Category', 'fa-solid fa-tag');
        yield MenuItem::linkTo(UserCrudController::class, 'User', 'fa-regular fa-user');
        yield MenuItem::linkTo(ProfilIconCrudController::class, 'Profil Icon', 'fa-regular fa-image');
    }
}
