<?php
/**
 * api/reserver.php — Réservation d'un livre par le MEMBRE CONNECTÉ (réponse JSON)
 *
 * POST : id_livre, csrf, trap_field_x7 (champ piège)
 * Réponse : { "ok": true, "position": 2, "pret": true }  ou  { "ok": false, "error": "<clé de traduction>" }
 *
 * Règles :
 *  - il faut être connecté (sinon erreur 401 : le site ouvre la fenêtre de connexion)
 *  - on peut réserver N'IMPORTE QUEL livre :
 *      * s'il reste un exemplaire en rayon non réservé, il est MIS DE CÔTÉ ("pret": true) ;
 *      * sinon on rejoint la FILE D'ATTENTE du livre
 *  - une seule réservation en attente par livre et par membre, 3 en attente au maximum par membre
 *  - impossible de réserver un livre qu'on a déjà en cours d'emprunt
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/garde-public.php';

garde_public();   // POST, CSRF, champ piège, délai minimal

const MAX_RESERVATIONS_PAR_MEMBRE = 3;

/** Répond par une erreur et arrête le script (avant la transaction). */
function refuser(string $cle, int $code = 422): never
{
    json_response(['ok' => false, 'error' => $cle], $code);
}

// Le membre connecté (session)
$membre = membre_connecte();
if ($membre === null) {
    refuser('res.err.login', 401);
}
$idMembre = $membre['id'];

$idLivre = (int) ($_POST['id_livre'] ?? 0);
if ($idLivre <= 0) {
    refuser('res.err.book');
}

// Limite par session : 10 tentatives par heure
if (!rate_limit('reservation', 10, 3600)) {
    refuser('form.err.rate', 429);
}

$pdo = db();

/** Annule la transaction en cours, puis répond par une erreur. */
$abandonner = static function (string $cle, int $code = 422) use ($pdo): never {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_response(['ok' => false, 'error' => $cle], $code);
};

try {
    // Transaction : toutes les vérifications et l'enregistrement réussissent ensemble ou pas du tout
    $pdo->beginTransaction();

    // Plafond global : 40 réservations par heure, toutes sessions confondues
    $s = $pdo->prepare('SELECT COUNT(*) FROM reservations WHERE date_reservation >= :depuis');
    $s->execute([':depuis' => date('Y-m-d H:i:s', time() - 3600)]);
    if ((int) $s->fetchColumn() >= 40) {
        $abandonner('form.err.busy', 429);
    }

    // FOR UPDATE verrouille le livre : même ordre de verrouillage que emprunts.php,
    // pour éviter qu'un emprunt et une réservation se croisent
    $s = $pdo->prepare('SELECT stock FROM livres WHERE id = :id FOR UPDATE');
    $s->execute([':id' => $idLivre]);
    $stock = $s->fetchColumn();
    if ($stock === false) {
        $abandonner('res.err.book_notfound', 404);
    }

    // Le membre existe-t-il toujours ? (le bibliothécaire a pu le supprimer)
    $s = $pdo->prepare('SELECT COUNT(*) FROM membres WHERE id = :id');
    $s->execute([':id' => $idMembre]);
    if ((int) $s->fetchColumn() !== 1) {
        deconnecter_membre();
        $abandonner('res.err.login', 401);
    }

    // Exemplaires présents en rayon (non empruntés)
    $s = $pdo->prepare('SELECT COUNT(*) FROM emprunts WHERE id_livre = :id AND date_retour IS NULL');
    $s->execute([':id' => $idLivre]);
    $enRayon = max(0, (int) $stock - (int) $s->fetchColumn());

    // Le membre a-t-il déjà ce livre en main ?
    $s = $pdo->prepare('SELECT COUNT(*) FROM emprunts
                        WHERE id_livre = :livre AND id_membre = :membre AND date_retour IS NULL');
    $s->execute([':livre' => $idLivre, ':membre' => $idMembre]);
    if ((int) $s->fetchColumn() > 0) {
        $abandonner('res.err.has_it', 409);
    }

    // A-t-il déjà réservé ce livre ?
    $s = $pdo->prepare("SELECT COUNT(*) FROM reservations
                        WHERE id_livre = :livre AND id_membre = :membre AND statut = 'en_attente'");
    $s->execute([':livre' => $idLivre, ':membre' => $idMembre]);
    if ((int) $s->fetchColumn() > 0) {
        $abandonner('res.err.dup', 409);
    }

    // Trop de réservations en attente ?
    $s = $pdo->prepare("SELECT COUNT(*) FROM reservations WHERE id_membre = :membre AND statut = 'en_attente'");
    $s->execute([':membre' => $idMembre]);
    if ((int) $s->fetchColumn() >= MAX_RESERVATIONS_PAR_MEMBRE) {
        $abandonner('res.err.max', 409);
    }

    // Enregistrement (l'heure vient de PHP : fuseau du Bénin défini dans config.php)
    $pdo->prepare("INSERT INTO reservations (id_livre, id_membre, date_reservation, statut)
                   VALUES (:livre, :membre, :quand, 'en_attente')")
        ->execute([
            ':livre'  => $idLivre,
            ':membre' => $idMembre,
            ':quand'  => date('Y-m-d H:i:s'),
        ]);
    $idReservation = (int) $pdo->lastInsertId();

    // Rang dans la file : nombre de réservations en attente pour ce livre, la sienne comprise
    $s = $pdo->prepare("SELECT COUNT(*) FROM reservations
                        WHERE id_livre = :livre AND statut = 'en_attente' AND id <= :id");
    $s->execute([':livre' => $idLivre, ':id' => $idReservation]);
    $position = (int) $s->fetchColumn();

    $pdo->commit();

    // "pret" : un exemplaire en rayon est mis de côté pour ce membre (son rang ne dépasse pas les exemplaires en rayon)
    json_response(['ok' => true, 'position' => $position, 'pret' => $position <= $enRayon]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[api/reserver] ' . $e->getMessage());
    refuser('form.err.server', 500);
}