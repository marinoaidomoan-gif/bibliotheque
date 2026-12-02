/* ============================================================
   membre.js — Formulaires PUBLICS : inscription et réservation
   Contenu :
     1. Fenêtres <dialog> (ouvrir, fermer, passer de l'une à l'autre)
     2. Envoi des formulaires avec fetch() et affichage des messages
     3. Fenêtre de réservation, appelée par catalogue.js : window.Biblio.reserver(livre)

   Les messages d'erreur renvoyés par le serveur sont des CLÉS de traduction :
   ils s'affichent dans la langue choisie, et se retraduisent si on la change
   (attributs data-i18n et data-i18n-vars lus par app.js).
   ============================================================ */
(function () {
    'use strict';

    const API_INSCRIPTION = 'api/inscription.php';
    const API_RESERVATION = 'api/reserver.php';
    const CLE_EMAIL = 'member_email';   // dernier e-mail utilisé (pré-rempli la prochaine fois)

    // Traduction fournie par app.js : t('res.ok', {n: 2}) → "Réservation enregistrée ! Vous êtes n°2…"
    const t = (cle, vars) => (window.App ? window.App.t(cle, vars) : cle);

    // localStorage sans planter s'il est bloqué
    function lire(cle) { try { return localStorage.getItem(cle) || ''; } catch (e) { return ''; } }
    function ecrire(cle, valeur) { try { localStorage.setItem(cle, valeur); } catch (e) { /* ignoré */ } }

    /* ------------------------------------------------------------
       Messages traduisibles
       ------------------------------------------------------------ */
    // Affiche un message (clé de traduction + variables éventuelles)
    function afficher(el, cle, vars) {
        el.setAttribute('data-i18n', cle);
        if (vars) { el.setAttribute('data-i18n-vars', JSON.stringify(vars)); }
        else { el.removeAttribute('data-i18n-vars'); }
        el.textContent = t(cle, vars);
        el.hidden = false;
    }
    // Cache un message d'erreur
    function masquer(el) {
        if (!el) { return; }
        el.hidden = true;
        el.removeAttribute('data-i18n');
        el.removeAttribute('data-i18n-vars');
        el.textContent = '';
    }

    /* ------------------------------------------------------------
       1. FENÊTRES <dialog>
       ------------------------------------------------------------ */
    function ouvrir(dialogue) {
        if (dialogue && typeof dialogue.showModal === 'function' && !dialogue.open) {
            dialogue.showModal();
            document.body.classList.add('modal-open');   // bloque le défilement de la page derrière
        }
    }

    // Boutons qui ouvrent une fenêtre : <button data-dialog-open="id">
    document.querySelectorAll('[data-dialog-open]').forEach(function (bouton) {
        bouton.addEventListener('click', function () {
            ouvrir(document.getElementById(bouton.getAttribute('data-dialog-open')));
        });
    });

    // Boutons "Pas encore membre ? Inscrivez-vous" : on ferme la fenêtre actuelle, on ouvre l'autre
    document.querySelectorAll('[data-switch]').forEach(function (bouton) {
        bouton.addEventListener('click', function () {
            const actuelle = bouton.closest('dialog');
            if (actuelle) { actuelle.close(); }
            ouvrir(document.getElementById(bouton.getAttribute('data-switch')));
        });
    });

    document.querySelectorAll('dialog').forEach(function (dialogue) {
        // Fermeture : bouton croix / Annuler / Fermer, clic sur le fond sombre (Échap est géré par le navigateur)
        dialogue.querySelectorAll('[data-dialog-close]').forEach(function (b) {
            b.addEventListener('click', function () { dialogue.close(); });
        });
        dialogue.addEventListener('click', function (e) { if (e.target === dialogue) { dialogue.close(); } });

        dialogue.addEventListener('close', function () {
            // L'événement "close" arrive après coup : si une autre fenêtre vient de s'ouvrir, on garde le blocage
            if (!document.querySelector('dialog[open]')) { document.body.classList.remove('modal-open'); }

            // On remet la fenêtre à zéro pour la prochaine ouverture
            const form = dialogue.querySelector('form');
            if (!form) { return; }
            if (form.classList.contains('is-done')) {
                form.classList.remove('is-done');
                if (form.id === 'signup-form') { form.reset(); }   // l'e-mail de la réservation est conservé
            }
            form.querySelectorAll('.js-error').forEach(masquer);
        });
    });

    /* ------------------------------------------------------------
       2. ENVOI DES FORMULAIRES
       auSucces(reponse) est appelée quand le serveur répond { ok: true }.
       ------------------------------------------------------------ */
    function brancher(form, url, auSucces) {
        if (!form) { return; }
        const zoneErreur = form.querySelector('.js-error');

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
                try { reponse = await res.json(); } catch (err) { reponse = null; }
                if (!reponse) { reponse = { ok: false, error: 'form.err.server' }; }
            } catch (err) {
                reponse = { ok: false, error: 'form.err.network' };   // pas de connexion
            } finally {
                bouton.disabled = false;
            }

            if (reponse.ok) {
                form.classList.add('is-done');   // le CSS cache le formulaire et montre le message de succès
                auSucces(reponse);
            } else {
                afficher(zoneErreur, reponse.error || 'form.err.server', reponse.vars);
            }
        });
    }

    // Inscription : on mémorise l'e-mail pour pré-remplir la réservation
    const formInscription = document.getElementById('signup-form');
    brancher(formInscription, API_INSCRIPTION, function () {
        ecrire(CLE_EMAIL, formInscription.elements.email.value.trim());
    });

    // Réservation : on affiche le rang dans la file d'attente
    const formReservation = document.getElementById('reserve-form');
    const zoneSucces = document.getElementById('reserve-ok');
    brancher(formReservation, API_RESERVATION, function (reponse) {
        ecrire(CLE_EMAIL, formReservation.elements.email.value.trim());
        if (reponse.position) { afficher(zoneSucces, 'res.ok', { n: reponse.position }); }
        else { afficher(zoneSucces, 'res.ok_plain'); }
    });

    /* ------------------------------------------------------------
       3. RÉSERVATION D'UN LIVRE (appelée par catalogue.js)
       ------------------------------------------------------------ */
    function reserver(livre) {
        if (!formReservation) { return; }
        const dialogue = document.getElementById('reserve-dialog');

        formReservation.classList.remove('is-done');
        formReservation.querySelectorAll('.js-error').forEach(masquer);
        formReservation.elements.id_livre.value = String(livre.id);
        formReservation.elements.email.value = lire(CLE_EMAIL);   // dernier e-mail utilisé, s'il existe

        // Phrase d'introduction avec le titre du livre (retraduite si la langue change)
        afficher(document.getElementById('reserve-intro'), 'res.intro', { titre: livre.titre });

        ouvrir(dialogue);
    }

    // Exposé pour catalogue.js
    window.Biblio = { reserver: reserver };
})();