<?php
// Déconnexion : uniquement par le formulaire (POST + jeton CSRF), pour qu'un lien ou une image
// placés sur une autre page ne puissent pas déconnecter l'utilisateur.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect(url('home'));
csrf_check();
Audit::log('auth.logout');
logout();
redirect(url('login'));
