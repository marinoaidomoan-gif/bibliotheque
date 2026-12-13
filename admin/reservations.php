<?php
/**
 * admin/reservations.php — Gestion des réservations de livres
 *
 * Fonctionnement :
 *  - les lecteurs réservent depuis le site public quand tous les exemplaires sont empruntés
 *  - pour un livre donné, les réservations forment une file d'attente (la plus ancienne d'abord)
 *  - "Transformer en emprunt" est possible seulement si le livre est revenu ET si la réservation
 *    est la première de la file : elle crée l'emprunt et marque la réservation "honorée"
 *  - "Annuler" libère la place dans la file
 *
 * Tous les messages ont une clé de traduction (rs.*) : voir le dictionnaire de app.js.
 * Les styles réutilisent les classes "lv-*" (section 17) et "mb-avatar" (section 18).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_admin();   // page réservée aux administrateurs connectés

const DUREE_PRET_JOURS = 14;   // durée du prêt quand on honore une réservation

$pdo        = db();
$aujourdhui = date('Y-m-d');

/* ============================================================
   1) TRAITEMENT DES FORMULAIRES
   ============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();   // refuse tout formulaire sans le bon jeton de sécurité
    $action = (string) ($_POST['action'] ?? '');
    $id     = (int) ($_POST['id'] ?? 0);

    /* ---------- ANNULER UNE RÉSERVATION ---------- */
    if ($action === 'annuler') {
        try {
            // "AND statut = 'en_attente'" : on ne peut annuler que ce qui est encore en attente
            $s = $pdo->prepare("UPDATE reservations SET statut = 'annulee' WHERE id = :id AND statut = 'en_attente'");
            $s->execute([':id' => $id]);

            if ($s->rowCount() === 1) {
                flash('success', 'Réservation annulée.', 'rs.ok.cancelled');
            } else {
                flash('danger', "Cette réservation n'existe plus ou a déjà été traitée.", 'rs.err.gone');
            }
        } catch (Throwable $e) {
            error_log('[reservations/annuler] ' . $e->getMessage());
            flash('danger', "L'opération n'a pas été effectuée.", 'rs.err.tech');
        }
        redirect('reservations.php');
    }

    /* ---------- HONORER : TRANSFORMER EN EMPRUNT ---------- */
    if ($action === 'honorer') {
        try {
            // Quel livre et quel membre ? (lecture simple, sans verrou)
            $s = $pdo->prepare('SELECT id_livre, id_membre FROM reservations WHERE id = :id');
            $s->execute([':id' => $id]);
            $base = $s->fetch();

            if (!$base) {
                flash('danger', "Cette réservation n'existe plus ou a déjà été traitée.", 'rs.err.gone');
            } else {
                $pdo->beginTransaction();

                // 1) On verrouille d'abord le LIVRE (même ordre que emprunts.php et api/reserver.php)
                $s = $pdo->prepare('SELECT stock FROM livres WHERE id = :id FOR UPDATE');
                $s->execute([':id' => $base['id_livre']]);
                $stock = $s->fetchColumn();

                // 2) puis la réservation : est-elle toujours en attente ?
                $s = $pdo->prepare('SELECT statut FROM reservations WHERE id = :id FOR UPDATE');
                $s->execute([':id' => $id]);
                $statut = $s->fetchColumn();

                // 3) exemplaires actuellement sortis
                $s = $pdo->prepare('SELECT COUNT(*) FROM emprunts WHERE id_livre = :id AND date_retour IS NULL');
                $s->execute([':id' => $base['id_livre']]);
                $nonRendus = (int) $s->fetchColumn();

                // 4) y a-t-il une réservation plus ancienne en attente pour ce livre ?
                $s = $pdo->prepare("SELECT COUNT(*) FROM reservations
                                    WHERE id_livre = :livre AND statut = 'en_attente' AND id < :id");
                $s->execute([':livre' => $base['id_livre'], ':id' => $id]);
                $avant = (int) $s->fetchColumn();

                // Quelle règle est violée, s'il y en a une ? [clé de traduction, texte français]
                $libres = (int) $stock - $nonRendus;   // exemplaires en rayon
                $refus = null;
                if ($stock === false || $statut !== 'en_attente') {
                    $refus = ['rs.err.gone', "Cette réservation n'existe plus ou a déjà été traitée."];
                } elseif ($libres <= 0) {
                    $refus = ['rs.err.unavailable', "Ce livre n'est pas encore disponible : aucun exemplaire n'a été rendu."];
                } elseif ($avant >= $libres) {
                    // Il y a autant (ou plus) de réservations plus anciennes que d'exemplaires en rayon : ce n'est pas son tour
                    $refus = ['rs.err.not_first', 'Une réservation plus ancienne doit être honorée en premier pour ce livre.'];
                }

                if ($refus !== null) {
                    $pdo->rollBack();
                    flash('danger', $refus[1], $refus[0]);
                } else {
                    // Création de l'emprunt (date du jour, retour dans DUREE_PRET_JOURS jours)
                    $pdo->prepare(
                        'INSERT INTO emprunts (id_livre, id_membre, date_emprunt, date_prevue)
                         VALUES (:livre, :membre, :emprunt, :prevue)'
                    )->execute([
                        ':livre'   => $base['id_livre'],
                        ':membre'  => $base['id_membre'],
                        ':emprunt' => $aujourdhui,
                        ':prevue'  => date('Y-m-d', strtotime('+' . DUREE_PRET_JOURS . ' days')),
                    ]);
                    // La réservation est honorée
                    $pdo->prepare("UPDATE reservations SET statut = 'honoree' WHERE id = :id")
                        ->execute([':id' => $id]);
                    $pdo->commit();

                    flash('success',
                        'Emprunt créé : le livre est prêté au membre (retour prévu dans ' . DUREE_PRET_JOURS . ' jours).',
                        'rs.ok.honored', ['n' => DUREE_PRET_JOURS]);
                }
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[reservations/honorer] ' . $e->getMessage());
            flash('danger', "L'opération n'a pas été effectuée.", 'rs.err.tech');
        }
        redirect('reservations.php');
    }
}

/* ============================================================
   2) LECTURE DES DONNÉES
   ============================================================ */

// Nombre de réservations par statut (pastilles de filtre et cartes du haut)
$compteurs = ['en_attente' => 0, 'honoree' => 0, 'annulee' => 0];
foreach ($pdo->query('SELECT statut, COUNT(*) AS n FROM reservations GROUP BY statut')->fetchAll() as $ligne) {
    $compteurs[(string) $ligne['statut']] = (int) $ligne['n'];
}
$nbTotal = array_sum($compteurs);

// Réservations "prêtes à honorer" : en attente et assez d'exemplaires en rayon pour son rang
$nbPretes = (int) $pdo->query(
    "SELECT COUNT(*)
     FROM reservations r
     JOIN v_livres l ON l.id = r.id_livre
     WHERE r.statut = 'en_attente'
       AND (SELECT COUNT(*) FROM reservations r2
            WHERE r2.id_livre = r.id_livre AND r2.statut = 'en_attente' AND r2.id < r.id) < l.disponibles"
)->fetchColumn();

// Filtre du tableau : ?statut=attente | honorees | annulees | toutes (par défaut : en attente)
$filtres = [
    'attente'  => "WHERE r.statut = 'en_attente'",
    'honorees' => "WHERE r.statut = 'honoree'",
    'annulees' => "WHERE r.statut = 'annulee'",
    'toutes'   => '',
];
$filtre = (string) ($_GET['statut'] ?? 'attente');
if (!isset($filtres[$filtre])) {
    $filtre = 'attente';
}

// La clause WHERE vient d'une liste fixe ci-dessus (jamais de l'utilisateur) : pas d'injection possible.
// "rang" = position dans la file d'attente du livre (1 = la plus ancienne en attente).
$reservations = $pdo->query(
    "SELECT r.id, r.date_reservation, r.statut,
            l.titre, l.auteur, l.couverture, l.disponibles,
            m.nom, m.email, m.telephone,
            (SELECT COUNT(*) FROM reservations r2
             WHERE r2.id_livre = r.id_livre AND r2.statut = 'en_attente' AND r2.id < r.id) + 1 AS rang
     FROM reservations r
     JOIN v_livres l ON l.id = r.id_livre
     JOIN membres  m ON m.id = r.id_membre
     {$filtres[$filtre]}
     ORDER BY (r.statut = 'en_attente') DESC, r.date_reservation ASC, r.id ASC
     LIMIT 500"
)->fetchAll();
$nb = count($reservations);

// Couleurs des miniatures et avatars (aucun bleu)
$palette = ['#9E3B2C', '#2D6A57', '#85621F', '#B8470A', '#6B2D3C', '#3F5B3A', '#5A3E2B', '#A63D2F'];

// Pastilles de filtre : clé => [clé de traduction, texte français, compteur]
$pastilles = [
    'attente'  => ['rs.f.pending',   'En attente', $compteurs['en_attente']],
    'honorees' => ['rs.f.honored',   'Honorées',   $compteurs['honoree']],
    'annulees' => ['rs.f.cancelled', 'Annulées',   $compteurs['annulee']],
    'toutes'   => ['rs.f.all',       'Toutes',     $nbTotal],
];

/* ============================================================
   3) AFFICHAGE
   ============================================================ */
$pageTitle    = 'Réservations';
$pageTitleKey = 'admin.reservations';
$pageKey      = 'reservations';
require __DIR__ . '/../includes/header.php';

render_flash();   // messages "Emprunt créé", etc.
?>

<!-- ========== 4 CARTES DE CHIFFRES ========== -->
<div class="lv-stats">
    <article class="lv-stat reveal">
        <span class="lv-stat-ico" aria-hidden="true">
            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21l-7-5-7 5V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"/></svg>
        </span>
        <div><div class="lv-stat-num"><?= $compteurs['en_attente'] ?></div><div class="lv-stat-label" data-i18n="rs.stat.pending">En attente</div></div>
    </article>
    <article class="lv-stat reveal" style="--delay:.05s">
        <span class="lv-stat-ico" aria-hidden="true">
            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M8 12.5l2.5 2.5L16 9.5"/></svg>
        </span>
        <div><div class="lv-stat-num"><?= $nbPretes ?></div><div class="lv-stat-label" data-i18n="rs.stat.ready">Prêtes à honorer</div></div>
    </article>
    <article class="lv-stat reveal" style="--delay:.1s">
        <span class="lv-stat-ico" aria-hidden="true">
            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 1l4 4-4 4"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><path d="M7 23l-4-4 4-4"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/></svg>
        </span>
        <div><div class="lv-stat-num"><?= $compteurs['honoree'] ?></div><div class="lv-stat-label" data-i18n="rs.stat.honored">Honorées</div></div>
    </article>
    <article class="lv-stat reveal" style="--delay:.15s">
        <span class="lv-stat-ico" aria-hidden="true">
            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M4.9 4.9l14.2 14.2"/></svg>
        </span>
        <div><div class="lv-stat-num"><?= $compteurs['annulee'] ?></div><div class="lv-stat-label" data-i18n="rs.stat.cancelled">Annulées</div></div>
    </article>
</div>

<!-- ========== BARRE D'OUTILS : recherche ========== -->
<div class="lv-toolbar">
    <div class="lv-search">
        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"
             stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
        <input type="search" class="input" data-table-filter="#table-reservations" autocomplete="off"
               data-i18n-placeholder="rs.search" data-i18n-aria="rs.search"
               placeholder="Filtrer par livre, membre…" aria-label="Filtrer par livre, membre…">
    </div>
</div>

<!-- Filtres par statut : de simples liens (?statut=...), avec les compteurs -->
<div class="pills lv-pills" role="group" aria-label="Filtres">
    <?php foreach ($pastilles as $cle => [$cleTrad, $texte, $nombre]): ?>
        <a href="reservations.php<?= $cle === 'attente' ? '' : '?statut=' . e($cle) ?>" class="pill<?= $filtre === $cle ? ' active' : '' ?>">
            <span data-i18n="<?= e($cleTrad) ?>"><?= e($texte) ?></span>
            <span class="pill-n"><?= $nombre ?></span>
        </a>
    <?php endforeach; ?>
</div>

<!-- ========== TABLEAU DES RÉSERVATIONS ========== -->
<section class="lv-card">
    <div class="lv-card-head">
        <h2<?= i18n_attrs($nb > 1 ? 'rs.count_other' : 'rs.count_one', ['n' => $nb]) ?>><?= $nb ?> <?= $nb > 1 ? 'réservations' : 'réservation' ?></h2>
    </div>

    <div class="table-wrap lv-table-wrap">
        <table class="table" id="table-reservations">
            <thead>
                <tr>
                    <th data-i18n="ep.col.book">Livre</th>
                    <th data-i18n="ep.col.member">Membre</th>
                    <th data-i18n="rs.col.date">Réservé le</th>
                    <th data-i18n="ep.col.status">Statut</th>
                    <th data-i18n="ep.col.action">Action</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$reservations): ?>
                <tr class="lv-empty-row">
                    <td colspan="5" class="text-muted"
                        data-i18n="<?= $filtre === 'toutes' || $filtre === 'attente' ? 'rs.empty' : 'rs.empty_f' ?>"><?= $filtre === 'toutes' || $filtre === 'attente' ? 'Aucune réservation pour le moment.' : 'Aucune réservation dans cette catégorie.' ?></td>
                </tr>
            <?php endif; ?>

            <?php foreach ($reservations as $r):
                $enAttente = $r['statut'] === 'en_attente';
                $rang      = (int) $r['rang'];
                $dispo     = max(0, (int) $r['disponibles']);
                $pret      = $enAttente && $rang <= $dispo;   // un exemplaire en rayon est à lui : peut être honorée maintenant

                // Badge de statut : [classe, clé de traduction, texte français, variables]
                if ($r['statut'] === 'honoree') {
                    $badge = ['badge-ok', 'rs.st.honored', 'Honorée', []];
                } elseif ($r['statut'] === 'annulee') {
                    $badge = ['badge-no', 'rs.st.cancelled', 'Annulée', []];
                } elseif ($pret) {
                    $badge = ['badge-ok', 'rs.st.ready', 'À honorer', []];
                } elseif ($rang - $dispo === 1) {
                    $badge = ['badge-run', 'rs.st.waiting', 'En attente du retour', []];
                } else {
                    $badge = ['badge-run', 'rs.st.queue', 'File n°' . $rang, ['n' => $rang]];
                }

                $couleurLivre  = $palette[abs(crc32((string) $r['titre'])) % count($palette)];
                $couleurMembre = $palette[abs(crc32((string) $r['nom'])) % count($palette)];
            ?>
                <tr<?= $pret ? ' class="row-ready"' : '' ?>>
                    <td>
                        <div class="lv-book">
                            <?php if (!empty($r['couverture'])): ?>
                                <img class="lv-thumb" loading="lazy" alt=""
                                     src="../assets/uploads/couvertures/<?= e(rawurlencode(basename((string) $r['couverture']))) ?>">
                            <?php else: ?>
                                <span class="lv-thumb" style="--c: <?= e($couleurLivre) ?>"><?= e(mb_strtoupper(mb_substr((string) $r['titre'], 0, 1))) ?></span>
                            <?php endif; ?>
                            <div>
                                <strong class="lv-title"><?= e($r['titre']) ?></strong>
                                <span class="lv-author"><?= e($r['auteur']) ?></span>
                            </div>
                        </div>
                    </td>
                    <td>
                        <div class="lv-book">
                            <span class="mb-avatar" style="--c: <?= e($couleurMembre) ?>" aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string) $r['nom'], 0, 1))) ?></span>
                            <div>
                                <strong class="lv-title"><?= e($r['nom']) ?></strong>
                                <span class="lv-author"><?= e($r['email']) ?><?= !empty($r['telephone']) ? ' · ' . e($r['telephone']) : '' ?></span>
                            </div>
                        </div>
                    </td>
                    <td class="nowrap"><?= e(date('d/m/Y H:i', strtotime((string) $r['date_reservation']))) ?></td>
                    <td><span class="badge <?= e($badge[0]) ?>"<?= i18n_attrs($badge[1], $badge[3]) ?>><?= e($badge[2]) ?></span></td>
                    <td>
                        <?php if ($enAttente): ?>
                            <div class="table-actions">
                                <?php if ($pret): ?>
                                    <!-- Honorer : crée l'emprunt (confirmation traduite, voir admin.js) -->
                                    <form method="post" action="reservations.php"
                                          data-confirm="Prêter « <?= e($r['titre']) ?> » à <?= e($r['nom']) ?> ? Un emprunt sera créé (retour prévu dans <?= DUREE_PRET_JOURS ?> jours)."
                                          data-confirm-i18n="rs.confirm_honor"
                                          data-confirm-vars="<?= e(json_encode(['titre' => $r['titre'], 'nom' => $r['nom'], 'n' => DUREE_PRET_JOURS], JSON_UNESCAPED_UNICODE)) ?>">
                                        <input type="hidden" name="action" value="honorer">
                                        <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                                        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                        <button type="submit" class="btn btn-primary btn-sm" data-i18n="rs.honor">Transformer en emprunt</button>
                                    </form>
                                <?php endif; ?>

                                <!-- Annuler : bouton rouge, donc fenêtre de confirmation rouge -->
                                <form method="post" action="reservations.php"
                                      data-confirm="Annuler la réservation de « <?= e($r['titre']) ?> » par <?= e($r['nom']) ?> ?"
                                      data-confirm-i18n="rs.confirm_cancel"
                                      data-confirm-vars="<?= e(json_encode(['titre' => $r['titre'], 'nom' => $r['nom']], JSON_UNESCAPED_UNICODE)) ?>">
                                    <input type="hidden" name="action" value="annuler">
                                    <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                    <button type="submit" class="btn btn-danger btn-sm" data-i18n="rs.cancel">Annuler</button>
                                </form>
                            </div>
                        <?php else: ?>
                            <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<?php require __DIR__ . '/../includes/footer.php'; ?>