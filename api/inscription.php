<?php
/**
 * api/inscription.php — Inscription d'un membre depuis le site public (réponse JSON)
 *
 * POST : nom, email, telephone (facultatif), csrf, website (champ piège, doit rester vide)
 * Réponse : { "ok": true, "membre": { "nom": "..." } }  ou  { "ok": false, "error": "<clé de traduction>" }
 *
 * Il n'y a pas de mot de passe : le membre est identifié par son e-mail.
 * Une fois inscrit, il est AUTOMATIQUEMENT connecté (session).
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/garde-public.php';

garde_public();   // POST, CSRF, champ piège, délai minimal

/** Répond par une erreur (clé de traduction + code HTTP) et arrête le script. */
function refuser(string $cle, int $code = 422): never
{
    json_response(['ok' => false, 'error' => $cle], $code);
}

// ---- Lecture et validation (mêmes règles que l'espace admin) ----
$nom       = trim((string) ($_POST['nom'] ?? ''));
$email     = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
$telephone = trim((string) ($_POST['telephone'] ?? ''));

if (mb_strlen($nom) < 2 || mb_strlen($nom) > 150) {
    refuser('sign.err.name');
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
    refuser('sign.err.email');
}
// Téléphone facultatif : chiffres, +, espaces, tirets, points, parenthèses
if ($telephone !== '' && !preg_match('/^[0-9+().\s-]{6,30}$/', $telephone)) {
    refuser('sign.err.phone');
}

// Limite par session : 3 inscriptions par heure (comptée seulement quand le formulaire est valide)
if (!rate_limit('inscription', 3, 3600)) {
    refuser('form.err.rate', 429);
}

try {
    $pdo = db();

    // Plafond global : 20 nouvelles inscriptions par heure, toutes sessions confondues
    // (protège contre un robot qui jetterait ses cookies à chaque envoi)
    $recentes = (int) $pdo->query(
        'SELECT COUNT(*) FROM membres WHERE created_at >= (NOW() - INTERVAL 1 HOUR)'
    )->fetchColumn();
    if ($recentes >= 20) {
        refuser('form.err.busy', 429);
    }

    $pdo->prepare('INSERT INTO membres (nom, email, telephone) VALUES (:nom, :email, :tel)')
        ->execute([
            ':nom'   => $nom,
            ':email' => $email,
            ':tel'   => $telephone !== '' ? $telephone : null,
        ]);
    $idMembre = (int) $pdo->lastInsertId();

    // Le nouveau membre est connecté tout de suite : son prénom s'affichera dans le menu du site
    connecter_membre($idMembre, $nom);

    json_response(['ok' => true, 'membre' => ['nom' => $nom]]);
} catch (PDOException $e) {
    // Code 1062 = doublon sur une colonne UNIQUE (ici l'e-mail)
    if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
        refuser('sign.err.email_dup', 409);
    }
    error_log('[api/inscription] ' . $e->getMessage());
    refuser('form.err.server', 500);
}