<?php
/**
 * api/connexion.php — Connexion d'un membre déjà inscrit (réponse JSON)
 *
 * POST : email, csrf, website (champ piège)
 * Réponse : { "ok": true, "membre": { "nom": "..." } }  ou  { "ok": false, "error": "<clé de traduction>" }
 *
 * Sans mot de passe : le membre est reconnu par son adresse e-mail.
 * Limite : 6 essais par tranche de 10 minutes et par session.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/garde-public.php';

garde_public();   // POST, CSRF, champ piège, délai minimal

/** Répond par une erreur (clé de traduction + code HTTP) et arrête le script. */
function refuser(string $cle, int $code = 422): never
{
    json_response(['ok' => false, 'error' => $cle], $code);
}

$email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
    refuser('sign.err.email');
}

// Freine les essais en rafale
if (!rate_limit('connexion', 6, 600)) {
    refuser('form.err.rate', 429);
}

try {
    $s = db()->prepare('SELECT id, nom FROM membres WHERE email = :email LIMIT 1');
    $s->execute([':email' => $email]);
    $membre = $s->fetch();

    if (!$membre) {
        usleep(300000);   // petite pause : ralentit quelqu'un qui testerait des adresses au hasard
        refuser('member.err.unknown', 404);
    }

    connecter_membre((int) $membre['id'], (string) $membre['nom']);
    json_response(['ok' => true, 'membre' => ['nom' => (string) $membre['nom']]]);
} catch (Throwable $e) {
    error_log('[api/connexion] ' . $e->getMessage());
    refuser('form.err.server', 500);
}