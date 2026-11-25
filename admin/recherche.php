<?php
/**
 * admin/recherche.php — Recherche globale de la barre du haut (réponse JSON)
 *
 * GET /admin/recherche.php?q=clean
 *   → { "livres":  [ {id, titre, auteur, categorie} ... 5 maximum ],
 *       "membres": [ {id, nom, email} ... 5 maximum ] }
 *
 * Réservé aux administrateurs connectés : sans session, on répond 401 en JSON
 * (on ne redirige pas vers la page de connexion, car c'est un appel fetch()).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config.php';

header('Cache-Control: no-store');            // données toujours fraîches
header('X-Content-Type-Options: nosniff');

// Seul un administrateur connecté peut chercher
start_secure_session();
if (empty($_SESSION['admin_id'])) {
    json_response(['error' => 'Non autorisé.'], 401);
}

// Cette recherche ne sert qu'à LIRE : toute autre méthode est refusée
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    json_response(['error' => 'Méthode non autorisée.'], 405);
}

// Texte cherché : nettoyé et limité à 60 caractères
$q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60);

// Moins de 2 lettres : on ne cherche pas (trop de résultats inutiles)
if (mb_strlen($q) < 2) {
    json_response(['livres' => [], 'membres' => []]);
}

// Les caractères % et _ tapés par l'utilisateur sont "neutralisés" (sinon ils joueraient le rôle de jokers)
$like = '%' . addcslashes($q, '%_\\') . '%';

try {
    $pdo = db();

    // Livres : titre, auteur ou catégorie. Les valeurs passent par des placeholders (jamais collées dans le SQL).
    // Trois noms différents : PDO n'accepte pas le même placeholder deux fois.
    $s = $pdo->prepare(
        'SELECT id, titre, auteur, categorie
         FROM livres
         WHERE titre LIKE :q1 OR auteur LIKE :q2 OR categorie LIKE :q3
         ORDER BY titre ASC
         LIMIT 5'
    );
    $s->execute([':q1' => $like, ':q2' => $like, ':q3' => $like]);
    $livres = array_map(static fn(array $r): array => [
        'id'        => (int) $r['id'],
        'titre'     => (string) $r['titre'],
        'auteur'    => (string) $r['auteur'],
        'categorie' => (string) $r['categorie'],
    ], $s->fetchAll());

    // Membres : nom, e-mail ou téléphone
    $s = $pdo->prepare(
        'SELECT id, nom, email
         FROM membres
         WHERE nom LIKE :q1 OR email LIKE :q2 OR telephone LIKE :q3
         ORDER BY nom ASC
         LIMIT 5'
    );
    $s->execute([':q1' => $like, ':q2' => $like, ':q3' => $like]);
    $membres = array_map(static fn(array $r): array => [
        'id'    => (int) $r['id'],
        'nom'   => (string) $r['nom'],
        'email' => (string) $r['email'],
    ], $s->fetchAll());

    json_response(['livres' => $livres, 'membres' => $membres]);
} catch (Throwable $e) {
    // Le détail va dans le journal ; le navigateur reçoit un message simple
    error_log('[recherche] ' . $e->getMessage());
    json_response(['error' => 'Recherche impossible pour le moment.'], 500);
}