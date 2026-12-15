/* ============================================================
   membre.js — Espace MEMBRE du site public
   Contenu :
     1. État de connexion (menu : "Espace membre" ou pastille avec le prénom)
     2. Fenêtres <dialog> (ouvrir, fermer, passer de l'une à l'autre)
     3. Formulaires : inscription, connexion, réservation (fetch)
     4. Fenêtre "Mon espace" : réservations, emprunts, annulation, déconnexion
     5. window.Biblio.reserver(livre) : appelée par catalogue.js

   Les messages d'erreur renvoyés par le serveur sont des CLÉS de traduction :
   ils s'affichent dans la langue choisie et se retraduisent si on la change
   (attributs data-i18n et data-i18n-vars lus par app.js).

   Règle importante : le site n'affiche "connecté" QUE si le serveur a renvoyé
   un membre réel. Sinon on montre une erreur (et le détail dans la console, F12).
   ============================================================ */
(function () {
    'use strict';

    const API = {
        inscription: 'api/inscription.php',
        connexion: 'api/connexion.php',
        deconnexion: 'api/deconnexion.php',
        reserver: 'api/reserver.php',
        espace: 'api/mon-espace.php'
    };
    const CLE_EMAIL = 'member_email';   // dernier e-mail utilisé (pré-rempli à la prochaine connexion)

    // Traduction fournie par app.js : t('res.ok', {n: 2})
    const t = (cle, vars) => (window.App ? window.App.t(cle, vars) : cle);

    // localStorage sans planter s'il est bloqué
    function lire(cle) { try { return localStorage.getItem(cle) || ''; } catch (e) { return ''; } }
    function ecrire(cle, valeur) { try { localStorage.setItem(cle, valeur); } catch (e) { /* ignoré */ } }

    // Crée un élément : el('p', 'classe', 'texte')
    function el(tag, classe, texte) {
        const n = document.createElement(tag);
        if (classe) { n.className = classe; }
        if (texte !== undefined && texte !== null) { n.textContent = texte; }
        return n;
    }
    // Crée un élément traduit automatiquement (et retraduit si la langue change)
    function elT(tag, classe, cle, vars) {
        const n = el(tag, classe);
        n.setAttribute('data-i18n', cle);
        if (vars) { n.setAttribute('data-i18n-vars', JSON.stringify(vars)); }
        n.textContent = t(cle, vars);
        return n;
    }

    // Affiche un message traduisible dans un élément existant
    function afficher(zone, cle, vars) {
        if (!zone) { return; }
        zone.setAttribute('data-i18n', cle);
        if (vars) { zone.setAttribute('data-i18n-vars', JSON.stringify(vars)); }
        else { zone.removeAttribute('data-i18n-vars'); }
        zone.textContent = t(cle, vars);
        zone.hidden = false;
    }
    function masquer(zone) {
        if (!zone) { return; }
        zone.hidden = true;
        zone.removeAttribute('data-i18n');
        zone.removeAttribute('data-i18n-vars');
        zone.textContent = '';
    }

    /* ------------------------------------------------------------
       1. ÉTAT DE CONNEXION
       PHP pose l'attribut "hidden" sur le bon bouton au chargement ;
       ici on le change quand le visiteur se connecte ou se déconnecte.
       ------------------------------------------------------------ */
    const boutonInvite = document.getElementById('member-guest');
    const boutonMembre = document.getElementById('member-user');

    const etat = {
        connecte: !!boutonMembre && !boutonMembre.hidden,
        livre: null,    // livre que le visiteur voulait réserver avant de se connecter
        courant: null   // livre dont la fenêtre de réservation est ouverte
    };

    function premierMot(nom) { return (nom || '').trim().split(/\s+/)[0] || ''; }

    function majConnecte(nom) {
        etat.connecte = true;
        if (boutonInvite) { boutonInvite.hidden = true; }
        if (boutonMembre) {
            boutonMembre.hidden = false;
            document.getElementById('member-initial').textContent = (nom || '?').trim().charAt(0).toUpperCase();
            document.getElementById('member-name').textContent = premierMot(nom);
        }
    }

    function majDeconnecte() {
        etat.connecte = false;
        if (boutonMembre) { boutonMembre.hidden = true; }
        if (boutonInvite) { boutonInvite.hidden = false; }
    }

    /* ------------------------------------------------------------
       2. FENÊTRES <dialog>
       ------------------------------------------------------------ */
    function ouvrir(dialogue) {
        if (!dialogue || typeof dialogue.showModal !== 'function' || dialogue.open) { return; }

        // Connexion : on pré-remplit le dernier e-mail utilisé
        if (dialogue.id === 'login-dialog') {
            const champ = dialogue.querySelector('input[name="email"]');
            if (champ && !champ.value) { champ.value = lire(CLE_EMAIL); }
        }
        dialogue.showModal();
        document.body.classList.add('modal-open');   // bloque le défilement de la page derrière
    }

    // Boutons qui ouvrent une fenêtre : <button data-dialog-open="id">
    document.querySelectorAll('[data-dialog-open]').forEach(function (bouton) {
        bouton.addEventListener('click', function () {
            ouvrir(document.getElementById(bouton.getAttribute('data-dialog-open')));
        });
    });

    // Liens "Pas encore membre ? Inscrivez-vous" : on ferme la fenêtre actuelle, on ouvre l'autre
    document.querySelectorAll('[data-switch]').forEach(function (bouton) {
        bouton.addEventListener('click', function () {
            const actuelle = bouton.closest('dialog');
            if (actuelle) { actuelle.close(); }
            ouvrir(document.getElementById(bouton.getAttribute('data-switch')));
        });
    });

    document.querySelectorAll('dialog').forEach(function (dialogue) {
        // Fermeture : croix / Annuler / Fermer, clic sur le fond sombre (Échap est géré par le navigateur)
        dialogue.querySelectorAll('[data-dialog-close]').forEach(function (b) {
            b.addEventListener('click', function () { dialogue.close(); });
        });
        dialogue.addEventListener('click', function (e) { if (e.target === dialogue) { dialogue.close(); } });

        dialogue.addEventListener('close', function () {
            // L'événement "close" arrive après coup : si une autre fenêtre vient de s'ouvrir, on ne touche à rien
            if (!document.querySelector('dialog[open]')) {
                document.body.classList.remove('modal-open');
                etat.livre = null;   // le visiteur a abandonné : on oublie la réservation en attente
            }

            // On remet la fenêtre à zéro pour la prochaine ouverture
            const form = dialogue.querySelector('form');
            if (form) {
                if (form.classList.contains('is-done')) {
                    form.classList.remove('is-done');
                    if (form.id === 'signup-form') { form.reset(); }
                }
                form.querySelectorAll('.js-error, .js-pending').forEach(masquer);
            }
        });
    });

    /* ------------------------------------------------------------
       3. FORMULAIRES
       brancher(form, url, options) : envoie le formulaire avec fetch().
         options.exigerMembre : la réponse doit contenir le membre (inscription, connexion),
                                sinon on affiche une erreur au lieu de "connecté"
         options.auSucces(reponse, form) : appelée en cas de succès ; renvoie false pour ne PAS
                                afficher le message de succès du formulaire
       ------------------------------------------------------------ */
    function brancher(form, url, options) {
        if (!form) { return; }
        const zoneErreur = form.querySelector('.js-error');
        const exigerMembre = !!(options && options.exigerMembre);
        const auSucces = (options && options.auSucces) || function () {};

        form.addEventListener('submit', async function (e) {
            e.preventDefault();
            masquer(zoneErreur);

            const bouton = form.querySelector('button[type="submit"]');
            bouton.disabled = true;   // évite le double envoi

            let reponse;
            try {
                const res = await fetch(url, {
                    method: 'POST',
                    body: new FormData(form),
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin'
                });
                let texte = '';
                try { texte = await res.text(); reponse = JSON.parse(texte); } catch (err) { reponse = null; }
                if (!reponse) {
                    // Le serveur n'a pas répondu en JSON (erreur PHP ?) : le détail est dans la console (F12)
                    console.error('[membre] Réponse inattendue de ' + url + ' (HTTP ' + res.status + ') :', texte.slice(0, 400));
                    reponse = { ok: false, error: 'form.err.server' };
                }
            } catch (err) {
                reponse = { ok: false, error: 'form.err.network' };   // pas de connexion
            } finally {
                bouton.disabled = false;
            }

            // Inscription / connexion : sans membre dans la réponse, on ne prétend PAS être connecté
            if (reponse.ok && exigerMembre && !(reponse.membre && reponse.membre.nom)) {
                console.error('[membre] Réponse sans membre :', url, reponse);
                reponse = { ok: false, error: 'form.err.server' };
            }

            if (reponse.ok) {
                if (auSucces(reponse, form) !== false) { form.classList.add('is-done'); }
                return;
            }

            // Session expirée pendant une réservation : on repasse en mode visiteur et on propose de se reconnecter
            if (reponse.error === 'res.err.login') {
                majDeconnecte();
                if (form.id === 'reserve-form' && etat.courant) {
                    demanderConnexion(etat.courant, 'res.err.login');
                    return;
                }
            }
            afficher(zoneErreur, reponse.error || 'form.err.server', reponse.vars);
        });
    }

    // Ouvre la fenêtre de connexion pour réserver un livre (éventuellement avec un message d'erreur)
    function demanderConnexion(livre, cleErreur) {
        etat.livre = livre;
        const dialogue = document.getElementById('login-dialog');
        const ouverte = document.querySelector('dialog[open]');
        if (ouverte) { ouverte.close(); }

        afficher(dialogue.querySelector('.js-pending'), 'member.login_pending', { titre: livre.titre });
        if (cleErreur) { afficher(dialogue.querySelector('.js-error'), cleErreur); }
        ouvrir(dialogue);
    }

    // Après une connexion ou une inscription réussie :
    //  - s'il y avait une réservation en attente, on la continue (fenêtre de réservation)
    //  - sinon on ferme la fenêtre (connexion) ou on affiche le message de bienvenue (inscription)
    function apresConnexion(form, messageDeBienvenue) {
        ecrire(CLE_EMAIL, form.elements.email.value.trim());
        const dialogue = form.closest('dialog');

        if (etat.livre) {
            const livre = etat.livre;
            etat.livre = null;
            dialogue.close();
            ouvrirReservation(livre);
            return false;
        }
        if (messageDeBienvenue) { return true; }

        form.reset();
        dialogue.close();
        return false;
    }

    brancher(document.getElementById('signup-form'), API.inscription, {
        exigerMembre: true,
        auSucces: function (rep, form) {
            majConnecte(rep.membre.nom);
            return apresConnexion(form, true);
        }
    });

    brancher(document.getElementById('login-form'), API.connexion, {
        exigerMembre: true,
        auSucces: function (rep, form) {
            majConnecte(rep.membre.nom);
            return apresConnexion(form, false);
        }
    });

    const formReservation = document.getElementById('reserve-form');
    const zoneSucces = document.getElementById('reserve-ok');
    brancher(formReservation, API.reserver, {
        auSucces: function (rep) {
            if (rep.pret) { afficher(zoneSucces, 'res.ok_ready'); }                           // exemplaire mis de côté
            else if (rep.position) { afficher(zoneSucces, 'res.ok', { n: rep.position }); }   // file d'attente
            else { afficher(zoneSucces, 'res.ok_plain'); }
            return true;
        }
    });

    /* ------------------------------------------------------------
       4. FENÊTRE "MON ESPACE"
       ------------------------------------------------------------ */
    const dialogCompte = document.getElementById('account-dialog');
    const listeRes = document.getElementById('acct-reservations');
    const listeEmp = document.getElementById('acct-loans');
    const zoneErreurCompte = dialogCompte ? dialogCompte.querySelector('.js-error') : null;

    function jeton() {
        const champ = document.getElementById('acct-csrf');
        return champ ? champ.value : '';
    }

    // Une ligne de réservation : titre, rang dans la file (ou "prêt"), bouton Annuler
    function ligneReservation(r) {
        const li = el('li', 'acct-item' + (r.pret ? ' acct-item-ready' : ''));
        const texte = el('div');
        texte.appendChild(el('strong', null, r.titre));
        texte.appendChild(el('small', null, r.auteur));
        li.appendChild(texte);

        const cote = el('div', 'acct-side');
        cote.appendChild(r.pret
            ? elT('span', 'badge badge-ok', 'acct.ready')
            : elT('span', 'badge badge-run', 'acct.queue', { n: r.rang }));
        const annuler = elT('button', 'btn btn-outline btn-sm', 'acct.cancel');
        annuler.type = 'button';
        annuler.dataset.cancel = String(r.id);
        cote.appendChild(annuler);
        li.appendChild(cote);
        return li;
    }

    // Une ligne d'emprunt : titre, date de retour, badge si en retard
    function ligneEmprunt(e) {
        const li = el('li', 'acct-item' + (e.retard ? ' acct-item-late' : ''));
        const texte = el('div');
        texte.appendChild(el('strong', null, e.titre));
        texte.appendChild(elT('small', null, 'acct.due', { d: e.date_prevue }));
        li.appendChild(texte);
        if (e.retard) {
            const cote = el('div', 'acct-side');
            cote.appendChild(elT('span', 'badge badge-late', 'acct.late'));
            li.appendChild(cote);
        }
        return li;
    }

    function remplir(liste, lignes, cleVide) {
        liste.textContent = '';
        if (!lignes.length) { liste.appendChild(elT('li', 'acct-empty', cleVide)); return; }
        lignes.forEach(function (l) { liste.appendChild(l); });
    }

    async function chargerEspace() {
        masquer(zoneErreurCompte);
        try {
            const res = await fetch(API.espace, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

            // Le serveur ne te reconnaît pas (session expirée) : on repasse en visiteur
            // et on ouvre la connexion avec un message, au lieu de fermer la fenêtre sans rien dire
            if (res.status === 401) {
                majDeconnecte();
                dialogCompte.close();
                const dialogueConnexion = document.getElementById('login-dialog');
                afficher(dialogueConnexion.querySelector('.js-error'), 'res.err.login');
                ouvrir(dialogueConnexion);
                return;
            }
            const d = await res.json();
            if (!d.ok) { afficher(zoneErreurCompte, d.error || 'form.err.server'); return; }

            document.getElementById('acct-initial').textContent = d.membre.nom.trim().charAt(0).toUpperCase();
            document.getElementById('acct-name').textContent = d.membre.nom;
            document.getElementById('acct-email').textContent = d.membre.email;

            remplir(listeRes, d.reservations.map(ligneReservation), 'acct.no_res');
            remplir(listeEmp, d.emprunts.map(ligneEmprunt), 'acct.no_loans');
        } catch (err) {
            console.error('[membre] Mon espace :', err);
            afficher(zoneErreurCompte, 'form.err.network');
        }
    }

    // Clic sur la pastille du menu : on ouvre "Mon espace" et on charge les données
    if (boutonMembre && dialogCompte) {
        boutonMembre.addEventListener('click', function () {
            ouvrir(dialogCompte);
            chargerEspace();
        });
    }

    // Annulation d'une réservation (un seul écouteur pour toute la liste)
    if (listeRes) {
        listeRes.addEventListener('click', async function (e) {
            const bouton = e.target.closest('[data-cancel]');
            if (!bouton) { return; }
            if (!window.confirm(t('acct.confirm_cancel'))) { return; }

            bouton.disabled = true;
            const donnees = new FormData();
            donnees.append('action', 'annuler');
            donnees.append('id', bouton.dataset.cancel);
            donnees.append('csrf', jeton());

            try {
                const res = await fetch(API.espace, {
                    method: 'POST', body: donnees, headers: { Accept: 'application/json' }, credentials: 'same-origin'
                });
                const rep = await res.json().catch(function () { return null; });
                if (!rep || !rep.ok) { afficher(zoneErreurCompte, (rep && rep.error) || 'form.err.server'); }
            } catch (err) {
                afficher(zoneErreurCompte, 'form.err.network');
            }
            chargerEspace();   // on rafraîchit la liste dans tous les cas
        });
    }

    // Déconnexion
    const boutonDeconnexion = document.getElementById('logout-btn');
    if (boutonDeconnexion) {
        boutonDeconnexion.addEventListener('click', async function () {
            const donnees = new FormData();
            donnees.append('csrf', jeton());
            try {
                await fetch(API.deconnexion, {
                    method: 'POST', body: donnees, headers: { Accept: 'application/json' }, credentials: 'same-origin'
                });
            } catch (err) { /* même hors ligne, on repasse le menu en mode visiteur */ }
            majDeconnecte();
            dialogCompte.close();
        });
    }

    /* ------------------------------------------------------------
       5. RÉSERVATION D'UN LIVRE (appelée par catalogue.js)
       ------------------------------------------------------------ */
    function ouvrirReservation(livre) {
        if (!formReservation) { return; }
        etat.courant = livre;
        formReservation.classList.remove('is-done');
        formReservation.querySelectorAll('.js-error').forEach(masquer);
        formReservation.elements.id_livre.value = String(livre.id);

        // Phrase d'introduction avec le titre du livre : livre disponible → mis de côté, sinon file d'attente
        afficher(document.getElementById('reserve-intro'), livre.disponible ? 'res.intro_free' : 'res.intro', { titre: livre.titre });
        ouvrir(document.getElementById('reserve-dialog'));
    }

    function reserver(livre) {
        if (etat.connecte) {
            ouvrirReservation(livre);
            return;
        }
        // Pas connecté : on ouvre la connexion, et la réservation continuera après
        demanderConnexion(livre);
    }

    // Exposé pour catalogue.js
    window.Biblio = { reserver: reserver, estConnecte: function () { return etat.connecte; } };
})();