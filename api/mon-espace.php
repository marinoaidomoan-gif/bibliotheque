<?php
/**
 * api/mon-espace.php — Espace du membre connecté (réponse JSON)
 *
 * GET  : { ok, membre: {nom, email}, reservations: [...], emprunts: [...] }
 * POST : action=annuler, id=<réservation>, csrf  → annule UNE de SES réservations en attente
 *
 * Sans membre connecté : erreur 401.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/garde-public.php';

$membre = membre_connecte();
if ($membre === null) {
    json_response(['ok' => false, 'error' => 'res.err.login'], 401);
}

$pdo = db();

try {
    /* ---------- ANNULER UNE RÉSERVATION ---------- */
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        garde_public(false);   // POST + CSRF

        if ((string) ($_POST['action'] ?? '') !== 'annuler') {
            json_response(['ok' => false, 'error' => 'form.err.method'], 400);
        }

        // Le membre ne peut annuler que SES réservations, et seulement celles encore en attente
        $s = $pdo->prepare(
            "UPDATE reservations SET statut = 'annulee'
             WHERE id = :id AND id_membre = :membre AND statut = 'en_attente'"
        );
        $s->execute([':id' => (int) ($_POST['id'] ?? 0), ':membre' => $membre['id']]);

        if ($s->rowCount() === 1) {
            json_response(['ok' => true]);
        }
        json_response(['ok' => false, 'error' => 'acct.err.gone'], 404);
    }

    /* ---------- LECTURE ---------- */
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET, POST');
        json_response(['ok' => false, 'error' => 'form.err.method'], 405);
    }

    // Le membre existe-t-il toujours ? (le bibliothécaire a pu le supprimer)
    $s = $pdo->prepare('SELECT nom, email FROM membres WHERE id = :id');
    $s->execute([':id' => $membre['id']]);
    $infos = $s->fetch();
    if (!$infos) {
        deconnecter_membre();
        json_response(['ok' => false, 'error' => 'res.err.login'], 401);
    }

    // Réservations en attente, avec le rang dans la file d'attente du livre (1 = la plus ancienne)
    $s = $pdo->prepare(
        "SELECT r.id, l.titre, l.auteur, l.disponibles,
                (SELECT COUNT(*) FROM reservations r2
                 WHERE r2.id_livre = r.id_livre AND r2.statut = 'en_attente' AND r2.id < r.id) + 1 AS rang
         FROM reservations r
         JOIN v_livres l ON l.id = r.id_livre
         WHERE r.id_membre = :m AND r.statut = 'en_attente'
         ORDER BY r.date_reservation ASC, r.id ASC"
    );
    $s->execute([':m' => $membre['id']]);
    $reservations = array_map(static function (array $r): array {
        $rang = (int) $r['rang'];
        return [
            'id'     => (int) $r['id'],
            'titre'  => (string) $r['titre'],
            'auteur' => (string) $r['auteur'],
            'rang'   => $rang,
            // "pret" : un exemplaire en rayon est à lui (son rang ne dépasse pas les exemplaires en rayon)
            'pret'   => $rang <= max(0, (int) $r['disponibles']),       ];
    }, $s->fetchAll());

    // Emprunts en cours (non rendus)
    $aujourdhui = date('Y-m-d');
    $s = $pdo->prepare(
        'SELECT l.titre, l.auteur, e.date_prevue
         FROM emprunts e
         JOIN livres l ON l.id = e.id_livre
         WHERE e.id_membre = :m AND e.date_retour IS NULL
         ORDER BY e.date_prevue ASC'
    );
    $s->execute([':m' => $membre['id']]);
    $emprunts = array_map(static fn(array $e): array => [
        'titre'       => (string) $e['titre'],
        'auteur'      => (string) $e['auteur'],
        'date_prevue' => date('d/m/Y', strtotime((string) $e['date_prevue'])),
        'retard'      => (string) $e['date_prevue'] < $aujourdhui,
    ], $s->fetchAll());

    json_response([
        'ok'           => true,
        'membre'       => ['nom' => (string) $infos['nom'], 'email' => (string) $infos['email']],
        'reservations' => $reservations,
        'emprunts'     => $emprunts,
    ]);
} catch (Throwable $e) {
    error_log('[api/mon-espace] ' . $e->getMessage());
    json_response(['ok' => false, 'error' => 'form.err.server'], 500);
}