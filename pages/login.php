<?php
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    // limitation des tentatives (par adresse IP et par identifiant, hors session)
    if (($wait = login_throttle((string)post('user'))) > 0) {
        Audit::log('auth.fail', (string)post('user'), 'tentative bloquée (trop d\'échecs)', false);
        flash('err', 'Trop de tentatives échouées : réessayez dans ' . max(1, (int)ceil($wait / 60)) . ' minute(s).');
        redirect(url('login'));
    }
    try {
        login((string)post('user'), (string)($_POST['pass'] ?? ''));
        login_throttle((string)post('user'), false, true);
        Audit::log('auth.login', '', ['rôle' => $_SESSION['role'] ?? '']);
        redirect(url('home'));
    } catch (Throwable $e) {
        login_throttle((string)post('user'), true);
        $_SESSION['auth']['user'] = (string)post('user');
        Audit::log('auth.fail', (string)post('user'), $e->getMessage(), false);
        unset($_SESSION['auth']);
        sleep(1);
        flash('err', $e->getMessage());
        redirect(url('login'));
    }
}
if (is_logged()) redirect(url('home'));

page_start('Connexion');
?>
<div class="login">
  <div class="login-logo" aria-hidden="true">🛡️</div>
  <h1><?= h(cfg('app_name')) ?></h1>
  <p class="login-sub">Administration du domaine <strong><?= h(cfg('realm')) ?></strong></p>
  <form method="post" class="form">
    <?= csrf_field() ?>
    <label>Utilisateur
      <input name="user" autocomplete="username" required autofocus placeholder="administrator">
    </label>
    <label>Mot de passe
      <input name="pass" type="password" autocomplete="current-password" required placeholder="••••••••">
    </label>
    <button class="btn primary block">Se connecter</button>
  </form>
  <p class="login-hint">Formats acceptés : <code>utilisateur</code> · <code><?= h(cfg('netbios')) ?>\utilisateur</code> · <code>utilisateur@<?= h(cfg('realm')) ?></code></p>
</div>
<?php page_end();
