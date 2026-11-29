<?php
// Actions de glisser-déposer (JSON). Chaque réponse peut contenir « undo » : l'action inverse.
header('Content-Type: application/json; charset=utf-8');
$reply = function (array $r): never { echo json_encode($r, JSON_UNESCAPED_UNICODE); exit; };

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); $reply(['ok' => false, 'msg' => 'Méthode non autorisée.']); }
if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['_csrf'] ?? ''))) {
    http_response_code(400); $reply(['ok' => false, 'msg' => 'Jeton de sécurité expiré : rechargez la page.']);
}

$opCaps = ['set_enabled' => 'user.enable', 'unlock' => 'user.password', 'reset_pwd' => 'user.password', 'must_change' => 'user.password',
           'clear_noexpire' => 'user.enable', 'set_noexpire' => 'objects.manage'];
$op = (string)post('op');
$need = $opCaps[$op] ?? (str_starts_with($op, 'gpo_') ? 'gpo.manage' : (str_starts_with($op, 'dns_') ? 'dns.manage' : 'objects.manage'));
if (!can($need)) { http_response_code(403); $reply(['ok' => false, 'msg' => 'Action non autorisée pour votre rôle (' . ($_SESSION['role'] ?? '?') . ').']); }

$ad = ad();
$base = strtolower($ad->baseDn);
$inDomain = fn(string $dn): bool => $dn !== '' && str_ends_with(strtolower($dn), $base);
$label = fn(string $dn): string => strcasecmp($dn, $ad->baseDn) === 0 ? (string)cfg('realm') : AD::rdnValue($dn);
$items = array_values(array_filter(array_map('strval', (array)($_POST['items'] ?? [])), $inDomain));
$errors = [];
$plural = fn(int $n, string $one, string $many) => $n . ' ' . ($n > 1 ? $many : $one);

try {
    switch ((string)post('op')) {

        // ---- Déplacer des objets dans un conteneur ------------------------
        case 'move':
            $target = (string)post('target');
            if (!$inDomain($target)) throw new RuntimeException('Destination invalide.');
            $t = $ad->read($target, ['objectClass']);
            if (!$t) throw new RuntimeException('Destination introuvable.');
            $tt = strcasecmp($target, $ad->baseDn) === 0 ? 'domain' : AD::typeOf($t);
            if (!AD::isContainerType($tt)) throw new RuntimeException('« ' . $label($target) . ' » n\'est pas un conteneur.');
            $pairs = [];
            foreach ($items as $dn) {
                $lt = strtolower($target); $ld = strtolower($dn);
                if ($lt === $ld || str_ends_with($lt, ',' . $ld)) { $errors[] = '« ' . AD::rdnValue($dn) . ' » ne peut pas être déplacé dans lui-même.'; continue; }
                if (strcasecmp(AD::parentDn($dn), $target) === 0) continue;
                if (strcasecmp($dn, $ad->baseDn) === 0) continue;
                try { $pairs[] = [$ad->move($dn, $target), AD::parentDn($dn)]; }
                catch (Throwable $e) { $errors[] = AD::rdnValue($dn) . ' : ' . $e->getMessage(); }
            }
            $reply(['ok' => (bool)$pairs || !$errors, 'errors' => $errors,
                'msg' => $pairs ? $plural(count($pairs), 'objet déplacé', 'objets déplacés') . ' vers « ' . $label($target) . ' ».' : ($errors ? 'Aucun objet déplacé.' : 'Rien à déplacer.'),
                'undo' => $pairs ? ['op' => 'move_back', 'pairs' => json_encode($pairs)] : null]);

        case 'move_back':
            $pairs = json_decode((string)post('pairs'), true);
            if (!is_array($pairs)) throw new RuntimeException('Annulation impossible.');
            $n = 0; $redo = [];
            foreach ($pairs as [$dn, $parent]) {
                if (!$inDomain((string)$dn) || !$inDomain((string)$parent)) continue;
                try { $redo[] = [$ad->move((string)$dn, (string)$parent), AD::parentDn((string)$dn)]; $n++; }
                catch (Throwable $e) { $errors[] = AD::rdnValue((string)$dn) . ' : ' . $e->getMessage(); }
            }
            $reply(['ok' => $n > 0, 'errors' => $errors, 'msg' => 'Déplacement annulé (' . $plural($n, 'objet', 'objets') . ').',
                    'undo' => $redo ? ['op' => 'move_back', 'pairs' => json_encode($redo)] : null]);

        // ---- Ajouter / retirer des membres d'un groupe --------------------
        case 'add_members':
        case 'remove_members':
            $group = (string)post('group');
            if (!$inDomain($group)) throw new RuntimeException('Groupe invalide.');
            $add = post('op') === 'add_members';
            $done = [];
            foreach ($items as $dn) {
                if (strcasecmp($dn, $group) === 0) { $errors[] = 'Un groupe ne peut pas être membre de lui-même.'; continue; }
                try { $add ? $ad->addValue($group, 'member', $dn) : $ad->removeValue($group, 'member', $dn); $done[] = $dn; }
                catch (Throwable $e) {
                    $msg = $e->getMessage();
                    $errors[] = AD::rdnValue($dn) . ' : ' . (str_contains($msg, 'xists') || str_contains($msg, '20') ? 'déjà membre' : $msg);
                }
            }
            $reply(['ok' => (bool)$done, 'errors' => $errors,
                'msg' => $done ? $plural(count($done), 'objet', 'objets') . ($add ? ' ajouté(s) au groupe « ' : ' retiré(s) du groupe « ') . $label($group) . ' ».' : 'Aucune modification.',
                'undo' => $done ? ['op' => $add ? 'remove_members' : 'add_members', 'group' => $group, 'items' => $done] : null]);

        // ---- Ajouter / retirer un objet de plusieurs groupes ---------------
        case 'add_to_groups':
        case 'remove_from_groups':
            $member = (string)post('member');
            if (!$inDomain($member)) throw new RuntimeException('Objet invalide.');
            $add = post('op') === 'add_to_groups';
            $done = [];
            foreach ($items as $g) {
                if (strcasecmp($g, $member) === 0) { $errors[] = 'Un groupe ne peut pas être membre de lui-même.'; continue; }
                try { $add ? $ad->addValue($g, 'member', $member) : $ad->removeValue($g, 'member', $member); $done[] = $g; }
                catch (Throwable $e) {
                    $msg = $e->getMessage();
                    $errors[] = AD::rdnValue($g) . ' : ' . (str_contains($msg, 'xists') ? 'déjà membre' : $msg);
                }
            }
            $names = implode(', ', array_map(fn($g) => '« ' . AD::rdnValue($g) . ' »', array_slice($done, 0, 3))) . (count($done) > 3 ? '…' : '');
            $reply(['ok' => (bool)$done, 'errors' => $errors,
                'msg' => $done ? ($add ? 'Ajouté à ' : 'Retiré de ') . $plural(count($done), 'groupe', 'groupes') . ' : ' . $names . '.' : 'Aucune modification.',
                'undo' => $done ? ['op' => $add ? 'remove_from_groups' : 'add_to_groups', 'member' => $member, 'items' => $done] : null]);

        // ---- Plusieurs objets -> plusieurs groupes -------------------------
        case 'add_many_to_groups':
            $groups = array_values(array_filter(array_map('strval', (array)($_POST['groups'] ?? [])), $inDomain));
            $pairs = [];
            foreach ($groups as $g) foreach ($items as $m) {
                if (strcasecmp($g, $m) === 0) continue;
                try { $ad->addValue($g, 'member', $m); $pairs[] = [$g, $m]; }
                catch (Throwable $e) { if (!str_contains($e->getMessage(), 'xists')) $errors[] = AD::rdnValue($m) . ' → ' . AD::rdnValue($g) . ' : ' . $e->getMessage(); }
            }
            $reply(['ok' => (bool)$pairs || !$errors, 'errors' => $errors,
                'msg' => $plural(count($items), 'objet ajouté', 'objets ajoutés') . ' à ' . $plural(count($groups), 'groupe', 'groupes') . '.',
                'undo' => $pairs ? ['op' => 'remove_pairs', 'pairs' => json_encode($pairs)] : null]);

        case 'remove_pairs':
            $pairs = json_decode((string)post('pairs'), true) ?: [];
            $n = 0;
            foreach ($pairs as [$g, $m]) {
                if (!$inDomain((string)$g) || !$inDomain((string)$m)) continue;
                try { $ad->removeValue((string)$g, 'member', (string)$m); $n++; } catch (Throwable $e) { $errors[] = $e->getMessage(); }
            }
            $reply(['ok' => $n > 0, 'errors' => $errors, 'msg' => "Ajout annulé ($n appartenance(s) retirée(s))."]);

        // ---- Activer / désactiver / déverrouiller / supprimer -------------
        case 'set_enabled':
            $on = post('on') === '1';
            $done = [];
            foreach ($items as $dn) {
                try { $ad->setUacFlag($dn, AD::UAC_DISABLED, !$on); $done[] = $dn; }
                catch (Throwable $e) { $errors[] = AD::rdnValue($dn) . ' : ' . $e->getMessage(); }
            }
            $reply(['ok' => (bool)$done, 'errors' => $errors,
                'msg' => $plural(count($done), 'compte', 'comptes') . ($on ? ' activé(s).' : ' désactivé(s).'),
                'undo' => $done ? ['op' => 'set_enabled', 'on' => $on ? '0' : '1', 'items' => $done] : null]);

        case 'must_change':
            $n = 0;
            foreach ($items as $dn) { try { $ad->replace($dn, ['pwdLastSet' => ['0']]); $n++; } catch (Throwable $e) { $errors[] = AD::rdnValue($dn) . ' : ' . $e->getMessage(); } }
            $reply(['ok' => $n > 0, 'errors' => $errors, 'msg' => $plural($n, 'compte devra', 'comptes devront') . ' changer de mot de passe à la prochaine connexion.']);

        case 'clear_noexpire':
        case 'set_noexpire':
            $on = post('op') === 'set_noexpire';
            $done = [];
            foreach ($items as $dn) { try { $ad->setUacFlag($dn, AD::UAC_DONT_EXPIRE_PWD, $on); $done[] = $dn; } catch (Throwable $e) { $errors[] = AD::rdnValue($dn) . ' : ' . $e->getMessage(); } }
            $reply(['ok' => (bool)$done, 'errors' => $errors,
                'msg' => $plural(count($done), 'compte', 'comptes') . ($on ? ' : « n\'expire jamais » rétabli.' : ' : le mot de passe expirera désormais normalement.'),
                'undo' => $done ? ['op' => $on ? 'clear_noexpire' : 'set_noexpire', 'items' => $done] : null]);

        case 'unlock':
            $n = 0;
            foreach ($items as $dn) { try { $ad->unlock($dn); $n++; } catch (Throwable $e) { $errors[] = AD::rdnValue($dn) . ' : ' . $e->getMessage(); } }
            $reply(['ok' => $n > 0, 'errors' => $errors, 'msg' => $plural($n, 'compte déverrouillé', 'comptes déverrouillés') . '.']);

        case 'delete':
            $recursive = post('recursive') === '1';
            $n = 0;
            $me = strtolower(AD::samOf((string)($_SESSION['auth']['user'] ?? '')));
            foreach ($items as $dn) {
                $o = $ad->read($dn, ['objectClass', 'sAMAccountName', 'isCriticalSystemObject']);
                if (!$o) continue;
                $t = AD::typeOf($o);
                if (!in_array($t, ['user', 'computer', 'group', 'ou', 'contact'], true) || strcasecmp($dn, $ad->baseDn) === 0) { $errors[] = AD::rdnValue($dn) . ' : suppression non autorisée ici'; continue; }
                if (strtoupper($o['iscriticalsystemobject'][0] ?? '') === 'TRUE') { $errors[] = AD::rdnValue($dn) . ' : objet système protégé'; continue; }
                if (strtolower($o['samaccountname'][0] ?? '') === $me) { $errors[] = AD::rdnValue($dn) . ' : vous ne pouvez pas supprimer votre propre compte'; continue; }
                try { $ad->delete($dn, $recursive && $t === 'ou'); $n++; }
                catch (Throwable $e) { $errors[] = AD::rdnValue($dn) . ' : ' . $e->getMessage(); }
            }
            $reply(['ok' => $n > 0, 'errors' => $errors, 'msg' => $plural($n, 'objet supprimé', 'objets supprimés') . '.']);

        case 'reset_pwd':
            $dn = $items[0] ?? '';
            if ($dn === '') throw new RuntimeException('Compte invalide.');
            $pwd = (string)($_POST['password'] ?? '');
            if ($pwd === '') $pwd = AD::generatePassword();
            $ad->setPassword($dn, $pwd, post('mustChange') === '1');
            if (post('unlock') === '1') $ad->unlock($dn);
            $reply(['ok' => true, 'msg' => 'Mot de passe de « ' . AD::rdnValue($dn) . ' » réinitialisé.', 'password' => $pwd]);

        // ---- GPO : gestion depuis le menu contextuel -----------------------
        case 'gpo_rename':
            $guid = Gpo::checkGuid((string)post('guid'));
            $old = gpo()->get($guid)['displayname'][0] ?? '';
            gpo()->rename($guid, (string)post('name'));
            $reply(['ok' => true, 'msg' => 'GPO renommée en « ' . post('name') . ' ».', 'undo' => ['op' => 'gpo_rename', 'guid' => $guid, 'name' => $old]]);
        case 'gpo_status':
            $guid = Gpo::checkGuid((string)post('guid'));
            $old = (int)(gpo()->get($guid)['flags'][0] ?? 0);
            gpo()->setStatus($guid, (int)post('flags'));
            $reply(['ok' => true, 'msg' => 'État : ' . Gpo::statusLabel((int)post('flags')) . '.', 'undo' => ['op' => 'gpo_status', 'guid' => $guid, 'flags' => (string)$old]]);
        case 'gpo_delete':
            $guid = Gpo::checkGuid((string)post('guid'));
            $name = gpo()->get($guid)['displayname'][0] ?? $guid;
            gpo()->delete($guid);
            $reply(['ok' => true, 'msg' => "GPO « $name » supprimée."]);
        case 'gpo_create':
            $target = (string)post('target');
            $guid = gpo()->create((string)post('name'));
            if ($target !== '' && $inDomain($target)) gpo()->link($target, $guid);
            $reply(['ok' => true, 'msg' => 'GPO « ' . post('name') . ' » créée' . ($target !== '' ? ' et liée à « ' . $label($target) . ' »' : '') . '.', 'go' => url('gpo_view', ['guid' => $guid])]);
        case 'gpo_linkflag':
            $target = (string)post('target'); $guid = Gpo::checkGuid((string)post('guid'));
            if (!$inDomain($target)) throw new RuntimeException('Destination invalide.');
            $flag = post('flag') === 'enforced' ? Gpo::LINK_ENFORCED : Gpo::LINK_DISABLED;
            gpo()->setLinkFlag($target, $guid, $flag, post('on') === '1');
            $txt = $flag === Gpo::LINK_ENFORCED ? (post('on') === '1' ? 'Lien « Appliqué ».' : 'Lien non appliqué.') : (post('on') === '1' ? 'Lien désactivé.' : 'Lien activé.');
            $reply(['ok' => true, 'msg' => $txt, 'undo' => ['op' => 'gpo_linkflag', 'guid' => $guid, 'target' => $target, 'flag' => post('flag'), 'on' => post('on') === '1' ? '0' : '1']]);
        case 'gpo_order':
            $target = (string)post('target'); $guid = Gpo::checkGuid((string)post('guid'));
            if (!$inDomain($target)) throw new RuntimeException('Destination invalide.');
            $dir = post('dir') === 'up' ? -1 : 1;
            gpo()->moveLink($target, $guid, $dir);
            $reply(['ok' => true, 'msg' => 'Ordre de liaison modifié.', 'undo' => ['op' => 'gpo_order', 'guid' => $guid, 'target' => $target, 'dir' => $dir < 0 ? 'down' : 'up']]);
        case 'gpo_block':
            $target = (string)post('target');
            if (!$inDomain($target) || strcasecmp($target, $ad->baseDn) === 0) throw new RuntimeException('Le blocage d\'héritage s\'applique à une OU.');
            $on = !gpo()->blocked($target);
            gpo()->setBlockInheritance($target, $on);
            $reply(['ok' => true, 'msg' => ($on ? 'Héritage bloqué sur « ' : 'Héritage rétabli sur « ') . $label($target) . ' ».', 'undo' => ['op' => 'gpo_block', 'target' => $target]]);

        // ---- DNS ----------------------------------------------------------
        case 'dns_delete':
            $t = (string)post('type');
            if ($t === 'SOA') throw new RuntimeException('Le SOA ne peut pas être supprimé.');
            dns()->delete((string)post('zone'), (string)post('name'), $t, (string)post('data'));
            $reply(['ok' => true, 'msg' => "Enregistrement $t « " . post('name') . ' » supprimé.',
                    'undo' => ['op' => 'dns_add', 'zone' => post('zone'), 'name' => post('name'), 'type' => $t, 'data' => post('data')]]);
        case 'dns_add':
            dns()->add((string)post('zone'), (string)post('name'), (string)post('type'), (string)post('data'));
            $reply(['ok' => true, 'msg' => 'Enregistrement ' . post('type') . ' « ' . post('name') . ' » ajouté.',
                    'undo' => ['op' => 'dns_delete', 'zone' => post('zone'), 'name' => post('name'), 'type' => post('type'), 'data' => Dns::normalizeData((string)post('type'), (string)post('data'))]]);
        case 'dns_update':
            $t = (string)post('type');
            $new = Dns::normalizeData($t, (string)post('data'));
            dns()->update((string)post('zone'), (string)post('name'), $t, (string)post('old'), $new);
            $reply(['ok' => true, 'msg' => "Enregistrement $t « " . post('name') . ' » modifié.',
                    'undo' => ['op' => 'dns_update', 'zone' => post('zone'), 'name' => post('name'), 'type' => $t, 'old' => $new, 'data' => post('old')]]);
        case 'dns_zone_delete':
            $z = (string)post('zone');
            if (strcasecmp($z, (string)cfg('realm')) === 0 || strcasecmp($z, '_msdcs.' . cfg('realm')) === 0) throw new RuntimeException('Les zones principales du domaine ne peuvent pas être supprimées.');
            dns()->zoneDelete($z);
            $reply(['ok' => true, 'msg' => "Zone « $z » supprimée.", 'go' => url('dns')]);

        // ---- GPO : lier / délier / déplacer un lien -----------------------
        case 'gpo_link':
            $target = (string)post('target'); $guid = Gpo::checkGuid((string)post('guid'));
            if (!$inDomain($target)) throw new RuntimeException('Destination invalide.');
            gpo()->link($target, $guid);
            $reply(['ok' => true, 'msg' => '« ' . post('name', $guid) . ' » liée à « ' . $label($target) . ' ».',
                    'undo' => ['op' => 'gpo_unlink', 'guid' => $guid, 'target' => $target, 'name' => post('name')]]);

        case 'gpo_unlink':
            $target = (string)post('target'); $guid = Gpo::checkGuid((string)post('guid'));
            if (!$inDomain($target)) throw new RuntimeException('Destination invalide.');
            gpo()->unlink($target, $guid);
            $reply(['ok' => true, 'msg' => 'Lien vers « ' . $label($target) . ' » supprimé.',
                    'undo' => ['op' => 'gpo_link', 'guid' => $guid, 'target' => $target, 'name' => post('name')]]);

        case 'gpo_movelink':
            $from = (string)post('from'); $target = (string)post('target'); $guid = Gpo::checkGuid((string)post('guid'));
            if (!$inDomain($from) || !$inDomain($target)) throw new RuntimeException('Destination invalide.');
            gpo()->moveLinkTo($from, $target, $guid);
            $reply(['ok' => true, 'msg' => 'Lien de « ' . post('name', $guid) . ' » déplacé de « ' . $label($from) . ' » vers « ' . $label($target) . ' ».',
                    'undo' => ['op' => 'gpo_movelink', 'guid' => $guid, 'from' => $target, 'target' => $from, 'name' => post('name')]]);
    }
    throw new RuntimeException('Action inconnue.');
} catch (Throwable $e) {
    $reply(['ok' => false, 'msg' => $e->getMessage(), 'errors' => $errors]);
}
