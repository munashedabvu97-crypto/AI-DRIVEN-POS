<?php
/** Lets a signed-in user set their own password. Required after an administrator gave them a temporary one. */
require_once 'config/database.php';
require_once 'config/session.php';
require_once 'config/password_reset.php';
requireLogin();

$db = (new Database())->getConnection();
$forced = !empty($_SESSION['must_change_password']);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $current = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
    $new = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
    $confirm = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
    $q = $db->prepare('SELECT password FROM users WHERE id = ?');
    $q->execute([$_SESSION['user_id']]);
    $hash = (string)$q->fetchColumn();

    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $error = 'Your session expired. Please try again.';
    } elseif (!$forced && !password_verify($current, $hash)) {
        // When forced, the user has just proved the temporary password by signing in with it.
        $error = 'Your current password is wrong.';
        logUserActivity('change_own_password_failed', 'Wrong current password when changing own password.');
    } elseif (strlen($new) < 8 || strlen($new) > 255) {
        $error = 'Choose a password of at least 8 characters.';
    } elseif (!hash_equals($new, $confirm)) {
        $error = 'The new passwords do not match.';
    } elseif (password_verify($new, $hash)) {
        $error = 'Choose a password that is different from the ' . ($forced ? 'temporary' : 'current') . ' one.';
    } else {
        $newHash = password_hash($new, PASSWORD_DEFAULT);
        prEnsureMustChangeColumn($db);
        $db->prepare('UPDATE users SET password = ?, must_change_password = 0 WHERE id = ?')->execute([$newHash, $_SESSION['user_id']]);
        $_SESSION['pw_fp'] = substr(hash('sha256', $newHash), 0, 16);
        unset($_SESSION['must_change_password']);
        session_regenerate_id(true);
        logUserActivity('change_own_password', $forced ? 'Replaced temporary password with own password.' : 'Changed own password.');
        header('Location: ' . prHomeFor($_SESSION['role'] ?? '') . '?success=' . urlencode('Your new password is saved.'));
        exit;
    }
}
$page_title = 'Choose your password — Classic POS';
?>
<!DOCTYPE html>
<html lang="en">
<head><?php include 'includes/head.php'; ?></head>
<body>
<div class="container" style="max-width:460px;padding-top:8vh;">
    <div class="card shadow-sm">
        <div class="card-body p-4">
            <div class="text-center mb-3">
                <i class="bi bi-shield-lock" style="font-size:2.6rem;color:var(--accent, #6366f1)"></i>
                <h1 class="h4 mt-2 mb-1"><?php echo $forced ? 'Choose your own password' : 'Change your password'; ?></h1>
                <p class="text-muted small mb-0"><?php echo $forced
                    ? 'You signed in with a temporary password from your administrator. Now set a private password only you know.'
                    : 'Enter your current password, then choose a new one.'; ?></p>
            </div>
            <?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
            <form method="POST" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken()); ?>">
                <?php if (!$forced): ?>
                <div class="mb-3"><label class="form-label" for="cp_current">Current password</label>
                    <input type="password" class="form-control" id="cp_current" name="current_password" required autocomplete="off"></div>
                <?php endif; ?>
                <div class="mb-3"><label class="form-label" for="cp_new">New password (at least 8 characters)</label>
                    <input type="password" class="form-control" id="cp_new" name="new_password" minlength="8" maxlength="255" required autocomplete="new-password"></div>
                <div class="mb-3"><label class="form-label" for="cp_confirm">Repeat new password</label>
                    <input type="password" class="form-control" id="cp_confirm" name="confirm_password" minlength="8" maxlength="255" required autocomplete="new-password"></div>
                <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="cp_show"
                    onchange="['cp_current','cp_new','cp_confirm'].forEach(i => { const el = document.getElementById(i); if (el) el.type = this.checked ? 'text' : 'password'; })">
                    <label class="form-check-label" for="cp_show">Show passwords</label></div>
                <button type="submit" class="btn btn-primary w-100"><i class="bi bi-check2-circle"></i> Save my new password</button>
            </form>
            <div class="text-center mt-3"><a href="logout.php" class="small">Sign out</a></div>
        </div>
    </div>
</div>
</body>
</html>
