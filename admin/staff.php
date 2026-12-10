<?php
require_once "../includes/admin_guard.php";
require_once "../includes/db.php";
require_once "../includes/csrf.php";

// Only administrators may create staff accounts
if (!$is_admin) {
    http_response_code(403);
    echo "<p>Access denied. Only administrators can manage staff. ";
    echo "<a href='index.php'>Back to the dashboard</a></p>";
    exit;
}

$errors = [];
$form = ["full_name" => "", "email" => "", "phone" => "", "role" => "operator"];

// ---------- 1. The administrator pressed "Create account" ----------
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    csrf_check();

    //csrf_check();

    $form["full_name"] = trim($_POST["full_name"]);
    $form["email"]     = trim($_POST["email"]);
    $form["phone"]     = trim($_POST["phone"]);
    $form["role"]      = trim($_POST["role"]);
    $password          = $_POST["password"];

    if ($form["full_name"] == "") {
        $errors[] = "Please enter the full name.";
    }
    if (!filter_var($form["email"], FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please enter a valid email address.";
    }
    if (strlen($password) < 8) {
        $errors[] = "The password must be at least 8 characters.";
    }
    // Only these two roles may be created here. Never trust the form's value.
    if (!in_array($form["role"], ["administrator", "operator"])) {
        $errors[] = "Please choose a role.";
    }

    if (empty($errors)) {
        $hash = password_hash($password, PASSWORD_DEFAULT);

        try {
            $stmt = $conn->prepare(
                "INSERT INTO users (full_name, email, phone, password_hash, role)
                 VALUES (?, ?, ?, ?, ?)"
            );
            $stmt->bind_param("sssss", $form["full_name"], $form["email"], $form["phone"], $hash, $form["role"]);
            $stmt->execute();
            $stmt->close();

            $_SESSION["flash_success"] = "Account created for " . $form["full_name"]
                . " (" . $form["role"] . "). Give them the email and the password you chose.";
            header("Location: staff.php");
            exit;

        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() == 1062) {
                $errors[] = "That email is already registered.";
            } else {
                $errors[] = "Something went wrong. Please try again.";
            }
        }
    }
}

// ---------- 2. The current staff ----------
$staff = $conn->query(
    "SELECT full_name, email, phone, role
     FROM users
     WHERE role IN ('administrator', 'operator')
     ORDER BY role, full_name"
)->fetch_all(MYSQLI_ASSOC);

$flash_success = "";
if (isset($_SESSION["flash_success"])) {
    $flash_success = $_SESSION["flash_success"];
    unset($_SESSION["flash_success"]);
}

$admin_page = "staff";
$page_title = "Manage staff";
require "../includes/header.php";
require "../includes/admin_nav.php";
?>

<h1>Staff</h1>

<?php if ($flash_success != "") { ?>
    <div class="alert alert-success"><?php echo htmlspecialchars($flash_success); ?></div>
<?php } ?>
<?php if (!empty($errors)) { ?>
    <div class="alert alert-error">
        <?php foreach ($errors as $error) { ?>
            <div><?php echo htmlspecialchars($error); ?></div>
        <?php } ?>
    </div>
<?php } ?>

<form method="post" class="card">
    <?php //echo csrf_field(); ?>
    <h2>Add a staff member</h2>
    <div class="form-row">

        <div class="form-group">
            <label for="full_name">Full name</label>
            <input class="option" type="text" id="full_name" name="full_name"
                   value="<?php echo htmlspecialchars($form["full_name"]); ?>">
        </div>

        <div class="form-group">
            <label for="email">Email</label>
            <input class="option" type="email" id="email" name="email"
                   value="<?php echo htmlspecialchars($form["email"]); ?>">
        </div>

        <div class="form-group">
            <label for="phone">Phone (optional)</label>
            <input class="option" type="text" id="phone" name="phone"
                   value="<?php echo htmlspecialchars($form["phone"]); ?>">
        </div>

        <div class="form-group">
            <label for="password">Password (at least 8 characters)</label>
            <input  class="option" type="password" id="password" name="password">
        </div>

        <div class="form-group">
            <label for="role">Role</label>
            <select class="option" id="role" name="role">
                <option value="operator" <?php if ($form["role"] == "operator") { echo "selected"; } ?>>Operator (manages buses and trips)</option>
                <option class="option" value="administrator" <?php if ($form["role"] == "administrator") { echo "selected"; } ?>>Administrator (full access)</option>
            </select>
        </div>

        <button type="submit" class="btn">Create account</button>
    </div>
    <?php echo csrf_field(); ?>
</form>

<h2>Current staff</h2>

<div class="table-wrap">
<table>
    <tr>
        <th>Name</th>
        <th>Email</th>
        <th>Phone</th>
        <th>Role</th>
    </tr>
    <?php foreach ($staff as $s) { ?>
        <tr>
            <td><?php echo htmlspecialchars($s["full_name"]); ?></td>
            <td><?php echo htmlspecialchars($s["email"]); ?></td>
            <td><?php echo htmlspecialchars($s["phone"]); ?></td>
            <td><span class="badge badge-<?php echo $s["role"] == "administrator" ? "confirmed" : "completed"; ?>">
                <?php echo htmlspecialchars(ucfirst($s["role"])); ?></span></td>
        </tr>
    <?php } ?>
</table>
</div>

<?php require_once "../includes/footer.php"; ?>