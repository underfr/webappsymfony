# TP 8 : mot de passe oublié avec Symfony Mailer et Messenger

## Analyse de l'existant (étape 0)

| Fichier | Notes |
| --- | --- |
| EmailService.php | `sendEmail(User $user)` avec MailerInterface et TemplatedEmail, expéditeur `noreply@book-library.local`. Pas de try/catch : l'exception remonte au contrôleur |
| templates/email/registration.html.twig | Mail de bienvenue, CSS dans un bloc `<style>` à l'intérieur de `{% apply inline_css %}` |
| EmailController.php | Route `/email` de démo |
| UserService.php | `changePassword(User $user, string $plainPassword)` : hash + `flush()` |
| UserRepository.php | `findOneBy(['email' => ...])` pour retrouver le compte |
| login.html.twig | Formulaire de connexion, c'est là qu'on ajoute le lien « Mot de passe oublié ? » |
| messenger.yaml | Transports `async` (Doctrine), `failed`, `sync`. SendEmailMessage était routé vers `sync` |
| security.yaml | Connexion par `email`, access_control : seul `^/admin` est protégé |

Écarts avec la branche du formateur :
- Le dossier des mails est `templates/email/` (singulier), pas `templates/emails/`
- Pas de `assets/styles/email.css` ni d'alias `@styles` : `source('@styles/email.css')` plante, j'ai gardé le bloc `<style>` comme le mail de bienvenue
- Pas de `ChangePasswordTest.php`, les exemples de WebTestCase sont `RegistrationControllerTest` et `DashboardControllerTest`

Qui construit le courriel ?
- `EmailService` : il crée le TemplatedEmail (expéditeur, destinataire, sujet, template, contexte). Le HTML est rendu par Twig (`BodyRenderer`) juste avant l'envoi

Qui le transmet ?
- `MailerInterface` le met dans un `SendEmailMessage` sur le bus Messenger. Le handler du Mailer l'envoie au SMTP de `MAILER_DSN` (Mailpit). En sync c'est fait pendant la requête, en async c'est le worker

Où est stockée la demande lorsque le transport est asynchrone ?
- Dans la table `messenger_messages` (transport Doctrine de `MESSENGER_TRANSPORT_DSN`). Après 3 échecs elle part dans la file `failed` (même table, `queue_name = failed`)
- À ne pas confondre avec la demande de réinitialisation elle-même, qui est dans `reset_password_request`

Pourquoi un utilisateur non connecté doit-il accéder aux deux formulaires ?
- Il a oublié son mot de passe, donc il ne peut pas se connecter. Ici rien à ajouter dans security.yaml puisque seul `/admin` est restreint

## Le bundle reset-password (étape 1)

`composer require symfonycasts/reset-password-bundle` (v1.26.1), puis `make:reset-password` dans la branche temporaire `tp/reset-scaffold`. Je n'ai gardé que l'entité, le repository et `reset_password.yaml`.

| Champ de ResetPasswordRequest | Rôle |
| --- | --- |
| `user` | `ManyToOne` vers User, `user_id` NOT NULL + clé étrangère |
| `selector` | 20 caractères, sert à retrouver la demande en base |
| `hashed_token` | Hash (HMAC signé avec `APP_SECRET`) de la partie secrète du jeton |
| `requested_at` | Date de la demande, utilisée pour le throttle |
| `expires_at` | Date d'expiration (demande + `lifetime`) |

Le jeton complet n'est jamais en base : il fait 40 caractères (selector + vérificateur), la base garde le selector et un hash de 44 caractères. Vérifié en recette : `LENGTH(selector) = 20`, `LENGTH(hashed_token) = 44`.

Remarques :
- La migration `Version20261210111716` contient juste le `CREATE TABLE` et la clé étrangère
- `doctrine:migrations:migrate` avertit d'une ancienne migration exécutée dont le fichier n'existe plus (`Version20261207085154`), ce n'est pas bloquant
- La clé étrangère n'a pas de `onDelete: CASCADE` : on ne peut pas supprimer un compte qui a une demande en cours

## Formulaires et routes (étapes 2 et 4)

| Route | Méthode | Rôle |
| --- | --- | --- |
| `app_forgot_password` `/forgot-password` | GET, POST | Formulaire de demande (email seul, pas lié à User) |
| `app_forgot_password_sent` `/forgot-password/sent` | GET | Toujours le même message, que le compte existe ou pas |
| `app_reset_password_link` `/reset-password/link/{token}` | GET | Met le jeton en session puis redirige vers une URL sans jeton (`Referrer-Policy: no-referrer`, `Cache-Control: no-store`) |
| `app_reset_password` `/reset-password` | GET, POST | Formulaire du nouveau mot de passe (étape 8) |

Pourquoi passer le jeton en session ?
- Pour qu'il ne reste pas dans l'URL : historique du navigateur, en-tête Referer vers d'autres sites, logs du serveur

## Service de mail (étape 3)

`sendResetPasswordEmail(User $user, string $resetUrl)` ajouté dans `EmailService`, pas de deuxième service. Le contexte ne contient que des chaînes : `expediteur`, `destinataire`, `resetUrl`.

Pourquoi transmettre une URL complète au template plutôt que l'entité User ou `path()` ?
- En async, le message est mis en file **sans être rendu** : le rendu Twig se fait dans le worker. Il n'y a pas de requête HTTP, donc `path()` / `url()` ne connaissent pas le bon domaine
- Le contexte est sérialisé dans `messenger_messages` : une entité Doctrine c'est lourd (relations, proxies) et ça met des données du compte en clair dans la file

Du coup j'ai aussi corrigé `sendEmail()` : il passait `'user' => $user`, maintenant c'est `firstname`, `lastname` et `userEmail`. Attention, la clé `email` est interdite dans le contexte, c'est une variable réservée par Symfony dans les templates de mail.

## Orchestration (étape 5)

`PasswordResetService::requestReset()` :
1. Cherche le compte par email, s'il n'existe pas on sort sans rien envoyer
2. `generateResetToken()` : le bundle crée et enregistre la demande. Si une demande récente existe (throttle) on sort sans rien dire
3. Génère le chemin `app_reset_password_link` (`ABSOLUTE_PATH`) et le préfixe avec `APP_RESET_ORIGIN`
4. Appelle `EmailService::sendResetPasswordEmail()`

`APP_RESET_ORIGIN` est dans `.env.local` (`https://127.0.0.1:8001`, le port de `symfony serve`) et dans `.env.test` (`http://localhost`). Le domaine ne vient jamais de l'en-tête Host envoyé par le client.

Dans le contrôleur, l'appel est dans un try/catch : en cas de panne (SMTP, file) on log seulement la classe de l'exception, sans l'adresse, le lien ou le jeton, et on affiche la même page de confirmation.

Risque : un échec d'envoi après l'enregistrement laisse un jeton actif sans mail
- Pire, avec `throttle_limit` l'utilisateur ne peut pas refaire de demande pendant 30 minutes
- Stratégie simple : dans le service, attraper l'échec d'envoi, appeler `removeResetRequest()` du helper pour supprimer la demande, puis relancer l'exception
- Stratégie plus solide : une outbox transactionnelle, la demande et le message à envoyer sont écrits dans la même transaction, donc soit les deux existent, soit aucun

## Sync puis async (étape 6)

Seule la ligne de routage change : `SendEmailMessage: async`. En test, les transports `async` et `failed` sont en `in-memory://` (voir étape 9).

Le mail est mis en file **sans être rendu** : le rendu Twig se fait dans le worker. (Symfony rend quand même une copie pendant la requête pour les listeners, c'est elle que voient `assertEmailHtmlBodyContains` et le profiler, mais ce n'est pas le message qui part dans la file.)

Expérience :

| Moment | File `async` | Mails dans Mailpit |
| --- | --- | --- |
| Avant la demande, aucun worker | 0 | 3 |
| Après la demande (page de confirmation affichée) | 1 | 3 |
| Après `messenger:consume async` | 0 | 4 |

| Observation | Sync | Async |
| --- | --- | --- |
| Réponse HTTP attend le SMTP ? | Oui, l'envoi se fait pendant la requête | Non, juste un INSERT dans `messenger_messages` |
| Worker nécessaire ? | Non | Oui, `messenger:consume async` |
| Lieu de l'échec SMTP ? | Dans la requête : le contrôleur l'attrape | Dans le worker : 3 nouvelles tentatives puis file `failed` |
| Code EmailService modifié ? | Non | Non, seul `messenger.yaml` change |

Pourquoi aucun MessageHandler personnalisé n'est nécessaire ?
- Le Mailer fournit déjà le message `SendEmailMessage` et son handler (`Symfony\Component\Mailer\Messenger\MessageHandler`) qui appelle le transport SMTP. On choisit juste la file avec le routage

Conséquence : le mail de bienvenue de l'inscription passe aussi en async, il faut un worker qui tourne pour le recevoir. Et une file lente réduit le temps utile du lien de 30 minutes.

## Formulaire du nouveau mot de passe (étape 7)

`ResetPasswordType` : un RepeatedType `plainPassword`, `NotBlank` + `Length(min: 12, max: 128)`, `autocomplete="new-password"`. Template `security/reset_password.html.twig`. Il est branché dans `reset()` à l'étape 8.

Politique de mot de passe : l'inscription (`RegistrationFormType`) et le changement de mot de passe (`ChangePasswordType`) demandent 6 caractères minimum, la réinitialisation 12. Il faudrait la même règle partout, sinon on peut contourner les 12 caractères en passant par le changement de mot de passe.

## Valider le jeton et changer le mot de passe (étape 8)

### 8.1 UserService::changePassword()

Déjà propre chez moi : hash + `flush()`, pas de try/catch (le `catch (ORMException)` vide est dans `create()`, pas dans `changePassword()`). Côté EasyAdmin, `UserCrudController::changePassword()` appelle le service **avant** le flash de succès : si le `flush()` plante, l'exception remonte et le flash n'est jamais ajouté, donc pas de faux succès.

### 8.2 PasswordResetService

| Méthode | Rôle |
| --- | --- |
| `validateToken($token)` | `validateTokenAndFetchUser()` du bundle, lève une `ResetPasswordExceptionInterface` si le jeton est faux ou expiré. Ne consomme pas le jeton |
| `resetPassword($token, $plainPassword)` | Dans `wrapInTransaction()` : revalide le jeton, `UserService::changePassword()`, puis `removeRequests($user)` |

Pourquoi revalider le jeton dans la transaction ?
- Entre l'affichage du formulaire et l'envoi, le jeton a pu expirer ou être utilisé

Pourquoi une transaction ?
- Le changement de mot de passe et la suppression des demandes passent ensemble ou pas du tout. Si la suppression plante, le mot de passe n'est pas changé et le jeton reste valable, l'utilisateur peut réessayer
- Aucune exception Doctrine n'est attrapée : `wrapInTransaction()` fait le rollback et relance l'exception
- Tous les services utilisent le même EntityManager (celui par défaut, injecté partout par l'autowiring)

Limite : ça ne garantit pas l'usage unique si 2 requêtes arrivent en même temps avec le même jeton (les 2 peuvent valider avant que l'une supprime la demande)

### 8.3 Contrôleur reset()

- Pas de jeton en session : redirection vers `/forgot-password`
- Le jeton est validé **avant** de créer le formulaire : jamais de formulaire pour un jeton invalide
- Formulaire valide : `resetPassword()`, on retire le jeton de la session, flash de succès, redirection vers `/login` sans connexion automatique
- `ResetPasswordExceptionInterface` : on retire le jeton de la session, flash « Lien invalide ou expiré. », redirection vers `/forgot-password`
- Les erreurs de base ne sont pas attrapées : erreur 500, pas de faux succès, et elles ne sont pas confondues avec un lien invalide
- Toutes les réponses (pages et redirections) passent par une méthode privée `noStore()` qui ajoute `Referrer-Policy: no-referrer` et `Cache-Control: no-store`
- J'ai ajouté `<twig:Toast />` dans `forgot_password.html.twig` et `login.html.twig` pour afficher les flashs

Problème trouvé : Turbo
- Le projet a `symfony/ux-turbo`. Turbo intercepte l'envoi des formulaires et **ignore une réponse 200** : il attend une redirection ou une 422. Avec le code du TP (`'form' => $form->createView()`), un formulaire invalide renvoie 200 et l'utilisateur ne voit jamais ses erreurs (« les mots de passe doivent être identiques », email invalide)
- Correction : passer `'form' => $form` à `render()`. Quand le formulaire est soumis et invalide, Symfony met tout seul le statut 422 et Turbo affiche la page

## Tests (étape 9)

### Tests unitaires

`tests/Unit/Service/PasswordResetServiceTest.php` (mocks pour ce qu'on vérifie, stubs pour le reste) :

| Test | Vérifie |
| --- | --- |
| Adresse inconnue | `findOneBy` une fois, jamais de jeton ni de mail |
| Adresse connue | Jeton généré une fois, route `app_reset_password_link` en `ABSOLUTE_PATH`, mail envoyé au bon User avec `https://library.example.test/reset-password/link/fake-token` |
| Demande trop rapprochée | `TooManyPasswordRequestsException` : aucun mail |
| Jeton refusé | `InvalidResetPasswordTokenException` remonte, `changePassword()` et `removeRequests()` jamais appelés |
| Jeton valide | `changePassword()` puis `removeRequests()` une fois chacun |

`ResetPasswordToken` est une classe `final` : on crée un vrai objet (`new ResetPasswordToken('fake-token', $expiresAt)`) au lieu d'un mock. Le stub de l'EntityManager exécute le callback de `wrapInTransaction()`, sinon le test ne testerait rien.

`tests/Unit/Service/EmailServiceTest.php` :
- Le TemplatedEmail a le bon destinataire, sujet, template, `resetUrl`, et aucun objet dans le contexte
- Si le Mailer lève une `TransportException`, elle n'est pas masquée

### Tests HTTP

Dans `messenger.yaml`, bloc `when@test` : `async` et `failed` en `in-memory://`. Le routage reste `async`, il n'y a aucun envoi SMTP et on lit les enveloppes avec `messenger.transport.async` -> `getSent()`.

À savoir :
- Le transport in-memory est **vidé à chaque requête**, même avec `disableReboot()` (le kernel remet les services à zéro). Il faut compter les messages juste après la requête qui nous intéresse
- La base `app_test` est remise à zéro par Foundry (`ResetDatabase`), chaque test crée son compte avec `UserFactory`
- Les tests de l'inscription et de `/email` vérifient maintenant `assertQueuedEmailCount(1)` au lieu de `assertEmailCount(1)`

`tests/Controller/PasswordResetControllerTest.php` couvre la recette ci-dessous (12 tests).

## Recette (11.4)

| Scénario | Attendu | Test auto | Navigateur | OK |
| --- | --- | --- | --- | --- |
| Utilisateur anonyme | Accède aux formulaires publics | oui | oui | ✅ |
| Adresse mal formée | Validation refusée (422) | oui | | ✅ |
| Adresse inconnue | Confirmation générique, pas de mail | oui | oui | ✅ |
| Adresse connue | Même confirmation, mail en file | oui | oui | ✅ |
| Worker arrêté puis relancé | Mail reçu uniquement après traitement | | oui (file 1 -> 0, Mailpit 4 -> 5) | ✅ |
| Jeton modifié ou expiré | Aucun changement de mot de passe | oui (expiration simulée en base) | | ✅ |
| GET du lien | Aucun changement ni consommation du jeton | oui | oui (hash et demande inchangés) | ✅ |
| Confirmation différente | Formulaire invalide | oui | oui | ✅ |
| CSRF invalide | Aucun changement | oui | | ✅ |
| Jeton valide puis réutilisé | Premier changement OK, second refusé | oui | oui | ✅ |
| Ancien et nouveau mot de passe | Ancien refusé, nouveau accepté | oui | oui (connexion avec le nouveau) | ✅ |

Pour l'expiration je n'ai pas changé `lifetime` à 10 secondes : le test met `expires_at` dans le passé directement en base (`app_test`), c'est plus rapide et ça ne touche pas à la config.

## Vérification

- `php bin/phpunit` : 31 tests sur 32 passent, le seul échec est `BookDeletionTest` (déjà là avant ce TP, erreur Twig `book.user` dans `show_book_id.html.twig`)
- Recette navigateur avec 2 comptes fictifs (`reset.sync@example.com` et `reset.async@example.com`), voir le tableau au-dessus
