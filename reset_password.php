<?php
session_start();
require_once "includes/db.php";
require_once "includes/csrf.php";

$errors = [];

// The secret code comes from the link (?token=...) or from the form below
$token = $_POST["token"] ?? $_GET["token"] ?? "";

// ---------- 1. Is this a real, unused, unexpired link? ----------
$token_hash = hash("sha256", $token);

$stmt = $conn->prepare(
    "SELECT reset_id, user_id
     FROM password_resets
     WHERE token_hash = ? AND used = 0 AND expires_at > NOW()"
);
$stmt->bind_param("s", $token_hash);
$stmt->execute();
$reset = $stmt->get_result()->fetch_assoc();
$stmt->close();

// ---------- 2. The person pressed "Save new password" ----------
if ($reset && $_SERVER["REQUEST_METHOD"] == "POST") {
    csrf_check();

    $password = $_POST["password"] ?? "";
    $confirm  = $_POST["confirm_password"] ?? "";

    if (strlen($password) < 8) {
        $errors[] = "Password must be at least 8 characters.";
    }
    if ($password != $confirm) {
        $errors[] = "The two passwords do not match.";
    }

    if (count($errors) == 0) {
        $new_hash = password_hash($password, PASSWORD_DEFAULT);

        // Both changes happen together, or neither happens
        $conn->begin_transaction();

        $stmt = $conn->prepare("UPDATE users SET password_hash = ? WHERE user_id = ?");
        $stmt->bind_param("si", $new_hash, $reset["user_id"]);
        $stmt->execute();
        $stmt->close();

        // Use up the link so it cannot be used again
        $stmt = $conn->prepare("UPDATE password_resets SET used = 1 WHERE reset_id = ?");
        $stmt->bind_param("i", $reset["reset_id"]);
        $stmt->execute();
        $stmt->close();

        $conn->commit();

        $_SESSION["flash_success"] = "Your password has been changed. You can log in now.";
        header("Location: login.php");
        exit;
    }
}

$page_title = "Reset password";
require "includes/header.php";
?>

<h1>Choose a new password</h1>

<?php if (!$reset) { ?>

    <div class="alert alert-error">This reset link is invalid or has expired.</div>
    <p><a href="forgot_password.php">Ask for a new link</a></p>

<?php } else { ?>

    <?php foreach ($errors as $error) { ?>
        <div class="alert alert-error"><?php echo htmlspecialchars($error); ?></div>
    <?php } ?>

    <form method="post" class = "card">
        <?php echo csrf_field(); ?>
        <input class = "option" type="hidden" name="token" value="<?php echo htmlspecialchars($token); ?>">

        <label>New password (at least 8 characters)
            <input class = "option" type="password" name="password" minlength="8" required>
        </label>
        <label>Confirm new password
            <input  class = "option" type="password" name="confirm_password" minlength="8" required>
        </label>
        <button type="submit" class = "btn">Save new password</button>
    </form>

<?php } ?>

<?php require_once "includes/footer.php"; ?>