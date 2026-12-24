<?php
/**
 * config.exemple.php — MODÈLE de configuration (ce fichier est versionné avec le projet)
 *
 * COMMENT L'UTILISER :
 *   1. Copier ce fichier sous le nom  config.php  (dans le même dossier).
 *   2. Adapter si besoin les paramètres MySQL de la section 3.
 *   3. Pour une version finale : passer APP_DEBUG à false.
 *
 * config.php est ignoré par Git (voir .gitignore) : il peut contenir des identifiants.
 * Quand on modifie config.php, penser à reporter le changement ici (et inversement).
 *
 * Contenu : constantes, connexion PDO, fonctions communes (sécurité, session, JSON, messages).
 * Inclus par index.php, api/*.php et toutes les pages admin.
 */

declare(strict_types=1);

// ---------------------------------------------------------------------------
// 1) Affichage des erreurs
//    true  = on voit les erreurs à l'écran (développement : pratique pour comprendre un problème)
//    false = on les cache aux visiteurs (version finale)
// Dans tous les cas, les erreurs sont enregistrées dans le journal de PHP
// (XAMPP : xampp/apache/logs/error.log — WAMP : wamp64/logs/php_error.log).
// ---------------------------------------------------------------------------
const APP_DEBUG = true;

error_reporting(E_ALL);
ini_set('log_errors', '1');
ini_set('display_errors', APP_DEBUG ? '1' : '0');

// Fuseau horaire du Bénin : important pour comparer date_prevue et la date du jour
date_default_timezone_set('Africa/Porto-Novo');

// En-têtes de sécurité envoyés avec chaque page
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');                    // le navigateur ne "devine" pas le type des fichiers
    header('X-Frame-Options: SAMEORIGIN');                        // le site ne peut pas être affiché dans l'iframe d'un autre site
    header('Referrer-Policy: strict-origin-when-cross-origin');   // limite les informations envoyées aux autres sites
}

// ---------------------------------------------------------------------------
// 2) Paramètres de l'application
// ---------------------------------------------------------------------------
const APP_NAME = 'Bibliothèque UATM GASA Formation';

// Upload des couvertures (page admin/livres.php)
const UPLOAD_DIR       = __DIR__ . '/assets/uploads/couvertures/';
const UPLOAD_MAX_BYTES = 2 * 1024 * 1024;                          // 2 Mo
const UPLOAD_MIMES     = ['image/jpeg', 'image/png', 'image/webp']; // types autorisés

// ---------------------------------------------------------------------------
// 3) Paramètres MySQL
//    Valeurs par défaut de XAMPP et de WAMP : utilisateur "root", sans mot de passe.
//    À modifier si ton serveur MySQL est configuré autrement.
// ---------------------------------------------------------------------------
const DB_HOST    = 'localhost';
const DB_PORT    = 3306;
const DB_NAME    = 'bibliotheque';
const DB_USER    = 'root';
const DB_PASS    = '';          // mot de passe MySQL (vide par défaut en local)
const DB_CHARSET = 'utf8mb4';

// ---------------------------------------------------------------------------
// 4) Connexion PDO (une seule connexion partagée = "singleton")
// ---------------------------------------------------------------------------
final class Database
{
    private static ?PDO $instance = null;

    // Constructeur privé : on ne peut pas faire "new Database()", on passe par getInstance()
    private function __construct() {}
    private function __clone() {}

    public static function getInstance(): PDO
    {
        if (self::$instance === null) {
            // Les variables d'environnement (si définies) ont priorité sur les constantes
            $host = getenv('DB_HOST') ?: DB_HOST;
            $port = getenv('DB_PORT') ?: DB_PORT;
            $name = getenv('DB_NAME') ?: DB_NAME;
            $user = getenv('DB_USER') ?: DB_USER;
            $pass = getenv('DB_PASS') !== false ? getenv('DB_PASS') : DB_PASS;

            $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', $host, $port, $name, DB_CHARSET);

            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // une erreur SQL lève une exception
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,       // résultats en tableaux associatifs
                PDO::ATTR_EMULATE_PREPARES   => false,                  // vraies requêtes préparées (sécurité)
                PDO::ATTR_STRINGIFY_FETCHES  => false,                  // garde les types natifs (int, etc.)
            ];

            try {
                self::$instance = new PDO($dsn, $user, $pass, $options);
            } catch (PDOException $e) {
                // On enregistre le détail dans le journal, mais on ne l'affiche jamais en version finale
                error_log('[DB] Connexion impossible : ' . $e->getMessage());
                http_response_code(500);
                exit(APP_DEBUG
                    ? 'Erreur de connexion à la base : ' . $e->getMessage()
                    : 'Service temporairement indisponible.');
            }
        }

        return self::$instance;
    }
}

/** Raccourci : db()->prepare(...) au lieu de Database::getInstance()->prepare(...) */
function db(): PDO
{
    return Database::getInstance();
}

// ---------------------------------------------------------------------------
// 5) Fonctions communes
// ---------------------------------------------------------------------------

/**
 * Échappe une valeur pour l'affichage HTML (protection contre les failles XSS).
 * Accepte tout type (int, null…) pour éviter les erreurs de type.
 */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Redirige vers une page puis arrête le script. */
function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

/** Envoie une réponse JSON (utilisée par les API) puis arrête le script. */
function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Démarre une session sécurisée (admin comme membre).
 * Pas appelée par les pages qui n'en ont pas besoin.
 */
function start_secure_session(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        // Mode strict : PHP refuse un identifiant de session inventé par un tiers
        ini_set('session.use_strict_mode', '1');

        session_set_cookie_params([
            'httponly' => true,       // le cookie n'est pas lisible par JavaScript
            'samesite' => 'Lax',      // limite l'envoi du cookie depuis d'autres sites
            'secure'   => !empty($_SERVER['HTTPS']),
        ]);
        session_start();
    }
}

/**
 * Protège une page admin : sans connexion, retour vers login.php.
 * L'adresse est RELATIVE : cette fonction n'est appelée que par les pages du dossier admin/,
 * donc "login.php" désigne admin/login.php quel que soit le dossier où le projet est installé
 * (http://localhost/bibliotheque/, un sous-dossier, un domaine…).
 */
function require_admin(): void
{
    start_secure_session();
    if (empty($_SESSION['admin_id'])) {
        redirect('login.php');
    }
}

/** Génère (une fois par session) le jeton CSRF à mettre dans chaque formulaire. */
function csrf_token(): string
{
    start_secure_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

/**
 * Le jeton CSRF reçu en POST est-il valide ? (renvoie true / false, sans arrêter le script)
 * Utilisée par les API JSON, qui doivent répondre en JSON plutôt qu'avec un message brut.
 */
function csrf_valid(): bool
{
    start_secure_session();
    $recu = $_POST['csrf'] ?? '';
    return is_string($recu)
        && isset($_SESSION['csrf'])
        && hash_equals((string) $_SESSION['csrf'], $recu);
}

/** Vérifie le jeton CSRF ; arrête avec une erreur 403 s'il est faux (formulaires classiques). */
function csrf_check(): void
{
    if (!csrf_valid()) {
        http_response_code(403);
        exit('Requête refusée (jeton de sécurité invalide).');
    }
}

/**
 * Limite le nombre d'actions par session : au plus $max actions pendant $fenetre secondes.
 * Renvoie true si l'action est autorisée (et la note), false si la limite est atteinte.
 * Exemple : rate_limit('inscription', 3, 3600) = 3 inscriptions par heure.
 */
function rate_limit(string $cle, int $max, int $fenetre): bool
{
    start_secure_session();
    $maintenant = time();

    // On ne garde que les actions encore dans la fenêtre de temps
    $essais = array_values(array_filter(
        $_SESSION['rl'][$cle] ?? [],
        static fn($instant): bool => (int) $instant > $maintenant - $fenetre
    ));

    if (count($essais) >= $max) {
        $_SESSION['rl'][$cle] = $essais;
        return false;
    }
    $essais[] = $maintenant;
    $_SESSION['rl'][$cle] = $essais;
    return true;
}

/**
 * Attributs HTML qui rendent un texte traduisible par app.js :
 *   data-i18n="clé"  et, si le texte contient des nombres, data-i18n-vars='{"n":3}'
 * Si $key est vide, ne renvoie rien (texte non traduit).
 */
function i18n_attrs(string $key, array $vars = []): string
{
    if ($key === '') {
        return '';
    }
    $html = ' data-i18n="' . e($key) . '"';
    if ($vars) {
        $html .= ' data-i18n-vars="' . e(json_encode($vars, JSON_UNESCAPED_UNICODE)) . '"';
    }
    return $html;
}

/**
 * Crée une erreur de formulaire : texte français + clé de traduction (+ variables éventuelles).
 * Exemple : erreur('lv.err.stock_low', 'Le stock ... (3).', ['n' => 3])
 */
function erreur(string $cle, string $texte, array $vars = []): array
{
    return ['key' => $cle, 'text' => $texte, 'vars' => $vars];
}

/**
 * Messages "flash" : un message affiché UNE seule fois après une redirection
 * (ex. "Livre enregistré"). $type = 'success' ou 'danger'.
 */
function flash(string $type, string $message, string $key = '', array $vars = []): void
{
    start_secure_session();
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message, 'key' => $key, 'vars' => $vars];
}

/** Affiche (puis efface) les messages flash en attente. */
function render_flash(): void
{
    start_secure_session();
    foreach ($_SESSION['flash'] ?? [] as $msg) {
        $classe = $msg['type'] === 'success' ? 'alert-success' : 'alert-danger';
        echo '<div class="alert ' . $classe . '" role="status"'
            . i18n_attrs((string) ($msg['key'] ?? ''), (array) ($msg['vars'] ?? []))
            . '>' . e($msg['message']) . '</div>';
    }
    unset($_SESSION['flash']);
}

/** Affiche une date AAAA-MM-JJ au format JJ/MM/AAAA (vide si null). */
function fmt_date(?string $date): string
{
    return $date ? date('d/m/Y', strtotime($date)) : '—';
}

// ---------------------------------------------------------------------------
// Espace MEMBRE du site public (sans mot de passe : le membre est reconnu par son e-mail)
// Les clés de session sont différentes de celles de l'admin ($_SESSION['admin_id']) :
// être membre ne donne JAMAIS accès à l'administration.
// ---------------------------------------------------------------------------

/** Renvoie le membre connecté ['id' => ..., 'nom' => ...], ou null si personne n'est connecté. */
function membre_connecte(): ?array
{
    start_secure_session();
    $id = (int) ($_SESSION['membre_id'] ?? 0);
    if ($id <= 0) {
        return null;
    }
    return ['id' => $id, 'nom' => (string) ($_SESSION['membre_nom'] ?? '')];
}

/** Connecte un membre : nouvel identifiant de session (contre la fixation de session) puis mémorisation. */
function connecter_membre(int $id, string $nom): void
{
    start_secure_session();
    session_regenerate_id(true);
    $_SESSION['membre_id']  = $id;
    $_SESSION['membre_nom'] = $nom;
}

/** Déconnecte le membre (l'éventuelle session admin n'est pas touchée). */
function deconnecter_membre(): void
{
    start_secure_session();
    unset($_SESSION['membre_id'], $_SESSION['membre_nom']);
}