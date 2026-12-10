<?php
require_once "includes/db.php";
require_once "includes/csrf.php";

// These start empty. They fill up if the form is sent with mistakes,
// so the user doesn't have to retype everything.
$errors = [];
$full_name = "";
$email = "";
$phone = "";

// Did the user press the Register button?
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    csrf_check();

// 1. Read what the user typed (trim removes spaces at the start and end)
$full_name = trim($_POST["full_name"]);
$email = trim($_POST["email"]);
$phone = trim($_POST["phone"]);
$password = $_POST["password"];
$confirm = $_POST["confirm_password"];

// 2. Check the values
if ($full_name == "") { $errors[] = "Please enter your full name.";
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $errors[] = "Please enter a valid email address.";
}
if (strlen($password) < 8) { $errors[] = "The password must be at least 8 characters.";
}
if ($password != $confirm) {
$errors[] = "The two passwords do not match.";
}

// 3. Check that the email is not already used
if (empty($errors)) {
    $stmt = $conn->prepare("SELECT user_id FROM users WHERE email = ?");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $stmt->store_result();

    if ($stmt->num_rows > 0) { $errors[] = "That email is already registered. Try logging in.";
    }
    $stmt->close();
}

// 4. No mistakes: save the new user
if (empty($errors)) { 

$hash = password_hash($password, PASSWORD_DEFAULT);
$role = "passenger";

$stmt = $conn->prepare(
"INSERT INTO users (full_name, email, phone, password_hash, role)
VALUES (?, ?, ?, ?, ?)"
);
$stmt->bind_param("sssss", $full_name, $email, $phone, $hash, $role);
$stmt->execute();
$stmt->close();

// Send the user to the login page, then stop this page
header("Location: login.php?registered=1");
exit;
}
}

$page_title = "Register";
require "includes/header.php";
?>

<div class="form-narrow">
<h1>Create an Account</h1>

<?php if (!empty($errors))
 { ?>
 <div class="alert alert-error">
<?php foreach ($errors as $error) { ?>
<div><?php echo htmlspecialchars($error); ?></div>
<?php } ?>
</div>
<?php } ?>

<form method="post" class="card">
     <?php echo csrf_field(); ?>
<div class="form-group">
<label for="full_name">Full name</label>
<input class= "option" type="text" id="full_name" name="full_name"
value="<?php echo htmlspecialchars($full_name); ?>" required>
</div>

<div class="form-group">
<label for="email">Email</label>
<input class= "option" type="email" id="email" name="email"
value="<?php echo htmlspecialchars($email); ?>" required>
</div>

<div class="form-group">
<label for="phone">Phone (optional)</label>
<input class= "option" type="text" id="phone" name="phone"
value="<?php echo htmlspecialchars($phone); ?>">
</div>

<div class="form-group">
<label for="password">Password (at least 8 characters)</label>
<input class= "option" type="password" id="password" name="password" required>
</div>

<div class="form-group">
<label for="confirm_password">Confirm password</label>
<input class= "option" type="password" id="confirm_password" name="confirm_password" required>
</div>

<button type="submit" class="btn">Register</button>
</form>

<p>Already registered? <a href="login.php">Log in</a></p>
</div>

<?php require_once "includes/footer.php"; ?>
