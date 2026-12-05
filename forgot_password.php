<?php
/**
 * Forgot password: files a request for an administrator. The same answer is shown whether or not
 * the account exists, so this page cannot be used to discover usernames.
 */
require_once 'config/database.php';
require_once 'config/session.php';
require_once 'config/rate_limiter.php';
require_once 'config/password_reset.php';

$done = false;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $error = 'Your session expired. Please try again.';
    } else {
        $identifier = trim(is_string($_POST['identifier'] ?? null) ? $_POST['identifier'] : '');
        $note = trim(is_string($_POST['note'] ?? null) ? $_POST['note'] : '');
        $note = function_exists('mb_substr') ? mb_substr($note, 0, 300) : substr($note, 0, 300);
        try {
            $db = (new Database())->getConnection();
            $limiter = new RateLimiter($db);
            if (!$limiter->checkLimit('forgot_password', 3, 900)) {
                $error = 'Too many requests from this device. Please wait 15 minutes, or speak to your administrator directly.';
            } elseif ($identifier === '' || strlen($identifier) > 100) {
                $error = 'Enter your username or email.';
            } else {
                prEnsure($db);
                $q = $db->prepare("SELECT id, username, status FROM users WHERE username = ? OR email = ? LIMIT 2");
                $q->execute([$identifier, $identifier]);
                $matches = $q->fetchAll(PDO::FETCH_ASSOC);
                if (count($matches) === 1 && ($matches[0]['status'] ?? 'active') === 'active') {
                    $user = $matches[0];
                    $pending = $db->prepare("SELECT COUNT(*) FROM password_reset_requests WHERE user_id = ? AND status = 'pending'");
                    $pending->execute([$user['id']]);
                    if ((int)$pending->fetchColumn() === 0) {
                        $db->prepare("INSERT INTO password_reset_requests (user_id, note, ip_address) VALUES (?, ?, ?)")
                           ->execute([$user['id'], $note !== '' ? $note : null, substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45)]);
                        logUserActivity('password_reset_requested', 'Forgot-password request filed', (int)$user['id']);
                        try {
                            $admins = $db->query("SELECT id FROM users WHERE role = 'admin'")->fetchAll(PDO::FETCH_COLUMN);
                            $n = $db->prepare("INSERT INTO notifications (type, title, message, user_id, priority, action_url)
                                               VALUES ('system', ?, ?, ?, 'high', 'user_management.php#resetRequests')");
                            foreach ($admins as $adminId) {
                                $n->execute(['Password reset request', $user['username'] . ' forgot their password and is asking for a new one.', $adminId]);
                            }
                        } catch (PDOException $e) {
                            error_log('Reset request notification failed: ' . $e->getMessage());
                        }
                    }
                }
                $done = true; // same answer either way
            }
        } catch (Throwable $e) {
            error_log('Forgot password failed: ' . $e->getMessage());
            $error = 'The request could not be sent. Please speak to your administrator.';
        }
    }
}
$page_title = 'Forgot password — Classic POS';
?>
<!DOCTYPE html>
<html lang="en">
<head><?php include 'includes/head.php'; ?></head>
<body>
<div class="container" style="max-width:460px;padding-top:8vh;">
    <div class="card shadow-sm">
        <div class="card-body p-4">
            <div class="text-center mb-3">
                <i class="bi bi-key" style="font-size:2.6rem;color:var(--accent, #6366f1)"></i>
                <h1 class="h4 mt-2 mb-1">Forgot your password?</h1>
                <p class="text-muted small mb-0">Your administrator will set a new one for you.</p>
            </div>
            <?php if ($done): ?>
                <div class="alert alert-success">
                    <strong>Request sent.</strong> If that account exists, your administrator has been told.
                    Ask them for your temporary password. When you sign in with it, you will be asked to choose your own new password.
                </div>
                <a href="login.php" class="btn btn-primary w-100"><i class="bi bi-arrow-left"></i> Back to sign in</a>
            <?php else: ?>
                <?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
                <form method="POST" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken()); ?>">
                    <div class="mb-3">
                        <label class="form-label" for="identifier">Username or email</label>
                        <input type="text" class="form-control" id="identifier" name="identifier" maxlength="100" required autofocus>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="note">Message for the administrator <span class="text-muted">(optional)</span></label>
                        <textarea class="form-control" id="note" name="note" rows="2" maxlength="300" placeholder="e.g. I'm at till 2 this morning"></textarea>
                    </div>
                    <button type="submit" class="btn btn-primary w-100"><i class="bi bi-send"></i> Ask for a new password</button>
                </form>
                <div class="text-center mt-3"><a href="login.php" class="small">Back to sign in</a></div>
            <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>
