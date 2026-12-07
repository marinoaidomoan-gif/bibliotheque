<?php
/**
 * api/deconnexion.php — Déconnexion du membre (réponse JSON)
 * POST : csrf
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/garde-public.php';

garde_public(false);   // POST + CSRF suffisent

deconnecter_membre();
json_response(['ok' => true]);