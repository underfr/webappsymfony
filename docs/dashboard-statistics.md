# TP EasyAdmin : tableau de bord statistique

## Analyse de l'existant

| Fichier | Notes |
| --- | --- |
| Book.php | 2 relations `ManyToMany` : `$categories` (vers Category) et `$users` (vers User). Les deux sont unidirectionnelles, il n'y a pas de `mappedBy` / `inversedBy` |
| Category.php | Pas de relation inverse vers Book, on ne peut pas faire `c.books` |
| User.php | Pas de relation vers Book non plus, juste un `ManyToOne` vers ProfilIcon |
| BookRepository | Seulement le constructeur au départ, les requêtes sont à ajouter |
| Base de données | Tables de jointure `book_user` (les réservations) et `book_category` |
| security.yaml | access_control : `^/admin` exige ROLE_ADMIN |

```mermaid
erDiagram
    BOOK }o--o{ USER : "book_user (réservations)"
    BOOK }o--o{ CATEGORY : "book_category (classification)"
```

Conséquence : toutes les requêtes doivent partir de `Book` (`b.users`, `b.categories`), puisque c'est le seul côté qui connaît les relations.

## Définitions des indicateurs

| Indicateur | Définition |
| --- | --- |
| Livres | Nombre de Book distincts |
| Livres réservés | Livres qui ont au moins 1 utilisateur dans `book_user` |
| Livres non réservés | Livres qui n'ont aucune ligne dans `book_user` |
| Réservations | Nombre de lignes dans `book_user` (une ligne = un couple livre / utilisateur) |
| Utilisateurs | Tous les User, admins compris |
| Catégories | Toutes les Category, même vides |
| Taux de réservation | Livres réservés / livres × 100, 0 s'il n'y a aucun livre |
| Livres par catégorie | Nombre de livres pour chaque catégorie qui a au moins un livre |
| Top 5 | Les 5 livres qui ont le plus d'utilisateurs, seulement ceux réservés au moins une fois |

Le modèle n'a pas de date ni de statut de réservation, donc pas d'historique : on compte uniquement les associations actuelles.

## Questions de l'étape 1

Un livre réservé par trois utilisateurs représente combien de livres réservés ? Combien de réservations ?
- 1 livre réservé et 3 réservations. Le livre ne compte qu'une fois, mais chaque couple livre / utilisateur est une réservation

La somme des livres par catégorie doit-elle être égale au total des livres ?
- Non. Un livre peut avoir plusieurs catégories, il est alors compté dans chacune (Dune compte en Science-fiction et en Aventure). Et un livre sans catégorie n'est compté nulle part
- Dans le jeu de référence : 6 associations aux catégories pour 4 livres

Que doit afficher le taux de réservation si aucun livre n'existe ?
- 0 %. On vérifie que le total n'est pas 0 avant de diviser, sinon c'est une division par zéro (`DivisionByZeroError` en PHP)

## Mise en place de la page (étape 2)

- `templates/admin/dashboard.html.twig` hérite de `@EasyAdmin/page/content.html.twig`, ça garde le menu latéral et le layout de l'admin
- `index()` fait un `render()` du template au lieu de rediriger vers le CRUD des catégories
- `AdminUrlGenerator` n'est plus utilisé, retiré du constructeur et des `use`
- On garde `#[AdminDashboard]`, le titre, le thème et le menu. Pas de nouvelle route, `/admin` existe déjà

## Requêtes d'agrégation (étape 3)

### 5.1 Compteurs simples

Méthodes ajoutées : `BookRepository::countBooks()`, `UserRepository::countUsers()`, `CategoryRepository::countCategories()`. Même principe : `select('COUNT(x.id)')`, aucune entité chargée.

Le rôle de `getSingleScalarResult()` ?
- Il renvoie une seule valeur (la 1re colonne de l'unique ligne) au lieu d'objets. S'il y a 0 ligne il lance `NoResultException`, s'il y en a plusieurs `NonUniqueResultException`
- Un `COUNT` sans `GROUP BY` renvoie toujours exactement une ligne, donc pas de risque ici

Pourquoi le cast en `int` ?
- `getSingleScalarResult()` renvoie `mixed` : le type dépend du pilote de base de données. Ici (MySQL, PHP 8.5) on reçoit déjà un `int`, mais d'autres pilotes peuvent renvoyer une chaîne (`"60"`)
- Le `(int)` garantit le type annoncé par la méthode (`: int`), quelle que soit la base

### 5.2 Livres réservés et réservations

`countReservedBooks()` : `COUNT(DISTINCT b.id)` + `innerJoin('b.users', 'u')`

```sql
SELECT COUNT(DISTINCT b0_.id) FROM book b0_
INNER JOIN book_user b2_ ON b0_.id = b2_.book_id
INNER JOIN user u1_ ON u1_.id = b2_.user_id
```

`countReservations()` : `COUNT(u.id)` + `innerJoin('b.users', 'u')`, sans DISTINCT parce que chaque ligne de la jointure est une réservation

Comparaison :
- Sur le jeu simplifié du TP (Dune 3 users, Fondation 1 user) : 2 livres réservés et 4 réservations, vérifié en insérant le jeu dans une transaction annulée ensuite (rollback)
- Sur ma base actuelle : 0 et 0, `book_user` est vide

Pourquoi `COUNT(DISTINCT u.id)` ne serait pas le bon calcul du nombre de réservations ?
- Il compte les utilisateurs différents qui ont réservé, pas les réservations. U1 a réservé Dune et Fondation, il ne serait compté qu'une fois : on obtiendrait 3 (U1, U2, U3) au lieu de 4

Pourquoi un `INNER JOIN` exclut les livres sans utilisateur ?
- Le `INNER JOIN` garde seulement les lignes qui ont une correspondance des deux côtés. Un livre sans ligne dans `book_user` n'a pas de correspondance, donc il disparaît du résultat
- C'est ce qu'on veut pour compter les réservés. Pour les non réservés il faudra un `LEFT JOIN` (5.3)

### 5.3 Livres non réservés

`countUnreservedBooks()` : `leftJoin('b.users', 'u')` + `andWhere('u.id IS NULL')` + `COUNT(b.id)`

```sql
SELECT COUNT(b0_.id) FROM book b0_
LEFT JOIN book_user b2_ ON b0_.id = b2_.book_id
LEFT JOIN user u1_ ON u1_.id = b2_.user_id
WHERE u1_.id IS NULL
```

Pourquoi ça marche ?
- Le `LEFT JOIN` garde tous les livres. Un livre sans réservation sort sur une seule ligne avec `u.id` à NULL, le `IS NULL` ne garde que ceux-là
- Pas besoin de DISTINCT : un livre non réservé ne donne qu'une ligne

Réservés + non réservés = total ?
- Oui. Base actuelle : 0 + 60 = 60. Jeu de référence : 2 + 2 = 4

Et calculer par soustraction (`total - réservés`) ?
- Une requête en moins, et l'égalité est garantie à l'affichage (avec 2 requêtes séparées, si une réservation arrive entre les deux, les chiffres peuvent ne plus tomber juste)
- On garde la requête `LEFT JOIN` pour le TP, la soustraction serait le choix plus sobre en vrai

### 5.4 Livres par catégorie

`countBooksByCategory()` : part de Book, `innerJoin('b.categories', 'c')`, `groupBy('c.id')` + `addGroupBy('c.name')`, `orderBy('total', 'DESC')` + `addOrderBy('c.name', 'ASC')`, puis `getScalarResult()`

`groupBy()` / `addGroupBy()` et `orderBy()` / `addOrderBy()` ?
- `groupBy()` et `orderBy()` remplacent ce qui existait, les `add...()` ajoutent un critère en plus. Deux `orderBy()` à la suite = seul le 2e compte

Pourquoi grouper par `c.id` et `c.name` ?
- Si on groupe seulement par nom, deux catégories avec le même nom seraient fusionnées. L'id sépare, le nom sert à l'affichage (et certaines bases refusent une colonne dans le SELECT qui n'est pas dans le GROUP BY)

Pourquoi les catégories vides n'apparaissent pas ?
- La requête part de Book avec un `INNER JOIN` : une catégorie sans livre n'a aucune ligne dans `book_category`, donc elle n'est jamais atteinte. Et Category n'a pas de relation inverse pour partir de l'autre côté
- C'est voulu : le compteur des catégories (`countCategories()`) les inclut, la répartition non

Résultat sur le jeu de référence : Science-fiction 3, Aventure 2, Fantasy 1, Histoire absente

Sur ma base, plusieurs catégories ont le même nom (« et » 3 fois, « sit » et « rerum » 2 fois) : grâce au groupement par id elles restent sur des lignes séparées. La somme du tableau fait 276, comme le nombre de lignes de `book_category`

Type des valeurs : ici `category` est une `string` et `total` un `int` (MySQL, PHP 8.5), mais ça dépend du pilote. Le service convertira en `int` avant le DTO

### 5.5 Top 5 des livres réservés

`findTopReservedBooks(int $limit = 5)` : `innerJoin('b.users', 'u')`, `COUNT(u.id) AS total`, `groupBy('b.id')` + `addGroupBy('b.title')`, `orderBy('total', 'DESC')` + `addOrderBy('b.id', 'ASC')`, `setMaxResults($limit)`

```sql
SELECT b0_.id AS id_0, b0_.title AS title_1, COUNT(u1_.id) AS sclr_2 FROM book b0_
INNER JOIN book_user b2_ ON b0_.id = b2_.book_id
INNER JOIN user u1_ ON u1_.id = b2_.user_id
GROUP BY b0_.id, b0_.title ORDER BY sclr_2 DESC, b0_.id ASC LIMIT 5
```

Choix :
- `INNER JOIN` : un livre sans réservation ne peut pas entrer dans le classement
- Groupé par id et titre : deux livres avec le même titre restent séparés
- Tri secondaire par id : à égalité de réservations, l'ordre est toujours le même (déterministe)
- `setMaxResults()` devient un `LIMIT 5` en SQL : la base ne renvoie que 5 lignes. Trier et couper en PHP obligerait à récupérer tous les livres réservés pour en garder 5

Résultats vérifiés :
- Jeu de référence : Dune (3), Fondation (1), seulement 2 lignes
- Avec 5 livres de plus à 1 réservation : 5 lignes max, les ex æquo sont départagés par id

### Point de contrôle

Les 8 méthodes : `countBooks()`, `countReservedBooks()`, `countUnreservedBooks()`, `countReservations()`, `countBooksByCategory()`, `findTopReservedBooks()` (BookRepository), `countUsers()` (UserRepository), `countCategories()` (CategoryRepository)

Différence entre `getSingleScalarResult()` et `getScalarResult()` ?
- `getSingleScalarResult()` : une seule valeur (ex : `60`). Exception s'il n'y a pas exactement une ligne
- `getScalarResult()` : un tableau de lignes, chaque ligne est un tableau associatif avec les alias comme clés (`['category' => 'Fantasy', 'total' => 1]`). Pas d'entités hydratées non plus

## Organisation des données (étape 4)

### 6.1 Architecture

| Fichier | Rôle |
| --- | --- |
| Repositories | Les requêtes, rien d'autre |
| StatisticsService | Appelle les repositories, calcule le taux, convertit les valeurs en `int`, construit le DTO |
| DashboardStatsDTO | Transporte les résultats, en lecture seule |
| DashboardController | Récupère le DTO auprès du service et le passe au template |
| dashboard.html.twig | Affiche, aucun calcul |

### 6.2 DTO

`src/DTO/DashboardStatsDTO.php` : `final readonly class` avec les 9 propriétés en promotion de constructeur

Pourquoi un DTO plutôt qu'un tableau ?
- Les propriétés sont typées et nommées : une faute de frappe ou un mauvais type plante tout de suite au lieu d'afficher une case vide dans Twig
- `readonly` : une fois construit, personne ne peut le modifier (ni le contrôleur, ni le template)
- `final` : il n'est pas fait pour être étendu

Pourquoi les PHPDoc `list<array{...}>` ?
- PHP sait seulement typer `array`, pas ce qu'il y a dedans. Le PHPDoc décrit la forme des lignes (`category: string, total: int`) pour l'IDE et PHPStan
- Le DTO annonce des `int` : c'est au service de convertir les valeurs des requêtes avant de le construire

### 6.3 Service

`src/Service/StatisticsService.php` : reçoit les 3 repositories, `getDashboardStats()` renvoie le DTO construit avec des arguments nommés

Choix :
- Taux : `$totalBooks > 0 ? $reservedBooks / $totalBooks * 100 : 0.0`. On réutilise les 2 variables déjà récupérées, pas de requête en plus, et pas de division par zéro
- Les tableaux passent dans un `array_map()` qui convertit `total` (et `id` pour le top) en `int`, comme annoncé dans le DTO
- Pas d'EntityManager : le service ne fait que lire
- La page fait 8 requêtes de statistiques (6 sur Book, 1 sur User, 1 sur Category). Profiler : 9 requêtes au total, la 9e est le rechargement de l'utilisateur connecté par la sécurité

### 6.4 Contrôleur

- `StatisticsService` est injecté dans le constructeur du DashboardController, `index()` garde sa signature
- `index()` passe un seul objet au template : `'stats' => $this->statisticsService->getDashboardStats()`. Aucune requête ni calcul dans le contrôleur

## Restitution dans Twig (étape 5)

- Les 7 cartes sont générées par une boucle sur un tableau Twig `libellé => valeur`, au lieu de copier 7 fois le même bloc HTML
- Taux : `stats.reservationRate|number_format(2, ',', ' ') ~ ' %'` donne `50,00 %` (2 décimales, virgule à la française)
- Les deux tableaux ont un `{% else %}` : « Aucune donnée disponible. » et « Aucun livre réservé. » quand la liste est vide
- Le top n'affiche que les lignes renvoyées par la requête : avec 2 livres réservés, il n'y a que 2 lignes
- Classes Bootstrap d'EasyAdmin (`row`, `col-md-6`, `col-xl-3`, `card`, `table`) : responsive sans bundle en plus. Pas de barre de progression (facultatif)

## Vérification (étape 6)

### Comment j'ai testé

- Ma base de dev n'est pas dédiée (60 livres de fixtures, 20 catégories, 4 utilisateurs, aucune réservation). Le jeu de référence a été inséré **par-dessus** dans une transaction annulée à la fin (rollback) : les valeurs attendues sont donc adaptées (on regarde les écarts), comme le TP le permet. La base est revenue à l'identique après
- Tests automatisés ajoutés : `tests/Controller/Admin/DashboardControllerTest.php` (affichage, base vide, anonyme, ROLE_USER) et `tests/Unit/Service/StatisticsServiceTest.php` (taux et conversion en `int`, taux à 0 sans livre)

Jeu de référence, sur une base qui ne contiendrait que lui :

| Indicateur | Attendu |
| --- | ---: |
| Livres | 4 |
| Livres réservés | 2 |
| Livres non réservés | 2 |
| Réservations | 4 |
| Utilisateurs | 3 (ou 4 selon le compte admin) |
| Catégories | 4 |
| Taux | 50 % |

Sur ma base (60 livres en plus) : +4 livres, +2 réservés, +2 non réservés, +4 réservations, +4 catégories, taux 2 / 64 = 3,13 %. Le rendu `50,00 %` avec exactement les valeurs du tableau est vérifié par le test fonctionnel

### Grille de recette

| N° | Scénario | Attendu | Résultat |
| --- | --- | --- | --- |
| 1 | Admin connecté sur `/admin` | Dashboard affiché | OK : affiché dans le navigateur avec mes données (60 / 0 / 60 / 0 / 4 / 20, taux 0,00 %) + test fonctionnel |
| 2 | Accès anonyme à `/admin` | Redirection vers la connexion | OK : 302 vers `/login` sur le serveur local + test fonctionnel |
| 3 | Compte ROLE_USER | 403 | OK (test fonctionnel), et les stats ne sont jamais calculées |
| 4 | Jeu de référence | Valeurs du tableau ci-dessus | OK : SF 3 / Aventure 2 / Fantasy 1, Histoire absente, top Dune 3 / Fondation 1 |
| 5 | Fondation + U2 (livre déjà réservé) | Réservations +1, réservés inchangés | OK |
| 6 | Hobbit + U1 (livre pas réservé) | Réservations +1, réservés +1, non réservés −1 | OK |
| 7 | Hobbit − U1 (dernière association) | Réservés −1, non réservés +1 | OK |
| 8 | Catégorie vide ajoutée | Catégories +1, répartition inchangée | OK |
| 9 | 1984 + Aventure | Répartition modifiée (Aventure 3), livres inchangés | OK : Aventure passe à 3, à égalité avec SF elle passe devant (tri par nom) |
| 10 | Aucun livre | Compteurs à 0, taux 0 %, tableaux vides | OK au niveau service et affichage (tests). Pas testé sur une vraie base vide |
| 11 | Livres sans aucune réservation | Taux 0 %, top vide, tout non réservé | OK : c'est l'état actuel de ma base (60 / 0 / 60, taux 0) |
| 12 | Plus de 5 livres réservés avec ex æquo | 5 lignes max, ordre stable | OK : Dune 3, Fondation 2, puis 3 livres à 1 départagés par id, même ordre à chaque appel |
| 13 | CRUD et changement de mot de passe | Pas de régression | OK : listes Livres, Catégories, Utilisateurs, Icônes et page « Modifier le mot de passe » en 200, lien Dashboard présent partout (vérifié en GET, rien soumis) |

### Sécurité

- `access_control` : `^/admin` exige ROLE_ADMIN, pas modifié
- Anonyme : redirection vers `/login`. ROLE_USER : 403. Dans les deux cas le service n'est jamais appelé (vérifié par le test)
- Le dashboard n'affiche que des compteurs, des noms de catégories et des titres de livres : ni email, ni mot de passe, ni hash
