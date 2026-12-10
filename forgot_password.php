<?php
session_start();
require_once "includes/db.php";
require_once "includes/csrf.php";
require_once "includes/mail.php";

// A logged-in person has no need for this page
if (isset($_SESSION["user_id"])) {
    header("Location: index.php");
    exit;
}

// TEST MODE: XAMPP cannot send emails, so we show the link on the page.
// In a real system this would be false and the link would be emailed.
//$test_mode = true;

$message    = "";
$reset_link = "";
$email_sent = false;

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    csrf_check();

    $email = trim($_POST["email"] ?? "");

    // 1. Is there a user with this email?
   $stmt = $conn->prepare("SELECT user_id, full_name FROM users WHERE email = ?");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($user) {
        // 2. Make a random secret code, and store only a scrambled copy of it
        $token      = bin2hex(random_bytes(32));
        $token_hash = hash("sha256", $token);

        // 3. Cancel any older reset links this person had
        $stmt = $conn->prepare("UPDATE password_resets SET used = 1 WHERE user_id = ? AND used = 0");
        $stmt->bind_param("i", $user["user_id"]);
        $stmt->execute();
        $stmt->close();

        // 4. Save the new request. It stops working after 1 hour.
        $stmt = $conn->prepare(
            "INSERT INTO password_resets (user_id, token_hash, expires_at)
             VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))"
        );
        $stmt->bind_param("is", $user["user_id"], $token_hash);
        $stmt->execute();
        $stmt->close();

               $reset_link = "reset_password.php?token=" . $token;
        $full_link  = "http://localhost/bus-booking/" . $reset_link;

        $body = "Hello " . $user["full_name"] . ",\n\n"
              . "Use this link to choose a new password (valid for 1 hour):\n"
              . $full_link . "\n\n"
              . "If you did not ask for this, please ignore this email.";

        $email_sent = send_mail($email, $user["full_name"], "Reset your password", $body);
    }

    // The SAME message whether or not the email exists,
    // so nobody can use this page to find out who is registered.
    $message = "A reset link sent to the email.";
}

$page_title = "Forgot password";
require "includes/header.php";
?>

<h1>Forgot your password?</h1>
<p>Enter your email to  create a link to choose a new password.</p>

<?php if ($message != "") { ?>
    <div class="alert alert-success"><?php echo htmlspecialchars($message); ?></div>
<?php } ?>

<?php if ($reset_link != "" && !$email_sent) { ?>
    <div class="card">
        <p>The email could not be sent, so here is your link instead:</p>
        <p><a class = "trip-back" href="<?php echo htmlspecialchars($reset_link); ?>">Click here to reset your password</a></p>
    </div>
<?php } ?>

<form method="post"  class="card">
    <?php echo csrf_field(); ?>
    <label>Email
        <input class="option" type="email" name="email" required>
    </label>
    <button type="submit" class = "btn" >Create reset link</button>
</form>

<p><a href="login.php">Back to log in</a></p>

<?php require "includes/footer.php"; ?>
