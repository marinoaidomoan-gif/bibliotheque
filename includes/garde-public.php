<?php
/**
 * includes/garde-public.php — Contrôles communs des API PUBLIQUES
 * (inscription, connexion, réservation, espace membre).
 *
 * Ces formulaires sont ouverts à tout le monde : on se protège donc des robots
 * et des envois en rafale. Chaque erreur renvoyée est une CLÉ de traduction
 * (form.err.*) : c'est le navigateur qui l'affiche dans la bonne langue.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config.php';

header('Cache-Control: no-store');           // données toujours fraîches
header('X-Content-Type-Options: nosniff');

/**
 * Lance les vérifications. En cas de problème, répond en JSON et arrête le script.
 *
 * $complet = true  : POST + CSRF + champ piège + délai minimal (formulaires remplis par un visiteur)
 * $complet = false : POST + CSRF seulement (actions simples : déconnexion, annulation)
 */
function garde_public(bool $complet = true): void
{
    // 1) Seule la méthode POST est acceptée
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        json_response(['ok' => false, 'error' => 'form.err.method'], 405);
    }

    // 2) Jeton CSRF : prouve que l'envoi vient bien de notre page
    if (!csrf_valid()) {
        json_response(['ok' => false, 'error' => 'form.err.csrf'], 403);
    }

    if (!$complet) {
        return;
    }

    // 3) Champ piège (name="trap_field_x7") : invisible et en lecture seule pour un humain, un robot le remplit.
    //    On répond par une erreur EXPLICITE (et non par un faux "ok") : si un navigateur le remplissait par
    //    erreur, la personne ne croirait pas avoir réussi alors que rien n'a été enregistré.
    if (trim((string) ($_POST['trap_field_x7'] ?? '')) !== '') {
        json_response(['ok' => false, 'error' => 'form.err.spam'], 422);
    }

    // 4) Délai minimal : la page doit avoir été chargée il y a au moins 2 secondes
    //    ($_SESSION['pub_loaded'] est posé par index.php à chaque affichage de la page)
    $charge = (int) ($_SESSION['pub_loaded'] ?? 0);
    if ($charge === 0 || time() - $charge < 2) {
        json_response(['ok' => false, 'error' => 'form.err.fast'], 429);
    }
}