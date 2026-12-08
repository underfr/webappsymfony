# TP EasyAdmin : modifier le mot de passe d'un utilisateur

## Analyse de l'existant

| Fichier | Notes |
| --- | --- |
| DashboardController | `routeName: 'admin'` et `routePath: '/admin'` : toutes les routes CRUD s'appellent `admin_<entité>_<action>` (ex : `admin_user_index` -> `/admin/user`). Pas de `configureUserMenu()` : c'est le menu utilisateur par défaut |
| UserCrudController | Il gère User. Le champ password est un RepeatedType avec `hash_property_path` et `->onlyWhenCreating()` |
| User.php | `$password` contient le hash, avec `getPassword()` / `setPassword()`. Les contraintes NotBlank / Length sur ce champ sont commentées |
| UserService | Il reçoit EntityManagerInterface, UserRepository, ValidatorInterface et UploadFileService. Méthodes : `editProfile()` et `create()` |
| security.yaml | Hasher `'auto'` (choisit le meilleur algorithme disponible). access_control : `^/admin` exige ROLE_ADMIN |
| easyadmin.yaml | `type: easyadmin.routes` : c'est EasyAdmin qui génère les routes à partir des dashboards et des CrudControllers |

Pourquoi password n'est pas dans le formulaire d'édition ?
- À cause de `->onlyWhenCreating()`

Length sur l'attribut password vérifie-t-il le mot de passe saisi ?
- Non, le validateur vérifie la propriété de l'entité, qui contient le hash (environ 60 caractères ou plus), pas ce que l'utilisateur a tapé

## Questions des étapes

Différence entre `linkToCrudAction()` et `linkToRoute()` ?
- `linkToCrudAction()` vise une méthode du CrudController, EasyAdmin génère l'URL avec l'id et le contexte admin
- `linkToRoute()` vise n'importe quelle route Symfony, il faut passer les paramètres soi-même

Qui génère la route ?
- Le chargeur `easyadmin.routes` (dashboard + CRUD + `#[AdminRoute]`)

Le rôle de MapEntity ?
- Il prend `{id}` dans l'URL, fait la requête Doctrine find et donne directement le User, si l'id n'existe pas il renvoie une 404

Pourquoi le GET ne doit rien modifier ?
- GET est une méthode « sûre » : un lien, un rechargement du navigateur, un robot ou une simple balise `<img>` peuvent la déclencher sans que l'utilisateur le veuille, et elle n'a pas de jeton CSRF. Les modifications passent uniquement par le POST du formulaire

Pourquoi le layout du bundle plutôt que base.html.twig ?
- base.html.twig est le layout du site public, le layout du bundle garde le menu latéral, la barre du haut, le thème, le CSS/JS de l'admin

L'intérêt de garder le contexte EasyAdmin ?
- La fonction `ea()` donne au template le dashboard en cours, le menu, le thème, les traductions

Pourquoi pas `md5()` ou `sha256()` ?
- Trop rapides (force brute facile) et pas de sel (même mot de passe = même hash). Le hasher `'auto'` (bcrypt / argon2id) est lent exprès et salé

Pourquoi `persist()` n'est pas nécessaire ?
- Le User est déjà managé par Doctrine (chargé par MapEntity), `flush()` suffit pour faire l'UPDATE. `persist()` sert seulement pour une nouvelle entité

L'intérêt de réutiliser le service dans une commande ?
- Une seule logique de hachage pour le web et la console (ex : débloquer un admin). La commande doit gérer ses propres droits

Quel problème évite le Post/Redirect/Get ?
- Sans redirection, F5 renvoie le POST et refait la modification. Avec la redirection, F5 recharge juste la liste

## Répartition des responsabilités

| Fichier | Rôle |
| --- | --- |
| UserCrudController | Route, droits (IsGranted), récupère le User, gère le formulaire, le flash et la redirection |
| ChangePasswordType | Les 2 champs, la validation (NotBlank, Length) et le CSRF. Pas lié à User (`data_class: null`) |
| UserService | Hache le mot de passe, `setPassword()` et `flush()` |
| change_password.html.twig | Affiche l'email du compte, le formulaire et le bouton Annuler |

Choix :
- Longueur min 6 (règle du TP, le squelette disait 12 : à confirmer avec le formateur), max 4096 (limite du hasher Symfony)
- `'form' => $form` dans `render()` : statut 422 automatique si le formulaire est invalide
- Le flash est ajouté seulement après l'appel au service

## Recette

Tests faits avec un admin, un compte cible non admin et un compte témoin. Les tests « auto » viennent d'un script de requêtes HTTP (28/28 OK).

| Test | Attendu | Résultat |
| --- | --- | --- |
| Ouverture depuis la liste | Page et compte corrects | OK |
| Navigation Annuler | Retour à la liste sans modification | OK |
| GET direct sur la page | Aucun changement | OK |
| Soumission vide | Erreur, aucune modification | OK |
| Confirmation différente | Erreur, aucune modification | OK |
| Mot de passe trop court | Erreur, aucune modification | OK |
| Jeton CSRF absent ou altéré | Rejeté, aucune modification | OK |
| Soumission valide | Redirection et message de succès | OK |
| Connexion avec le nouveau mot de passe | Connexion réussie | OK |
| Connexion avec l'ancien mot de passe | Connexion refusée | OK |
| Compte témoin et autres attributs | Aucune modification | OK |
| GET direct avec ROLE_USER | 403 | OK |
| POST direct avec ROLE_USER | 403, aucune modification | OK |
| Accès sans authentification | Redirection vers la connexion | OK |
| Id inexistant (admin connecté) | 404 | OK |
| Création et édition standard | Fonctionnement conservé | OK |

## Synthèse sécurité

Masquer l'action suffit à bloquer l'accès à l'URL ?
- Non, on peut taper l'URL à la main. access_control bloque `^/admin` avant le contrôleur, IsGranted protège la méthode elle-même (défense en profondeur)

Pourquoi un jeton CSRF quand on est connecté ?
- Le navigateur envoie le cookie de session tout seul, un site malveillant pourrait soumettre le formulaire à la place de l'admin. Le jeton prouve que la requête vient de notre page

Pourquoi RepeatedType / PasswordType ne hachent pas le mot de passe ?
- Ce sont des types de saisie, ils récupèrent juste une chaîne. Le hachage c'est de la logique métier, donc dans le service

Un admin peut changer le mot de passe d'un autre admin ?
- Risqué : un admin compromis pourrait prendre tous les comptes admin. Un Voter (attribut CHANGE_PASSWORD, sujet = le User ciblé) pourrait refuser si la cible est admin et que l'auteur n'est pas ROLE_SUPER_ADMIN

Que journaliser ?
- Qui (l'admin), sur quel compte, quand, l'IP et le résultat
- Jamais : le mot de passe (en clair ou haché), le jeton CSRF, l'id de session
