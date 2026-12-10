<?php
/**
 * index.php — Page publique : Hero + catalogue au scroll
 *
 * Le contenu des livres est chargé en JavaScript (catalogue.js)
 * avec fetch() sur api/livres.php : il n'est pas écrit dans ce fichier.
 *
 * Les textes qui ont l'attribut data-i18n sont traduits par app.js (FR / EN).
 * Le texte écrit ici est la version française par défaut.
 */

// Connexion, constantes (APP_NAME) et fonction e() — voir config.php
require_once __DIR__ . '/config.php';

// Session pour les formulaires publics (inscription, réservation) :
// elle porte le jeton CSRF et l'heure de chargement de la page (délai minimal anti-robot)
start_secure_session();
$_SESSION['pub_loaded'] = time();

// Membre connecté sur le site public (session) : sert à afficher son prénom dans le menu
$membre   = membre_connecte();
$prenom   = $membre ? (explode(' ', trim($membre['nom']))[0]) : '';
$initiale = $membre ? mb_strtoupper(mb_substr($membre['nom'], 0, 1)) : '';

// Le logo est optionnel : si le fichier n'existe pas, la page s'affiche quand même
$logoFile = 'assets/img/logo-uatm-gasa.webp';
$hasLogo  = is_file(__DIR__ . '/' . $logoFile);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Catalogue de la bibliothèque universitaire de l'UATM GASA Formation.">
    <title><?= e(APP_NAME) ?></title>

    <!-- Favicon : le logo s'il existe, sinon une icône vide (évite une erreur 404) -->
    <link rel="icon" href="<?= $hasLogo ? e($logoFile) : 'data:,' ?>">

    <!-- Police des titres : Space Grotesk (demandée dans le prompt) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;700&display=swap">

    <!-- Feuille de style principale -->
    <link rel="stylesheet" href="assets/css/style.css">

    <script>
        // Ce petit script s'exécute AVANT l'affichage de la page :
        //  - il ajoute la classe "js" (le CSS sait que JavaScript fonctionne)
        //  - il applique le thème et la langue mémorisés (évite le flash clair → sombre)
        (function () {
            var d = document.documentElement;
            d.classList.add('js');
            try {
                var theme = localStorage.getItem('theme');
                if (theme !== 'dark' && theme !== 'light') {
                    // Pas de choix mémorisé : on suit le réglage du système
                    theme = (window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light';
                }
                d.setAttribute('data-theme', theme);

                var lang = localStorage.getItem('lang');
                if (lang === 'fr' || lang === 'en') { d.setAttribute('lang', lang); }
            } catch (e) {
                d.setAttribute('data-theme', 'light'); // localStorage bloqué : thème clair
            }
        })();
    </script>
</head>
<body>

    <!-- ========== EN-TÊTE ========== -->
    <header class="site-header">
        <nav aria-label="Navigation principale">
            <!-- Logo à gauche -->
            <a href="#hero" class="logo">
                <?php if ($hasLogo): ?>
                    <img src="<?= e($logoFile) ?>" alt="Logo UATM GASA Formation">
                <?php endif; ?>
            </a>

            <!-- Actions à droite -->
            <div class="lien-con">
                <!-- Mène à la section "Comment emprunter en 3 étapes" -->
                <a href="#emprunter" class="nav-link" data-i18n="nav.how">Emprunter</a>

                <!-- Mène à la section "Catalogue" -->
                <a href="#catalogue" class="nav-link" data-i18n="nav.catalogue">Catalogue</a>

                <!-- Espace membre : visiteur → bouton "Espace membre" ; membre connecté → pastille avec son prénom.
                     L'attribut "hidden" est posé par PHP selon l'état, puis changé par membre.js sans recharger la page. -->
                <button type="button" class="member-btn" id="member-guest" data-dialog-open="login-dialog"<?= $membre ? ' hidden' : '' ?>>
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2"
                         stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    <span class="member-btn-label" data-i18n="member.space">Espace membre</span>
                </button>
                <button type="button" class="member-btn is-member" id="member-user" aria-haspopup="dialog"<?= $membre ? '' : ' hidden' ?>>
                    <span class="member-avatar" id="member-initial" aria-hidden="true"><?= e($initiale) ?></span>
                    <span class="member-btn-label" id="member-name"><?= e($prenom) ?></span>
                </button>

                <!-- Switch de langue : app.js y écrit "EN" ou "FR" -->
                <button type="button" class="btn btn-icon" data-lang-toggle aria-label="Changer de langue">EN</button>

                <!-- Switch de thème : la lune s'affiche en mode clair, le soleil en mode sombre (voir CSS) -->
                <button type="button" class="btn btn-icon" data-theme-toggle aria-label="Changer de thème">
                    <svg class="icon icon-moon" viewBox="0 0 24 24" width="20" height="20" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>
                    </svg>
                    <svg class="icon icon-sun" viewBox="0 0 24 24" width="20" height="20" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="12" cy="12" r="4"/>
                        <path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"/>
                    </svg>
                </button>

                <!-- Bouton orange vers la connexion admin ("magnetic" = suit légèrement la souris) -->
                <a href="admin/login.php" class="btn btn-primary btn-con magnetic" data-i18n="hero.login">Connexion</a>
            </div>
        </nav>
    </header>

    <main>
        <!-- ========== HERO PLEIN ÉCRAN ========== -->
        <section id="hero">
            <div class="hero-conteneur reveal">
                <span class="eyebrow" data-i18n="hero.eyebrow">Université UATM GASA Formation</span>

                <h1 data-i18n="hero.title">
                    La Bibliothèque universitaire de l’UATM GASA Formation est plus proche de vous.
                </h1>

                <p data-i18n="hero.subtitle">
                    La Bibliothèque universitaire de l’UATM GASA Formation met à votre disposition
                    des ressources documentaires et pédagogiques pour faciliter l’accès au savoir,
                    accompagner la réussite académique des étudiants et soutenir les activités de
                    recherche des enseignants. Elle contribue à la promotion de la lecture, au
                    développement des connaissances et à la diffusion du savoir au sein de la
                    communauté universitaire.
                </p>

                <!-- Fait défiler la page jusqu'au catalogue -->
                <a href="#catalogue" id="btn-dem" class="btn btn-primary btn-lg magnetic" data-strength="0.35"
                   data-i18n="hero.discover">Découvrir le catalogue</a>
            </div>

            <!-- Simple flèche vers le bas (descend au catalogue) -->
            <a href="#catalogue" class="scroll-cue" aria-label="Aller au catalogue">
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"
                     stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M6 9l6 6 6-6"/>
                </svg>
            </a>
        </section>

        <!-- ========== COMMENT EMPRUNTER EN 3 ÉTAPES ========== -->
        <section id="emprunter" class="section steps-section">
            <div class="container">

                <!-- Titre de la section -->
                <div class="section-head reveal">
                    <div>
                        <span class="eyebrow" data-i18n="steps.eyebrow">Mode d’emploi</span>
                        <h2 data-i18n="steps.title">Comment emprunter en 3 étapes</h2>
                    </div>
                </div>

                <!-- 3 cartes. Chaque carte = un ONGLET coloré (numéro + titre, avec une pointe vers le bas)
                     posé sur une CARTE blanche (icône | trait vertical | texte).
                     La couleur de chaque carte est définie en CSS (--c). -->
                <ol class="steps">

                    <!-- Étape 1 : chercher -->
                    <li class="reveal" style="--delay:0s">
                        <article class="step-card">
                            <h3 class="step-tab">
                                <span class="step-n" aria-hidden="true">1</span>
                                <span data-i18n="steps.1.title">Cherchez</span>
                            </h3>
                            <!-- "glow" : bordure lumineuse au survol -->
                            <div class="step-body glow">
                                <span class="step-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" width="46" height="46" fill="none" stroke="currentColor"
                                         stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                                        <circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/>
                                    </svg>
                                </span>
                                <p class="step-text" data-i18n="steps.1.text">Trouvez un ouvrage par titre, auteur ou catégorie grâce au catalogue.</p>
                            </div>
                        </article>
                    </li>

                    <!-- Étape 2 : vérifier la disponibilité -->
                    <li class="reveal" style="--delay:.1s">
                        <article class="step-card">
                            <h3 class="step-tab">
                                <span class="step-n" aria-hidden="true">2</span>
                                <span data-i18n="steps.2.title">Vérifiez</span>
                            </h3>
                            <div class="step-body glow">
                                <span class="step-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" width="46" height="46" fill="none" stroke="currentColor"
                                         stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                                        <circle cx="12" cy="12" r="10"/><path d="M8 12.5l2.5 2.5L16 9.5"/>
                                    </svg>
                                </span>
                                <p class="step-text" data-i18n="steps.2.text">Le badge indique si au moins un exemplaire est disponible.</p>
                            </div>
                        </article>
                    </li>

                    <!-- Étape 3 : emprunter à l'accueil -->
                    <li class="reveal" style="--delay:.2s">
                        <article class="step-card">
                            <h3 class="step-tab">
                                <span class="step-n" aria-hidden="true">3</span>
                                <span data-i18n="steps.3.title">Empruntez</span>
                            </h3>
                            <div class="step-body glow">
                                <span class="step-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" width="46" height="46" fill="none" stroke="currentColor"
                                         stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/>
                                        <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>
                                    </svg>
                                </span>
                                <p class="step-text" data-i18n="steps.3.text">Présentez-vous à l’accueil de la bibliothèque : le bibliothécaire enregistre votre emprunt.</p>
                            </div>
                        </article>
                    </li>
                </ol>

                <!-- Boutons sous les 3 étapes : chercher, ou devenir membre -->
                <p class="steps-cta reveal">
                    <a href="#catalogue" class="btn btn-primary btn-lg magnetic" data-i18n="steps.cta">Commencer ma recherche</a>
                    <button type="button" class="btn btn-outline btn-lg" data-dialog-open="signup-dialog"
                            data-i18n="steps.signup">Devenir membre</button>
                </p>
            </div>
        </section>

        <!-- ========== CATALOGUE ========== -->
        <section id="catalogue" class="section">
            <div class="container">

                <!-- Titre de section + compteur de résultats -->
                <div class="section-head reveal">
                    <div>
                        <span class="eyebrow" data-i18n="catalogue.eyebrow">Fonds documentaire</span>
                        <h2 data-i18n="catalogue.title">Livres disponibles</h2>
                    </div>
                    <!-- Rempli par catalogue.js : "12 livres trouvés" -->
                    <p class="text-muted" id="result-count"></p>
                </div>

                <!-- Recherche + filtres par catégorie -->
                <form class="search-form reveal" role="search" onsubmit="return false;">
                    <label for="search" class="sr-only" data-i18n="common.search">Rechercher</label>
                    <input type="search" id="search" class="input" autocomplete="off"
                           data-i18n-placeholder="catalogue.search"
                           placeholder="Rechercher un titre, un auteur…">
                    <!-- Boutons de catégories ("pills") : créés par catalogue.js -->
                    <div id="categories" class="pills" role="group" aria-label="Catégories"></div>
                </form>

                <!-- Message si l'API ne répond pas -->
                <div id="catalogue-error" class="empty-state hidden mt-8" role="alert" data-i18n="catalogue.error">
                    Impossible de charger le catalogue. Réessayez.
                </div>

                <!-- Grille des livres : remplie par catalogue.js (fetch) -->
                <div id="book-grid" class="book-grid mt-8" aria-live="polite"></div>

                <!-- Pagination -->
                <nav id="pager" class="pager hidden mt-8" aria-label="Pagination">
                    <button type="button" class="btn btn-ghost" id="pager-prev" data-i18n="catalogue.prev">Précédent</button>
                    <span id="pager-info" class="text-muted" aria-live="polite"></span>
                    <button type="button" class="btn btn-ghost" id="pager-next" data-i18n="catalogue.next">Suivant</button>
                </nav>

                <!-- Message si la recherche ne donne rien -->
                <div id="catalogue-empty" class="empty-state hidden mt-8" data-i18n="catalogue.empty">
                    Aucun livre ne correspond à votre recherche.
                </div>
            </div>
        </section>
    </main>

    <!-- ========== PIED DE PAGE ========== -->
    <footer class="site-footer">
        <div class="container footer-row text-muted">
            <span>&copy; <?= date('Y') ?> UATM GASA Formation</span>
            <a href="admin/login.php" data-i18n="nav.login">Espace administration</a>
        </div>
    </footer>

        <!-- ========== FENÊTRE D'INSCRIPTION ========== -->
    <dialog id="signup-dialog" class="lv-dialog lv-dialog-sm pub-form" aria-labelledby="signup-title">
        <form id="signup-form" method="post" action="api/inscription.php" class="lv-dialog-inner" novalidate>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">

            <header class="lv-dialog-head">
                <h2 id="signup-title" data-i18n="sign.title">Rejoindre la bibliothèque</h2>
                <button type="button" class="lv-close" data-dialog-close data-i18n-aria="modal.close" aria-label="Fermer">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"
                         stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
                </button>
            </header>

            <div class="lv-dialog-body">
                <!-- Message affiché une fois l'inscription réussie (le formulaire disparaît) -->
                <div class="alert alert-success pub-done" role="status" data-i18n="sign.ok">Bienvenue ! Votre inscription est terminée et vous êtes connecté(e) : votre prénom s’affiche en haut de la page. Vous pouvez réserver un livre emprunté.</div>

                <p class="pub-intro pub-hide" data-i18n="sign.intro">Inscrivez-vous en quelques secondes pour pouvoir réserver des livres. Aucun mot de passe n’est nécessaire.</p>

                <!-- Rempli par membre.js en cas d'erreur -->
                <div class="alert alert-danger js-error" role="alert" hidden></div>

                <!-- Champ piège : invisible pour les humains, les robots le remplissent -->
                <div class="hp" aria-hidden="true">
                    <label>Ne pas remplir <input type="text" name="trap_field_x7" tabindex="-1" autocomplete="off" readonly></label>
                </div>

                <div class="lv-fields pub-hide">
                    <div class="field field-full">
                        <label for="sg-nom"><span data-i18n="sign.name">Nom complet</span> *</label>
                        <input type="text" id="sg-nom" name="nom" class="input" required maxlength="150"
                               autocomplete="name" autofocus>
                    </div>
                    <div class="field field-full">
                        <label for="sg-email"><span data-i18n="sign.email">Adresse e-mail</span> *</label>
                        <input type="email" id="sg-email" name="email" class="input" required maxlength="190"
                               autocomplete="email">
                    </div>
                    <div class="field field-full">
                        <label for="sg-tel" data-i18n="sign.phone">Téléphone (facultatif)</label>
                        <input type="tel" id="sg-tel" name="telephone" class="input" maxlength="30"
                               autocomplete="tel" placeholder="+229 97 00 00 00">
                    </div>
                </div>

                <!-- Pour ceux qui sont déjà inscrits -->
                <p class="pub-note pub-hide">
                    <span data-i18n="member.has_account">Déjà membre ?</span>
                    <button type="button" class="link-btn" data-switch="login-dialog" data-i18n="member.login_link">Connectez-vous</button>
                </p>
            </div>

            <footer class="lv-dialog-foot">
                <button type="button" class="btn btn-outline pub-hide" data-dialog-close data-i18n="modal.cancel">Annuler</button>
                <button type="submit" class="btn btn-primary pub-hide" data-i18n="sign.submit">Je m’inscris</button>
                <button type="button" class="btn btn-primary pub-done" data-dialog-close data-i18n="modal.close">Fermer</button>
            </footer>
        </form>
    </dialog>

    <!-- ========== FENÊTRE DE CONNEXION (membre déjà inscrit) ========== -->
    <dialog id="login-dialog" class="lv-dialog lv-dialog-sm pub-form" aria-labelledby="mlogin-title">
        <form id="login-form" method="post" action="api/connexion.php" class="lv-dialog-inner" novalidate>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">

            <header class="lv-dialog-head">
                <h2 id="mlogin-title" data-i18n="member.login_title">Espace membre</h2>
                <button type="button" class="lv-close" data-dialog-close data-i18n-aria="modal.close" aria-label="Fermer">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"
                         stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
                </button>
            </header>

            <div class="lv-dialog-body">
                <!-- Rempli par membre.js quand on arrive depuis "Réserver ce livre" sans être connecté -->
                <p class="pub-intro js-pending" hidden></p>

                <p class="pub-intro" data-i18n="member.login_intro">Entrez l’adresse e-mail de votre inscription pour vous connecter. Aucun mot de passe n’est nécessaire.</p>

                <div class="alert alert-danger js-error" role="alert" hidden></div>

                <div class="hp" aria-hidden="true">
                    <label>Ne pas remplir <input type="text" name="trap_field_x7" tabindex="-1" autocomplete="off" readonly></label>
                </div>

                <div class="lv-fields">
                    <div class="field field-full">
                        <label for="lg-email" data-i18n="member.email">Adresse e-mail</label>
                        <input type="email" id="lg-email" name="email" class="input" required maxlength="190"
                               autocomplete="email" autofocus>
                    </div>
                </div>

                <p class="pub-note">
                    <span data-i18n="member.no_account">Pas encore membre ?</span>
                    <button type="button" class="link-btn" data-switch="signup-dialog" data-i18n="member.signup_link">Inscrivez-vous</button>
                </p>
            </div>

            <footer class="lv-dialog-foot">
                <button type="button" class="btn btn-outline" data-dialog-close data-i18n="modal.cancel">Annuler</button>
                <button type="submit" class="btn btn-primary" data-i18n="member.login_submit">Se connecter</button>
            </footer>
        </form>
    </dialog>

    <!-- ========== FENÊTRE DE RÉSERVATION (membre connecté) ========== -->
    <dialog id="reserve-dialog" class="lv-dialog lv-dialog-sm pub-form" aria-labelledby="reserve-title">
        <form id="reserve-form" method="post" action="api/reserver.php" class="lv-dialog-inner" novalidate>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="id_livre" value="">

            <header class="lv-dialog-head">
                <h2 id="reserve-title" data-i18n="res.title">Réserver un livre</h2>
                <button type="button" class="lv-close" data-dialog-close data-i18n-aria="modal.close" aria-label="Fermer">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"
                         stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
                </button>
            </header>

            <div class="lv-dialog-body">
                <!-- Succès : rempli par membre.js (avec le rang dans la file) -->
                <div class="alert alert-success pub-done" id="reserve-ok" role="status"></div>

                <!-- Phrase d'introduction avec le titre du livre : remplie par membre.js -->
                <p class="pub-intro pub-hide" id="reserve-intro"></p>

                <div class="alert alert-danger js-error" role="alert" hidden></div>

                <div class="hp" aria-hidden="true">
                    <label>Ne pas remplir <input type="text" name="trap_field_x7" tabindex="-1" autocomplete="off" readonly></label>
                </div>
            </div>

            <footer class="lv-dialog-foot">
                <button type="button" class="btn btn-outline pub-hide" data-dialog-close data-i18n="modal.cancel">Annuler</button>
                <button type="submit" class="btn btn-primary pub-hide" data-i18n="res.confirm">Confirmer la réservation</button>
                <button type="button" class="btn btn-primary pub-done" data-dialog-close data-i18n="modal.close">Fermer</button>
            </footer>
        </form>
    </dialog>

    <!-- ========== FENÊTRE "MON ESPACE" (ouverte par la pastille du menu) ========== -->
    <dialog id="account-dialog" class="lv-dialog lv-dialog-md pub-form" aria-labelledby="account-title">
        <div class="lv-dialog-inner">
            <!-- Jeton CSRF pour l'annulation d'une réservation et la déconnexion -->
            <input type="hidden" id="acct-csrf" value="<?= e(csrf_token()) ?>">

            <header class="lv-dialog-head">
                <h2 id="account-title" data-i18n="acct.title">Mon espace</h2>
                <button type="button" class="lv-close" data-dialog-close data-i18n-aria="modal.close" aria-label="Fermer">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"
                         stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
                </button>
            </header>

            <div class="lv-dialog-body">
                <!-- Qui est connecté ? (rempli par membre.js) -->
                <div class="acct-hello">
                    <span class="member-avatar" id="acct-initial" aria-hidden="true"></span>
                    <div>
                        <strong id="acct-name"></strong>
                        <small id="acct-email"></small>
                    </div>
                </div>

                <div class="alert alert-danger js-error" role="alert" hidden></div>

                <h3 class="acct-sub" data-i18n="acct.reservations">Mes réservations</h3>
                <ul class="acct-list" id="acct-reservations"></ul>

                <h3 class="acct-sub" data-i18n="acct.loans">Mes emprunts en cours</h3>
                <ul class="acct-list" id="acct-loans"></ul>
            </div>

            <footer class="lv-dialog-foot">
                <button type="button" class="btn btn-outline" id="logout-btn" data-i18n="acct.logout">Se déconnecter</button>
                <button type="button" class="btn btn-primary" data-dialog-close data-i18n="modal.close">Fermer</button>
            </footer>
        </div>
    </dialog>


    <script src="assets/js/app.js" defer></script>
    <script src="assets/js/membre.js" defer></script>

    <script src="assets/js/catalogue.js" defer></script>
</body>
</html>